<?php

namespace Modules\Transport\Tests;

use App\Models\AuditLog;
use App\Models\Island;
use App\Models\Partner;
use App\Support\AuditContext;
use App\Support\Services;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\BoatRoute;
use Modules\Transport\Models\Sailing;
use Modules\Transport\Models\Vessel;
use Modules\Transport\Services\TransportDesk;
use Modules\Umrah\Services\Documents\Reading\PdfText;
use Tests\TestCase;

/**
 * Follow-ups plan, item 7: the tickets as a PDF, found by the same random
 * key, only while the booking holds seats, and written to the audit trail.
 */
class BoatTicketPdfTest extends TestCase
{
    use RefreshDatabase;

    private Sailing $sailing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 06:00'));
        Services::save(['transport' => Services::ON]);

        $rihla = Partner::rihla();
        $this->assertNotNull($rihla);
        [$from, $to] = Island::query()->orderBy('id')->limit(2)->get()->all();
        $boat = Vessel::create(['partner_id' => $rihla->id, 'name' => 'Rihla One', 'kind' => Vessel::SPEEDBOAT, 'seats' => 10]);
        $route = BoatRoute::create(['partner_id' => $rihla->id, 'origin_island_id' => $from->id, 'destination_island_id' => $to->id, 'duration_minutes' => 60, 'adult_fare_minor' => 50000, 'child_fare_minor' => 25000]);
        $this->sailing = Sailing::create(['boat_route_id' => $route->id, 'vessel_id' => $boat->id, 'departs_at' => now()->addDay()->setTime(7, 30), 'seats_total' => 10]);
    }

    private function booking(): BoatBooking
    {
        return app(TransportDesk::class)->book($this->sailing, [['full_name' => 'Aminath Ali'], ['full_name' => 'Ali Hassan', 'is_child' => true]], 'Aminath', '7771234');
    }

    private function url(BoatBooking $booking): string
    {
        return '/en/boats/tickets/'.$booking->tickets_key.'/pdf';
    }

    public function test_a_held_or_confirmed_booking_downloads_its_tickets_and_the_download_is_audited(): void
    {
        $booking = $this->booking();

        $held = $this->get($this->url($booking))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $held->getContent());
        $this->assertStringContainsString('boat-tickets-'.$booking->reference.'.pdf', (string) $held->headers->get('Content-Disposition'));

        if (PdfText::isAvailable()) {
            $text = (string) preg_replace('/\s+/', ' ', implode("\n", PdfText::pages((string) $held->getContent())));
            foreach (['Aminath Ali', 'Ali Hassan', 'Child', 'Adult', $booking->reference, 'Rihla One', 'Held', $this->sailing->route->label()] as $expected) {
                $this->assertStringContainsString($expected, $text);
            }
        }

        app(TransportDesk::class)->confirm($booking);
        $this->get($this->url($booking))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $rows = AuditLog::query()->where('auditable_type', $booking->getMorphClass())->where('auditable_id', $booking->id)->where('event', AuditLog::DOWNLOADED)->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['document' => 'boat tickets'], $rows->first()->new_values);
        $this->assertSame(AuditContext::WEB, $rows->first()->channel);
        $this->assertNull($rows->first()->user_id, 'The booker is not signed in; their key is the page.');

        // The page offers it.
        $this->get('/en/boats/tickets/'.$booking->tickets_key)->assertOk()
            ->assertSee('Download tickets (PDF)')
            ->assertSee($this->url($booking), false);
    }

    public function test_a_cancelled_booking_and_a_wrong_key_are_not_found(): void
    {
        $booking = $this->booking();
        app(TransportDesk::class)->cancel($booking);

        $this->get($this->url($booking))->assertNotFound();
        $this->get('/en/boats/tickets/'.Str::random(40).'/pdf')->assertNotFound();
        $this->get('/en/boats/tickets/'.$booking->reference.'/pdf')->assertNotFound();
        $this->assertSame(0, AuditLog::query()->where('event', AuditLog::DOWNLOADED)->count());

        $this->get('/en/boats/tickets/'.$booking->tickets_key)->assertOk()->assertDontSee('Download tickets (PDF)');
    }
}
