{{--
    Boat tickets, one block per passenger — docs/FOLLOWUPS_PLAN.md, item 7.
    No Tailwind and no hex: colours come from App\Support\Brand, as in
    list.blade.php. English only (dompdf does not shape Arabic).
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Boat tickets {{ $booking->reference }}</title>
    <style>
        @page { margin: 14mm 14mm; }
        body { font-family: 'DejaVu Sans', sans-serif; color: {{ \App\Support\Brand::INK }}; font-size: 9pt; line-height: 1.35; margin: 0; }
        .brand { font-size: 13pt; font-weight: bold; color: {{ \App\Support\Brand::WINE }}; }
        .contact { font-size: 8pt; color: {{ \App\Support\Brand::INK_MUTED }}; margin-bottom: 6mm; }
        table.ticket { width: 100%; border-collapse: collapse; border: 0.6px solid {{ \App\Support\Brand::BORDER }}; margin-bottom: 6mm; page-break-inside: avoid; }
        table.ticket td { vertical-align: top; padding: 4mm; }
        .route { font-size: 12pt; font-weight: bold; }
        .when { font-size: 10pt; margin-top: 1mm; }
        .name { font-size: 12pt; font-weight: bold; margin-top: 4mm; }
        .line { margin-top: 1.2mm; }
        .k { color: {{ \App\Support\Brand::INK_MUTED }}; }
        .status { font-weight: bold; color: {{ \App\Support\Brand::WINE }}; }
        .qr { width: 40mm; height: 40mm; }
        .hint { font-size: 7pt; color: {{ \App\Support\Brand::INK_MUTED }}; text-align: center; }
        .foot { font-size: 7.5pt; color: {{ \App\Support\Brand::INK_MUTED }}; border-top: 0.4px solid {{ \App\Support\Brand::RULE }}; padding-top: 2mm; }
    </style>
</head>
<body>
    <div class="brand">{{ $issuer['name'] }}</div>
    <div class="contact">{{ $issuer['phone'] }}@if (! empty($issuer['email'])) · {{ $issuer['email'] }}@endif</div>

    @foreach ($tickets as $item)
        <table class="ticket">
            <tr>
                <td>
                    <div class="route">{{ $booking->sailing->route->label() }}</div>
                    <div class="when">{{ $booking->sailing->departs_at->format('l j F Y, H:i') }}</div>
                    <div class="line"><span class="k">Boat</span> {{ $booking->sailing->vessel->name ?? '—' }}</div>
                    <div class="name">{{ $item['ticket']->full_name }}</div>
                    <div class="line"><span class="k">Passenger</span> {{ $item['ticket']->is_child ? 'Child' : 'Adult' }}</div>
                    <div class="line"><span class="k">Booking</span> {{ $booking->reference }}</div>
                    <div class="line"><span class="k">Status</span> <span class="status">{{ \Modules\Transport\Models\BoatBooking::STATUSES[$booking->status] ?? $booking->status }}</span></div>
                </td>
                <td style="width: 44mm; text-align: center;">
                    <img class="qr" src="{{ $item['qr'] }}" alt="">
                    <div class="hint">Show this to the crew when you board.</div>
                </td>
            </tr>
        </table>
    @endforeach

    <div class="foot">
        @if ($booking->status === \Modules\Transport\Models\BoatBooking::HELD)
            These seats are held, not yet confirmed. They are confirmed once paid.
        @else
            Be at the jetty before {{ $booking->sailing->departs_at->format('H:i') }}.
        @endif
        Each code boards one passenger once.
    </div>
</body>
</html>
