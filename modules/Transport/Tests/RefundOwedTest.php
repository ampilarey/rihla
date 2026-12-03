<?php

namespace Modules\Transport\Tests;

use App\Models\Island;
use App\Models\Notice;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\Ledger;
use App\Support\Access;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Transport\Filament\Resources\BoatBookings\BoatBookingResource;
use Modules\Transport\Filament\Resources\BoatBookings\Pages\ManageBoatBookings;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\BoatRoute;
use Modules\Transport\Models\OperatorMembership;
use Modules\Transport\Models\Sailing;
use Modules\Transport\Models\Vessel;
use Modules\Transport\Services\OperatorTeam;
use Modules\Transport\Services\TransportDesk;
use Tests\TestCase;

/**
 * Follow-ups plan, item 3: a cancelled booking that had money on it is a
 * refund owed, listed until the Ledger has given the money back.
 */
class RefundOwedTest extends TestCase
{
    use RefreshDatabase;

    private Sailing $sailing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 06:00'));
        $rihla = Partner::rihla();
        $this->assertNotNull($rihla);
        $this->sailing = $this->sailingFor($rihla);
    }

    private function sailingFor(Partner $operator): Sailing
    {
        [$from, $to] = Island::query()->orderBy('id')->limit(2)->get()->all();
        $boat = Vessel::create(['partner_id' => $operator->id, 'name' => $operator->name.' One', 'kind' => Vessel::SPEEDBOAT, 'seats' => 12]);
        $route = BoatRoute::create(['partner_id' => $operator->id, 'origin_island_id' => $from->id, 'destination_island_id' => $to->id, 'duration_minutes' => 60, 'adult_fare_minor' => 50000]);

        return Sailing::create(['boat_route_id' => $route->id, 'vessel_id' => $boat->id, 'departs_at' => now()->addDay(), 'seats_total' => 12]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    /** One paid (MVR 500 recorded and verified) and one unpaid booking. */
    private function paidAndUnpaid(Sailing $sailing): array
    {
        $desk = app(TransportDesk::class);
        $paid = $desk->book($sailing, [['full_name' => 'Aminath Ali']], 'Aminath', '7771234');
        $unpaid = $desk->book($sailing, [['full_name' => 'Ali Hassan']], 'Ali', '7775678');

        Livewire::actingAs($this->staff(Access::OPERATIONS_MANAGER))->test(ManageBoatBookings::class)
            ->callTableAction('recordPayment', $paid, data: ['method' => Payment::CASH, 'amount' => 500, 'paid_at' => '2026-11-25'])
            ->assertNotified('Recorded MVR 500');
        $payment = Payment::query()->where('payable_id', $paid->id)->where('payable_type', $paid->getMorphClass())->sole();
        app(Ledger::class)->reconcile($payment, null, $this->staff(Access::FINANCE));

        return [$paid->fresh(), $unpaid->fresh()];
    }

    public function test_cancelling_a_sailing_lists_exactly_the_paid_booking_and_a_refund_empties_the_list(): void
    {
        [$paid, $unpaid] = $this->paidAndUnpaid($this->sailing);
        $this->assertSame(BoatBooking::CONFIRMED, $paid->status, 'Paid in full confirms it.');

        app(TransportDesk::class)->cancelSailing($this->sailing, 'Bad weather');

        $this->assertSame([$paid->id], BoatBooking::query()->refundOwed()->pluck('id')->all());
        $this->assertSame(50000, $paid->fresh()->refundOwed()->minor);
        $this->assertSame(0, $unpaid->fresh()->refundOwed()->minor);

        // The paid booker is told the amount; the unpaid one is not.
        $this->assertStringContainsString('You paid MVR 500', (string) Notice::query()->where('noticeable_id', $paid->id)->sole()->body);
        $this->assertStringNotContainsString('You paid', (string) Notice::query()->where('noticeable_id', $unpaid->id)->sole()->body);

        $manager = $this->staff(Access::OPERATIONS_MANAGER);
        $this->actingAs($manager);
        $this->assertSame('1', BoatBookingResource::getNavigationBadge());

        Livewire::test(ManageBoatBookings::class)
            ->assertTableActionHidden('refund', $unpaid)
            ->filterTable('refund_owed', true)
            ->assertCanSeeTableRecords([$paid])
            ->assertCanNotSeeTableRecords([$unpaid])
            ->callTableAction('refund', $paid, data: ['reason' => 'Sailing cancelled'])
            ->assertNotified('Refund recorded');

        $paid->refresh();
        $this->assertSame(0, $paid->paid_minor, 'The Ledger re-derived it from the negative row.');
        $this->assertSame(BoatBooking::CANCELLED, $paid->status, 'A refund never re-confirms a cancelled booking.');
        $this->assertSame(-50000, (int) Payment::query()->whereNotNull('refund_of_id')->sole()->amount_minor);
        $this->assertSame(0, BoatBooking::query()->refundOwed()->count());
        $this->assertNull(BoatBookingResource::getNavigationBadge());

        Livewire::test(ManageBoatBookings::class)
            ->filterTable('refund_owed', true)
            ->assertCanNotSeeTableRecords([$paid, $unpaid]);
    }

    public function test_the_ledger_refund_leaves_the_booking_cancelled_and_off_the_list(): void
    {
        [$paid] = $this->paidAndUnpaid($this->sailing);
        app(TransportDesk::class)->cancel($paid);

        $payment = Payment::query()->sole();
        auth()->logout();
        app(Ledger::class)->refund($payment, null, 'Cancelled', $this->staff(Access::FINANCE));

        $paid->refresh();
        $this->assertSame(BoatBooking::CANCELLED, $paid->status);
        $this->assertSame(0, $paid->paid_minor);
        $this->assertSame(0, BoatBooking::query()->refundOwed()->count());

        // storePaidTotal() only confirms from held: a cancelled booking that
        // somehow received its total again is still cancelled.
        $paid->storePaidTotal($paid->total_minor);
        $this->assertSame(BoatBooking::CANCELLED, $paid->fresh()->status);
    }

    public function test_a_role_without_the_refund_permission_sees_the_list_but_no_refund_button(): void
    {
        [$paid] = $this->paidAndUnpaid($this->sailing);
        app(TransportDesk::class)->cancel($paid);

        $desk = $this->staff(Access::BOOKING_STAFF);
        $this->assertTrue($desk->can('transport.book'));
        $this->assertFalse($desk->can('payment.refund'));

        Livewire::actingAs($desk)->test(ManageBoatBookings::class)
            ->filterTable('refund_owed', true)
            ->assertCanSeeTableRecords([$paid])
            ->assertTableActionHidden('refund', $paid);
    }

    public function test_inside_the_operator_panel_the_filter_shows_only_that_operators_bookings_and_no_refund(): void
    {
        Notification::fake();
        $coral = Partner::factory()->create(['name' => 'Coral Ferries', 'kind' => Partner::KIND_OPERATOR, 'commission_pct' => 10]);
        $other = Partner::factory()->create(['name' => 'Other Boats', 'kind' => Partner::KIND_OPERATOR, 'commission_pct' => 10]);
        $owner = app(OperatorTeam::class)->add($coral, 'Hassan', 'hassan@coral.example', OperatorMembership::OWNER, null)->user()->firstOrFail();

        $mineSailing = $this->sailingFor($coral);
        $theirsSailing = $this->sailingFor($other);
        [$mine] = $this->paidAndUnpaid($mineSailing);
        [$theirs] = $this->paidAndUnpaid($theirsSailing);
        app(TransportDesk::class)->cancelSailing($mineSailing, 'Engine trouble');
        app(TransportDesk::class)->cancelSailing($theirsSailing, 'Engine trouble');
        $this->assertSame(2, BoatBooking::query()->refundOwed()->count());

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('operator'));
        Filament::setTenant($coral);

        $this->assertSame('1', BoatBookingResource::getNavigationBadge());
        Livewire::test(ManageBoatBookings::class)
            ->filterTable('refund_owed', true)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs])
            ->assertTableActionHidden('refund', $mine);
    }
}
