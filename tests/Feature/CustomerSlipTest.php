<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Island;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\Ledger;
use App\Support\Access;
use App\Support\Money;
use App\Support\Services;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Transport\Http\Controllers\BoatController;
use Modules\Transport\Http\Controllers\TransportRequestController;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\BoatRoute;
use Modules\Transport\Models\Sailing;
use Modules\Transport\Models\TransportRequest;
use Modules\Transport\Models\Vessel;
use Modules\Transport\Services\TransportDesk;
use Modules\Transport\Services\TransportRequests;
use Modules\Travel\Http\Controllers\TravelController;
use Modules\Travel\Models\TravelRequest;
use Modules\Travel\Services\TravelRequests;
use Tests\TestCase;

/**
 * Follow-ups, item 1 (docs/FOLLOWUPS_PLAN.md): a customer sends their
 * transfer slip from a boat booking's tickets, a cargo request or a trip.
 * It is a claim for Finance — nothing is paid until Finance says so.
 */
class CustomerSlipTest extends TestCase
{
    use RefreshDatabase;

    private Island $from;

    private Island $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 09:00'));
        Services::save(['transport' => Services::ON, 'travel' => Services::ON]);
        config([
            'payments.methods.bank_transfer.enabled' => true,
            'payments.bank.name' => 'Bank of Maldives',
            'payments.bank.account_name' => 'Rihla Travels',
            'payments.bank.accounts' => ['MVR' => '7730000123456'],
        ]);
        Storage::fake((string) config('payments.slips.disk'));
        [$this->from, $this->to] = Island::query()->where('is_active', true)->orderBy('id')->limit(2)->get()->all();
    }

    /** @return array<string, mixed> */
    private function slip(int $amount): array
    {
        return ['amount' => $amount, 'paid_at' => '2026-11-25', 'payer_name' => 'Aminath Ali', 'slip' => UploadedFile::fake()->image('slip.jpg')];
    }

    private function boatBooking(?Customer $customer = null): BoatBooking
    {
        $rihla = Partner::rihla();
        $this->assertNotNull($rihla);
        $boat = Vessel::create(['partner_id' => $rihla->id, 'name' => 'Rihla One', 'kind' => Vessel::SPEEDBOAT, 'seats' => 10]);
        $route = BoatRoute::create(['partner_id' => $rihla->id, 'origin_island_id' => $this->from->id, 'destination_island_id' => $this->to->id, 'duration_minutes' => 60, 'adult_fare_minor' => 50000]);
        $sailing = Sailing::create(['boat_route_id' => $route->id, 'vessel_id' => $boat->id, 'departs_at' => now()->addDay(), 'seats_total' => 10]);

        return app(TransportDesk::class)->book($sailing, [['full_name' => 'Aminath Ali'], ['full_name' => 'Ali Hassan']], 'Aminath Ali', '7771234', $customer);
    }

    private function quotedCargo(): TransportRequest
    {
        $requests = app(TransportRequests::class);
        $made = $requests->submit([
            'kind' => 'cargo', 'origin_island_id' => $this->from->id, 'destination_island_id' => $this->to->id,
            'wanted_on' => '2026-11-28', 'contact_name' => 'Ibrahim', 'contact_phone' => '7781234', 'cargo_description' => 'Two fridges.',
        ]);
        $requests->quote($made, Money::ofMajor(1500, 'MVR'), null, null);

        return $made->fresh() ?? $made;
    }

    private function acceptedTrip(): TravelRequest
    {
        $requests = app(TravelRequests::class);
        $trip = $requests->submit([
            'wants_flight' => true, 'wants_hotel' => false, 'wants_visa' => false, 'destination' => 'Colombo',
            'depart_on' => '2026-12-20', 'adults' => 1, 'contact_name' => 'Mariyam', 'contact_phone' => '7795555',
        ]);
        $option = $requests->addOption($trip, 'SriLankan', null, Money::ofMajor(4000, 'MVR'));
        $requests->sendQuote($trip, 3, null);
        $requests->accept($trip, $option->id);

        return $trip->fresh() ?? $trip;
    }

    private function assertOneWaitingClaimWithSlip(object $payable, int $minor): Payment
    {
        $payment = Payment::query()->sole();
        $this->assertSame($payable->getMorphClass(), $payment->payable_type);
        $this->assertSame($payable->getKey(), $payment->payable_id);
        $this->assertSame($minor, $payment->amount_minor);
        $this->assertSame(Payment::BANK_TRANSFER, $payment->method);
        $this->assertContains($payment->status, [Payment::PENDING, Payment::AWAITING_REVIEW]);
        $this->assertTrue($payment->hasSlip());
        Storage::disk((string) $payment->slip_disk)->assertExists((string) $payment->slip_path);

        return $payment;
    }

    public function test_a_booker_sends_a_slip_from_the_tickets_page_and_nothing_moves_until_finance_verifies(): void
    {
        $booking = $this->boatBooking();
        $page = BoatController::ticketUrl($booking);
        $this->get($page)->assertOk()->assertSee('Send us your transfer slip');

        $this->post(route('transport.tickets.slip', ['locale' => 'en', 'key' => $booking->tickets_key]), $this->slip(1000))
            ->assertRedirect($page)->assertSessionHasNoErrors();

        $payment = $this->assertOneWaitingClaimWithSlip($booking, 100000);
        $this->assertSame(0, $booking->fresh()?->paid_minor, 'A slip is a claim, not money.');
        $this->assertSame(BoatBooking::HELD, $booking->fresh()?->status);

        // The page says it has the slip and does not ask again.
        $this->get($page)->assertSee('We have your slip')->assertDontSee('Send us your transfer slip');

        app(Ledger::class)->reconcile($payment, null, User::factory()->create()->assignRole(Access::FINANCE));
        $this->assertSame(100000, $booking->fresh()?->paid_minor);
        $this->assertSame(BoatBooking::CONFIRMED, $booking->fresh()?->status);
    }

    public function test_an_asker_sends_a_slip_for_a_quoted_cargo_request(): void
    {
        $made = $this->quotedCargo();
        $this->get(TransportRequestController::statusUrl($made))->assertOk()->assertSee('Send us your transfer slip');

        $this->post(route('transport.requests.slip', ['locale' => 'en', 'key' => $made->status_key]), $this->slip(1500))
            ->assertRedirect(TransportRequestController::statusUrl($made))->assertSessionHasNoErrors();

        $this->assertOneWaitingClaimWithSlip($made, 150000);
        $this->assertSame(TransportRequest::QUOTED, $made->fresh()?->status);
        $this->assertSame(0, $made->fresh()?->paid_minor);
    }

    public function test_a_customer_sends_a_slip_for_an_accepted_trip(): void
    {
        $trip = $this->acceptedTrip();
        $this->get(TravelController::statusUrl($trip))->assertOk()->assertSee('Send us your transfer slip');

        $this->post(route('travel.requests.slip', ['locale' => 'en', 'key' => $trip->status_key]), $this->slip(4000))
            ->assertRedirect(TravelController::statusUrl($trip))->assertSessionHasNoErrors();

        $this->assertOneWaitingClaimWithSlip($trip, 400000);
        $this->assertSame(TravelRequest::ACCEPTED, $trip->fresh()?->status);
        $this->assertSame(0, $trip->fresh()?->paid_minor);
    }

    public function test_more_than_is_owed_is_refused(): void
    {
        $booking = $this->boatBooking();

        $this->post(route('transport.tickets.slip', ['locale' => 'en', 'key' => $booking->tickets_key]), $this->slip(1001))
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, Payment::count());
    }

    public function test_nothing_is_taken_when_nothing_is_owed_or_the_state_takes_no_money(): void
    {
        // A cancelled boat booking.
        $booking = $this->boatBooking();
        app(TransportDesk::class)->cancel($booking);
        $this->post(route('transport.tickets.slip', ['locale' => 'en', 'key' => $booking->tickets_key]), $this->slip(100))->assertNotFound();
        $this->get(BoatController::ticketUrl($booking))->assertDontSee('Send us your transfer slip');

        // A booking already paid in full.
        $paid = $this->boatBooking();
        $paid->storePaidTotal(100000);
        $this->post(route('transport.tickets.slip', ['locale' => 'en', 'key' => $paid->tickets_key]), $this->slip(100))->assertNotFound();

        // A cargo request not yet quoted.
        $unquoted = app(TransportRequests::class)->submit([
            'kind' => 'cargo', 'origin_island_id' => $this->from->id, 'destination_island_id' => $this->to->id,
            'wanted_on' => '2026-11-28', 'contact_name' => 'X', 'contact_phone' => '1', 'cargo_description' => 'A box.',
        ]);
        $this->post(route('transport.requests.slip', ['locale' => 'en', 'key' => $unquoted->status_key]), $this->slip(100))->assertNotFound();

        // A trip quoted but not yet chosen.
        $requests = app(TravelRequests::class);
        $quoted = $requests->submit(['wants_flight' => true, 'wants_hotel' => false, 'wants_visa' => false, 'destination' => 'Delhi', 'depart_on' => '2026-12-20', 'adults' => 1, 'contact_name' => 'Y', 'contact_phone' => '2']);
        $requests->addOption($quoted, 'IndiGo', null, Money::ofMajor(3000, 'MVR'));
        $requests->sendQuote($quoted, 3, null);
        $this->post(route('travel.requests.slip', ['locale' => 'en', 'key' => $quoted->status_key]), $this->slip(100))->assertNotFound();

        $this->assertSame(0, Payment::count());
    }

    public function test_a_wrong_key_opens_nothing_and_no_bank_account_means_no_form(): void
    {
        $this->post(route('transport.tickets.slip', ['locale' => 'en', 'key' => str_repeat('a', 40)]), $this->slip(100))->assertNotFound();
        $this->post(route('transport.requests.slip', ['locale' => 'en', 'key' => str_repeat('a', 40)]), $this->slip(100))->assertNotFound();
        $this->post(route('travel.requests.slip', ['locale' => 'en', 'key' => str_repeat('a', 40)]), $this->slip(100))->assertNotFound();

        config(['payments.bank.accounts' => []]);
        $booking = $this->boatBooking();
        $this->get(BoatController::ticketUrl($booking))->assertDontSee('Send us your transfer slip');
        $this->post(route('transport.tickets.slip', ['locale' => 'en', 'key' => $booking->tickets_key]), $this->slip(100))->assertNotFound();
        $this->assertSame(0, Payment::count());
    }

    public function test_forgetting_the_customer_deletes_the_slip(): void
    {
        $customer = Customer::factory()->create();
        $booking = $this->boatBooking($customer);
        $this->post(route('transport.tickets.slip', ['locale' => 'en', 'key' => $booking->tickets_key]), $this->slip(500));
        $payment = Payment::query()->sole();
        $disk = Storage::disk((string) $payment->slip_disk);
        $path = (string) $payment->slip_path;
        $disk->assertExists($path);

        app(TransportDesk::class)->cancel($booking);
        $this->artisan('data:forget', ['customer' => (string) $customer->id])->assertSuccessful();

        $disk->assertMissing($path);
    }
}
