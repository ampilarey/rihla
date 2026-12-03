<?php

namespace Modules\Transport\Console\Commands;

use App\Models\Notice;
use Illuminate\Console\Command;
use Modules\Transport\Http\Controllers\BoatController;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\Sailing;

/**
 * The day-before reminder — docs/FOLLOWUPS_PLAN.md, item 5.
 *
 * Every confirmed booking on a scheduled sailing leaving between 12 and 36
 * hours from now gets one "Sailing tomorrow" notice: the route, the time,
 * the boat and the tickets link. Hourly, and the window is a day wide, so a
 * run that is late or missed is caught by the next one; SAILING_SOON is in
 * Notice::ONCE, so running it again raises nothing twice. `notices:email`
 * then mails it to whoever gave an address.
 */
class RemindBoatPassengers extends Command
{
    protected $signature = 'transport:remind';

    protected $description = 'Remind confirmed boat passengers the day before they sail';

    public function handle(): int
    {
        $raised = 0;

        BoatBooking::query()
            ->where('status', BoatBooking::CONFIRMED)
            ->whereHas('sailing', fn ($sailing) => $sailing
                ->where('status', Sailing::SCHEDULED)
                ->whereBetween('departs_at', [now()->addHours(12), now()->addHours(36)]))
            ->with(['sailing.route.origin', 'sailing.route.destination', 'sailing.vessel'])
            ->orderBy('id')
            ->each(function (BoatBooking $booking) use (&$raised): void {
                $sailing = $booking->sailing;
                $when = $sailing->departs_at->format('D j M, H:i');
                $boat = $sailing->vessel?->name;

                $notice = Notice::raise(
                    $booking,
                    Notice::SAILING_SOON,
                    'Your boat '.$sailing->route->label().' leaves '.$when,
                    'Booking '.$booking->reference.', '.$booking->seats.' '.($booking->seats === 1 ? 'seat' : 'seats')
                        .($boat !== null ? ', on '.$boat : '').'. Be at the jetty before '.$sailing->departs_at->format('H:i')
                        .".\n\nYour tickets: ".BoatController::ticketUrl($booking),
                );

                $raised += $notice === null ? 0 : 1;
            });

        $this->info('Reminded '.$raised.' booking(s).');

        return self::SUCCESS;
    }
}
