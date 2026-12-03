{{--
    The customer's transfer slip on a page found by its key — a boat
    booking, a cargo request, a trip (docs/FOLLOWUPS_PLAN.md, item 1).
    Needs $canSendSlip, $slipWaiting, $balance (Money) and $action.

    While a slip is waiting for Finance the form is not offered again, so a
    second upload of the same transfer is not invited.
--}}
@if($slipWaiting)
    <p role="status" dir="auto" class="mt-4 rounded-xl border-s-4 border-s-success bg-cream p-3 text-sm text-ink">
        {{ __('messages.We have your slip. We will confirm once the money is in.') }}
    </p>
@elseif($canSendSlip)
    <x-portal-slip-form :balance="$balance" :action="$action" />
@endif
