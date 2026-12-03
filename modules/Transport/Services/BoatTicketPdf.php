<?php

namespace Modules\Transport\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\AuditContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfDocument;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\BoatTicket;
use Modules\Transport\Support\TicketQr;
use Modules\Umrah\Services\Invoices\Documents;

/**
 * A booking's boat tickets as a PDF to print or keep offline — follow-ups
 * plan, item 7. One block per passenger with the boarding code. English
 * only: dompdf does not shape Arabic (AGENTS.md).
 */
final class BoatTicketPdf
{
    public function __construct(private readonly Documents $documents) {}

    public function pdf(BoatBooking $booking): PdfDocument
    {
        $booking->loadMissing(['sailing.route.origin', 'sailing.route.destination', 'sailing.vessel', 'tickets']);

        return Pdf::loadView('pdf.boat-tickets', [
            'booking' => $booking,
            'tickets' => $booking->tickets->map(fn (BoatTicket $ticket): array => [
                'ticket' => $ticket,
                'qr' => TicketQr::png($ticket->token),
            ])->all(),
            'issuer' => $this->documents->issuer(),
        ])->setPaper('a4');
    }

    public static function filename(BoatBooking $booking): string
    {
        return 'boat-tickets-'.$booking->reference.'.pdf';
    }

    /** Recorded as `Manifest::audit()` records a manifest. */
    public function audit(BoatBooking $booking, ?User $user): void
    {
        AuditLog::create([
            'user_id' => $user?->getKey(),
            'user_name' => $user?->name,
            'user_email' => $user?->email,
            'event' => AuditLog::DOWNLOADED,
            'channel' => AuditContext::channel(),
            'auditable_type' => $booking->getMorphClass(),
            'auditable_id' => $booking->getKey(),
            'old_values' => null,
            'new_values' => ['document' => 'boat tickets'],
            'ip_address' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 255) ?: null,
            'url' => request()->fullUrl(),
        ]);
    }
}
