<?php

namespace Modules\Transport\Models;

use App\Models\Concerns\HasNotices;
use App\Models\Contracts\NoticeSubject;
use App\Models\Customer;
use App\Models\Payment;
use App\Services\Payments\TakesPayments;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * One booker's seats on one sailing — docs/TRANSPORT_PLAN.md. Held while
 * the names go in, confirmed by staff or by being paid in full, and
 * cancelled or lapsed otherwise; every change goes through TransportDesk,
 * which keeps the sailing's seat counter.
 *
 * @property Carbon|null $held_until
 * @property int|null $commission_pct
 * @property int $paid_minor
 * @property int $total_minor
 * @property string $currency
 * @property string|null $contact_email
 */
class BoatBooking extends Model implements NoticeSubject, TakesPayments
{
    use HasNotices;

    public const HELD = 'held';

    public const CONFIRMED = 'confirmed';

    public const CANCELLED = 'cancelled';

    public const LAPSED = 'lapsed';

    /** @var array<string, string> */
    public const STATUSES = [
        self::HELD => 'Held',
        self::CONFIRMED => 'Confirmed',
        self::CANCELLED => 'Cancelled',
        self::LAPSED => 'Lapsed',
    ];

    /** Held and confirmed bookings hold seats; the others gave theirs back. */
    public const HOLDS_SEATS = [self::HELD, self::CONFIRMED];

    protected $fillable = [];

    protected $casts = [
        'seats' => 'integer',
        'total_minor' => 'integer',
        'paid_minor' => 'integer',
        'held_until' => 'datetime',
        'commission_pct' => 'integer',
    ];

    /** @return BelongsTo<Sailing, $this> */
    public function sailing(): BelongsTo
    {
        return $this->belongsTo(Sailing::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The other leg of a return trip (follow-ups plan, item 6), booked in
     * the same breath; each leg points at the other.
     *
     * @return BelongsTo<BoatBooking, $this>
     */
    public function linked(): BelongsTo
    {
        return $this->belongsTo(self::class, 'linked_booking_id');
    }

    /** @return HasMany<BoatTicket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(BoatTicket::class);
    }

    /** @return MorphMany<Payment, $this> */
    public function payments(): MorphMany
    {
        return $this->morphMany(Payment::class, 'payable')->orderByDesc('id');
    }

    public function paymentCurrency(): string
    {
        return $this->currency;
    }

    /**
     * The ledger's re-derived total. Paid in full confirms a held booking:
     * its seats are already counted, so this changes only the status.
     */
    public function storePaidTotal(int $minor): void
    {
        $this->forceFill(['paid_minor' => $minor]);

        if ($this->status === self::HELD && $minor >= $this->total_minor) {
            $this->forceFill(['status' => self::CONFIRMED, 'held_until' => null]);
        }

        $this->save();
    }

    public function total(): Money
    {
        return Money::ofMinor($this->total_minor, $this->currency);
    }

    public function owed(): Money
    {
        return Money::ofMinor(max(0, $this->total_minor - $this->paid_minor), $this->currency);
    }

    /**
     * Cancelled with money still on it: Rihla owes it back (follow-ups plan,
     * item 3). Derived, not stored — a refund through the Ledger brings
     * `paid_minor` to 0 and the booking leaves this list by itself.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeRefundOwed(Builder $query): Builder
    {
        return self::whereRefundOwed($query);
    }

    /**
     * The same rule for a query that only knows it holds a Model — a
     * Filament resource's — where the scope cannot be named.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereRefundOwed(Builder $query): Builder
    {
        return $query->where('status', self::CANCELLED)->where('paid_minor', '>', 0);
    }

    public function refundOwed(): Money
    {
        return Money::ofMinor($this->status === self::CANCELLED ? max(0, $this->paid_minor) : 0, $this->currency);
    }

    public function holdsSeats(): bool
    {
        return in_array($this->status, self::HOLDS_SEATS, true);
    }

    public function noticeCustomer(): ?Customer
    {
        return $this->customer;
    }

    public function noticeName(): string
    {
        return $this->contact_name;
    }

    public function noticeEmail(): ?string
    {
        // The address typed on the form first: it is the one given for this.
        return $this->contact_email ?? $this->customer?->email;
    }

    public function noticePhone(): ?string
    {
        return $this->contact_phone;
    }

    public function noticeReference(): string
    {
        return $this->reference;
    }

    public function noticeDate(): ?CarbonInterface
    {
        return $this->sailing?->departs_at;
    }
}
