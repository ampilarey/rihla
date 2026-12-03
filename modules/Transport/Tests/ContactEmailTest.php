<?php

namespace Modules\Transport\Tests;

use App\Mail\NoticeMail;
use App\Models\Customer;
use App\Models\Island;
use App\Models\Notice;
use App\Models\Partner;
use App\Models\User;
use App\Support\Access;
use App\Support\Services;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Transport\Filament\Resources\Sailings\Pages\ManageSailings;
use Modules\Transport\Filament\Resources\TransportRequests\Pages\ManageTransportRequests;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\BoatRoute;
use Modules\Transport\Models\Sailing;
use Modules\Transport\Models\TransportRequest;
use Modules\Transport\Models\Vessel;
use Modules\Transport\Services\TransportDesk;
use Tests\TestCase;

/**
 * Follow-ups, item 2 (docs/FOLLOWUPS_PLAN.md): the boat and cargo forms ask
 * for an optional e-mail, so `notices:email` reaches people who booked
 * online with no customer record.
 */
class ContactEmailTest extends TestCase
{
    use RefreshDatabase;

    private Sailing $sailing;

    private Island $from;

    private Island $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 09:00'));
        Services::save(['transport' => Services::ON]);
        $rihla = Partner::rihla();
        $this->assertNotNull($rihla);
        [$this->from, $this->to] = Island::query()->where('is_active', true)->orderBy('id')->limit(2)->get()->all();
        $boat = Vessel::create(['partner_id' => $rihla->id, 'name' => 'Rihla One', 'kind' => Vessel::SPEEDBOAT, 'seats' => 10]);
        $route = BoatRoute::create(['partner_id' => $rihla->id, 'origin_island_id' => $this->from->id, 'destination_island_id' => $this->to->id, 'duration_minutes' => 60, 'adult_fare_minor' => 50000]);
        $this->sailing = Sailing::create(['boat_route_id' => $route->id, 'vessel_id' => $boat->id, 'departs_at' => now()->addDay(), 'seats_total' => 10]);
    }

    public function test_the_public_boat_form_stores_the_address_and_a_cancellation_is_emailed_to_it(): void
    {
        config(['mail.default' => 'smtp', 'mail.from.address' => 'hello@rihla.mv']);
        Mail::fake();

        $this->post('/en/boats/sailings/'.$this->sailing->id.'/book', [
            'contact_name' => 'Aminath Ali', 'contact_phone' => '7771234', 'contact_email' => '  Aminath@Example.com ',
            'passengers' => [['full_name' => 'Aminath Ali']],
        ])->assertRedirect();

        $booking = BoatBooking::query()->sole();
        $this->assertSame('aminath@example.com', $booking->contact_email);
        $this->assertNull($booking->customer_id);

        app(TransportDesk::class)->cancelSailing($this->sailing, 'Rough sea.');
        $notice = Notice::query()->where('kind', Notice::SAILING_CANCELLED)->sole();
        $this->assertSame('aminath@example.com', $notice->recipientEmail());

        $this->artisan('notices:email')->expectsOutputToContain('Sent 1 notice e-mail(s).')->assertSuccessful();
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('aminath@example.com'));
    }

    public function test_the_address_is_optional_and_must_be_one(): void
    {
        $form = ['contact_name' => 'A', 'contact_phone' => '1', 'passengers' => [['full_name' => 'A']]];

        $this->from('/en/boats/sailings/'.$this->sailing->id.'/book')
            ->post('/en/boats/sailings/'.$this->sailing->id.'/book', $form + ['contact_email' => 'not an address'])
            ->assertSessionHasErrors('contact_email');

        $this->post('/en/boats/sailings/'.$this->sailing->id.'/book', $form)->assertRedirect();
        $this->assertNull(BoatBooking::query()->sole()->contact_email);
    }

    public function test_the_public_cargo_form_and_both_staff_forms_store_it(): void
    {
        $this->post('/en/boats/request', [
            'kind' => 'cargo', 'origin_island_id' => $this->from->id, 'destination_island_id' => $this->to->id,
            'wanted_on' => '2026-11-28', 'cargo_description' => 'A generator.', 'contact_name' => 'Ibrahim',
            'contact_phone' => '7781234', 'contact_email' => 'ibrahim@example.com',
        ])->assertRedirect();
        $this->assertSame('ibrahim@example.com', TransportRequest::query()->sole()->contact_email);

        $desk = User::factory()->create()->assignRole(Access::BOOKING_STAFF);
        Livewire::actingAs($desk)->test(ManageSailings::class)
            ->callTableAction('book', $this->sailing, data: [
                'contact_name' => 'Mariyam', 'contact_phone' => '7779999', 'contact_email' => 'mariyam@example.com',
                'passengers' => [['full_name' => 'Mariyam Hassan', 'is_child' => false]],
            ])->assertNotified();
        $this->assertSame('mariyam@example.com', BoatBooking::query()->sole()->contact_email);

        Livewire::actingAs($desk)->test(ManageTransportRequests::class)
            ->callAction('new', data: [
                'kind' => 'charter', 'origin_island_id' => $this->from->id, 'destination_island_id' => $this->to->id,
                'wanted_on' => '2026-12-02', 'passengers' => 10, 'contact_name' => 'Hassan', 'contact_phone' => '7790001',
                'contact_email' => 'hassan@example.com',
            ])->assertNotified();
        $this->assertSame('hassan@example.com', TransportRequest::query()->where('kind', 'charter')->sole()->contact_email);
    }

    public function test_the_typed_address_wins_over_the_customers_and_falls_back_to_it(): void
    {
        $customer = Customer::factory()->create(['email' => 'customer@example.com']);
        $typed = app(TransportDesk::class)->book($this->sailing, [['full_name' => 'A']], 'A', '1', $customer, contactEmail: 'typed@example.com');
        $none = app(TransportDesk::class)->book($this->sailing, [['full_name' => 'B']], 'B', '2', $customer);

        $this->assertSame('typed@example.com', $typed->noticeEmail());
        $this->assertSame('customer@example.com', $none->noticeEmail());
    }

    public function test_anonymising_and_forgetting_scrub_it(): void
    {
        $customer = Customer::factory()->create();
        $booking = app(TransportDesk::class)->book($this->sailing, [['full_name' => 'A']], 'A', '1', $customer, contactEmail: 'secret@example.com');
        app(TransportDesk::class)->cancel($booking);

        $this->artisan('data:forget', ['customer' => (string) $customer->id])->assertSuccessful();
        $this->assertNotSame('secret@example.com', DB::table('boat_bookings')->where('id', $booking->id)->value('contact_email'));

        $other = app(TransportDesk::class)->book($this->sailing, [['full_name' => 'B']], 'B', '2', contactEmail: 'other@example.com');
        $this->artisan('data:anonymise', ['--force' => true])->assertSuccessful();
        $this->assertNotSame('other@example.com', DB::table('boat_bookings')->where('id', $other->id)->value('contact_email'));
    }
}
