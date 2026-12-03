<?php

namespace Modules\Transport\Models;

use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One bank transfer Rihla made to a boat operator against a statement —
 * docs/FOLLOWUPS_PLAN.md, item 4, mirroring the hosts' `Payout`.
 *
 * Recorded after the money has left Rihla's bank; nothing here sends
 * anything. Never edited or deleted: a mistake is answered at the bank and
 * recorded as what it was.
 *
 * @property int $amount_minor
 * @property string $currency
 * @property Carbon $paid_on
 * @property string $reference
 */
class OperatorPayout extends Model
{
    protected $fillable = [];

    /** @var array<string, string> */
    protected $casts = [
        'amount_minor' => 'integer',
        'paid_on' => 'date',
    ];

    /** @return BelongsTo<OperatorStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(OperatorStatement::class, 'operator_statement_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor, $this->currency);
    }
}
