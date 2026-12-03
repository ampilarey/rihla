<?php

namespace Modules\Transport\Models;

use App\Models\Partner;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What Rihla owes a boat operator for one month — docs/TRANSPORT_PLAN.md
 * (T5). The money for seats sold online came to Rihla; Rihla keeps its
 * commission and pays the rest. Seats the operator sold themselves are
 * listed for the record and change nothing.
 *
 * @property string $reference
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property string $currency
 * @property int $online_count
 * @property int $online_paid_minor
 * @property int $commission_minor
 * @property int $payable_minor
 * @property int $desk_count
 * @property int $desk_total_minor
 */
class OperatorStatement extends Model
{
    protected $fillable = [];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'issued_at' => 'datetime',
        'online_count' => 'integer',
        'online_paid_minor' => 'integer',
        'commission_minor' => 'integer',
        'payable_minor' => 'integer',
        'desk_count' => 'integer',
        'desk_total_minor' => 'integer',
    ];

    /** @return BelongsTo<Partner, $this> */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    /** @return HasMany<OperatorPayout, $this> */
    public function payouts(): HasMany
    {
        return $this->hasMany(OperatorPayout::class);
    }

    /** What Rihla has transferred against this statement so far. */
    public function paid(): Money
    {
        return $this->money((int) $this->payouts()->sum('amount_minor'));
    }

    /** What Rihla still owes on it, never below zero. */
    public function outstanding(): Money
    {
        return $this->money(max(0, $this->payable_minor - $this->paid()->minor));
    }

    /** unpaid, part paid or paid — nothing payable reads as paid. */
    public function payState(): string
    {
        $paid = $this->paid()->minor;

        return match (true) {
            $paid >= $this->payable_minor => 'paid',
            $paid > 0 => 'part paid',
            default => 'unpaid',
        };
    }

    public function money(int $minor): Money
    {
        return Money::ofMinor($minor, $this->currency);
    }
}
