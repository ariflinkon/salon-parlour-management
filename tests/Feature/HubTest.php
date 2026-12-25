<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Salon;
use App\Models\Service;
use App\Services\Hub;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class HubTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow();                                       // signatures go by the real clock
        Storage::fake('local');
    }

    /** @param array<string, mixed> $data */
    private function hub(string $path, array $data = [], ?string $signature = null, int $age = 0): TestResponse
    {
        [$body, $time] = [json_encode((object) $data), (string) (time() - $age)];
        $signature ??= Hub::signature('site-to-tool', "/site/$path", $time, $body);

        return $this->call('POST', "/site/$path", [], [], [], ['HTTP_X_GX_TIMESTAMP' => $time, 'HTTP_X_GX_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    /** @return array<string, mixed> */
    private function access(string $plan = 'pro'): array
    {
        return ['license' => 'LIC-9', 'plan' => $plan, 'status' => 'active', 'ends_at' => time() + 86400, 'entitlements' => ['max_staff' => 5]];
    }

    /** @param array<string, array<string, mixed>> $on */
    private function channels(array $on): TestResponse
    {
        $channels = [];
        foreach (Platform::CHANNELS as $name) {
            $channels[$name] = ($on[$name] ?? []) + ['mode' => $name === 'share' ? 'on' : 'off', 'cost' => 35, 'plans' => array_fill_keys(config('salon.plans'), ['on' => $name === 'share', 'quota' => null])];
        }

        return $this->hub('admin/channels/save', ['channels' => $channels, 'carriers' => ['sms' => ['url' => 'https://sms.test/send', 'method' => 'POST', 'fields' => 'key={key}&to={to}&text={text}', 'key' => 'K-1']]]);
    }

    public function test_only_fresh_calls_signed_by_the_shop_are_heard(): void
    {
        $this->hub('face')->assertOk();
        $this->hub('face', signature: str_repeat('a', 64))->assertStatus(401);
        $this->hub('face', age: 90)->assertStatus(401);
        $this->postJson('/site/admin/branding')->assertStatus(401);
        // A signature made for the way back does not open the way in.
        $time = (string) time();
        $this->hub('face', signature: Hub::signature('tool-to-site', '/site/face', $time, '{}'))->assertStatus(401);
        config(['salon.hub.secret' => null]);
        $this->hub('face')->assertStatus(401);
    }

    public function test_a_salon_is_set_up_from_the_shop_with_ready_services_without_prices(): void
    {
        $user = ['id' => 77, 'name' => 'Nila', 'phone' => '01712345678'];
        $this->hub('setup', ['user' => $user, 'locale' => 'bn'])->assertJsonPath('ready', false)->assertJsonCount(6, 'fields.0.options');
        $this->hub('setup/save', ['user' => $user, 'answers' => ['company' => ''], 'access' => $this->access()])->assertStatus(422)->assertJsonValidationErrors(['answers.kind', 'answers.company']);
        foreach ([1, 2] as $time) {
            $this->hub('setup/save', ['user' => $user, 'answers' => ['company' => 'Nila Beauty', 'kind' => 'ladies'], 'access' => $this->access()])->assertOk();
        }
        $salon = Salon::sole();
        Tenant::for($salon, function (): void {
            $this->assertGreaterThan(15, Service::count());
            $this->assertSame(0, Service::whereNotNull('price')->count());
        });
        $this->hub('setup', ['user' => $user])->assertJsonPath('ready', true);

        // And the owner comes in with the account of the shop, with no password here.
        Http::fake(['hub.test/api/tools/geckox-salon/session' => Http::response(['user' => ['id' => 77, 'name' => 'Nila'], 'access' => $this->access()])]);
        $state = [];
        parse_str(parse_url($this->get('/login')->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $state);
        $this->get('/sso?code=abc&state=wrong')->assertRedirect('/login');
        parse_str(parse_url($this->get('/login')->headers->get('Location'), PHP_URL_QUERY), $state);
        $answer = $this->get('/sso?code=abc&state='.$state['state'])->assertRedirect('/');
        $key = $answer->getCookie('salon_key')->getValue();
        $this->withHeader('Authorization', "Bearer $key")->getJson('/api/boot')->assertOk()->assertJsonPath('me.role', 'owner')->assertJsonPath('salon.name', 'Nila Beauty');
        Http::assertSent(fn ($r) => $r->hasHeader('X-GX-Signature') && $r['code'] === 'abc');
        $this->hub('sign-out', ['user' => 77])->assertOk();
        $this->withHeader('Authorization', "Bearer $key")->getJson('/api/boot')->assertStatus(401);
    }

    public function test_a_silent_shop_does_not_close_the_salon_but_an_ended_package_does(): void
    {
        $salon = $this->salon(5);
        $owner = $this->member($salon, 'owner');
        $this->by($owner, 'GET', 'boot')->assertJsonPath('running', true);
        $this->hub('access-changed', ['user' => 5])->assertOk();
        Http::fake(['hub.test/*' => Http::sequence()->pushStatus(500)->push(['access' => ['status' => 'expired'] + $this->access()])]);
        $this->by($owner, 'GET', 'boot')->assertJsonPath('running', true);
        $this->hub('access-changed', ['user' => 5]);
        $this->by($owner, 'GET', 'boot')->assertJsonPath('running', false);
    }

    /** Acceptance test 9: a changed name, logo and colour are there for everybody, without a new release. */
    public function test_new_branding_is_seen_by_customers_at_once_and_can_be_taken_back(): void
    {
        $salon = $this->salon();
        $owner = $this->member($salon, 'owner');
        $this->getJson("/api/public/{$salon->slug}")->assertJsonPath('brand.colours.main', '#6B1F3D');
        $this->hub('admin/branding/save', ['name' => 'রূপঘর', 'name_en' => 'Rupghor', 'main' => '#0B4F4A', 'pictures' => ['light' => self::PNG, 'icon' => self::PNG]])->assertOk()->assertJsonPath('main', '#0B4F4A');
        $logo = $this->getJson("/api/public/{$salon->slug}")->assertJsonPath('brand.name', 'রূপঘর')->assertJsonPath('brand.colours.main', '#0B4F4A')->json('brand.pictures.light');
        $this->get(parse_url($logo, PHP_URL_PATH))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->by($owner, 'GET', 'boot')->assertJsonPath('brand.name', 'রূপঘর');
        $this->get('/manifest.webmanifest')->assertJsonPath('name', 'রূপঘর')->assertJsonPath('theme_color', '#0B4F4A');
        $this->hub('admin/branding/save', ['name' => 'A', 'name_en' => 'A', 'main' => '#FFE0F0'])->assertStatus(422);              // white text would not be read
        $this->hub('admin/branding/save', ['name' => 'A', 'name_en' => 'A', 'pictures' => ['light' => base64_encode('<html>')]])->assertStatus(422);
        $this->hub('admin/branding/back')->assertOk();
        $this->getJson('/api/door')->assertJsonPath('brand.name', 'সেলুন ও পার্লার');
    }

    /** Title, supporting colour, letters and the icon of a phone are chosen too, and unreadable colours are refused. */
    public function test_the_whole_look_is_chosen_in_the_admin(): void
    {
        $page = $this->hub('admin/branding')->assertOk()->assertJsonPath('title', null)->assertJsonPath('font', 'anek')->assertJsonPath('letters', null)->assertJsonCount(8, 'themes');
        foreach ($page->json('themes') as $theme) {
            $this->hub('admin/branding/save', ['name' => 'A', 'name_en' => 'A', 'main' => $theme['main'], 'accent' => $theme['accent']])->assertOk()->assertJsonPath('accent', $theme['accent']);
        }
        foreach ([...$page->json('font_files.bn'), ...$page->json('font_files.en')] as $file) {
            $this->assertFileExists(public_path(ltrim(parse_url($file, PHP_URL_PATH), '/')));
        }
        $this->hub('admin/branding/save', ['name' => 'রূপঘর', 'name_en' => 'Rupghor', 'title' => 'রূপঘর: সেলুনের হিসাব', 'title_en' => null, 'main' => '#0B4F4A', 'accent' => '#8F5B3E', 'font' => 'noto', 'font_en' => 'inter', 'pictures' => ['app' => self::PNG]])->assertOk()->assertJsonPath('title_en', null);
        $this->get('/')->assertSee('<title>রূপঘর: সেলুনের হিসাব</title>', false)->assertSee('--accent: #8F5B3E', false)->assertSee('/mark/0b4f4a.svg');
        $brand = $this->getJson('/api/door')->assertJsonPath('brand.title_en', 'Rupghor')->assertJsonPath('brand.letters.stack', "'Inter', 'Noto Sans Bengali'")->json('brand');
        $this->get('/manifest.webmanifest')->assertJsonPath('icons.0.src', $brand['pictures']['app'])->assertJsonPath('icons.0.sizes', '512x512');
        $this->get('/mark/0b4f4a.svg')->assertOk()->assertHeader('Content-Type', 'image/svg+xml')->assertSee('#0b4f4a', false);
        $this->hub('admin/branding/save', ['name' => 'A', 'name_en' => 'A', 'accent' => '#F7C9D3'])->assertStatus(422)->assertJsonPath('message', 'Words cannot be read with this supporting colour. Choose a darker one.');
        $this->hub('admin/branding/save', ['name' => 'A', 'name_en' => 'A', 'font' => 'comic'])->assertStatus(422);
        // Another colour: the icon that was drawn in the old one goes.
        $this->hub('admin/branding/save', ['name' => 'A', 'name_en' => 'A', 'main' => '#1F3A5F'])->assertOk()->assertJsonPath('pictures.app', null)->assertJsonPath('font', 'noto');
        $this->hub('admin/branding/back')->assertOk()->assertJsonPath('title', 'রূপঘর: সেলুনের হিসাব')->assertJsonPath('accent', '#8F5B3E');
    }

    public function test_an_svg_logo_brings_no_script(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script><a href="javascript:alert(1)">x</a><path d="M0 0h9v9z" onclick="x()"/><image href="https://evil.test/x.png"/></svg>';
        $url = $this->hub('admin/branding/save', ['name' => 'A', 'name_en' => 'A', 'pictures' => ['light' => base64_encode($svg)]])->json('pictures.light');
        if ($url !== null) {
            $kept = $this->get(parse_url($url, PHP_URL_PATH))->assertHeader('X-Content-Type-Options', 'nosniff')->getContent();
            $this->assertDoesNotMatchRegularExpression('/script|onload|onclick|evil|<a/i', $kept);
            $this->assertStringContainsString('M0 0h9v9z', $kept);
        }
    }

    /** Acceptance test 9: with the automatic channels off there is no trace of them, and calls are refused. */
    public function test_automatic_channels_leave_no_trace_until_switched_on(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon)];
        $book = fn (string $at) => $this->book($owner, [['service_id' => $service->id, 'member_id' => $a->id]], $at, ['phone' => '01712345678'])->assertCreated()->json('booking.id');
        $day = now()->addDay()->format('Y-m-d');
        $id = $book("{$day}T14:00");
        $boot = $this->by($owner, 'GET', 'boot')->assertJsonPath('share', true)->assertJsonMissingPath('auto')->getContent();
        $this->assertDoesNotMatchRegularExpression('/sms|"whatsapp|quota/i', $boot);
        foreach (['sms', 'whatsapp', 'email'] as $channel) {
            $this->by($owner, 'POST', 'messages', ['channel' => $channel, 'event' => 'confirm', 'id' => $id])->assertStatus(404);
        }
        $this->by($owner, 'GET', 'settings/messages')->assertStatus(404);
        $this->by($owner, 'POST', 'share', ['event' => 'confirm'])->assertOk();
        $this->assertSame(['share'], Message::withoutGlobalScopes()->pluck('channel')->all());

        // On for another package only: still nothing.
        $plans = fn (string $plan): array => array_merge(array_fill_keys(config('salon.plans'), ['on' => false, 'quota' => null]), [$plan => ['on' => true, 'quota' => 2]]);
        $this->channels(['sms' => ['mode' => 'on', 'plans' => $plans('business')]])->assertOk()->assertJsonPath('carriers.sms.has_key', true)->assertJsonMissing(['key' => 'K-1']);
        $this->by($owner, 'POST', 'messages', ['channel' => 'sms', 'event' => 'confirm', 'id' => $id])->assertStatus(404);
        // On for this one: sent by the account of the product, counted, and refused above the quota.
        $this->channels(['sms' => ['mode' => 'on', 'plans' => $plans('pro')]])->assertOk();
        $this->by($owner, 'GET', 'boot')->assertJsonPath('auto', ['sms']);
        $this->by($owner, 'POST', 'messages', ['channel' => 'sms', 'event' => 'confirm', 'id' => $id])->assertStatus(202);
        $this->by($owner, 'POST', 'messages', ['channel' => 'sms', 'event' => 'confirm', 'id' => $id])->assertStatus(202);
        $this->by($owner, 'POST', 'messages', ['channel' => 'sms', 'event' => 'confirm', 'id' => $id])->assertStatus(429);
        Http::fake(['sms.test/*' => Http::response('ok')]);
        $this->artisan('salon:messages')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r['key'] === 'K-1' && $r['to'] === '8801712345678');
        $this->hub('admin/report')->assertOk()->assertJsonFragment(['channel' => 'sms', 'messages' => 2]);
    }
}
