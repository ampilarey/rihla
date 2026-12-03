<?php

namespace Modules\Transport\Tests;

use App\Exceptions\DeskRefusal;
use App\Models\Partner;
use App\Models\User;
use App\Support\Access;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Transport\Filament\Resources\OperatorStatements\Pages\ManageOperatorStatements;
use Modules\Transport\Models\OperatorMembership;
use Modules\Transport\Models\OperatorPayout;
use Modules\Transport\Models\OperatorStatement;
use Modules\Transport\Services\OperatorStatements;
use Modules\Transport\Services\OperatorTeam;
use Modules\Umrah\Services\Documents\Reading\PdfText;
use Tests\TestCase;

/**
 * Follow-ups plan, item 4: Rihla records what it transferred against an
 * operator's statement, and the operator's owner sees it as paid.
 */
class OperatorPayoutTest extends TestCase
{
    use RefreshDatabase;

    private Partner $coral;

    private Partner $other;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-03 09:00'));
        Notification::fake();

        $this->coral = Partner::factory()->create(['name' => 'Coral Ferries', 'kind' => Partner::KIND_OPERATOR, 'commission_pct' => 10]);
        $this->other = Partner::factory()->create(['name' => 'Other Boats', 'kind' => Partner::KIND_OPERATOR, 'commission_pct' => 10]);
        $this->owner = app(OperatorTeam::class)->add($this->coral, 'Hassan', 'hassan@coral.example', OperatorMembership::OWNER, null)->user()->firstOrFail();
    }

    /** A November statement saying Rihla owes MVR 900. */
    private function statement(Partner $operator, int $payable = 90000): OperatorStatement
    {
        $statement = new OperatorStatement;
        $statement->forceFill([
            'reference' => 'RIH-OS-202611-'.$operator->id.'-MVR',
            'partner_id' => $operator->id,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'currency' => 'MVR',
            'online_count' => 3,
            'online_paid_minor' => 100000,
            'commission_minor' => 100000 - $payable,
            'payable_minor' => $payable,
            'desk_count' => 0,
            'desk_total_minor' => 0,
            'issued_at' => now(),
        ])->save();

        return $statement;
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    private function enter(Partner $operator): void
    {
        Filament::setCurrentPanel(Filament::getPanel('operator'));
        Filament::setTenant($operator);
    }

    public function test_a_part_payment_then_the_rest_and_the_owner_sees_it_paid_in_their_panel(): void
    {
        $statement = $this->statement($this->coral);
        $this->assertSame('unpaid', $statement->payState());

        $manager = $this->staff(Access::OPERATIONS_MANAGER);
        Livewire::actingAs($manager)->test(ManageOperatorStatements::class)
            ->assertTableActionVisible('recordPayout', $statement)
            ->callTableAction('recordPayout', $statement, data: ['amount' => 400, 'paid_on' => '2026-12-02', 'reference' => 'BML-111'])
            ->assertNotified('Payout recorded');

        $statement->refresh();
        $this->assertSame('part paid', $statement->payState());
        $this->assertSame(40000, $statement->paid()->minor);
        $this->assertSame(50000, $statement->outstanding()->minor);
        $this->assertSame($manager->id, OperatorPayout::query()->sole()->recorded_by);

        Livewire::actingAs($manager)->test(ManageOperatorStatements::class)
            ->callTableAction('recordPayout', $statement, data: ['amount' => 500, 'paid_on' => '2026-12-03', 'reference' => 'BML-222'])
            ->assertNotified('Payout recorded')
            ->assertTableActionHidden('recordPayout', $statement);

        $statement->refresh();
        $this->assertSame('paid', $statement->payState());
        $this->assertSame(0, $statement->outstanding()->minor);

        // The operator's owner reads it as paid, and can record nothing.
        $this->actingAs($this->owner);
        $this->enter($this->coral);
        Livewire::test(ManageOperatorStatements::class)
            ->assertCanSeeTableRecords([$statement])
            ->assertTableColumnStateSet('pay_state', 'paid', $statement)
            ->assertTableColumnStateSet('paid', 'MVR 900 of MVR 900', $statement)
            ->assertTableActionHidden('recordPayout', $statement);

        // And the statement PDF lists both transfers.
        if (PdfText::isAvailable()) {
            $text = implode("\n", PdfText::pages(app(OperatorStatements::class)->pdf($statement)->output()));
            $text = (string) preg_replace('/\s+/', ' ', $text);
            $this->assertStringContainsString('bank reference BML-111', $text);
            $this->assertStringContainsString('bank reference BML-222', $text);
            $this->assertStringContainsString('Paid so far: MVR 900. Outstanding: MVR 0.', $text);
        }
    }

    public function test_over_payment_wrong_currency_nothing_and_a_future_date_are_refused(): void
    {
        $statement = $this->statement($this->coral);
        $payouts = app(OperatorStatements::class);
        $refusals = [];

        foreach ([
            [Money::ofMajor(901, 'MVR'), '2026-12-01'],
            [Money::ofMajor(100, 'USD'), '2026-12-01'],
            [Money::ofMinor(0, 'MVR'), '2026-12-01'],
            [Money::ofMajor(100, 'MVR'), '2026-12-04'],
        ] as [$amount, $day]) {
            try {
                $payouts->recordPayout($statement, $amount, CarbonImmutable::parse($day), 'REF');
                $this->fail('Recorded '.$amount->format().' on '.$day);
            } catch (DeskRefusal $refusal) {
                $refusals[] = $refusal->getMessage();
            }
        }

        $this->assertSame([
            'Only MVR 900 is still owed on this statement.',
            'This statement is in MVR; a payout against it is too.',
            'A payout is more than nothing.',
            'Record a transfer once it has been made, not before.',
        ], $refusals);
        $this->assertSame(0, OperatorPayout::count());

        // Paying it in full, then a penny more, is refused too.
        $payouts->recordPayout($statement, Money::ofMajor(900, 'MVR'), CarbonImmutable::parse('2026-12-01'), 'BML-1');
        $this->expectExceptionMessage('Nothing is owed on this statement.');
        $payouts->recordPayout($statement, Money::ofMinor(1, 'MVR'), CarbonImmutable::parse('2026-12-01'), 'BML-2');
    }

    public function test_the_action_is_hidden_for_booking_staff(): void
    {
        $statement = $this->statement($this->coral);
        $desk = $this->staff(Access::BOOKING_STAFF);
        $this->assertTrue($desk->can('transport.viewAny'));
        $this->assertFalse($desk->can('transport.manage'));

        Livewire::actingAs($desk)->test(ManageOperatorStatements::class)
            ->assertCanSeeTableRecords([$statement])
            ->assertTableActionHidden('recordPayout', $statement);
    }

    public function test_an_operator_sees_only_their_own_statements_payouts(): void
    {
        $mine = $this->statement($this->coral);
        $theirs = $this->statement($this->other, 50000);
        $payouts = app(OperatorStatements::class);
        $payouts->recordPayout($mine, Money::ofMajor(100, 'MVR'), CarbonImmutable::parse('2026-12-01'), 'MINE');
        $payouts->recordPayout($theirs, Money::ofMajor(500, 'MVR'), CarbonImmutable::parse('2026-12-01'), 'THEIRS');

        $this->actingAs($this->owner);
        $this->enter($this->coral);
        Livewire::test(ManageOperatorStatements::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs])
            ->assertTableColumnStateSet('pay_state', 'part paid', $mine)
            ->assertTableColumnStateSet('paid', 'MVR 100 of MVR 900', $mine)
            ->assertTableActionHidden('recordPayout', $mine);
    }
}
