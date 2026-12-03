{{-- One leg's passengers and their boarding codes. Needs $leg and $qr (ticket id => PNG data URI). --}}
@if(in_array($leg->status, \Modules\Transport\Models\BoatBooking::HOLDS_SEATS, true))
    {{-- Follow-ups plan, item 7: the same tickets to print or keep offline. --}}
    <p class="mb-4">
        <a href="{{ route('transport.tickets.pdf', ['key' => $leg->tickets_key]) }}" class="btn-outline inline-flex items-center gap-2" download>
            {{ __('messages.Download tickets (PDF)') }}
        </a>
    </p>
    <ul class="grid gap-4 sm:grid-cols-2">
        @foreach($leg->tickets as $ticket)
            <li class="card text-center">
                <p dir="auto" class="font-bold text-ink">{{ $ticket->full_name }}</p>
                <p dir="auto" class="mb-3 text-sm text-ink-muted">{{ $ticket->is_child ? __('messages.Child') : __('messages.Adult') }}@if($ticket->boarded_at) · {{ __('messages.On board :time', ['time' => $ticket->boarded_at->format('H:i')]) }}@endif</p>
                <img src="{{ $qr[$ticket->id] }}" alt="{{ __('messages.Boarding code for :name', ['name' => $ticket->full_name]) }}" width="240" height="240" class="mx-auto">
            </li>
        @endforeach
    </ul>
@else
    <p dir="auto" class="card text-brand-body">{{ __('messages.This booking no longer holds seats, so its tickets are not valid.') }}</p>
@endif
