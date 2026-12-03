<?php

namespace Modules\Transport\Tests;

use App\Exceptions\DeskRefusal;
use App\Models\Island;
use App\Models\Partner;
use App\Support\Services;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\BoatRoute;
use Modules\Transport\Models\Sailing;
use Modules\Transport\Models\Vessel;
use Modules\Transport\Services\TransportDesk;
use Tests\TestCase;

/**
 * Follow-ups plan, item 6: a return trip is two ordinary bookings made
 * together — both or neither — shown together, and each lives on its own.
 */
class ReturnTripTest extends TestCase
{
    use RefreshDatabase;

    private Partner $rihla;

    private Island $male;

    private Island $fulidhoo;

    private Vessel $boat;

    private BoatRoute $out;

    private BoatRoute $back;

    private Sailing $outbound;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 06:00'));
        Services::save(['transport' => Services::ON]);

        $rihla = Partner::rihla();
        $this->assertNotNull($rihla);
        $this->rihla = $rihla;
        [$this->male, $this->fulidhoo] = Island::query()->orderBy('id')->limit(2)->get()->all();
        $this->boat = Vessel::create(['partner_id' => $rihla->id, 'name' => 'Rihla One', 'kind' => Vessel::SPEEDBOAT, 'seats' => 3]);
        $this->out = $this->route($rihla, $this->male, $this->fulidhoo);
        $this->back = $this->route($rihla, $this->fulidhoo, $this->male);
        $this->outbound = $this->sailing($this->out, 1);
    }

    private function route(Partner $operator, Island $from, Island $to): BoatRoute
    {
        return BoatRoute::create(['partner_id' => $operator->id, 'origin_island_id' => $from->id, 'destination_island_id' => $to->id, 'duration_minutes' => 90, 'adult_fare_minor' => 50000]);
    }

    private function sailing(BoatRoute $route, int $days, int $seats = 3, ?Vessel $boat = null): Sailing
    {
        return Sailing::create(['boat_route_id' => $route->id, 'vessel_id' => ($boat ?? $this->boat)->id, 'departs_at' => now()->addDays($days)->setTime(7, 30), 'seats_total' => $seats]);
    }

    /** @return array<string, mixed> */
    private function form(?Sailing $return, int $passengers = 2): array
    {
        return [
            'contact_name' => 'Aminath Ali', 'contact_phone' => '7771234',
            'passengers' => array_map(fn (int $n): array => ['full_name' => 'Passenger '.$n], range(1, $passengers)),
            'return_sailing_id' => $return?->id,
        ];
    }

    public function test_the_form_offers_only_the_same_operators_boats_back_with_room_within_30_days(): void
    {
        $good = $this->sailing($this->back, 3);
        $full = $this->sailing($this->back, 4, 1);
        $full->forceFill(['seats_taken' => 1])->save();
        $tooLate = $this->sailing($this->back, 32);
        $before = $this->sailing($this->back, 0);
        $sameWay = $this->sailing($this->out, 3);

        $other = Partner::factory()->create(['name' => 'Other Boats', 'kind' => Partner::KIND_OPERATOR]);
        $otherBoat = Vessel::create(['partner_id' => $other->id, 'name' => 'Other One', 'kind' => Vessel::SPEEDBOAT, 'seats' => 10]);
        $theirs = $this->sailing($this->route($other, $this->fulidhoo, $this->male), 3, 10, $otherBoat);

        $offered = app(TransportDesk::class)->returnsFor($this->outbound)->pluck('id')->all();
        $this->assertSame([$good->id], $offered);
        $this->assertNotContains($full->id, $offered);
        $this->assertNotContains($theirs->id, $offered);
        $this->assertNotContains($tooLate->id, $offered);
        $this->assertNotContains($before->id, $offered);
        $this->assertNotContains($sameWay->id, $offered);

        $this->get('/en/boats/sailings/'.$this->outbound->id.'/book')->assertOk()
            ->assertSee('Coming back?')
            ->assertSee('name="return_sailing_id"', false)
            ->assertSee('value="'.$good->id.'"', false)
            ->assertDontSee('value="'.$theirs->id.'"', false);
    }

    /**
     * "Seats on sale" can be edited below what is already taken. The columns
     * are unsigned, and MySQL refuses a negative unsigned subtraction
     * outright, so the room filter must never subtract: before this test the
     * booking page of every sailing with such a boat back answered 500 on
     * MySQL, and SQLite could not see it.
     */
    public function test_an_overbooked_boat_back_is_left_out_without_breaking_the_page(): void
    {
        $overbooked = $this->sailing($this->back, 3, 2);
        $overbooked->forceFill(['seats_taken' => 3])->save();

        $this->assertSame([], app(TransportDesk::class)->returnsFor($this->outbound)->pluck('id')->all());
        $this->get('/en/boats/sailings/'.$this->outbound->id.'/book')->assertOk()->assertDontSee('Coming back?');
    }

    public function test_with_no_boat_back_the_select_is_not_shown(): void
    {
        $this->get('/en/boats/sailings/'.$this->outbound->id.'/book')->assertOk()
            ->assertDontSee('Coming back?')
            ->assertDontSee('name="return_sailing_id"', false);
    }

    public function test_both_legs_are_booked_linked_and_either_key_shows_both(): void
    {
        $return = $this->sailing($this->back, 3);

        $response = $this->post('/en/boats/sailings/'.$this->outbound->id.'/book', $this->form($return));

        $there = BoatBooking::query()->where('sailing_id', $this->outbound->id)->sole();
        $back = BoatBooking::query()->where('sailing_id', $return->id)->sole();
        $response->assertRedirect('/en/boats/tickets/'.$there->tickets_key);
        $this->assertSame($back->id, $there->linked_booking_id);
        $this->assertSame($there->id, $back->linked_booking_id);
        $this->assertNotSame($there->tickets_key, $back->tickets_key);
        $this->assertSame(100000, $there->total_minor, 'Two ordinary bookings: no return fare.');
        $this->assertSame(100000, $back->total_minor);
        $this->assertSame(2, $this->outbound->fresh()->seats_taken);
        $this->assertSame(2, $return->fresh()->seats_taken);

        foreach ([[$there, 'Coming back'], [$back, 'Going out']] as [$opened, $heading]) {
            $page = $this->get('/en/boats/tickets/'.$opened->tickets_key)->assertOk()
                ->assertSee($there->reference)
                ->assertSee($back->reference)
                ->assertSee($heading);
            $this->assertSame(4, substr_count((string) $page->getContent(), 'data:image/png;base64,'), 'Two passengers, two legs.');
        }
    }

    public function test_a_full_return_books_neither_leg(): void
    {
        $return = $this->sailing($this->back, 3, 1);

        $this->post('/en/boats/sailings/'.$this->outbound->id.'/book', $this->form($return))
            ->assertSessionHasErrors('return_sailing_id');

        $this->assertSame(0, BoatBooking::count());
        $this->assertSame(0, $this->outbound->fresh()->seats_taken, 'A refused return leaves the outbound untouched.');
        $this->assertSame(0, $return->fresh()->seats_taken);

        // Straight through the desk, too: the caller's objects match the rows.
        try {
            app(TransportDesk::class)->bookReturn($this->outbound, $return, [['full_name' => 'A'], ['full_name' => 'B']], 'A', '1');
            $this->fail('Booked a return onto a full sailing.');
        } catch (DeskRefusal $refusal) {
            $this->assertSame('Only 1 seat is left on that sailing.', $refusal->getMessage());
        }
        $this->assertSame(0, (int) $this->outbound->seats_taken, "The caller's sailing is put back to match its row.");
        $this->assertSame(0, BoatBooking::count());
    }

    public function test_a_sailing_that_is_not_the_way_back_is_refused(): void
    {
        $sameWay = $this->sailing($this->out, 3);

        $this->expectException(DeskRefusal::class);
        $this->expectExceptionMessage('That sailing does not bring you back on this route.');
        app(TransportDesk::class)->bookReturn($this->outbound, $sameWay, [['full_name' => 'A']], 'A', '1');
    }

    public function test_cancelling_one_leg_leaves_the_other(): void
    {
        $return = $this->sailing($this->back, 3);
        [$there, $back] = app(TransportDesk::class)->bookReturn($this->outbound, $return, [['full_name' => 'A']], 'A', '1');

        app(TransportDesk::class)->cancel($back);

        $this->assertSame(BoatBooking::CANCELLED, $back->fresh()->status);
        $this->assertSame(BoatBooking::HELD, $there->fresh()->status);
        $this->assertSame(0, $return->fresh()->seats_taken);
        $this->assertSame(1, $this->outbound->fresh()->seats_taken);

        // The live leg still shows the cancelled one, saying so.
        $this->get('/en/boats/tickets/'.$there->tickets_key)->assertOk()
            ->assertSee($back->reference)
            ->assertSee('This booking no longer holds seats, so its tickets are not valid.');
    }
}
