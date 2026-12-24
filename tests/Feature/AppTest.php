<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Member;
use App\Models\PushSub;
use App\Models\Salon;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** What only the phone app uses: signing in through the browser of the phone, its own address, and notifications of Android and iPhone. */
class AppTest extends TestCase
{
    use RefreshDatabase;

    private const APP = ['X-Salon' => '1', 'X-Salon-App' => '1', 'Origin' => 'https://localhost'];

    private Salon $salon;

    private Member $owner;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salon = $this->salon(77);
        $this->owner = $this->member($this->salon, 'owner');
        $this->secret = Str::random(64);
    }

    /** Through the shop and back. @return string the address that opens the app */
    private function around(): string
    {
        Http::fake(['hub.test/api/tools/geckox-salon/session' => Http::response(['user' => ['id' => 77, 'name' => 'Nila'], 'access' => $this->salon->access])]);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $this->secret, true)), '+/', '-_'), '=');
        parse_str(parse_url($this->get("/login?app=$challenge")->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);
        $page = $this->get('/sso?code=abc&state='.$query['state'])->assertOk()->assertCookieMissing('salon_key');
        $this->assertSame(1, preg_match('/href="([^"]+)"/', $page->getContent(), $found));

        return html_entity_decode($found[1]);
    }

    public function test_the_owner_signs_in_in_the_browser_and_only_the_app_that_asked_gets_the_key(): void
    {
        $to = $this->around();
        $this->assertStringStartsWith('bd.salonparlour.app://in?code=', $to);
        parse_str(parse_url($to, PHP_URL_QUERY), $back);
        $this->withHeaders(['X-Salon' => '1'])->postJson('/api/enter', ['code' => $back['code'], 'secret' => $this->secret])->assertStatus(404);      // a browser
        $this->flushHeaders();
        $key = $this->postJson('/api/enter', ['code' => $back['code'], 'secret' => $this->secret], self::APP)->assertOk()->assertCookieMissing('salon_key')->json('key');
        $this->getJson('/api/boot', self::APP + ['Authorization' => "Bearer $key"])->assertOk()->assertJsonPath('me.role', 'owner')->assertJsonPath('me.by_pin', false);
        $this->postJson('/api/enter', ['code' => $back['code'], 'secret' => $this->secret], self::APP)->assertStatus(422)->assertJsonPath('error.code', 'SIGN_IN');   // once
    }

    public function test_a_code_that_was_caught_is_worth_nothing(): void
    {
        parse_str(parse_url($this->around(), PHP_URL_QUERY), $back);
        $this->postJson('/api/enter', ['code' => $back['code'], 'secret' => Str::random(64)], self::APP)->assertStatus(422);
        $this->postJson('/api/enter', ['code' => $back['code'], 'secret' => $this->secret], self::APP)->assertStatus(422);         // and it is used up
        $this->get('/login?app=short')->assertRedirect()->assertSessionHasErrors('app');
    }

    public function test_only_the_app_may_ask_from_another_address_and_never_with_cookies(): void
    {
        $this->getJson('/api/door', ['Origin' => 'https://localhost'])->assertHeader('Access-Control-Allow-Origin', 'https://localhost')->assertHeaderMissing('Access-Control-Allow-Credentials');
        $this->getJson('/api/door', ['Origin' => 'https://evil.example'])->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->call('OPTIONS', '/api/boot', server: ['HTTP_ORIGIN' => 'capacitor://localhost', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,x-salon'])
            ->assertHeader('Access-Control-Allow-Origin', 'capacitor://localhost');
    }

    public function test_a_demo_opens_in_the_app_only_where_demos_are_on(): void
    {
        $this->salon->update(['is_demo' => true]);
        $this->postJson('/api/demo', ['kind' => 'ladies', 'as' => 'owner'], self::APP)->assertStatus(404);
        config(['salon.demo' => true]);
        $this->postJson('/api/demo', ['kind' => 'ladies', 'as' => 'owner'], self::APP)->assertOk()->assertJsonStructure(['key']);
    }

    // ------------------------------------------------------------------ notifications

    private function phones(): void
    {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $rsa);
        openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']), $ec);
        file_put_contents($google = tempnam(sys_get_temp_dir(), 'fcm'), json_encode(['project_id' => 'salon-1', 'client_email' => 'push@salon-1.test', 'private_key' => $rsa]));
        file_put_contents($apple = tempnam(sys_get_temp_dir(), 'apns'), $ec);
        config(['salon.push' => ['fcm_file' => $google, 'apns_file' => $apple, 'apns_key' => 'KEY1234567', 'apns_team' => 'TEAM123456', 'apns_sandbox' => false], 'salon.push_in_tests' => true]);
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'T-1']), 'fcm.googleapis.com/*' => Http::response(['name' => 'x']), 'api.push.apple.com/*' => Http::response(null, 200)]);
    }

    public function test_a_phone_is_only_let_in_when_the_server_can_reach_it(): void
    {
        $token = str_repeat('a1', 32);
        $this->by($this->owner, 'GET', 'push')->assertJsonPath('fcm', false)->assertJsonPath('apns', false);
        $this->by($this->owner, 'POST', 'push', ['kind' => 'fcm', 'endpoint' => $token])->assertStatus(422);
        $this->phones();
        $this->by($this->owner, 'GET', 'push')->assertJsonPath('fcm', true)->assertJsonPath('apns', true);
        $this->by($this->owner, 'POST', 'push', ['kind' => 'apns', 'endpoint' => '../../etc'])->assertStatus(422);
        $this->by($this->owner, 'POST', 'push', ['kind' => 'web', 'endpoint' => 'https://fcm.googleapis.com/x'])->assertStatus(422);
        $this->by($this->owner, 'POST', 'push', ['kind' => 'apns', 'endpoint' => $token])->assertCreated();
        // Signing out on this phone ends it.
        $this->by($this->owner, 'POST', 'leave', ['push' => $token])->assertOk();
        $this->assertSame(0, Tenant::for($this->salon, fn () => PushSub::count()));
    }

    public function test_staff_hear_of_their_new_moved_and_cancelled_work_without_the_customer(): void
    {
        $this->phones();
        [$nila, $rima] = [$this->member($this->salon), $this->member($this->salon)];
        $desk = $this->member($this->salon, 'reception');
        $facial = $this->service($this->salon, ['name' => 'ফেসিয়াল'])->id;
        $this->by($nila, 'POST', 'push', ['kind' => 'fcm', 'endpoint' => 'nila-phone-token-0001'])->assertCreated();
        $this->by($rima, 'POST', 'push', ['kind' => 'apns', 'endpoint' => str_repeat('b2', 32)])->assertCreated();
        $booking = $this->book($desk, [['service_id' => $facial, 'member_id' => $nila->id]])->assertCreated()->json('booking');
        Http::assertSent(fn (Sent $r) => str_contains($r->url(), 'projects/salon-1/messages:send') && $r->hasHeader('Authorization', 'Bearer T-1') && $r['message']['token'] === 'nila-phone-token-0001'
            && $r['message']['notification'] === ['title' => 'নতুন কাজ', 'body' => 'আজ দুপুর ২:০০: ফেসিয়াল']);
        // To another person: one loses it, the other gets it.
        $this->by($desk, 'POST', "booking-items/{$booking['items'][0]['id']}/move", ['start' => '2026-12-24T15:00', 'member_id' => $rima->id])->assertOk();
        Http::assertSent(fn (Sent $r) => str_contains($r->url(), 'messages:send') && $r['message']['notification']['title'] === 'একটি কাজ বাতিল হয়েছে');
        Http::assertSent(fn (Sent $r) => $r->url() === 'https://api.push.apple.com/3/device/'.str_repeat('b2', 32) && $r->hasHeader('apns-topic', 'bd.salonparlour.app') && $r['aps']['alert']['title'] === 'নতুন কাজ'
            && count(explode('.', substr($r->header('Authorization')[0], 7))) === 3);
        // Starting it, and a booking of next week, wake nobody.
        // One test process keeps the work of earlier requests and does it again, so equal messages count once.
        $sent = fn (): int => Http::recorded()->map(fn (array $pair): string => $pair[0]->url().$pair[0]->body())->unique()->count();
        $count = $sent();
        $this->by($desk, 'POST', "bookings/{$booking['id']}/status", ['status' => 'serving'])->assertOk();
        $this->by($desk, 'POST', "bookings/{$booking['id']}/status", ['status' => 'confirmed'])->assertOk();
        $this->book($desk, [['service_id' => $facial, 'member_id' => $nila->id]], '2026-12-31T14:00')->assertCreated();
        $this->assertSame($count, $sent());
        Http::assertNotSent(fn (Sent $r) => str_contains($r->body(), 'Karima'));
    }

    public function test_a_phone_that_has_left_and_a_device_that_was_thrown_out_hear_nothing(): void
    {
        $this->phones();
        $staff = $this->member($this->salon);
        $this->by($staff, 'POST', 'push', ['kind' => 'fcm', 'endpoint' => 'old-phone-token-00001'])->assertCreated();
        Http::swap(new Factory);
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'T-1']), 'fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'NOT_FOUND']], 404)]);
        $this->book($this->owner, [['service_id' => $this->service($this->salon)->id, 'member_id' => $staff->id]])->assertCreated();
        $this->assertSame(0, Tenant::for($this->salon, fn () => PushSub::count()));

        $made = $this->by($this->owner, 'POST', 'settings/devices', ['name' => 'Phone', 'member_id' => $staff->id])->assertCreated()->json();
        $device = $this->postJson('/api/join', ['code' => $made['code']], self::APP)->assertOk()->json('key');
        $key = $this->postJson('/api/pin', ['member_id' => $staff->id, 'pin' => '1234'], self::APP + ['X-Salon-Device' => $device])->assertOk()->json('key');
        $this->postJson('/api/push', ['kind' => 'fcm', 'endpoint' => 'new-phone-token-00001'], self::APP + ['Authorization' => "Bearer $key"])->assertCreated();
        $this->by($this->owner, 'DELETE', 'settings/devices/'.Tenant::for($this->salon, fn () => Device::sole()->id))->assertOk();
        $this->assertSame(0, Tenant::for($this->salon, fn () => PushSub::count()));
    }
}
