<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Services\Payments\Drivers\BankTransfer;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A customer sends their transfer slip from a page found by its key — a
 * boat booking's tickets, a cargo request, a trip (docs/FOLLOWUPS_PLAN.md,
 * item 1). The same rules as a guest's stay page
 * (`MyStayController::storePayment()`), in one place for all three.
 *
 * The amount is the customer's word, recorded as a **claim**: a bank-transfer
 * payment waiting for Finance, with the slip attached. Nothing here touches a
 * paid total or a status — only `Ledger::reconcile()` does, once Finance has
 * seen the money arrive.
 */
final class CustomerSlip
{
    public function __construct(
        private readonly BankTransfer $bank,
        private readonly SlipVault $slips,
    ) {}

    /** Whether this site takes bank transfers at all, and has an account for the currency. */
    public function canTake(string $currency): bool
    {
        return $this->bank->isAvailable() && $this->bank->hasAccountFor($currency);
    }

    /** A slip is already waiting for Finance: the page says so instead of asking again. */
    public function waiting(Model $payable): bool
    {
        return Payment::query()
            ->where('payable_type', $payable->getMorphClass())
            ->where('payable_id', $payable->getKey())
            ->whereIn('status', [Payment::PENDING, Payment::AWAITING_REVIEW])
            ->where('amount_minor', '>', 0)
            ->exists();
    }

    /**
     * Validate the form and record the claim with its slip.
     *
     * @param  Model&TakesPayments  $payable
     */
    public function accept(Request $request, Model $payable, Money $owed, string $note): Payment
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'paid_at' => ['nullable', 'date', 'before_or_equal:today'],
            'payer_name' => ['nullable', 'string', 'max:255'],
            'payer_reference' => ['nullable', 'string', 'max:80'],
            'slip' => [
                'required', 'file',
                'mimetypes:'.implode(',', (array) config('payments.slips.mime_types')),
                'max:'.(int) config('payments.slips.max_kilobytes'),
            ],
        ]);

        $amount = Money::ofMajor((int) $validated['amount'], $payable->paymentCurrency());

        if ($amount->minor > $owed->minor) {
            throw ValidationException::withMessages([
                'amount' => __('messages.That is more than is owed: :amount.', ['amount' => $owed->format()]),
            ]);
        }

        if ($this->bank->hasTooManyWaiting($payable)) {
            throw ValidationException::withMessages([
                'slip' => __('messages.We already have slips waiting to be checked. We will be in touch once they are.'),
            ]);
        }

        $payment = $this->bank->start($payable, $amount, [
            'paid_at' => $validated['paid_at'] ?? null,
            'payer_name' => $validated['payer_name'] ?? null,
            'payer_reference' => $validated['payer_reference'] ?? null,
            'notes' => $note,
        ]);

        return $this->slips->attach($payment, $validated['slip']);
    }
}
