<?php

namespace Modules\Transport\Tests;

use App\Models\Island;
use App\Models\Notice;
use App\Models\Partner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Transport\Http\Controllers\BoatController;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\BoatRoute;
use Modules\Transport\Models\Sailing;
use Modules\Transport\Models\Vessel;
use Modules\Transport\Services\TransportDesk;
use Tests\TestCase;

/**
 * Follow-ups plan, item 5: a confirmed booking is reminded once, the day
 * before it sails.
 */
class SailingReminderTest extends TestCase
{
    use RefreshDatabase;

    private BoatRoute $route;

    private Vessel $boat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-03 09:00'));
        $rihla = Partner::rihla();
        $this->assertNotNull($rihla);
        [$from, $to] = Island::query()->orderBy('id')->limit(2)->get()->all();
        $this->boat = Vessel::create(['partner_id' => $rihla->id, 'name' => 'Rihla One', 'kind' => Vessel::SPEEDBOAT, 'seats' => 12]);
        $this->route = BoatRoute::create(['partner_id' => $rihla->id, 'origin_island_id' => $from->id, 'destination_island_id' => $to->id, 'duration_minutes' => 60, 'adult_fare_minor' => 30000]);
    }

    private function sailingIn(int $hours): Sailing
    {
        return Sailing::create(['boat_route_id' => $this->route->id, 'vessel_id' => $this->boat->id, 'departs_at' => now()->addHours($hours), 'seats_total' => 12]);
    }

    private function confirmedOn(Sailing $sailing, string $name = 'Aminath Ali'): BoatBooking
    {
        $desk = app(TransportDesk::class);
        $booking = $desk->book($sailing, [['full_name' => $name]], $name, '7771234');
        $desk->confirm($booking);

        return $booking->fresh();
    }

    /** @return list<int> */
    private function reminded(): array
    {
        return Notice::query()->where('kind', Notice::SAILING_SOON)->orderBy('noticeable_id')->pluck('noticeable_id')->all();
    }

    public function test_a_confirmed_booking_tomorrow_is_reminded_once_across_two_runs(): void
    {
        $booking = $this->confirmedOn($this->sailingIn(24));

        $this->artisan('transport:remind')->expectsOutputToContain('Reminded 1 booking(s).')->assertSuccessful();
        $this->artisan('transport:remind')->expectsOutputToContain('Reminded 0 booking(s).')->assertSuccessful();

        $notice = Notice::query()->where('kind', Notice::SAILING_SOON)->sole();
        $this->assertSame($booking->id, $notice->noticeable_id);
        $this->assertSame('Sailing tomorrow', $notice->kindLabel());
        $this->assertStringContainsString($this->route->label(), $notice->headline);
        $this->assertStringContainsString('Fri 4 Dec, 09:00', $notice->headline);
        $this->assertStringContainsString('Rihla One', (string) $notice->body);
        $this->assertStringContainsString(BoatController::ticketUrl($booking), (string) $notice->body);

        // Handled by staff is still raised only once: nothing new happened.
        $notice->markHandled();
        $this->artisan('transport:remind')->assertSuccessful();
        $this->assertSame(1, Notice::query()->where('kind', Notice::SAILING_SOON)->count());

        $this->assertContains(Notice::SAILING_SOON, Notice::ONCE);
        $this->assertNotContains(Notice::SAILING_SOON, Notice::NEEDS_THEM_TO_ACT);
    }

    public function test_held_cancelled_and_lapsed_bookings_and_a_cancelled_sailing_are_not_reminded(): void
    {
        $desk = app(TransportDesk::class);
        $tomorrow = $this->sailingIn(20);

        $held = $desk->book($tomorrow, [['full_name' => 'Held']], 'Held', '1');
        $cancelled = $this->confirmedOn($tomorrow, 'Cancelled');
        $desk->cancel($cancelled);
        $lapsed = $desk->book($tomorrow, [['full_name' => 'Lapsed']], 'Lapsed', '2');
        $lapsed->forceFill(['status' => BoatBooking::LAPSED])->save();
        $kept = $this->confirmedOn($tomorrow, 'Kept');

        $called = $this->sailingIn(30);
        $onCalledOff = $this->confirmedOn($called, 'Called off');
        $desk->cancelSailing($called, 'Bad weather');

        $this->artisan('transport:remind')->assertSuccessful();

        $this->assertSame([$kept->id], $this->reminded());
        $this->assertSame(BoatBooking::HELD, $held->fresh()->status);
        $this->assertSame(BoatBooking::CANCELLED, $onCalledOff->fresh()->status);
    }

    public function test_only_sailings_leaving_between_12_and_36_hours_away_are_reminded(): void
    {
        $soon = $this->confirmedOn($this->sailingIn(2), 'In two hours');
        $edgeEarly = $this->confirmedOn($this->sailingIn(12), 'Twelve');
        $edgeLate = $this->confirmedOn($this->sailingIn(36), 'Thirty-six');
        $later = $this->confirmedOn($this->sailingIn(72), 'In three days');

        $this->artisan('transport:remind')->assertSuccessful();
        $this->assertSame([$edgeEarly->id, $edgeLate->id], $this->reminded());

        // A run that is late still catches the three-day one when its day comes.
        $this->travel(40)->hours();
        $this->artisan('transport:remind')->assertSuccessful();
        $this->assertSame([$edgeEarly->id, $edgeLate->id, $later->id], $this->reminded());
        $this->assertNotContains($soon->id, $this->reminded());
    }

    public function test_it_runs_hourly_and_cannot_overlap_itself_for_long(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'transport:remind'));

        $this->assertNotNull($event, 'transport:remind is not scheduled.');
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertLessThanOrEqual(10, $event->expiresAt);
    }
}
