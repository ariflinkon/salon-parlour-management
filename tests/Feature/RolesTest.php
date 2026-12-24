<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BookingItem;
use App\Models\Customer;
use App\Models\Member;
use App\Models\Place;
use App\Models\Service;
use App\Models\Token;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class RolesTest extends TestCase
{
    use RefreshDatabase;

    /** Acceptance test 8, first half. */
    public function test_staff_see_only_their_own_work_and_no_number_anywhere(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon), $this->service($salon)];
        $customer = $this->customer($salon);
        $booking = $this->book($owner, [['service_id' => $service->id, 'member_id' => $a->id]], more: ['customer_id' => $customer->id, 'note' => 'বোনের নম্বর 01712-345678, ০১৮১২৩৪৫৬৭৮'])->json('booking.id');
        $nameless = $this->customer($salon, ['name' => '01912345678', 'phone' => '01912345678']);
        $this->book($owner, [['service_id' => $service->id, 'member_id' => $a->id]], '2026-12-24T16:00', ['customer_id' => $nameless->id]);

        // Every address of the app that can be read, as staff.
        $seen = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/') || str_starts_with($route->uri(), 'api/public') || ! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $path = preg_replace('/\{\w+\}/', (string) $booking, substr($route->uri(), 4));
            $answer = $this->by($a, 'GET', $path.'?day=2026-12-24&services[]='.$service->id);
            in_array($path, ['door', 'boot', 'push', 'my/day', 'my/pay', 'my/leaves'], true) ? $answer->assertOk() : $this->assertContains($answer->status(), [403, 404], $path);
            $text = json_encode($answer->json(), JSON_UNESCAPED_UNICODE);
            foreach (['1712345678', '1712-345678', '১৮১২৩৪৫৬৭৮', '1912345678', '"price"', '"total"'] as $secret) {
                $this->assertStringNotContainsString($secret, $text, "$path tells $secret");
            }
            $seen++;
        }
        $this->assertGreaterThan(15, $seen);
        $this->by($a, 'GET', 'my/day')->assertJsonCount(2, 'items')->assertJsonPath('items.0.customer', 'Karima');
        $this->by($b, 'GET', 'my/day')->assertJsonCount(0, 'items');
        $this->by($b, 'POST', "my/bookings/$booking/status", ['status' => 'serving'])->assertStatus(404);
        $this->by($a, 'POST', "my/bookings/$booking/status", ['status' => 'serving'])->assertOk();
    }

    public function test_every_change_is_closed_to_staff_and_to_strangers(): void
    {
        $salon = $this->salon();
        $staff = $this->member($salon);
        $open = ['leave', 'my/bookings/{booking}/status', 'join', 'pin', 'enter', 'demo', 'push', 'push/leave', 'my/clock', 'my/leaves', 'my/work/{item}/uses'];
        foreach (Route::getRoutes() as $route) {
            $path = substr($route->uri(), 4);
            foreach (array_diff($route->methods(), ['GET', 'HEAD']) as $method) {
                if (! str_starts_with($route->uri(), 'api/') || str_starts_with($path, 'public') || in_array($path, $open, true)) {
                    continue;
                }
                $at = '/api/'.preg_replace('/\{which\}/', 'logo', preg_replace('/\{(?!which)\w+\}/', '1', $path));
                $this->withHeader('X-Salon', '1')->json($method, $at)->assertStatus(401);
                $this->flushHeaders();
                $this->assertContains($this->by($staff, $method, substr($at, 5))->status(), [403, 404], "$method $path");
            }
        }
    }

    /** Acceptance test 9, first part. */
    public function test_one_salon_never_reaches_another(): void
    {
        [$mine, $theirs] = [$this->salon(1), $this->salon(2)];
        [$owner, $other, $a] = [$this->member($mine, 'owner'), $this->member($theirs, 'owner'), $this->member($theirs)];
        [$service, $customer] = [$this->service($theirs), $this->customer($theirs, ['name' => 'Secretina'])];
        $own = $this->service($mine);
        $booking = $this->book($other, [['service_id' => $service->id, 'member_id' => $a->id]], more: ['customer_id' => $customer->id])->json('booking');
        $bill = $this->sell($other, [['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]]], [['method' => 'cash', 'amount' => 10000]], ['customer_id' => $customer->id])->json('bill.id');
        $token = $this->by($other, 'POST', 'tokens', ['uuid' => (string) Str::uuid(), 'services' => [['id' => $service->id]]])->json('token.id');
        $block = $this->by($other, 'POST', 'blocks', ['member_id' => $a->id, 'starts_at' => '2026-12-24T18:00', 'ends_at' => '2026-12-24T19:00'])->json('id');
        $uuid = (string) Str::uuid();
        foreach ([['GET', "bookings/{$booking['id']}"], ['PUT', "bookings/{$booking['id']}"], ['POST', "bookings/{$booking['id']}/status", ['status' => 'cancelled']], ['POST', "bookings/{$booking['id']}/advance", ['uuid' => $uuid, 'method' => 'cash', 'amount' => 100]],
            ['POST', "booking-items/{$booking['items'][0]['id']}/move", ['start' => '2026-12-24T20:00']], ['GET', "bills/$bill"], ['POST', "bills/$bill/pay", ['uuid' => $uuid, 'method' => 'cash', 'amount' => 100]], ['POST', "bills/$bill/void", ['reason' => 'test']],
            ['POST', "tokens/$token/start"], ['DELETE', "blocks/$block"], ['GET', "customers/{$customer->id}"], ['PUT', "customers/{$customer->id}", ['name' => 'X']], ['PUT', "services/{$service->id}"], ['PUT', "members/{$a->id}"]] as $call) {
            $this->by($owner, ...$call)->assertStatus(404);
        }
        // Nor by naming things of the other salon inside something of one's own.
        $this->book($owner, [['service_id' => $service->id]])->assertStatus(422);
        $this->book($owner, [['service_id' => $own->id, 'member_id' => $a->id]])->assertStatus(422);
        $this->book($owner, [['service_id' => $own->id]], more: ['customer_id' => $customer->id])->assertStatus(422);
        $this->sell($owner, [['service_id' => $service->id, 'staff' => [['member_id' => $owner->id]]]], [])->assertStatus(422);
        foreach (['board?day=2026-12-24', 'bills', 'customers', 'customers?q=Secret', 'tokens', 'requests', 'reminders', 'day', 'boot', 'settings/audits', 'settings/devices', 'waitlist'] as $path) {
            $text = $this->by($owner, 'GET', $path)->assertOk()->getContent();
            $this->assertStringNotContainsString('Secretina', $text, $path);
            $this->assertStringNotContainsString($service->name, $text, $path);
        }
        $this->assertSame('confirmed', DB::table('bookings')->where('id', $booking['id'])->value('status'));
        // The same phone may be a customer of both.
        $this->by($owner, 'POST', 'customers', ['name' => 'Same', 'phone' => '01712345678'])->assertCreated();
    }

    public function test_without_a_chosen_salon_nothing_is_read(): void
    {
        $this->salon();
        Tenant::use(null);
        foreach ([Member::class, Service::class, Customer::class, Bill::class, Place::class, Token::class, BookingItem::class] as $model) {
            try {
                $this->assertCount(0, $model::all());
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_change_needs_the_header_of_the_app(): void
    {
        $owner = $this->member($this->salon(), 'owner');
        $this->by($owner, 'POST', 'customers', ['name' => 'A'])->assertCreated();
        $this->postJson('/api/customers', ['name' => 'B'])->assertStatus(419);
    }

    public function test_a_manager_makes_no_managers_and_the_owner_stays(): void
    {
        $salon = $this->salon();
        [$owner, $manager, $staff] = [$this->member($salon, 'owner'), $this->member($salon, 'manager'), $this->member($salon)];
        $row = fn (string $role, array $more = []): array => $more + ['name' => 'N', 'role' => $role, 'level' => 'junior', 'takes_bookings' => true, 'is_active' => true];
        $this->by($manager, 'POST', 'members', $row('manager'))->assertStatus(403);
        $this->by($manager, 'PUT', "members/{$staff->id}", $row('manager'))->assertStatus(403);
        $this->by($manager, 'PUT', "members/{$owner->id}", $row('owner', ['pin' => '9999']))->assertStatus(403);
        $this->by($manager, 'PUT', "members/{$manager->id}", $row('staff'))->assertStatus(403);
        $this->by($manager, 'POST', 'members', $row('staff'))->assertOk();
        $this->by($owner, 'POST', 'members', $row('owner'))->assertStatus(403);
        $this->by($owner, 'PUT', "members/{$owner->id}", $row('owner', ['is_active' => false]))->assertStatus(403);
        $this->by($manager, 'PUT', 'settings', ['deposit' => 5])->assertStatus(403);
    }

    public function test_the_package_limits_staff_and_an_ended_one_only_shows(): void
    {
        $salon = $this->salon();
        $salon->update(['access' => ['entitlements' => ['max_staff' => 1]] + $salon->access]);
        [$owner, $service] = [$this->member($salon, 'owner'), $this->service($salon)];
        $row = ['name' => 'N', 'role' => 'staff', 'level' => 'junior', 'takes_bookings' => true, 'is_active' => true];
        $this->by($owner, 'POST', 'members', $row)->assertOk();
        $this->by($owner, 'POST', 'members', $row)->assertStatus(403)->assertJsonPath('error.code', 'STAFF_LIMIT');
        $salon->update(['access' => ['status' => 'expired'] + $salon->fresh()->access]);
        $this->by($owner, 'GET', 'board?day=2026-12-24')->assertOk();
        $this->by($owner, 'GET', 'boot')->assertJsonPath('running', false);
        $this->book($owner, [['service_id' => $service->id]])->assertStatus(402)->assertJsonPath('error.code', 'PACKAGE_ENDED');
    }

    public function test_a_device_is_let_in_with_a_code_and_a_person_with_a_pin(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon)];
        $app = fn (string $method, string $path, array $data = [], array $headers = []) => tap($this->withHeaders(['X-Salon' => '1', 'X-Salon-App' => '1'] + $headers)->json($method, "/api/$path", $data), fn () => $this->flushHeaders());
        $app('POST', 'pin', ['member_id' => $a->id, 'pin' => '1234'])->assertStatus(401);
        $code = $this->by($owner, 'POST', 'settings/devices', ['name' => 'Counter'])->assertCreated()->json('code');
        $device = $app('POST', 'join', ['code' => strtolower($code)])->assertOk()->json('key');
        $app('POST', 'join', ['code' => $code])->assertStatus(422);                                                           // works once
        $known = ['X-Salon-Device' => $device];
        $this->assertNotContains($this->member($this->salon(2))->id, array_column($app('GET', 'door', [], $known)->json('device.people'), 'id'));
        $key = $app('POST', 'pin', ['member_id' => $a->id, 'pin' => '1234'], $known)->assertOk()->json('key');
        $app('GET', 'boot', [], ['Authorization' => "Bearer $key"])->assertOk()->assertJsonPath('me.id', $a->id)->assertJsonPath('me.by_pin', true);

        // Five wrong ones close the door for ten minutes, also for the right one, and only for this person.
        foreach (range(1, 5) as $try) {
            $app('POST', 'pin', ['member_id' => $b->id, 'pin' => '0000'], $known)->assertStatus(422);
        }
        $app('POST', 'pin', ['member_id' => $b->id, 'pin' => '1234'], $known)->assertStatus(429)->assertJsonPath('error.code', 'PIN_LOCKED');
        $app('POST', 'pin', ['member_id' => $a->id, 'pin' => '1234'], $known)->assertOk();
        $this->travel(11)->minutes();
        $app('POST', 'pin', ['member_id' => $b->id, 'pin' => '1234'], $known)->assertOk();

        // Taking the device away ends what was opened on it.
        $id = $this->by($owner, 'GET', 'settings/devices')->json('devices.0.id');
        $this->by($owner, 'DELETE', "settings/devices/$id")->assertOk();
        $app('GET', 'boot', [], ['Authorization' => "Bearer $key"])->assertStatus(401);
        $app('POST', 'pin', ['member_id' => $a->id, 'pin' => '1234'], $known)->assertStatus(401);
    }

    public function test_the_browser_gets_a_cookie_scripts_cannot_read(): void
    {
        $salon = $this->salon();
        $code = $this->by($this->member($salon, 'owner'), 'POST', 'settings/devices', ['name' => 'Counter'])->json('code');
        $answer = $this->withHeader('X-Salon', '1')->postJson('/api/join', ['code' => $code])->assertOk()->assertJsonMissingPath('key');
        $cookie = collect($answer->headers->getCookies())->first(fn ($c) => $c->getName() === 'salon_device');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
    }
}
