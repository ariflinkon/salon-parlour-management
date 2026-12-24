<?php

namespace Tests\Feature;

use App\Models\Salon;
use App\Models\Service;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class OnlineTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $more */
    private function ask(Salon $salon, Service $service, array $more = []): TestResponse
    {
        $ticket = Crypt::encryptString(json_encode(['salon' => $salon->id, 'at' => time() - 30]));
        $answer = $this->withHeader('X-Salon', '1')->postJson("/api/public/{$salon->slug}/requests", $more + ['uuid' => (string) Str::uuid(), 'ticket' => $ticket, 'name' => 'Farzana', 'phone' => '01912345678', 'start' => '2026-12-25T15:00', 'services' => [$service->id]]);
        $this->flushHeaders();

        return $answer;
    }

    public function test_a_request_waits_until_the_salon_accepts_it(): void
    {
        $salon = $this->salon();
        [$desk, $a, $service] = [$this->member($salon, 'reception'), $this->member($salon), $this->service($salon)];
        $code = $this->ask($salon, $service)->assertCreated()->json('code');
        $this->getJson("/api/public/{$salon->slug}/requests/$code")->assertOk()->assertJsonPath('status', 'requested');
        $request = $this->by($desk, 'GET', 'requests')->assertOk()->json('bookings.0') ?? $this->by($desk, 'GET', 'requests')->json('requests.0');
        $this->assertSame('01912345678', $request['customer']['phone']);
        $this->assertSame(0, DB::table('busy_slots')->count());
        // Meanwhile somebody at the counter takes the time: then it cannot be accepted there.
        $taken = $this->book($desk, [['service_id' => $service->id, 'member_id' => $a->id]], '2026-12-25T15:00')->assertCreated()->json('booking.id');
        $this->by($desk, 'POST', "bookings/{$request['id']}/status", ['status' => 'confirmed'])->assertStatus(409);
        $this->by($desk, 'POST', "bookings/$taken/status", ['status' => 'cancelled']);
        $this->by($desk, 'POST', "bookings/{$request['id']}/status", ['status' => 'confirmed'])->assertOk();
        $this->getJson("/api/public/{$salon->slug}/requests/$code")->assertJsonPath('status', 'confirmed');
        $this->assertGreaterThan(0, DB::table('busy_slots')->count());
    }

    public function test_machines_and_crowds_are_kept_out(): void
    {
        $salon = $this->salon();
        [$service] = [$this->service($salon), $this->member($salon)];
        $young = Crypt::encryptString(json_encode(['salon' => $salon->id, 'at' => time()]));
        $this->ask($salon, $service, ['website' => 'http://spam'])->assertStatus(422)->assertJsonPath('error.code', 'AGAIN');
        $this->ask($salon, $service, ['ticket' => $young])->assertStatus(422);
        $this->ask($salon, $service, ['ticket' => 'made-up'])->assertStatus(422);
        $this->ask($salon, $service, ['phone' => '123'])->assertStatus(422)->assertJsonPath('error.code', 'PHONE');
        $this->ask($salon, $service)->assertCreated();
        $this->ask($salon, $service, ['start' => '2026-12-25T17:00'])->assertCreated();
        $this->ask($salon, $service, ['start' => '2026-12-25T18:00'])->assertStatus(429)->assertJsonPath('error.code', 'ENOUGH');
        $this->ask($salon, $service, ['phone' => '01812345678', 'start' => '2026-12-25T18:00'])->assertCreated();
        $this->ask($salon, $service, ['phone' => '01612345678', 'start' => '2026-12-25T19:00'])->assertStatus(429);              // too many from one place
    }

    public function test_only_free_times_of_online_services_can_be_asked(): void
    {
        $salon = $this->salon();
        [$service, $hidden] = [$this->service($salon), $this->service($salon, ['is_online' => false])];
        $this->member($salon);
        $this->ask($salon, $service, ['start' => '2026-12-25T03:00'])->assertStatus(409);
        $this->ask($salon, $service, ['start' => '2026-12-23T15:00'])->assertStatus(409);
        $this->ask($salon, $hidden)->assertStatus(422)->assertJsonPath('error.code', 'GONE');
        $page = $this->getJson("/api/public/{$salon->slug}")->assertOk();
        $this->assertNotContains($hidden->id, array_column($page->json('services'), 'id'));
        $salon->update(['settings' => ['online' => false] + $salon->settings]);
        $this->ask($salon, $service)->assertStatus(422)->assertJsonPath('error.code', 'CLOSED');
        $this->getJson('/api/public/no-such-salon')->assertStatus(404);
    }

    public function test_a_sent_advance_counts_only_after_the_counter_has_checked_it(): void
    {
        $salon = $this->salon();
        [$desk, $service] = [$this->member($salon, 'reception'), $this->service($salon)];
        $this->member($salon);
        $code = $this->ask($salon, $service)->json('code');
        $send = fn (string $trx, string $code) => tap($this->withHeader('X-Salon', '1')->postJson("/api/public/{$salon->slug}/requests/$code/deposit", ['method' => 'bkash', 'trx' => $trx, 'amount' => 20000]), fn () => $this->flushHeaders());
        $send('9ab8cd7ef6', $code)->assertCreated();
        $send('OTHER12345', $code)->assertStatus(409);
        $this->assertSame(0, (int) DB::table('ledger')->count());
        $this->by($desk, 'GET', 'requests');
        $deposit = DB::table('deposits')->first();
        $this->assertSame('9AB8CD7EF6', $deposit->trx);
        $this->by($desk, 'POST', "deposits/{$deposit->id}", ['accept' => true])->assertOk();
        $this->by($desk, 'POST', "deposits/{$deposit->id}", ['accept' => true]);
        $this->assertSame(['advances' => -20000, 'bkash' => 20000], DB::table('ledger')->groupBy('account')->selectRaw('account, sum(amount) n')->orderBy('account')->pluck('n', 'account')->map(fn ($n) => (int) $n)->all());
        // The same TrxID pays for nothing else.
        $second = $this->ask($salon, $service, ['phone' => '01812345678', 'start' => '2026-12-25T17:00'])->json('code');
        $send('9AB8CD7EF6', $second)->assertStatus(409)->assertJsonPath('error.code', 'TRX_USED');
    }

    public function test_the_tenant_is_forgotten_after_a_public_call(): void
    {
        $salon = $this->salon();
        $this->getJson("/api/public/{$salon->slug}")->assertOk()->assertJsonMissingPath('salon.id');
        $this->assertTrue(Tenant::member() === null);
    }
}
