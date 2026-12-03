<?php

namespace Modules\Transport\Http\Controllers;

use App\Exceptions\DeskRefusal;
use App\Http\Controllers\Controller;
use App\Models\Island;
use App\Services\Payments\CustomerSlip;
use App\Support\CompanyDetails;
use App\Support\Services;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Modules\Telegram\Services\Notifier;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\BoatRoute;
use Modules\Transport\Models\Sailing;
use Modules\Transport\Services\BoatTicketPdf;
use Modules\Transport\Services\TransportDesk;
use Modules\Transport\Support\TicketQr;
use Symfony\Component\HttpFoundation\Response;

/**
 * Booking a boat online — docs/TRANSPORT_PLAN.md, T2. Search by from, to and
 * date; pick a sailing; name the passengers; the seats are held and the
 * booker is sent to their tickets, a random link that is their only key.
 */
class BoatController extends Controller
{
    public function index(Request $request): View
    {
        $routes = BoatRoute::query()->where('is_active', true)->with(['origin', 'destination'])->get();
        $from = $request->integer('from') ?: null;
        $to = $request->integer('to') ?: null;
        $date = $this->date($request->query('date'));

        $sailings = Sailing::query()
            ->onSale()
            ->whereHas('route', fn ($q) => $q->where('is_active', true)
                ->when($from, fn ($q) => $q->where('origin_island_id', $from))
                ->when($to, fn ($q) => $q->where('destination_island_id', $to)))
            ->whereBetween('departs_at', [$date->startOfDay(), $date->addDays(6)->endOfDay()])
            ->with(['route.origin', 'route.destination', 'vessel'])
            ->orderBy('departs_at')
            ->limit(60)
            ->get();

        return view('transport.index', [
            'origins' => $this->islands($routes->pluck('origin_island_id')),
            'destinations' => $this->islands($routes->pluck('destination_island_id')),
            'from' => $from,
            'to' => $to,
            'date' => $date,
            'sailings' => $sailings,
            'selling' => Services::state('transport') === Services::ON,
        ]);
    }

    public function book(Sailing $sailing, TransportDesk $desk): View
    {
        abort_unless($this->sells($sailing), 404);

        return view('transport.book', [
            'sailing' => $sailing->load(['route.origin', 'route.destination', 'vessel']),
            // Follow-ups plan, item 6: the same operator's boats back, within 30 days.
            'returns' => $desk->returnsFor($sailing),
        ]);
    }

    public function store(Request $request, Sailing $sailing, TransportDesk $desk, Notifier $notifier): RedirectResponse
    {
        abort_unless($this->sells($sailing), 404);

        // A field a person never sees; a bot fills it in.
        if (filled($request->input('website'))) {
            return redirect()->route('transport.index');
        }

        $data = $request->validate([
            'contact_name' => ['required', 'string', 'max:120'],
            'contact_phone' => ['required', 'string', 'max:30'],
            'contact_email' => ['nullable', 'email', 'max:190'],
            'passengers' => ['required', 'array', 'min:1', 'max:10'],
            'passengers.*.full_name' => ['nullable', 'string', 'max:120'],
            'passengers.*.is_child' => ['nullable', 'boolean'],
            'return_sailing_id' => ['nullable', 'integer'],
        ]);

        $passengers = array_values(array_map(
            fn (array $p): array => ['full_name' => (string) ($p['full_name'] ?? ''), 'is_child' => (bool) ($p['is_child'] ?? false)],
            $data['passengers'],
        ));

        $return = filled($data['return_sailing_id'] ?? null)
            ? Sailing::query()->find((int) $data['return_sailing_id'])
            : null;

        if (filled($data['return_sailing_id'] ?? null) && ($return === null || ! $this->sells($return))) {
            return back()->withInput()->withErrors(['return_sailing_id' => __('messages.That return sailing is no longer on sale.')]);
        }

        try {
            $bookings = $return === null
                ? [$desk->book($sailing, $passengers, $data['contact_name'], $data['contact_phone'],
                    heldUntil: $this->heldUntil($sailing), contactEmail: $data['contact_email'] ?? null)]
                : $desk->bookReturn($sailing, $return, $passengers, $data['contact_name'], $data['contact_phone'],
                    heldUntil: $this->heldUntil($sailing), contactEmail: $data['contact_email'] ?? null);
        } catch (DeskRefusal $refusal) {
            return back()->withInput()->withErrors([$return === null ? 'passengers' : 'return_sailing_id' => $refusal->getMessage()]);
        }

        foreach ($bookings as $booking) {
            $leg = $booking->sailing()->firstOrFail();
            $notifier->tell('transport.book', '⛴ New boat booking '.$booking->reference.': '
                .$booking->seats.' on '.$leg->route->label().', '.$leg->departs_at->format('D j M H:i')
                .'. '.$booking->contact_name.', '.$booking->contact_phone.'.'
                .($booking->linked_booking_id !== null ? ' Return trip with '.BoatBooking::query()->whereKey($booking->linked_booking_id)->value('reference').'.' : ''));
        }

        return redirect()->to(self::ticketUrl($bookings[0]));
    }

    public function tickets(string $key, CustomerSlip $slips): View
    {
        $booking = BoatBooking::query()->where('tickets_key', $key)->firstOrFail();
        $booking->load(['sailing.route.origin', 'sailing.route.destination', 'sailing.vessel', 'tickets',
            'linked.sailing.route.origin', 'linked.sailing.route.destination', 'linked.sailing.vessel', 'linked.tickets']);
        $tickets = $booking->tickets->concat($booking->linked->tickets ?? []);

        return view('transport.tickets', [
            'booking' => $booking,
            'linked' => $booking->linked,
            'qr' => $tickets->mapWithKeys(fn ($ticket) => [$ticket->id => TicketQr::png($ticket->token)]),
            'transfer' => $this->transfer($booking),
            'canSendSlip' => self::takesMoney($booking) && $slips->canTake($booking->currency) && ! $slips->waiting($booking),
            'slipWaiting' => $slips->waiting($booking),
        ]);
    }

    /**
     * The tickets as a PDF, while the booking holds seats — follow-ups plan,
     * item 7. Found by the same random key as the page, and recorded in the
     * audit trail like a manifest: it carries every passenger's name.
     */
    public function pdf(Request $request, string $key, BoatTicketPdf $tickets): Response
    {
        $booking = BoatBooking::query()->where('tickets_key', $key)->firstOrFail();
        abort_unless($booking->holdsSeats(), 404);

        $pdf = $tickets->pdf($booking)->output();
        $tickets->audit($booking, $request->user());

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.BoatTicketPdf::filename($booking).'"',
        ]);
    }

    /** The booker's transfer slip, recorded as a claim for Finance (follow-ups, item 1). */
    public function slip(Request $request, string $key, CustomerSlip $slips): RedirectResponse
    {
        $booking = BoatBooking::query()->where('tickets_key', $key)->firstOrFail();
        abort_unless(self::takesMoney($booking) && $slips->canTake($booking->currency), 404);

        $slips->accept($request, $booking, $booking->owed(), 'Sent by the booker from their tickets page.');

        return redirect()->to(self::ticketUrl($booking))
            ->with('status', __('messages.Thank you — we have your slip. We will confirm once the money is in.'));
    }

    /** Holding seats and not yet paid in full: the only time money is taken. */
    private static function takesMoney(BoatBooking $booking): bool
    {
        return $booking->holdsSeats() && $booking->owed()->minor > 0;
    }

    /** The booker's key to their tickets: a random link, nothing to sign in to. */
    public static function ticketUrl(BoatBooking $booking): string
    {
        return route('transport.tickets', ['locale' => app()->getLocale(), 'key' => $booking->tickets_key]);
    }

    /**
     * Where the booker sends the money, or null when no account is set for
     * this currency — then the page says to message us instead.
     *
     * @return array{bank: ?string, account_name: ?string, account: string}|null
     */
    private function transfer(BoatBooking $booking): ?array
    {
        $bank = CompanyDetails::bank();
        $account = $bank['accounts'][$booking->currency] ?? null;

        return $account === null || $account === '' ? null
            : ['bank' => $bank['bank'], 'account_name' => $bank['account_name'], 'account' => (string) $account];
    }

    /** The online hold, never past the moment the boat leaves. */
    private function heldUntil(Sailing $sailing): CarbonImmutable
    {
        $until = CarbonImmutable::now()->addMinutes((int) config('transport.online_hold_minutes', 60));

        return $until->gt($sailing->departs_at) ? CarbonImmutable::parse($sailing->departs_at) : $until;
    }

    private function sells(Sailing $sailing): bool
    {
        return Services::state('transport') === Services::ON && $sailing->isOnSale() && $sailing->route->is_active;
    }

    private function date(mixed $given): CarbonImmutable
    {
        try {
            $date = is_string($given) && $given !== '' ? CarbonImmutable::parse($given) : CarbonImmutable::today();
        } catch (\Throwable) {
            $date = CarbonImmutable::today();
        }

        return $date->lt(CarbonImmutable::today()) ? CarbonImmutable::today() : $date;
    }

    /**
     * @param  Collection<int, mixed>  $ids
     * @return array<int, string>
     */
    private function islands($ids): array
    {
        return Island::query()->whereIn('id', $ids->unique())->orderBy('name')->get()
            ->mapWithKeys(fn (Island $island): array => [$island->id => $island->name])->all();
    }
}
