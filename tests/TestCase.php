<?php

namespace Tests;

use App\Models\Customer;
use App\Models\Member;
use App\Models\Place;
use App\Models\Product;
use App\Models\Salon;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Services\Doors;
use App\Services\Setup;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /** A Thursday, noon. The salons of the tests are open from 10 to 21. */
    protected const NOW = '2026-12-24 12:00:00';

    /** @var array<int, string> */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW));
        Cache::flush();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Tenant::use(null);
        parent::tearDown();
    }

    /** Another day: everybody signs in again and the package was just looked up. */
    protected function on(string|Carbon $time): void
    {
        Carbon::setTestNow($time);
        $this->keys = [];
        Salon::query()->update(['access_checked_at' => now()]);
    }

    /** @param array<string, mixed> $more */
    protected function salon(int $hubUser = 1, string $kind = 'ladies', array $more = []): Salon
    {
        return app(Setup::class)->open("Salon $hubUser", $kind, ['id' => $hubUser, 'name' => "Owner $hubUser", 'phone' => null],
            $more + ['access' => ['license' => 'LIC-1', 'plan' => 'pro', 'status' => 'active', 'ends_at' => now()->addYear()->timestamp, 'entitlements' => ['max_staff' => 10]], 'access_checked_at' => now()]);
    }

    protected function member(Salon $salon, string $role = 'staff', array $more = []): Member
    {
        return Tenant::for($salon, fn () => $role === 'owner' ? Member::where('role', 'owner')->first() : Member::create($more + ['branch_id' => Tenant::branch()->id, 'name' => ucfirst($role).' '.Str::random(4), 'role' => $role, 'level' => 'senior', 'takes_bookings' => $role === 'staff', 'pin' => Hash::make('1234')]));
    }

    protected function service(Salon $salon, array $more = []): Service
    {
        return Tenant::for($salon, fn () => Service::create($more + ['service_category_id' => ServiceCategory::first()->id, 'name' => 'Service '.Str::random(4), 'work_min' => 30, 'price' => 50000, 'place' => 'chair']));
    }

    protected function product(Salon $salon, int $price = 30000): Product
    {
        return Tenant::for($salon, fn () => Product::create(['name' => 'Serum', 'price' => $price]));
    }

    protected function customer(Salon $salon, array $more = []): Customer
    {
        return Tenant::for($salon, fn () => Customer::create($more + ['name' => 'Karima', 'phone' => '01712345678']));
    }

    /** @return list<int> */
    protected function chairs(Salon $salon): array
    {
        return Tenant::for($salon, fn () => Place::where('kind', 'chair')->orderBy('id')->pluck('id')->all());
    }

    /** A call to the API as this person. @param array<string, mixed> $data */
    protected function by(Member $member, string $method, string $path, array $data = []): TestResponse
    {
        $this->keys[$member->id] ??= Tenant::for(Salon::find($member->salon_id), fn () => app(Doors::class)->open($member, Request::create('/')))[1];
        $answer = $this->withHeaders(['X-Salon' => '1', 'Authorization' => 'Bearer '.$this->keys[$member->id]])->json($method, "/api/$path", $data);
        $this->flushHeaders();
        Tenant::use(null);

        return $answer;
    }

    /** @param array<string, mixed> $more */
    protected function book(Member $by, array $items, string $start = '2026-12-24T14:00', array $more = []): TestResponse
    {
        return $this->by($by, 'POST', 'bookings', $more + ['uuid' => (string) Str::uuid(), 'start' => $start, 'name' => 'Karima', 'items' => $items]);
    }

    /** @param array<string, mixed> $more */
    protected function sell(Member $by, array $items, array $payments, array $more = []): TestResponse
    {
        return $this->by($by, 'POST', 'bills', $more + ['uuid' => (string) Str::uuid(), 'items' => $items, 'payments' => $payments]);
    }
}
