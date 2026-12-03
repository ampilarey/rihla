<?php

namespace Modules\Transport\Tests;

use App\Exceptions\DeskRefusal;
use App\Models\AuditLog;
use App\Models\Island;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\Ledger;
use App\Support\Access;
use Carbon\CarbonImmutable;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Transport\Filament\Resources\OperatorStatements\Pages\ManageOperatorStatements;
use Modules\Transport\Filament\Resources\OperatorTeam\OperatorTeamResource;
use Modules\Transport\Filament\Resources\OperatorTeam\Pages\ManageOperatorTeam;
use Modules\Transport\Filament\Resources\TransportRequests\Pages\ManageTransportRequests;
use Modules\Transport\Filament\Resources\TransportRequests\TransportRequestResource;
use Modules\Transport\Models\OperatorMembership;
use Modules\Transport\Models\TransportRequest;
use Modules\Transport\Services\OperatorTeam;
use Modules\Transport\Services\TransportRequests;
use Tests\TestCase;

/**
 * Follow-ups plan, item 8: an operator's owners run their own team, and
 * cargo or charter requests Rihla hands them are quoted and moved on in
 * their panel — but money is only ever recorded by Rihla.
 */
class OperatorTeamAndRequestsTest extends TestCase
{
    use RefreshDatabase;

    private Partner $coral;

    private Partner $other;

    private OperatorMembership $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 06:00'));
        Notification::fake();

        $this->coral = Partner::factory()->create(['name' => 'Coral Ferries', 'kind' => Partner::KIND_OPERATOR]);
        $this->other = Partner::factory()->create(['name' => 'Other Boats', 'kind' => Partner::KIND_OPERATOR]);
        $this->owner = app(OperatorTeam::class)->add($this->coral, 'Hassan', 'hassan@coral.example', OperatorMembership::OWNER, null);
    }

    private function enter(Partner $operator, User $as): void
    {
        $this->actingAs($as);
        Filament::setCurrentPanel(Filament::getPanel('operator'));
        Filament::setTenant($operator);
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    private function request(): TransportRequest
    {
        [$from, $to] = Island::query()->orderBy('id')->limit(2)->get()->all();

        return app(TransportRequests::class)->submit([
            'kind' => TransportRequest::CARGO, 'origin_island_id' => $from->id, 'destination_island_id' => $to->id,
            'wanted_on' => '2026-11-30', 'contact_name' => 'Ibrahim', 'contact_phone' => '7781234', 'cargo_description' => 'Two fridges',
        ]);
    }

    public function test_the_last_owner_can_be_neither_demoted_nor_removed(): void
    {
        $team = app(OperatorTeam::class);
        $user = $this->owner->user()->firstOrFail();

        foreach ([
            fn () => $team->changeRole($this->owner, OperatorMembership::CREW),
            fn () => $team->remove($this->owner),
            fn () => $team->add($this->coral, 'Hassan', 'hassan@coral.example', OperatorMembership::CREW, null),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The only owner was demoted or removed.');
            } catch (DeskRefusal $refusal) {
                $this->assertSame('An operator always keeps an owner. Make somebody else an owner first.', $refusal->getMessage());
            }
        }
        $this->assertSame(OperatorMembership::OWNER, $this->owner->fresh()?->role);

        // Through the page, as the owner.
        $this->enter($this->coral, $user);
        Livewire::test(ManageOperatorTeam::class)
            ->assertCanSeeTableRecords([$this->owner])
            ->callTableAction('remove', $this->owner)
            ->assertNotified('An operator always keeps an owner. Make somebody else an owner first.');
        $this->assertNotNull($this->owner->fresh());

        // A second owner first, then the first may step down or leave.
        Livewire::test(ManageOperatorTeam::class)
            ->callAction('add', data: ['name' => 'Mariyam', 'email' => 'mariyam@coral.example', 'role' => OperatorMembership::OWNER])
            ->assertNotified('mariyam@coral.example can now sign in');
        Livewire::test(ManageOperatorTeam::class)
            ->callTableAction('role', $this->owner, data: ['role' => OperatorMembership::CREW])
            ->assertNotified('Role changed');
        $this->assertSame(OperatorMembership::CREW, $this->owner->fresh()?->role);

        $mariyam = OperatorMembership::query()->where('partner_id', $this->coral->id)->where('role', OperatorMembership::OWNER)->sole();
        $this->expectExceptionMessage('An operator always keeps an owner.');
        $team->remove($mariyam);
    }

    public function test_crew_cannot_open_team_and_staff_never_see_it(): void
    {
        $crew = app(OperatorTeam::class)->add($this->coral, 'Ali', 'ali@coral.example', OperatorMembership::CREW, null)->user()->firstOrFail();

        $this->enter($this->coral, $crew);
        $this->assertFalse(OperatorTeamResource::canViewAny());
        $this->get('/operator/'.$this->coral->slug.'/team')->assertForbidden();

        $this->flushSession(); // AuthenticateSession would sign the next person out
        $this->enter($this->coral, $this->owner->user()->firstOrFail());
        $this->assertTrue(OperatorTeamResource::canViewAny());
        $this->get('/operator/'.$this->coral->slug.'/team')->assertOk()->assertSee('hassan@coral.example');

        // Outside an operator's panel nobody has a Team screen, not even a Super Admin.
        Filament::setCurrentPanel(Filament::getPanel('staff'));
        Filament::setTenant(null);
        $this->actingAs($this->staff(Access::SUPER_ADMIN));
        $this->assertFalse(OperatorTeamResource::canViewAny());

        // The statements page's "Give access" stays Rihla's: hidden inside the panel.
        $this->enter($this->coral, $this->owner->user()->firstOrFail());
        Livewire::test(ManageOperatorStatements::class)->assertActionHidden('team');
    }

    public function test_an_assigned_operator_sees_only_its_requests_quotes_and_advances_and_never_records_money(): void
    {
        $mine = $this->request();
        $theirs = $this->request();
        $rihlas = $this->request();

        $manager = $this->staff(Access::OPERATIONS_MANAGER);
        Livewire::actingAs($manager)->test(ManageTransportRequests::class)
            ->callTableAction('assign', $mine, data: ['partner_id' => $this->coral->id])
            ->assertNotified('Assigned')
            ->callTableAction('assign', $theirs, data: ['partner_id' => $this->other->id])
            ->assertNotified('Assigned');
        $this->assertSame($this->coral->id, $mine->fresh()->partner_id);
        $audit = AuditLog::query()->where('auditable_id', $mine->id)->where('auditable_type', $mine->getMorphClass())->sole();
        $this->assertSame(['partner_id' => $this->coral->id], $audit->new_values);
        $this->assertSame(1, $mine->events()->count(), 'The asker\'s page lists events; an assignment is not one.');

        $owner = $this->owner->user()->firstOrFail();
        $this->enter($this->coral, $owner);
        $this->assertSame('1', TransportRequestResource::getNavigationBadge());

        Livewire::test(ManageTransportRequests::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs, $rihlas])
            ->assertActionHidden('new')
            ->assertTableActionHidden('assign', $mine)
            ->callTableAction('quote', $mine, data: ['amount' => 1500, 'note' => 'Loaded by our crew.'])
            ->assertNotified('Quoted')
            ->assertTableActionHidden('recordPayment', $mine->fresh());
        $this->assertSame(TransportRequest::QUOTED, $mine->fresh()->status);

        // Another operator's request cannot be reached by id.
        try {
            Livewire::test(ManageTransportRequests::class)->callTableAction('quote', $theirs, data: ['amount' => 1, 'note' => '']);
            $this->fail('Quoted another operator\'s request.');
        } catch (ActionNotResolvableException) {
            $this->assertSame(TransportRequest::REQUESTED, $theirs->fresh()->status);
        }

        // Rihla records the money; Finance verifies it; the operator moves it on.
        Filament::setCurrentPanel(Filament::getPanel('staff'));
        Filament::setTenant(null);
        Livewire::actingAs($manager)->test(ManageTransportRequests::class)
            ->callTableAction('recordPayment', $mine->fresh(), data: ['method' => Payment::CASH, 'amount' => 1500, 'paid_at' => '2026-11-25'])
            ->assertNotified('Recorded MVR 1,500');
        app(Ledger::class)->reconcile(Payment::query()->sole(), null, $this->staff(Access::FINANCE));
        $this->assertSame(TransportRequest::PAID, $mine->fresh()->status);

        $this->enter($this->coral, $owner);
        Livewire::test(ManageTransportRequests::class)
            ->callTableAction('advance', $mine->fresh())
            ->assertNotified('Moved on');
        $this->assertSame(TransportRequest::RECEIVED, $mine->fresh()->status);
    }

    public function test_isolation_holds_for_somebody_who_is_also_rihla_staff(): void
    {
        $mine = $this->request();
        $theirs = $this->request();
        app(TransportRequests::class)->assign($mine, $this->coral, null);
        app(TransportRequests::class)->assign($theirs, $this->other, null);

        // An Operations Manager (a role holding permission rows: transport.manage,
        // payment.*) who is also crew for Coral.
        $both = $this->staff(Access::OPERATIONS_MANAGER);
        $this->assertTrue($both->can('transport.manage'));
        app(OperatorTeam::class)->add($this->coral, $both->name, $both->email, OperatorMembership::CREW, null);

        $this->enter($this->coral, $both);
        $this->assertFalse(OperatorTeamResource::canViewAny(), 'Their Rihla role does not make them Coral\'s owner.');
        Livewire::test(ManageTransportRequests::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs])
            ->assertTableActionHidden('quote', $mine)
            ->assertTableActionHidden('assign', $mine)
            ->assertTableActionHidden('recordPayment', $mine);
    }

    public function test_assigning_refuses_a_paid_request_and_a_partner_who_is_not_an_operator(): void
    {
        $request = $this->request();
        $host = Partner::factory()->create(['name' => 'A guesthouse']);

        $paid = $this->request();
        $paid->forceFill(['status' => TransportRequest::PAID])->save();
        try {
            app(TransportRequests::class)->assign($paid, $this->coral, null);
            $this->fail('A paid request was handed to an operator.');
        } catch (DeskRefusal $refusal) {
            $this->assertSame('Only a request that is not yet paid can be handed to an operator.', $refusal->getMessage());
        }
        $this->assertNotSame($this->coral->id, $paid->fresh()->partner_id);

        $this->expectException(DeskRefusal::class);
        $this->expectExceptionMessage('Choose an outside boat operator, or Rihla.');
        app(TransportRequests::class)->assign($request, $host, null);
    }
}
