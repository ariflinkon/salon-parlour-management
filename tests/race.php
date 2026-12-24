<?php

/**
 * One device in a race: `php tests/race.php {member} {chair} {service} {start} {moment}` waits for the moment, books, and prints the
 * status code. BookingRaceTest starts several of these at once, each a process with its own connection to the database.
 */

use App\Models\Member;
use App\Models\Salon;
use App\Services\Doors;
use App\Support\Tenant;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
[, $member, $chair, $service, $start, $moment] = $argv;
$owner = Tenant::for(Salon::firstOrFail(), fn () => Member::where('role', 'owner')->firstOrFail());
$key = Tenant::for(Salon::firstOrFail(), fn () => app(Doors::class)->open($owner, Request::create('/')))[1];
$request = Request::create('/api/bookings', 'POST', ['uuid' => (string) Str::uuid(), 'start' => $start, 'name' => 'Race', 'items' => [['service_id' => (int) $service, 'member_id' => (int) $member, 'place_id' => (int) $chair]]],
    server: ['HTTP_AUTHORIZATION' => "Bearer $key", 'HTTP_X_SALON' => '1', 'HTTP_ACCEPT' => 'application/json']);
while (microtime(true) < (float) $moment) {
    usleep(200);
}
echo $app->make(Kernel::class)->handle($request)->getStatusCode();
