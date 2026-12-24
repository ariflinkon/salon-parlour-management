<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Acceptance test 6 with real devices: several processes at the same moment. SQLite in memory cannot do that, so it needs MySQL. */
class BookingRaceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql') {
            $this->markTestSkipped('Run with DB_CONNECTION=mysql.');
        }
        parent::setUp();
    }

    public function test_of_many_devices_at_the_same_moment_one_wins(): void
    {
        $salon = $this->salon();
        [$ruma, $service, $chairs] = [$this->member($salon), $this->service($salon), $this->chairs($salon)];
        $day = date('Y-m-d', strtotime('+3 days'));
        foreach (range(0, 4) as $round) {
            $moment = microtime(true) + 1.5;
            // Starts a little apart, so the slots of the bookings overlap without being the same.
            $devices = array_map(fn (int $n): Process => tap(new Process([PHP_BINARY, base_path('tests/race.php'), $ruma->id, $chairs[$n % count($chairs)], $service->id, sprintf('%sT%02d:%02d', $day, 11 + $round, 5 * ($n % 3)), $moment], env: ['CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'null'] + $_ENV))->start(), range(0, 5));
            $codes = array_map(function (Process $p): string {
                $p->wait();

                return $p->getOutput();
            }, $devices);
            sort($codes);
            $this->assertSame(['201', '409', '409', '409', '409', '409'], $codes);
        }
        $this->assertSame(5, DB::table('bookings')->count());
        $this->assertSame(5, DB::table('booking_items')->count());
    }
}
