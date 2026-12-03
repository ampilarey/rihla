<?php

namespace Modules\Transport\Services;

use App\Exceptions\DeskRefusal;
use App\Models\Customer;
use App\Models\Notice;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Telegram\Services\Notifier;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\BoatRoute;
use Modules\Transport\Models\BoatTicket;
use Modules\Transport\Models\Sailing;
use Modules\Transport\Models\Vessel;

/**
 * Every change to a boat seat goes through here — docs/TRANSPORT_PLAN.md.
 *
 * ## One lock, one counter
 *
 * `sailings.seats_taken` is held plus confirmed seats, and it is only ever
 * read and written inside `lockForUpdate()` on the sailing's row, as
 * `SeatAllocator` does for Umrah departures. Counting bookings at read time
 * instead would let two bookers each see the last seat free.
 *
 * Lapsed holds are reclaimed under the same lock before a new hold is
 * counted, so an abandoned booking never keeps a full boat full.
 */
final class TransportDesk
{
    /**
     * Hold seats for these passengers on this sailing.
     *
     * @param  list<array{full_name: string, is_child?: bool}>  $passengers
     * @param  string|null  $contactEmail  where notices are e-mailed when there is no customer (follow-ups, item 2)
     */
    public function book(Sailing $sailing, array $passengers, string $contactName, string $contactPhone, ?Customer $customer = null, ?User $by = null, ?CarbonInterface $heldUntil = null, ?string $contactEmail = null): BoatBooking
    {
        $passengers = array_values(array_filter($passengers, fn (array $p): bool => trim($p['full_name']) !== ''));

        if ($passengers === []) {
            throw new DeskRefusal('Name at least one passenger.');
        }

        $contactEmail = self::email($contactEmail);

        return DB::transaction(function () use ($sailing, $passengers, $contactName, $contactPhone, $customer, $by, $heldUntil, $contactEmail): BoatBooking {
            $locked = $this->lock($sailing);

            if (! $locked->isOnSale()) {
                throw new DeskRefusal('That sailing is not taking bookings.');
            }

            $this->reclaimLapsedOn($locked);
            $seats = count($passengers);

            if ($seats > $locked->seatsLeft()) {
                throw new DeskRefusal($locked->seatsLeft() === 0
                    ? 'That sailing is full.'
                    : 'Only '.$locked->seatsLeft().' '.($locked->seatsLeft() === 1 ? 'seat is' : 'seats are').' left on that sailing.');
            }

            /** @var BoatRoute $route */
            $route = $locked->route;
            $total = array_sum(array_map(fn (array $p): int => $route->fare((bool) ($p['is_child'] ?? false)), $passengers));

            $booking = new BoatBooking;
            $booking->forceFill([
                'sailing_id' => $locked->getKey(),
                'customer_id' => $customer?->getKey(),
                'reference' => 'pending-'.Str::random(16),
                'tickets_key' => Str::random(40),
                'contact_name' => trim($contactName),
                'contact_phone' => trim($contactPhone),
                'contact_email' => $contactEmail,
                'seats' => $seats,
                'currency' => $route->currency,
                'total_minor' => $total,
                'status' => BoatBooking::HELD,
                'held_until' => $heldUntil ?? now()->addMinutes((int) config('transport.hold_minutes', 15)),
                'booked_by' => $by?->getKey(),
                // Rihla's cut of a seat sold online, frozen now (T5). A seat
                // somebody books at a desk carries none.
                'commission_pct' => $by === null ? (int) ($route->operator->commission_pct ?? 0) : null,
            ])->save();
            $booking->forceFill(['reference' => sprintf('RIH-T-%s-%05d', now()->format('Y'), $booking->getKey())])->save();

            foreach ($passengers as $passenger) {
                $ticket = new BoatTicket;
                $ticket->forceFill([
                    'boat_booking_id' => $booking->getKey(),
                    'full_name' => trim($passenger['full_name']),
                    'is_child' => (bool) ($passenger['is_child'] ?? false),
                    'token' => Str::random(40),
                ])->save();
            }

            $locked->forceFill(['seats_taken' => $locked->seats_taken + $seats])->save();
            $sailing->setRawAttributes($locked->getAttributes(), sync: true);

            return $booking;
        });
    }

    /**
     * Sailings that can bring this party back: on sale, the reverse route
     * (origin and destination swapped) of the same operator, leaving after
     * this sailing and within 30 days of it, with room for them. Follow-ups
     * plan, item 6. A read for the form; `bookReturn()` checks again under
     * the locks.
     *
     * @return Collection<int, Sailing>
     */
    public function returnsFor(Sailing $outbound, int $seats = 1): Collection
    {
        return $this->reverseOf($outbound)
            ->whereRaw('seats_total >= seats_taken + ?', [max(1, $seats)])
            ->with(['route.origin', 'route.destination', 'vessel'])
            ->orderBy('departs_at')
            ->limit(60)
            ->get();
    }

    /**
     * On-sale sailings on the same operator's reverse route, leaving after
     * the outbound and within 30 days of it. Room is not this query's
     * business: `book()` refuses a full sailing in its own words.
     *
     * @return Builder<Sailing>
     */
    private function reverseOf(Sailing $outbound): Builder
    {
        /** @var BoatRoute $route */
        $route = $outbound->route()->firstOrFail();

        return Sailing::query()
            ->onSale()
            ->whereHas('route', fn ($q) => $q
                ->where('is_active', true)
                ->where('partner_id', $route->partner_id)
                ->where('origin_island_id', $route->destination_island_id)
                ->where('destination_island_id', $route->origin_island_id))
            ->where('departs_at', '>', $outbound->departs_at)
            ->where('departs_at', '<=', $outbound->departs_at->copy()->addDays(30));
    }

    /**
     * An outbound and a return booked together, or neither — follow-ups
     * plan, item 6. Two ordinary bookings, priced as two, each pointing at
     * the other; from then on each is paid, confirmed, cancelled and
     * boarded on its own.
     *
     * Both sailing rows are locked in ascending id order before anything
     * is read, whichever is the outbound: two people booking the same pair
     * the other way round then queue on the same first row rather than
     * each holding one and waiting for the other. A full return throws
     * inside the one transaction, so the outbound's seats are never taken.
     *
     * @param  list<array{full_name: string, is_child?: bool}>  $passengers
     * @return array{0: BoatBooking, 1: BoatBooking}
     */
    public function bookReturn(Sailing $outbound, Sailing $return, array $passengers, string $contactName, string $contactPhone, ?Customer $customer = null, ?User $by = null, ?CarbonInterface $heldUntil = null, ?string $contactEmail = null): array
    {
        if ($outbound->is($return)) {
            throw new DeskRefusal('Choose a different sailing to come back on.');
        }

        // `book()` syncs each sailing it touches with its locked row; if the
        // return then refuses, the transaction undoes the outbound in the
        // database and this puts the caller's objects back to match.
        $snapshots = [$outbound->getAttributes(), $return->getAttributes()];

        try {
            return $this->bookBoth($outbound, $return, $passengers, $contactName, $contactPhone, $customer, $by, $heldUntil, $contactEmail);
        } catch (\Throwable $e) {
            $outbound->setRawAttributes($snapshots[0], sync: true);
            $return->setRawAttributes($snapshots[1], sync: true);

            throw $e;
        }
    }

    /**
     * @param  list<array{full_name: string, is_child?: bool}>  $passengers
     * @return array{0: BoatBooking, 1: BoatBooking}
     */
    private function bookBoth(Sailing $outbound, Sailing $return, array $passengers, string $contactName, string $contactPhone, ?Customer $customer, ?User $by, ?CarbonInterface $heldUntil, ?string $contactEmail): array
    {
        return DB::transaction(function () use ($outbound, $return, $passengers, $contactName, $contactPhone, $customer, $by, $heldUntil, $contactEmail): array {
            $ids = [(int) $outbound->getKey(), (int) $return->getKey()];
            sort($ids);

            foreach ($ids as $id) {
                Sailing::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            }

            if (! $this->reverseOf($outbound)->whereKey($return->getKey())->exists()) {
                throw new DeskRefusal('That sailing does not bring you back on this route.');
            }

            $there = $this->book($outbound, $passengers, $contactName, $contactPhone, $customer, $by, $heldUntil, $contactEmail);
            $back = $this->book($return, $passengers, $contactName, $contactPhone, $customer, $by, $heldUntil, $contactEmail);

            $there->forceFill(['linked_booking_id' => $back->getKey()])->save();
            $back->forceFill(['linked_booking_id' => $there->getKey()])->save();

            return [$there, $back];
        });
    }

    /** Staff confirm a held booking (paid at the desk, or trusted to pay). */
    public function confirm(BoatBooking $booking): void
    {
        if ($booking->status !== BoatBooking::HELD) {
            throw new DeskRefusal('Only a held booking can be confirmed.');
        }

        $booking->forceFill(['status' => BoatBooking::CONFIRMED, 'held_until' => null])->save();
    }

    /** Cancel a booking and give its seats back. */
    public function cancel(BoatBooking $booking): void
    {
        DB::transaction(function () use ($booking): void {
            $locked = $this->lock($booking->sailing);
            $booking->refresh();

            if (! $booking->holdsSeats()) {
                throw new DeskRefusal('That booking is already '.strtolower(BoatBooking::STATUSES[$booking->status] ?? $booking->status).'.');
            }

            $booking->forceFill(['status' => BoatBooking::CANCELLED, 'held_until' => null])->save();
            $locked->forceFill(['seats_taken' => max(0, $locked->seats_taken - $booking->seats)])->save();
        });
    }

    /**
     * Every lapsed hold on every sailing, for the scheduled sweep.
     *
     * @return int seats given back
     */
    public function reclaimLapsed(): int
    {
        $released = 0;

        Sailing::query()
            ->whereIn('id', BoatBooking::query()->where('status', BoatBooking::HELD)->where('held_until', '<', now())->select('sailing_id'))
            ->each(function (Sailing $sailing) use (&$released): void {
                $released += DB::transaction(fn (): int => $this->reclaimLapsedOn($this->lock($sailing)));
            });

        return $released;
    }

    /**
     * A week's (or any range's) sailings from a timetable: this route, this
     * boat, these weekdays at these times. A sailing that already exists at
     * that moment is left alone, so running it twice adds nothing.
     *
     * @param  list<int>  $weekdays  ISO-8601, 1 = Monday
     * @param  list<string>  $times  "07:30"
     * @return int sailings created
     */
    public function schedule(BoatRoute $route, Vessel $vessel, CarbonInterface $from, CarbonInterface $to, array $weekdays, array $times, ?int $seats = null): int
    {
        if ($vessel->partner_id !== $route->partner_id) {
            throw new DeskRefusal('That boat belongs to another operator.');
        }

        if ($from->gt($to) || $from->diffInDays($to) > 120) {
            throw new DeskRefusal('Choose a range of up to 120 days, ending after it starts.');
        }

        $seats = min($seats ?? $vessel->seats, $vessel->seats);
        $created = 0;

        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day = $day->copy()->addDay()) {
            if (! in_array($day->dayOfWeekIso, $weekdays, true)) {
                continue;
            }

            foreach ($times as $time) {
                if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
                    throw new DeskRefusal('"'.$time.'" is not a time like 07:30.');
                }

                $departsAt = $day->copy()->setTimeFromTimeString($time);

                if ($departsAt->isPast()) {
                    continue;
                }

                $sailing = Sailing::query()->firstOrCreate(
                    ['boat_route_id' => $route->getKey(), 'departs_at' => $departsAt],
                    ['vessel_id' => $vessel->getKey(), 'seats_total' => $seats],
                );

                $created += $sailing->wasRecentlyCreated ? 1 : 0;
            }
        }

        return $created;
    }

    /**
     * Cancel a sailing, with a reason, and every booking on it. Every booker
     * is put on the staff notice queue with the reason, to be told by
     * WhatsApp, and their tickets page says so.
     */
    public function cancelSailing(Sailing $sailing, string $reason): int
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new DeskRefusal('Say why: every booker will be told.');
        }

        $cancelled = DB::transaction(function () use ($sailing, $reason): array {
            $locked = $this->lock($sailing);

            if ($locked->status === Sailing::CANCELLED || $locked->status === Sailing::DEPARTED) {
                throw new DeskRefusal('That sailing has already '.($locked->status === Sailing::DEPARTED ? 'left' : 'been cancelled').'.');
            }

            $ids = $locked->bookings()->whereIn('status', BoatBooking::HOLDS_SEATS)->pluck('id')->all();
            BoatBooking::query()->whereKey($ids)->update(['status' => BoatBooking::CANCELLED, 'held_until' => null]);
            $locked->forceFill(['status' => Sailing::CANCELLED, 'cancelled_reason' => $reason, 'seats_taken' => 0])->save();
            $sailing->setRawAttributes($locked->getAttributes(), sync: true);

            return $ids;
        });

        $when = $sailing->departs_at->format('D j M, H:i');
        $label = $sailing->route()->firstOrFail()->label();

        BoatBooking::query()->whereKey($cancelled)->each(function (BoatBooking $booking) use ($when, $label, $reason): void {
            Notice::raise(
                $booking,
                Notice::SAILING_CANCELLED,
                'Your boat '.$label.' on '.$when.' is cancelled',
                $reason."\n\nBooking ".$booking->reference.'. '.($booking->paid_minor > 0
                    ? 'You paid '.$booking->refundOwed()->format().'. Reply here and we will move you to another sailing or refund it.'
                    : 'Reply here and we will move you to another sailing or refund what you paid.'),
            );
        });

        if ($cancelled !== []) {
            app(Notifier::class)->tell('transport.book', '⛔ Sailing cancelled: '.$label.', '.$when.'. '.count($cancelled)
                .' booking(s) to tell; they are on the notice queue. Reason: '.$reason);
        }

        return count($cancelled);
    }

    /**
     * Find a ticket from what the crew scanned or typed: the QR link, the
     * bare token, or `rihla-boat:` and the token (the first T2 codes).
     */
    public function resolve(string $code): ?BoatTicket
    {
        $code = trim($code);

        if (str_contains($code, 't=')) {
            parse_str((string) parse_url($code, PHP_URL_QUERY), $query);
            $code = is_string($query['t'] ?? null) ? $query['t'] : '';
        }

        $code = (string) preg_replace('/^rihla-boat:/', '', $code);

        if (preg_match('/^[A-Za-z0-9]{40}$/', $code) !== 1) {
            return null;
        }

        return BoatTicket::query()->where('token', $code)->first();
    }

    /** Tick a passenger on board. Only a confirmed booking boards. */
    public function board(BoatTicket $ticket, ?User $by = null): void
    {
        $booking = $ticket->booking()->firstOrFail();
        $sailing = $booking->sailing()->firstOrFail();

        if ($ticket->boarded_at !== null) {
            throw new DeskRefusal($ticket->full_name.' boarded at '.$ticket->boarded_at->format('H:i').'.');
        }

        if (in_array($sailing->status, [Sailing::CANCELLED, Sailing::DEPARTED], true)) {
            throw new DeskRefusal('That sailing has '.($sailing->status === Sailing::DEPARTED ? 'left' : 'been cancelled').'.');
        }

        if ($booking->status !== BoatBooking::CONFIRMED) {
            throw new DeskRefusal($booking->status === BoatBooking::HELD
                ? 'Booking '.$booking->reference.' is not paid or confirmed yet. Take the fare and confirm it first.'
                : 'Booking '.$booking->reference.' is '.strtolower(BoatBooking::STATUSES[$booking->status] ?? $booking->status).': this ticket is not valid.');
        }

        $ticket->forceFill(['boarded_at' => now(), 'boarded_by' => $by?->getKey()])->save();

        // The first passenger on closes the sale: nobody books a boat that is loading.
        if ($sailing->status === Sailing::SCHEDULED) {
            $sailing->forceFill(['status' => Sailing::BOARDING])->save();
        }
    }

    /** A mistaken scan, undone. */
    public function unboard(BoatTicket $ticket): void
    {
        $ticket->forceFill(['boarded_at' => null, 'boarded_by' => null])->save();
    }

    /** The boat has left: boarding is closed and the manifest is final. */
    public function depart(Sailing $sailing): void
    {
        if (in_array($sailing->status, [Sailing::CANCELLED, Sailing::DEPARTED], true)) {
            throw new DeskRefusal('That sailing has already '.($sailing->status === Sailing::DEPARTED ? 'left' : 'been cancelled').'.');
        }

        $sailing->forceFill(['status' => Sailing::DEPARTED])->save();
    }

    /** Lower-cased and trimmed; null when blank. */
    public static function email(?string $given): ?string
    {
        $given = mb_strtolower(trim((string) $given));

        return $given === '' ? null : $given;
    }

    private function lock(Sailing $sailing): Sailing
    {
        /** @var Sailing */
        return Sailing::query()->whereKey($sailing->getKey())->lockForUpdate()->firstOrFail();
    }

    /** Lapse this sailing's expired holds and give their seats back. Inside the lock. */
    private function reclaimLapsedOn(Sailing $locked): int
    {
        $lapsed = $locked->bookings()->where('status', BoatBooking::HELD)->where('held_until', '<', now());
        $seats = (int) (clone $lapsed)->sum('seats');

        if ($seats === 0) {
            return 0;
        }

        $lapsed->update(['status' => BoatBooking::LAPSED, 'held_until' => null]);
        $locked->forceFill(['seats_taken' => max(0, $locked->seats_taken - $seats)])->save();

        return $seats;
    }
}
