<?php

namespace Modules\Transport\Tests;

use App\Models\Island;
use App\Models\Partner;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Transport\Models\BoatBooking;
use Modules\Transport\Models\BoatRoute;
use Modules\Transport\Models\Sailing;
use Modules\Transport\Models\Vessel;
use Modules\Transport\Services\TransportDesk;
use Tests\TestCase;

/**
 * A return trip locks both sailing rows in ascending id order, whichever
 * is the outbound — follow-ups plan, item 6. Two people booking the same
 * pair the other way round then queue on one row instead of each holding
 * one and waiting for the other.
 *
 * In the style of TransportLockTest: the test asserts *which* statement
 * blocked (the `sailings … for update` on the lower id), and that no row
 * lock on `sailings` succeeded before it — with the locks taken in
 * argument order, the outbound (the higher id here) would be locked first
 * and this would fail.
 *
 * No RefreshDatabase: two connections must see committed rows.
 */
class ReturnTripLockTest extends TestCase
{
    private const LOCK_TIMEOUT_SECONDS = 1;

    /** @var list<Sailing> */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Row locking needs MySQL or MariaDB; this runs in the MySQL job in CI.');
        }

        if (! Schema::hasTable('sailings')) {
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        }

        config(['database.connections.second' => config('database.connections.'.config('database.default'))]);
        DB::purge('second');
    }

    protected function tearDown(): void
    {
        foreach (['second', null] as $name) {
            try {
                $connection = DB::connection($name);
                while ($connection->transactionLevel() > 0) {
                    try {
                        $connection->rollBack();
                    } catch (\Throwable) {
                        break;
                    }
                }
                DB::disconnect($name);
            } catch (\Throwable) {
                // Never opened.
            }
        }

        foreach ($this->made as $sailing) {
            DB::table('boat_tickets')->whereIn('boat_booking_id', DB::table('boat_bookings')->where('sailing_id', $sailing->id)->pluck('id'))->delete();
            DB::table('boat_bookings')->where('sailing_id', $sailing->id)->delete();
            DB::table('sailings')->where('id', $sailing->id)->delete();
            DB::table('boat_routes')->where('id', $sailing->boat_route_id)->delete();
            DB::table('vessels')->where('id', $sailing->vessel_id)->delete();
        }

        parent::tearDown();
    }

    private function impatient(ConnectionInterface $connection): ConnectionInterface
    {
        $connection->unprepared('SET SESSION innodb_lock_wait_timeout = '.self::LOCK_TIMEOUT_SECONDS);

        return $connection;
    }

    private function sailing(Island $from, Island $to, int $days): Sailing
    {
        $rihla = Partner::rihla();
        $this->assertNotNull($rihla);
        $boat = Vessel::create(['partner_id' => $rihla->id, 'name' => 'Lock test', 'kind' => Vessel::SPEEDBOAT, 'seats' => 4]);
        $route = BoatRoute::create(['partner_id' => $rihla->id, 'origin_island_id' => $from->id, 'destination_island_id' => $to->id, 'duration_minutes' => 60, 'adult_fare_minor' => 100]);

        return $this->made[] = Sailing::create(['boat_route_id' => $route->id, 'vessel_id' => $boat->id, 'departs_at' => now()->addDays($days), 'seats_total' => 4]);
    }

    public function test_the_lower_id_is_locked_first_whichever_leg_it_is(): void
    {
        [$male, $fulidhoo] = Island::query()->orderBy('id')->limit(2)->get()->all();

        // The return is created first, so it has the lower id; the outbound
        // is passed first.
        $return = $this->sailing($fulidhoo, $male, 5);
        $outbound = $this->sailing($male, $fulidhoo, 3);
        $this->assertLessThan($outbound->id, $return->id);

        // Somebody else is booking the pair the other way round and holds the return.
        $second = DB::connection('second');
        $second->beginTransaction();
        $second->table('sailings')->where('id', $return->id)->lockForUpdate()->first();

        $main = $this->impatient(DB::connection());
        $main->flushQueryLog();
        $main->enableQueryLog();
        $failed = null;

        try {
            app(TransportDesk::class)->bookReturn($outbound, $return, [['full_name' => 'Aminath']], 'Aminath', '7771234');
        } catch (QueryException $refusal) {
            $failed = $refusal;
        }

        $main->disableQueryLog();

        $this->assertNotNull($failed, 'A return trip was booked while another session held one of its sailings.');
        $sql = strtolower((string) $failed->getSql());
        $this->assertStringContainsString('sailings', $sql, "Blocked on the wrong statement: {$sql}");
        $this->assertStringContainsString('for update', $sql, "The statement that blocked was not a row lock: {$sql}");
        $this->assertContains($return->id, array_map('intval', $failed->getBindings()), 'It blocked on the outbound, so the return was not locked first.');

        $lockedBefore = array_filter($main->getQueryLog(), fn (array $query): bool => str_contains(strtolower($query['query']), 'sailings')
            && str_contains(strtolower($query['query']), 'for update'));
        $this->assertSame([], array_values($lockedBefore), 'A sailing row was locked before the lower id: the locks follow argument order.');

        $this->assertSame(0, BoatBooking::query()->whereIn('sailing_id', [$outbound->id, $return->id])->count());
        $this->assertSame(0, (int) DB::table('sailings')->where('id', $outbound->id)->value('seats_taken'));
    }
}
