<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Leave;
use App\Models\Member;
use App\Models\Salon;
use App\Models\Service;
use App\Models\VoiceUse;
use App\Services\Hub;
use App\Services\Voice;
use App\Support\Feasts;
use App\Support\Platform;
use App\Support\Spoken;
use App\Support\Tenant;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/** Booking by voice and the forecast of busy days: hidden and refused until a super admin switches them on. */
class HelpTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{request: RequestInterface}> what went to the AI company */
    private array $sent = [];

    /** @param array<string, array<string, mixed>> $on */
    private function extras(array $on, ?string $key = 'sk-secret'): TestResponse
    {
        $channels = Platform::channels();
        $extras = [];
        foreach ($on as $name => $plan) {
            $extras[$name] = ['mode' => 'on', 'plans' => array_merge(array_fill_keys(config('salon.plans'), ['on' => false, 'quota' => null]), $plan)];
        }
        $body = json_encode(['channels' => $channels, 'extras' => $extras, 'carriers' => ['ai' => ['key' => $key]]]);
        // Signatures go by the real clock.
        [$clock, $time] = [now(), (string) time()];
        Carbon::setTestNow();
        $answer = $this->call('POST', '/site/admin/channels/save', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_GX_TIMESTAMP' => $time,
            'HTTP_X_GX_SIGNATURE' => Hub::signature('site-to-tool', '/site/admin/channels/save', $time, $body)], content: $body);
        Carbon::setTestNow($clock);

        return $answer;
    }

    private const PRO = ['pro' => ['on' => true, 'quota' => 2]];

    /** @param array<string, mixed>|string $said */
    private function answers(array|string $said, string $stop = 'end_turn', int $status = 200): void
    {
        $body = $status === 200 ? ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 900, 'output_tokens' => 80],
            'content' => [['type' => 'text', 'text' => is_string($said) ? $said : json_encode($said, JSON_UNESCAPED_UNICODE)]]] : ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'no']];
        $stack = HandlerStack::create(new MockHandler(array_fill(0, 5, new Response($status, ['Content-Type' => 'application/json'], json_encode($body)))));
        $stack->push(Middleware::history($this->sent));
        $line = new Guzzle(['handler' => $stack, 'http_errors' => false]);
        $this->app->bind(Voice::class, fn () => new class($line) extends Voice
        {
            public function __construct(private readonly ClientInterface $test) {}

            protected function line(): ClientInterface
            {
                return $this->test;
            }
        });
    }

    public function test_nothing_is_there_until_it_is_switched_on_for_the_package(): void
    {
        $salon = $this->salon();
        [$owner, $reception, $staff] = [$this->member($salon, 'owner'), $this->member($salon, 'reception'), $this->member($salon)];
        $hidden = function () use ($owner): void {
            $this->by($owner, 'GET', 'boot')->assertJsonMissingPath('helps');
            $this->by($owner, 'GET', 'forecast')->assertStatus(404);
            $this->by($owner, 'POST', 'bookings/heard', ['text' => 'কাল বিকেল চারটায় ফেসিয়াল'])->assertStatus(404);
        };
        $hidden();
        // Without a key there is nobody to understand anything.
        $this->extras(['voice' => self::PRO], null)->assertStatus(422)->assertJsonValidationErrors('extras.voice');
        $this->extras(['voice' => ['business' => ['on' => true, 'quota' => null]], 'forecast' => ['starter' => ['on' => true, 'quota' => null]]])->assertOk()
            ->assertJsonPath('carriers.ai.has_key', true)->assertJsonPath('extras.voice.mode', 'on')->assertJsonMissing(['key' => 'sk-secret']);
        $hidden();
        $this->assertStringNotContainsString('sk-secret', DB::table('platform_settings')->where('name', 'carriers')->value('value'));

        $this->extras(['voice' => self::PRO, 'forecast' => self::PRO], null)->assertOk();
        $this->by($owner, 'GET', 'boot')->assertJsonPath('helps', ['voice', 'forecast']);
        $this->by($reception, 'GET', 'boot')->assertJsonPath('helps', ['voice']);
        $this->by($staff, 'GET', 'boot')->assertJsonMissingPath('helps');
        $this->by($owner, 'GET', 'forecast')->assertOk();
        $this->by($reception, 'GET', 'forecast')->assertStatus(403);
        // A demo is open to everybody, and voice costs money.
        $salon->update(['is_demo' => true]);
        $this->assertSame(['forecast'], array_keys(Platform::helps($salon->refresh())));
        // A saved form of a shop that does not know this yet changes nothing.
        $salon->update(['is_demo' => false]);
        $body = Platform::extras();
        $this->extras([])->assertOk();
        $this->assertSame($body, Platform::extras());
    }

    public function test_a_spoken_booking_fills_in_the_form_and_tells_no_number_or_customer(): void
    {
        $salon = $this->salon();
        [$owner, $a, $facial, $hair] = [$this->member($salon, 'owner'), $this->member($salon, more: ['name' => 'সাদিয়া']), $this->service($salon, ['name' => 'গোল্ড ফেসিয়াল']), $this->service($salon, ['name' => 'হেয়ার স্পা'])];
        $b = $this->member($salon, more: ['name' => 'মিতু']);
        Tenant::for($salon, fn () => $b->services()->sync([$hair->id]));
        $this->customer($salon, ['name' => 'Secretina', 'phone' => '01999999999']);
        $foreign = $this->service($this->salon(2));
        $this->extras(['voice' => self::PRO])->assertOk();
        $this->answers(['services' => [['service_id' => $facial->id, 'member_id' => $a->id], ['service_id' => $facial->id, 'member_id' => $b->id], ['service_id' => $foreign->id, 'member_id' => null]], 'day' => '2026-12-25', 'time' => '16:32', 'name' => 'রিমা', 'note' => null]);

        $this->by($owner, 'POST', 'bookings/heard', ['text' => 'রিমা আপার জন্য কাল বিকেল সাড়ে চারটায় সাদিয়ার কাছে গোল্ড ফেসিয়াল, নম্বর ০১৭১২ ৩৪৫ ৬৭৮'])->assertOk()->assertExactJson([
            // Who cannot do the service, and what belongs to another salon, is left out.
            'items' => [['service_id' => $facial->id, 'member_id' => $a->id], ['service_id' => $facial->id, 'member_id' => null]], 'day' => '2026-12-25', 'time' => '16:30', 'name' => 'রিমা', 'phone' => '01712345678', 'note' => null]);
        $request = $this->sent[0]['request'];
        $said = json_encode(json_decode((string) $request->getBody()), JSON_UNESCAPED_UNICODE);
        $this->assertSame(['Bearer sk-secret', 'api.anthropic.com'], [$request->getHeaderLine('Authorization'), $request->getUri()->getHost()]);
        $this->assertStringContainsString('গোল্ড ফেসিয়াল', $said);
        $this->assertStringContainsString('Thursday, 2026-12-24', $said);
        foreach (['1712', '345 678', 'Secretina', '1999999999', 'image', 'Salon 1'] as $private) {
            $this->assertStringNotContainsString($private, $said);
        }
        // Nothing is booked, and nothing of what was said is kept.
        $this->assertSame(0, Booking::withoutGlobalScopes()->count());
        $this->assertSame([900, 80, '2026-12'], array_values(VoiceUse::withoutGlobalScopes()->sole()->only('tokens_in', 'tokens_out', 'month')));

        // A day that is over or no day at all, and an answer that was broken off.
        $this->answers(['services' => [], 'day' => '2026-02-31', 'time' => '25:00', 'name' => ' ', 'note' => 'জানালার পাশে']);
        $this->by($owner, 'POST', 'bookings/heard', ['text' => 'জানালার পাশে বসতে চান'])->assertOk()->assertJson(['items' => [], 'day' => null, 'time' => null, 'name' => null, 'note' => 'জানালার পাশে']);
        // Two a month in this package.
        $this->by($owner, 'POST', 'bookings/heard', ['text' => 'আরেকটা'])->assertStatus(429)->assertJsonPath('error.code', 'VOICE_LIMIT');
        $this->on('2027-01-01 12:00:00');
        $this->answers('{"services": [', 'max_tokens');
        $this->by($owner, 'POST', 'bookings/heard', ['text' => 'আরেকটা'])->assertOk()->assertJson(['items' => []]);
        $this->answers([], status: 401);
        $this->by($owner, 'POST', 'bookings/heard', ['text' => 'আরেকটা'])->assertStatus(503)->assertJsonPath('error.code', 'VOICE_DOWN');
    }

    public function test_numbers_are_found_in_speech(): void
    {
        foreach (['নম্বর ০১৭১২-৩৪৫৬৭৮ কাল ৪টায়' => ['01712345678', 'নম্বর কাল 4টায়'], 'ফোন +88 01712 345678' => ['01712345678', 'ফোন'], 'শূন্য এক সাত এক দুই তিন চার পাঁচ ছয় সাত আট রিমা' => ['01712345678', 'রিমা'],
            'জিরো ওয়ান সেভেন ডাবল টু থ্রি ফোর ফাইভ সিক্স সেভেন এইট, দুই জন' => ['01722345678', 'দুই জন'], '25-12-2026 বিকেল 4 30' => [null, '25-12-2026 বিকেল 4 30'], 'এক দুই তিন জন' => [null, 'এক দুই তিন জন'], 'কার্ড ৪১১১ ১১১১ ১১১১ ১১১১' => [null, 'কার্ড']] as $said => $found) {
            $this->assertSame($found, Spoken::phone($said), $said);
        }
    }

    public function test_the_forecast_adds_what_usually_still_comes_in(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon, ['work_min' => 60])];
        $this->extras(['forecast' => self::PRO])->assertOk();
        $this->by($owner, 'GET', 'forecast')->assertJsonCount(14, 'days')->assertJsonPath('days.1.guess', null)->assertJsonPath('off', null);

        // Every Friday six people, four of whom called two days before and two on the day; other days three, on the day. One in ten weeks did not come.
        for ($ago = 1; $ago <= 63; $ago++) {
            $day = today()->subDays($ago);
            for ($n = 0; $n < ($day->isFriday() ? 6 : 3); $n++) {
                $this->past($salon, $service, $a, $day->copy()->setTime(17, 0), $day->copy()->subDays($day->isFriday() && $n < 4 ? 2 : 0)->setTime(10, 0));
            }
            $this->past($salon, $service, $a, $day->copy()->setTime(12, 0), $day->copy()->setTime(10, 0), 'no_show');
        }
        // For tomorrow, a Friday, five have called already.
        for ($n = 0; $n < 5; $n++) {
            $this->past($salon, $service, $a, today()->addDay()->setTime(11, 0), now()->subDay(), 'confirmed');
        }
        Tenant::for($salon, fn () => Leave::create(['member_id' => $a->id, 'from_day' => '2026-12-26', 'to_day' => '2026-12-26', 'kind' => 'casual', 'days' => 1, 'status' => 'approved']));
        $days = $this->by($owner, 'GET', 'forecast')->assertOk()->assertJsonPath('days.1.booked', 5)->json('days');
        // Five, and the two who usually call on the day itself. Whoever came late in earlier weeks but had called in time is not counted twice.
        $this->assertSame([7, 'busy', ['from' => 660, 'to' => 840], 1], [$days[1]['guess']['visits'], $days[1]['guess']['level'], $days[1]['guess']['peak'], $days[1]['people']]);
        $this->assertSame([3, 0, null, [$a->name]], [$days[2]['guess']['visits'], $days[2]['people'], $days[2]['guess']['load'], $days[2]['away']]);
        // Next Friday nobody has called yet: all six, from five o'clock, six hours of eleven.
        $this->assertSame([6, 55, ['from' => 1020, 'to' => 1200]], [$days[8]['guess']['visits'], $days[8]['guess']['load'], $days[8]['guess']['peak']]);
        $this->assertSame('বড়দিন', $days[1]['feast']['name']);
        $answer = $this->by($owner, 'GET', 'forecast')->json();
        $this->assertEqualsWithDelta(3.4, $answer['usual'], 0.05);
        $this->assertSame([0, 28], [(int) $answer['off'], $answer['checked']]);
    }

    public function test_the_feasts_by_the_moon_are_a_day_off_at_most(): void
    {
        foreach (['2024-04-11' => 'Eid al-Fitr', '2025-03-31' => 'Eid al-Fitr', '2026-03-21' => 'Eid al-Fitr', '2024-06-17' => 'Eid al-Adha', '2025-06-07' => 'Eid al-Adha'] as $real => $name) {
            $near = Feasts::near(Carbon::parse($real)->subDays(4));
            $this->assertSame($name, $near['name_en'], $real);
            $this->assertEqualsWithDelta(4, $near['in'], 1);
        }
        $this->assertNull(Feasts::near(Carbon::parse('2026-07-15')));
        $this->assertSame(['Pohela Boishakh', 1], array_values(array_intersect_key(Feasts::near(Carbon::parse('2027-04-13')), ['name_en' => 1, 'in' => 1])));
    }

    private function past(Salon $salon, Service $service, Member $member, Carbon $start, Carbon $made, string $status = 'done'): void
    {
        Tenant::for($salon, function () use ($service, $member, $start, $made, $status): void {
            $booking = Booking::create(['uuid' => (string) Str::uuid(), 'branch_id' => Tenant::branch()->id, 'code' => Str::random(12), 'source' => 'counter', 'status' => $status, 'day' => $start->format('Y-m-d'), 'starts_at' => $start, 'ends_at' => $start->copy()->addHour()]);
            $booking->items()->create(['service_id' => $service->id, 'member_id' => $member->id, 'name' => $service->name, 'starts_at' => $start, 'work_min' => 60]);
            DB::table('bookings')->where('id', $booking->id)->update(['created_at' => $made->format('Y-m-d H:i:s')]);
        });
    }
}
