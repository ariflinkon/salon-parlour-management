<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\Bill;
use App\Models\Booking;
use App\Models\BridalAccept;
use App\Models\BridalFile;
use App\Models\Customer;
use App\Models\LedgerLine;
use App\Models\Member;
use App\Models\Photo;
use App\Models\Salon;
use App\Models\Service;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BridalTest extends TestCase
{
    use RefreshDatabase;

    private const TERMS = ['cancel' => 'No refund within 15 days', 'change' => 'Once for free', 'refund' => 'Half is returned'];

    private Salon $salon;

    private Member $owner;

    private Member $artist;

    private Service $makeup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salon = $this->salon(more: ['access' => ['plan' => 'pro', 'status' => 'active', 'ends_at' => now()->addYear()->timestamp, 'entitlements' => ['max_staff' => 10, 'bridal' => true, 'storage_gb' => 1]]]);
        [$this->owner, $this->artist, $this->makeup] = [$this->member($this->salon, 'owner'), $this->member($this->salon), $this->service($this->salon, ['name' => 'Bridal', 'price' => 1500000, 'work_min' => 120])];
    }

    /** @param array<string, mixed> $more @return array<string, mixed> */
    private function event(string $kind, string $start, int $price, array $more = []): array
    {
        return $more + ['kind' => $kind, 'starts_at' => $start, 'items' => [['service_id' => $this->makeup->id, 'price' => $price, 'member_id' => $this->artist->id]]];
    }

    /** @param list<array<string, mixed>>|null $events @param array<string, mixed> $more */
    private function make(?array $events = null, array $more = [], ?Member $by = null): TestResponse
    {
        return $this->by($by ?? $this->owner, 'POST', 'bridal', $more + ['uuid' => (string) Str::uuid(), 'name' => 'Farhana', 'phone' => '01712345678', 'terms' => self::TERMS,
            'events' => $events ?? [$this->event('holud', '2027-01-07T15:00', 1000000), $this->event('wedding', '2027-01-08T14:00', 1500000)]]);
    }

    private function act(int $id, string $what, array $data = [], ?Member $by = null): TestResponse
    {
        return $this->by($by ?? $this->owner, 'POST', "bridal/$id/$what", $data);
    }

    private function pay(int $id, int $amount, string $method = 'cash', ?string $trx = null): TestResponse
    {
        return $this->act($id, 'pay', ['uuid' => (string) Str::uuid(), 'method' => $method, 'amount' => $amount, 'trx' => $trx]);
    }

    private function booked(?array $events = null, array $more = []): array
    {
        $id = $this->make($events, $more)->assertCreated()->json('file.id');
        $this->act($id, 'accept', ['name' => 'Farhana'])->assertOk();

        return $this->act($id, 'book')->assertOk()->json('file');
    }

    /** @return array<string, int> */
    private function accounts(): array
    {
        return Tenant::for($this->salon, fn () => LedgerLine::groupBy('account')->selectRaw('account, sum(amount) as n')->pluck('n', 'account')->map(fn ($n): int => (int) $n)->filter()->sortKeys()->all());
    }

    /** Acceptance 3: ৳25,000 with ৳10,000 in advance and an instalment of ৳5,000 leaves ৳10,000. */
    public function test_advance_and_instalment_leave_the_rest(): void
    {
        $id = $this->make(more: ['dues' => [['day' => '2026-12-24', 'amount' => 1000000], ['day' => '2027-01-01', 'amount' => 500000], ['day' => '2027-01-08', 'amount' => 1000000]]])
            ->assertCreated()->assertJsonPath('file.money', ['total' => 2500000, 'held' => 0, 'paid' => 0, 'remaining' => 2500000, 'over' => 0])->json('file.id');
        $this->pay($id, 1000000)->assertStatus(422)->assertJsonPath('error.code', 'NOT_ACCEPTED');
        $this->act($id, 'accept', ['name' => 'Farhana'])->assertJsonPath('file.accepted.current', true)->assertJsonPath('file.accepted.how', 'counter')->assertJsonPath('file.accepted.at', '2026-12-24T12:00');
        $this->pay($id, 1000000, 'bkash', 'TRX1')->assertJsonPath('file.money.remaining', 1500000);
        $this->pay($id, 500000, 'bkash', 'TRX1')->assertStatus(409)->assertJsonPath('error.code', 'TRX_USED');
        $this->pay($id, 500000)->assertJsonPath('file.money', ['total' => 2500000, 'held' => 1500000, 'paid' => 1500000, 'remaining' => 1000000, 'over' => 0]);
        $this->pay($id, 1000001)->assertStatus(422)->assertJsonPath('error.code', 'TOO_MUCH');
        // Nothing of it is income yet, and an ordinary bill of the same customer cannot use it.
        $this->assertSame(['advances' => -1500000, 'bkash' => 1000000, 'cash' => 500000], $this->accounts());
        $this->assertSame(0, Tenant::for($this->salon, fn () => Customer::first()->advance()));
    }

    public function test_each_event_gets_its_own_bill_and_the_advance_becomes_income_then(): void
    {
        $file = $this->booked([$this->event('holud', '2026-12-24T15:00', 1000000), $this->event('wedding', '2026-12-25T14:00', 1500000)], ['discount' => 250000]);
        [$id, $first, $second] = [$file['id'], $file['days'][0], $file['days'][1]];
        $this->assertSame([900000, 1350000], [$first['sum']['total'], $second['sum']['total']]);
        $this->pay($id, 1000000);
        $this->by($this->owner, 'GET', "bookings/{$first['booking_id']}")->assertJsonPath('booking.event', ['file_id' => $id, 'kind' => 'holud'])->assertJsonPath('booking.advance', 1000000)->assertJsonPath('booking.agreed.total', 900000);

        // Whatever the app sends, the agreed price is billed. Somebody else did the work, and a product goes with it.
        $product = $this->product($this->salon, 30000);
        $other = $this->member($this->salon);
        $bill = $this->sell($this->owner, [['service_id' => $this->makeup->id, 'unit_price' => 1, 'staff' => [['member_id' => $other->id]]], ['product_id' => $product->id]], [['method' => 'advance', 'amount' => 930000]], ['booking_id' => $first['booking_id'], 'discount' => 5])
            ->assertCreated()->assertJsonPath('bill.total', 930000)->assertJsonPath('bill.discount', 100000)->assertJsonPath('bill.items.0.staff.0.member_id', $other->id)->assertJsonPath('bill.due', 0)->json('bill');
        $this->assertSame(['advances' => -70000, 'cash' => 1000000, 'discounts' => 100000, 'product_income' => -30000, 'service_income' => -1000000], $this->accounts());
        $this->by($this->owner, 'GET', "bridal/$id")->assertJsonPath('file.money', ['total' => 2280000, 'held' => 70000, 'paid' => 1000000, 'remaining' => 1280000, 'over' => 0])->assertJsonPath('file.status', 'booked');

        // The second is billed with money still due; the next payment settles that bill.
        $this->travelTo(Carbon::parse('2026-12-25 18:00'));
        $this->sell($this->owner, [['service_id' => $this->makeup->id]], [['method' => 'advance', 'amount' => 70000]], ['booking_id' => $second['booking_id']])->assertCreated()->assertJsonPath('bill.due', 1280000);
        $this->by($this->owner, 'GET', "bridal/$id")->assertJsonPath('file.status', 'done')->assertJsonPath('file.money.remaining', 1280000);
        $this->pay($id, 1280000)->assertJsonPath('file.money.remaining', 0)->assertJsonPath('file.money.held', 0);
        $this->assertSame(['cash' => 2280000, 'discounts' => 250000, 'product_income' => -30000, 'service_income' => -2500000], $this->accounts());

        // A void bill opens the file again and gives the advance back to it.
        $this->by($this->owner, 'POST', "bills/{$bill['id']}/void", ['reason' => 'mistake'])->assertOk();
        $this->by($this->owner, 'GET', "bridal/$id")->assertJsonPath('file.status', 'booked')->assertJsonPath('file.money.held', 930000)->assertJsonPath('file.money.remaining', 0)->assertJsonPath('file.money.over', 30000);
        $back = fn (int $amount) => $this->act($id, 'return', ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => $amount, 'reason' => 'too much']);
        $back(30001)->assertStatus(422);
        $back(30000)->assertOk()->assertJsonPath('file.money.over', 0);
    }

    public function test_the_customer_agrees_on_the_page_and_every_later_change_needs_a_new_yes(): void
    {
        $file = $this->make()->json('file');
        $this->act($file['id'], 'book')->assertStatus(422)->assertJsonPath('error.code', 'NOT_ACCEPTED');
        $page = $this->getJson("/api/public/q/{$file['code']}")->assertOk()->assertJsonPath('total', 2500000)->assertJsonPath('terms', self::TERMS)->assertJsonPath('accepted', null)->assertDontSee('01712345678');
        $this->assertCount(2, $page->json('events'));
        $this->getJson('/api/public/q/'.str_repeat('a', 20))->assertNotFound();
        $yes = fn (int $total, bool $agree = true) => $this->withHeaders(['X-Salon' => '1'])->postJson("/api/public/q/{$file['code']}/accept", ['name' => 'Farhana Islam', 'agree' => $agree, 'total' => $total]);
        $yes(2500000, false)->assertStatus(422);
        $yes(2400000)->assertStatus(409)->assertJsonPath('error.code', 'CHANGED');
        $yes(2500000)->assertCreated();
        $yes(2500000)->assertCreated();                             // tapped twice
        $accept = Tenant::for($this->salon, fn () => BridalAccept::all());
        $this->assertCount(1, $accept);
        $this->assertSame(self::TERMS, $accept[0]->agreed['terms']);
        $this->assertSame(['2026-12-24 12:00:00', 'online', 'Farhana Islam'], [$accept[0]->created_at->format('Y-m-d H:i:s'), $accept[0]->how, $accept[0]->name]);

        $change = fn (array $events, array $more = []) => $this->by($this->owner, 'PUT', "bridal/{$file['id']}", $more + ['customer_id' => $file['customer']['id'], 'terms' => self::TERMS, 'events' => $events]);
        // Another hour of the same day is not another agreement; another price or other terms are.
        $change([$this->event('holud', '2027-01-07T16:00', 1000000), $this->event('wedding', '2027-01-08T14:00', 1500000)])->assertOk()->assertJsonPath('file.accepted.current', true);
        $change([$this->event('holud', '2027-01-07T16:00', 1000000), $this->event('wedding', '2027-01-08T14:00', 1600000)])->assertOk()->assertJsonPath('file.accepted.current', false);
        $this->act($file['id'], 'book')->assertStatus(422);
        $yes(2600000)->assertCreated();
        $this->act($file['id'], 'book')->assertOk()->assertJsonPath('file.status', 'booked');
        $change([$this->event('wedding', '2027-01-08T14:00', 2600000)], ['terms' => ['cancel' => 'Other'] + self::TERMS])->assertJsonPath('file.accepted.current', false);

        try {
            DB::table('bridal_accepts')->update(['name' => 'X']);
            $this->fail('An agreement was changed.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
        // Old prices cannot be accepted after their day.
        $old = $this->make([$this->event('wedding', '2027-02-08T14:00', 1500000)], ['valid_until' => '2026-12-23'])->json('file.id');
        $this->act($old, 'accept', ['name' => 'Farhana'])->assertStatus(422)->assertJsonPath('error.code', 'TOO_OLD');
    }

    public function test_booking_takes_everybody_or_nobody_and_the_day_has_a_limit(): void
    {
        Tenant::for($this->salon, fn () => $this->salon->update(['settings' => ['bridal_per_day' => 1]]));
        $this->book($this->owner, [['service_id' => $this->makeup->id, 'member_id' => $this->artist->id]], '2027-01-08T15:00')->assertCreated();
        $id = $this->make()->json('file.id');
        $this->act($id, 'accept', ['name' => 'Farhana']);
        $this->act($id, 'book')->assertStatus(409)->assertJsonPath('error.code', 'BUSY')->assertJsonPath('error.event_id', $this->by($this->owner, 'GET', "bridal/$id")->json('file.days.1.id'));
        $this->assertSame(1, Tenant::for($this->salon, fn () => Booking::count()));
        $file = $this->by($this->owner, 'GET', "bridal/$id")->json('file');
        $this->assertSame('quote', $file['status']);

        $events = [$this->event('holud', '2027-01-07T15:00', 1000000), $this->event('wedding', '2027-01-08T18:00', 1500000)];
        $this->by($this->owner, 'PUT', "bridal/$id", ['customer_id' => $file['customer']['id'], 'terms' => self::TERMS, 'events' => $events])->assertOk();
        $days = $this->act($id, 'book')->assertOk()->json('file.days');
        $this->assertSame(['2027-01-07T15:00', '2027-01-08T18:00'], array_column($days, 'starts_at'));

        // Another artist is free, but there is a bride that day already. A trial does not count.
        $second = $this->member($this->salon);
        $items = fn () => [['service_id' => $this->makeup->id, 'price' => 1500000, 'member_id' => $second->id]];
        $next = $this->make([['kind' => 'trial', 'starts_at' => '2027-01-07T11:00', 'items' => $items()], ['kind' => 'wedding', 'starts_at' => '2027-01-08T11:00', 'items' => $items()]], ['name' => 'Sadia', 'phone' => '01812345678'])->json('file');
        $this->act($next['id'], 'accept', ['name' => 'Sadia']);
        $this->act($next['id'], 'book')->assertStatus(409)->assertJsonPath('error.code', 'DAY_FULL')->assertJsonPath('error.day', '2027-01-08');
        $this->by($this->owner, 'GET', 'bridal/days?days[]=2027-01-07&days[]=2027-01-08&days[]=2027-01-09')->assertJson(['most' => 1, 'days' => ['2027-01-07' => 1, '2027-01-08' => 1, '2027-01-09' => 0]]);
    }

    public function test_a_booked_file_moves_its_bookings_and_the_board_cannot_break_it(): void
    {
        $file = $this->booked();
        [$holud, $wedding] = $file['days'];
        $url = "bookings/{$wedding['booking_id']}";
        $this->by($this->owner, 'POST', "$url/status", ['status' => 'cancelled', 'reason' => 'no'])->assertStatus(422)->assertJsonPath('error.code', 'BRIDAL_FILE');
        $this->by($this->owner, 'PUT', $url, ['items' => [['service_id' => $this->makeup->id]]])->assertStatus(422)->assertJsonPath('error.code', 'BRIDAL_FILE');
        $this->by($this->owner, 'POST', "$url/advance", ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => 1000])->assertStatus(422);
        $item = Tenant::for($this->salon, fn () => Booking::find($wedding['booking_id'])->items[0]->id);
        $this->by($this->owner, 'POST', "booking-items/$item/move", ['start' => '2027-01-09T14:00'])->assertStatus(422)->assertJsonPath('error.code', 'BRIDAL_FILE');
        $this->by($this->owner, 'POST', "booking-items/$item/move", ['start' => '2027-01-08T16:00'])->assertOk();
        $this->by($this->owner, 'GET', "bridal/{$file['id']}")->assertJsonPath('file.days.1.starts_at', '2027-01-08T16:00')->assertJsonPath('file.accepted.current', true);

        // The holud goes, the wedding moves a day, a reception comes.
        $this->by($this->owner, 'PUT', "bridal/{$file['id']}", ['customer_id' => $file['customer']['id'], 'terms' => self::TERMS, 'version' => $file['version'], 'events' => [
            $this->event('wedding', '2027-01-09T14:00', 1500000, ['id' => $wedding['id']]), $this->event('reception', '2027-01-10T14:00', 1200000)]])->assertOk()->assertJsonPath('file.accepted.current', false)->assertJsonPath('file.money.total', 2700000);
        Tenant::for($this->salon, function () use ($holud, $wedding): void {
            $this->assertSame(['cancelled', 'confirmed'], [Booking::find($holud['booking_id'])->status, Booking::find($wedding['booking_id'])->status]);
            $this->assertSame('2027-01-09 14:00', Booking::find($wedding['booking_id'])->starts_at->format('Y-m-d H:i'));
        });
        $this->by($this->owner, 'PUT', "bridal/{$file['id']}", ['customer_id' => $file['customer']['id'], 'terms' => self::TERMS, 'version' => $file['version'], 'events' => [$this->event('wedding', '2027-01-09T14:00', 1)]])->assertStatus(409)->assertJsonPath('error.code', 'CHANGED');
        // The time of the holud is free for somebody else.
        $this->book($this->owner, [['service_id' => $this->makeup->id, 'member_id' => $this->artist->id]], '2027-01-07T15:00')->assertCreated();
    }

    public function test_cancelling_keeps_a_fee_returns_a_part_and_leaves_the_rest_with_the_customer(): void
    {
        $file = $this->booked();
        $this->pay($file['id'], 1000000);
        $desk = $this->member($this->salon, 'reception');
        $data = ['uuid' => (string) Str::uuid(), 'reason' => 'The wedding was put off', 'keep' => 300000, 'return' => 500000, 'method' => 'cash'];
        $this->act($file['id'], 'cancel', $data, $desk)->assertStatus(403);
        $this->act($file['id'], 'cancel', ['keep' => 600000] + $data)->assertStatus(422)->assertJsonPath('error.code', 'TOO_MUCH');
        $this->act($file['id'], 'cancel', $data)->assertOk()->assertJsonPath('file.status', 'cancelled')->assertJsonPath('file.money.held', 0)->assertJsonPath('file.money.remaining', 0);
        $this->act($file['id'], 'cancel', $data)->assertOk();
        $this->assertSame(['advances' => -200000, 'cash' => 500000, 'other_income' => -300000], $this->accounts());
        Tenant::for($this->salon, function (): void {
            $this->assertSame(200000, Customer::first()->advance());
            $this->assertSame(['cancelled'], Booking::pluck('status')->unique()->all());
            $this->assertSame('fee', Bill::first()->items[0]->kind);
        });
        $this->by($this->owner, 'GET', 'day')->assertJsonPath('income.other', 300000)->assertJsonPath('income.net', 300000);
        // A quotation without money can be closed by the counter.
        $quote = $this->make([$this->event('wedding', '2027-03-08T14:00', 1500000)])->json('file.id');
        $this->act($quote, 'cancel', ['uuid' => (string) Str::uuid(), 'reason' => 'too dear'], $desk)->assertOk();
    }

    public function test_reception_cannot_give_a_bigger_discount_than_allowed(): void
    {
        $desk = $this->member($this->salon, 'reception');
        $this->make([$this->event('wedding', '2027-01-08T14:00', 1200000)], by: $desk)->assertStatus(403)->assertJsonPath('error.code', 'DISCOUNT_LIMIT');
        // A package has its own price, so selling at it gives nothing away.
        $package = $this->by($this->owner, 'POST', 'packages', ['name' => 'Gold', 'is_active' => true, 'items' => [['event' => 'wedding', 'service_id' => $this->makeup->id, 'price' => 1200000]]])->assertOk()->json('id');
        $file = $this->make([$this->event('wedding', '2027-01-08T14:00', 1200000)], ['package_id' => $package], $desk)->assertCreated()->json('file');
        $this->by($this->owner, 'PUT', "bridal/{$file['id']}", ['customer_id' => $file['customer']['id'], 'terms' => self::TERMS, 'package_id' => $package, 'discount' => 300000, 'events' => [$this->event('wedding', '2027-01-08T14:00', 1200000)]])->assertOk();
        // The owner gave that discount; reception may still change the note, but not add to it.
        $again = fn (int $discount) => $this->by($desk, 'PUT', "bridal/{$file['id']}", ['customer_id' => $file['customer']['id'], 'terms' => self::TERMS, 'package_id' => $package, 'discount' => $discount, 'note' => 'x', 'events' => [$this->event('wedding', '2027-01-08T14:00', 1200000)]]);
        $again(300000)->assertOk();
        $again(300001)->assertStatus(403);
        $this->make(more: ['dues' => [['day' => '2027-01-01', 'amount' => 1]]])->assertStatus(422)->assertJsonPath('error.code', 'DUES');
        $this->make(more: ['discount' => 2500001])->assertStatus(422)->assertJsonPath('error.code', 'DISCOUNT');
    }

    public function test_pictures_are_locked_on_disk_and_seen_only_by_who_may(): void
    {
        Storage::fake('local');
        $file = $this->booked();
        $key = Tenant::for($this->salon, fn () => $this->artist);
        $photo = $this->withHeaders(['X-Salon' => '1'])->by($this->owner, 'POST', "bridal/{$file['id']}/photos", ['file' => UploadedFile::fake()->image('look.jpg', 400, 300), 'note' => 'like this'])->assertCreated()->json('file.photos.0.uuid');
        $kept = Storage::disk('local')->allFiles('photos');
        $this->assertCount(1, $kept);
        $this->assertFalse(@getimagesizefromstring(Storage::disk('local')->get($kept[0])));
        $this->by($this->owner, 'GET', "photos/$photo")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->by($key, 'GET', "photos/$photo")->assertOk();
        $this->by($this->member($this->salon), 'GET', "photos/$photo")->assertNotFound();
        $this->by($this->member($this->salon(2), 'owner'), 'GET', "photos/$photo")->assertNotFound();
        $this->getJson("/api/photos/$photo")->assertStatus(401);
        $this->by($key, 'DELETE', "photos/$photo")->assertStatus(403);
        $this->by($this->owner, 'DELETE', "photos/$photo")->assertOk();
        $this->assertSame([], Storage::disk('local')->allFiles('photos'));

        $this->assertSame(0, Photo::withoutGlobalScopes()->count());

        // The package has room for one gigabyte.
        Tenant::for($this->salon, fn () => Photo::create(['uuid' => (string) Str::uuid(), 'customer_id' => $file['customer']['id'], 'kind' => 'idea', 'bytes' => 1024 ** 3, 'created_by' => $this->owner->id]));
        $this->withHeaders(['X-Salon' => '1'])->by($this->owner, 'POST', "bridal/{$file['id']}/photos", ['file' => UploadedFile::fake()->image('look.jpg', 400, 300)])->assertStatus(403)->assertJsonPath('error.code', 'STORAGE_FULL');
    }

    public function test_home_service_takes_the_way_there_and_back_and_no_chair(): void
    {
        $area = $this->by($this->owner, 'POST', 'areas', ['name' => 'Uttara', 'charge' => 80000, 'travel_min' => 60, 'is_active' => true])->assertOk()->json('id');
        $booking = $this->book($this->owner, [['service_id' => $this->makeup->id, 'member_id' => $this->artist->id]], '2026-12-24T14:00', ['home' => ['area_id' => $area, 'address' => 'House 7, Road 3, call 01799999999', 'contact' => 'Rina 01811111111']])
            ->assertCreated()->assertJsonPath('booking.visit.charge', 80000)->assertJsonPath('booking.visit.travel_min', 60)->assertJsonPath('booking.items.0.place_id', null)->json('booking');
        $short = $this->service($this->salon, ['work_min' => 30]);
        $try = fn (string $at) => $this->book($this->owner, [['service_id' => $short->id, 'member_id' => $this->artist->id]], "2026-12-24T$at");
        $try('13:00')->assertStatus(409);
        $try('16:30')->assertStatus(409);
        $try('12:30')->assertCreated();
        $try('17:00')->assertCreated();
        $this->assertStringNotContainsString('House 7', DB::table('home_visits')->value('address'));

        // Staff see where to go, never a number.
        $day = $this->by($this->artist, 'GET', 'my/day')->assertOk()->assertDontSee('01799999999')->assertDontSee('01811111111')->assertDontSee('01712345678');
        $mine = collect($day->json('items'))->firstWhere('visit', '!=', null)['visit'];
        $this->assertStringContainsString('House 7', $mine['address']);
        $check = fn (Member $who, string $kind) => $this->by($who, 'POST', "my/visits/{$mine['id']}", ['kind' => $kind]);
        $check($this->artist, 'back')->assertStatus(422)->assertJsonPath('error.code', 'NOT_THERE');
        $check($this->member($this->salon), 'arrived')->assertNotFound();
        $check($this->artist, 'arrived')->assertOk();
        $this->travel(150)->minutes();
        $check($this->artist, 'back')->assertOk();
        $this->by($this->artist, 'POST', "my/visits/{$mine['id']}", ['kind' => 'kit', 'kit' => [0 => true]])->assertOk();
        $this->by($this->owner, 'GET', 'visits')->assertJsonPath('bookings.0.visit.checks.0', ['member_id' => $this->artist->id, 'kind' => 'arrived', 'at' => '2026-12-24T12:00'])->assertJsonPath('bookings.0.visit.checks.1.kind', 'back')->assertJsonPath('bookings.0.visit.kit.0.done', true);
        $this->by($this->artist, 'GET', 'my/day?day=2026-12-24')->assertJsonPath('items.1.visit.back', '14:30');

        // The travel charge is on the bill, and not in anybody's share.
        $this->sell($this->owner, [['service_id' => $this->makeup->id, 'staff' => [['member_id' => $this->artist->id]]]], [['method' => 'cash', 'amount' => 1430000]], ['booking_id' => $booking['id'], 'discount' => 150000])
            ->assertCreated()->assertJsonPath('bill.total', 1430000)->assertJsonPath('bill.items.1.kind', 'travel')->assertJsonPath('bill.items.1.discount', 0)->assertJsonPath('bill.items.1.staff', []);
        $this->assertSame(['cash' => 1430000, 'discounts' => 150000, 'other_income' => -80000, 'service_income' => -1500000], $this->accounts());
    }

    public function test_an_event_at_home_and_what_the_artist_sees(): void
    {
        $area = Tenant::for($this->salon, fn () => Area::create(['name' => 'Gulshan', 'charge' => 100000, 'travel_min' => 45]));
        $file = $this->booked([$this->event('wedding', '2026-12-25T14:00', 1500000, ['at_home' => true, 'area_id' => $area->id, 'address' => 'Road 11', 'ready_at' => '2026-12-25T17:00']) + [],
            $this->event('reception', '2027-01-02T14:00', 1000000)]);
        $this->assertSame(2600000, $file['money']['total']);
        $this->assertSame(100000, $file['days'][0]['visit']['charge']);
        $check = $this->act($file['id'], 'checks', ['text' => 'Pack the jewellery', 'member_id' => $this->artist->id])->json('file.checks');
        $job = end($check)['id'];
        $this->travelTo(Carbon::parse('2026-12-25 10:00'));
        $this->by($this->artist, 'GET', 'my/day')->assertJsonPath('items.0.event.kind', 'wedding')->assertJsonPath('items.0.event.ready_at', '2026-12-25T17:00')->assertJsonPath('items.0.visit.address', 'Road 11')->assertJsonPath('jobs.0.text', 'Pack the jewellery')->assertDontSee('1500000');
        $this->by($this->member($this->salon), 'POST', "my/jobs/$job")->assertNotFound();
        $this->by($this->artist, 'POST', "my/jobs/$job")->assertOk();
        $this->by($this->artist, 'GET', "bridal/{$file['id']}")->assertStatus(403);
        $this->sell($this->owner, [['service_id' => $this->makeup->id]], [], ['booking_id' => $file['days'][0]['booking_id']])->assertCreated()->assertJsonPath('bill.total', 1600000)->assertJsonPath('bill.items.1.kind', 'travel');
    }

    public function test_a_package_without_bridal_can_read_and_finish_but_not_begin(): void
    {
        $file = $this->booked([$this->event('wedding', '2026-12-24T14:00', 1500000)]);
        Tenant::for($this->salon, fn () => $this->salon->update(['access' => ['plan' => 'starter', 'status' => 'active', 'entitlements' => ['max_staff' => 3, 'bridal' => false]]]));
        $this->make()->assertStatus(403)->assertJsonPath('error.code', 'NOT_IN_PACKAGE');
        $this->book($this->owner, [['service_id' => $this->makeup->id]], '2027-01-24T14:00', ['home' => ['address' => 'Road 11']])->assertStatus(403)->assertJsonPath('error.code', 'NOT_IN_PACKAGE');
        $this->by($this->owner, 'GET', 'boot')->assertJsonPath('bridal', false)->assertJsonPath('bridal_files', true);
        $this->pay($file['id'], 500000)->assertOk();
        // Another salon does not even find it.
        $other = $this->member($this->salon(2), 'owner');
        $this->by($other, 'GET', "bridal/{$file['id']}")->assertNotFound();
        $this->by($other, 'POST', "bridal/{$file['id']}/pay", ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => 1000])->assertNotFound();
        $this->assertSame(1, BridalFile::withoutGlobalScopes()->count());
    }
}
