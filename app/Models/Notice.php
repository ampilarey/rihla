<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Contracts\NoticeSubject;
use App\Support\OfficeContact;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Auth;
use Modules\Stays\Models\Stay;
use Modules\Umrah\Models\Booking;
use Modules\Umrah\Models\Departure;

/**
 * Something a customer needs to know.
 *
 * Not a queued message: there is no WhatsApp API, no SMTP and no SMS
 * provider, and this codebase already records that it will not pretend
 * otherwise. A notice appears on the Pilgrim Portal — which needs no
 * credentials — and puts the customer on a staff list with a prepared
 * WhatsApp link, so the conversation staff were going to have anyway takes
 * one tap.
 */
class Notice extends Model
{
    use BelongsToCompany, HasFactory;

    protected $fillable = ['kind', 'headline', 'body'];

    protected $casts = [
        'seen_at' => 'datetime',
        'handled_at' => 'datetime',
    ];

    public const BOOKING_CONFIRMED = 'booking_confirmed';

    public const PAYMENT_RECORDED = 'payment_recorded';

    public const DOCUMENT_NEEDED = 'document_needed';

    public const DOCUMENT_REJECTED = 'document_rejected';

    public const VISA_ISSUED = 'visa_issued';

    public const PERMIT_ISSUED = 'permit_issued';

    public const DEPARTURE_SOON = 'departure_soon';

    // ── A stay, not a booking — §15.7 ────────────────────────────────────

    /** The guesthouse said yes. The deposit is now what stands in the way. */
    public const STAY_CONFIRMED = 'stay_confirmed';

    /**
     * A hold running out with the deposit unpaid.
     *
     * The one piece of news on this list with a clock on it: a hold that
     * lapses puts the room back on sale, and the customer finds out by
     * arriving at a page that no longer offers it.
     */
    public const DEPOSIT_DUE = 'deposit_due';

    /** The rest of the money, due the number of days the property sets. */
    public const BALANCE_DUE = 'balance_due';

    /** Check-in is close, and the directions are the useful part. */
    public const CHECK_IN_SOON = 'check_in_soon';

    /**
     * A guest asked for a room online and the host has not answered yet —
     * §16.7. The WhatsApp line that says "we have it, you pay nothing
     * until they say yes", which a guest who closed the tab never saw.
     *
     * A declined request has no notice of its own on purpose: §15.7 makes
     * it a CRM follow-up, a person ringing them, and a queue line saying
     * the same thing would be the second message about one event.
     */
    public const STAY_REQUESTED = 'stay_requested';

    /**
     * The stay is over and the guest has not reviewed it — §16.11. Raised
     * a day after check-out, once. The staff line mints the invitation
     * link on the stay itself (it is a credential and is never stored in a
     * notice), and the guest's own stay page carries the form meanwhile.
     */
    public const REVIEW_REQUESTED = 'review_requested';

    /**
     * A closed list, because every one of these is raised from a record
     * that already exists. There is no notice for anything this system
     * cannot observe — which is what stops it inventing news.
     *
     * @var list<string>
     */
    public const KINDS = [
        self::BOOKING_CONFIRMED, self::PAYMENT_RECORDED,
        self::DOCUMENT_NEEDED, self::DOCUMENT_REJECTED,
        self::VISA_ISSUED, self::PERMIT_ISSUED, self::DEPARTURE_SOON,
        self::STAY_CONFIRMED, self::DEPOSIT_DUE, self::BALANCE_DUE, self::CHECK_IN_SOON,
        self::STAY_REQUESTED, self::REVIEW_REQUESTED,
        self::SAILING_CANCELLED, self::SAILING_SOON, self::TRANSPORT_QUOTED, self::TRAVEL_QUOTED, self::TRAVEL_ISSUED, self::TRAVEL_VISA_DECIDED,
    ];

    /**
     * News that happens once, rather than a condition that can recur.
     *
     * A missing passport handled today and still missing next week is news
     * again ({@see raise()}). "We have your request" is not: handled once,
     * a sweep an hour later must not put it back on the queue.
     *
     * @var list<string>
     */
    /**
     * A boat sailing was cancelled — docs/TRANSPORT_PLAN.md (T3). About a
     * boat booking, whose booker may have no customer record at all: the
     * phone they typed is who staff message.
     */
    public const SAILING_CANCELLED = 'sailing_cancelled';

    /**
     * A confirmed boat booking sails tomorrow — follow-ups plan, item 5.
     * Raised once by `transport:remind`, with the route, the time, the boat
     * and the tickets link. Nothing is owed, so it is not in
     * NEEDS_THEM_TO_ACT.
     */
    public const SAILING_SOON = 'sailing_soon';

    /**
     * A cargo or charter request has a price — docs/TRANSPORT_PLAN.md
     * (T4). Staff send it by WhatsApp; the asker's status page shows it too.
     */
    public const TRANSPORT_QUOTED = 'transport_quoted';

    /**
     * A trip we were asked to plan has priced options — docs/
     * TRAVEL_AGENCY_PLAN.md (A1). They expire, so somebody chases it.
     */
    public const TRAVEL_QUOTED = 'travel_quoted';

    /** The trip is booked and its documents are on the customer's page (A2). */
    public const TRAVEL_ISSUED = 'travel_issued';

    /** A visa for another country was approved or refused (A3). */
    public const TRAVEL_VISA_DECIDED = 'travel_visa_decided';

    public const ONCE = [self::STAY_REQUESTED, self::REVIEW_REQUESTED, self::SAILING_CANCELLED, self::SAILING_SOON];

    /**
     * The ones a customer must act on, as opposed to be pleased about.
     *
     * A confirmation needs no chasing; a passport request does. The staff
     * queue is built from these, because a list containing "we received
     * your payment" is one people stop reading.
     *
     * @var list<string>
     */
    public const NEEDS_THEM_TO_ACT = [
        self::DOCUMENT_NEEDED, self::DOCUMENT_REJECTED,
        // Both are money the customer still owes, and a deposit has a hold
        // running out behind it. "We are waiting to be paid" is exactly
        // the kind of thing this queue exists to put in front of somebody.
        self::DEPOSIT_DUE, self::BALANCE_DUE,
        // A boat that will not sail: somebody must move them or refund them.
        self::SAILING_CANCELLED,
        // A price waiting to be paid, and options waiting to be chosen.
        self::TRANSPORT_QUOTED,
        self::TRAVEL_QUOTED,
    ];

    /**
     * What this is about — a Booking or a Stay, since §15.7.
     *
     * @return MorphTo<Model, $this>
     */
    public function noticeable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The booking, when there is one.
     *
     * Kept because a great deal of this codebase reads `$notice->booking`
     * and every one of those places genuinely means a booking. It returns
     * null for a stay rather than something booking-shaped: a caller that
     * wants either should ask {@see noticeable()}, and one that assumes a
     * booking should get a null it can see rather than a stay it will
     * mis-handle.
     */
    public function getBookingAttribute(): ?Booking
    {
        $owner = $this->noticeable;

        return $owner instanceof Booking ? $owner : null;
    }

    /** The person to contact, whichever kind of thing this is about. */
    public function customer(): ?Customer
    {
        $owner = $this->noticeable;

        if ($owner instanceof NoticeSubject) {
            return $owner->noticeCustomer();
        }

        return $owner instanceof Booking || $owner instanceof Stay
            ? $owner->customer
            : null;
    }

    /** Where to e-mail this notice, or null when nobody gave an address. */
    public function recipientEmail(): ?string
    {
        $owner = $this->noticeable;
        $address = $owner instanceof NoticeSubject ? $owner->noticeEmail() : $this->customer()?->email;

        return filled($address) && filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? (string) $address : null;
    }

    /** @return HasOne<NoticeEmail, $this> */
    public function email(): HasOne
    {
        return $this->hasOne(NoticeEmail::class);
    }

    /**
     * Who the queue says it is for. A boat booked online has no customer,
     * only the name the booker typed.
     */
    public function recipientName(): string
    {
        $owner = $this->noticeable;

        return $this->customer()->name
            ?? ($owner instanceof NoticeSubject ? $owner->noticeName() : null)
            ?? 'Unknown';
    }

    /**
     * The date the person is actually waiting for.
     *
     * A departure for a booking, a check-in for a stay. One question, two
     * columns in two tables — the staff queue asks it once rather than
     * carrying two mostly-empty columns.
     */
    public function travelsOn(): ?CarbonInterface
    {
        $owner = $this->noticeable;

        return match (true) {
            $owner instanceof Booking => $owner->departure?->date_start,
            $owner instanceof Stay => $owner->check_in,
            $owner instanceof NoticeSubject => $owner->noticeDate(),
            default => null,
        };
    }

    /** What staff would call it: `RIH-2026-0042`, or a stay's reference. */
    public function subjectReference(): ?string
    {
        $owner = $this->noticeable;

        if ($owner instanceof NoticeSubject) {
            return $owner->noticeReference();
        }

        return $owner instanceof Booking || $owner instanceof Stay
            ? $owner->reference
            : null;
    }

    /** @return BelongsTo<User, $this> */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /**
     * Raise one, unless the same thing is already outstanding.
     *
     * Without this a nightly sweep stacks fourteen identical passport
     * reminders and the portal becomes a wall nobody reads. A notice that
     * has been handled can be raised again — the situation recurring is
     * news.
     */
    public static function raise(Model $about, string $kind, string $headline, ?string $body = null): ?self
    {
        $outstanding = self::where('noticeable_type', $about->getMorphClass())
            ->where('noticeable_id', $about->getKey())
            ->where('kind', $kind)
            ->when(! in_array($kind, self::ONCE, true), fn ($query) => $query->whereNull('handled_at'))
            ->exists();

        if ($outstanding) {
            return null;
        }

        $notice = self::make([
            'kind' => $kind,
            'headline' => $headline,
            'body' => $body,
        ]);

        $notice->noticeable()->associate($about);
        $notice->save();

        return $notice;
    }

    public function markSeen(): void
    {
        if ($this->seen_at === null) {
            $this->forceFill(['seen_at' => now()])->save();
        }
    }

    public function markHandled(?User $actor = null): void
    {
        $this->forceFill([
            'handled_at' => now(),
            'handled_by' => ($actor ?? Auth::user())?->getKey(),
        ])->save();
    }

    public function isHandled(): bool
    {
        return $this->handled_at !== null;
    }

    /**
     * @param  Builder<Notice>  $query
     * @return Builder<Notice>
     */
    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereNull('handled_at');
    }

    /**
     * The queue staff actually work: outstanding, and needing the customer
     * to do something.
     *
     * @param  Builder<Notice>  $query
     * @return Builder<Notice>
     */
    public function scopeNeedsChasing(Builder $query): Builder
    {
        return $query->whereNull('handled_at')->whereIn('kind', self::NEEDS_THEM_TO_ACT);
    }

    /**
     * A WhatsApp conversation, opened at the right place.
     *
     * The bridge while there is no messaging API: staff tap this and the
     * conversation they were going to have anyway starts with the message
     * already written. The same pattern as the waitlist claim link, for the
     * same reason.
     *
     * Returns null without a number — an "open WhatsApp" button that opens
     * nothing is worse than no button.
     */
    public function whatsappUrl(): ?string
    {
        // About a booking, the office contact for it (Phase 3a); else the customer.
        $number = match (true) {
            $this->noticeable instanceof Booking => OfficeContact::forBooking($this->noticeable)->phone,
            // The phone the booker gave for this booking, customer or not.
            $this->noticeable instanceof NoticeSubject => $this->noticeable->noticePhone(),
            default => $this->customer()?->phone,
        };

        if (blank($number)) {
            return null;
        }

        $text = $this->headline.($this->body ? "\n\n".$this->body : '');

        return 'https://wa.me/'.preg_replace('/\D+/', '', (string) $number).'?text='.rawurlencode($text);
    }

    /** Whole words, never a key built by concatenation. */
    public function kindLabel(): string
    {
        return match ($this->kind) {
            self::BOOKING_CONFIRMED => 'Booking confirmed',
            self::PAYMENT_RECORDED => 'Payment recorded',
            self::DOCUMENT_NEEDED => 'Document needed',
            self::DOCUMENT_REJECTED => 'Document sent back',
            self::VISA_ISSUED => 'Visa issued',
            self::PERMIT_ISSUED => 'Umrah permit issued',
            self::DEPARTURE_SOON => 'Departure coming up',
            self::STAY_CONFIRMED => 'Guesthouse confirmed',
            self::DEPOSIT_DUE => 'Deposit due',
            self::BALANCE_DUE => 'Balance due',
            self::CHECK_IN_SOON => 'Check-in coming up',
            self::STAY_REQUESTED => 'Stay requested',
            self::REVIEW_REQUESTED => 'Ask for a review',
            self::SAILING_CANCELLED => 'Sailing cancelled',
            self::SAILING_SOON => 'Sailing tomorrow',
            self::TRANSPORT_QUOTED => 'Cargo or charter quoted',
            self::TRAVEL_QUOTED => 'Trip options ready',
            self::TRAVEL_ISSUED => 'Trip documents ready',
            self::TRAVEL_VISA_DECIDED => 'Visa decision',
            default => 'Unknown',
        };
    }

    /** @return list<string> */
    protected function companyParents(): array
    {
        return ['noticeable'];
    }
}
