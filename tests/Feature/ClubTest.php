<?php

namespace Tests\Feature;

use App\Models\GiftCard;
use App\Models\LedgerLine;
use App\Models\Member;
use App\Models\Pass;
use App\Models\Photo;
use App\Models\Salon;
use App\Services\Club;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ClubTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private Member $owner;

    private Member $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salon = $this->salon(more: ['access' => ['plan' => 'pro', 'status' => 'active', 'ends_at' => now()->addYear()->timestamp, 'entitlements' => ['max_staff' => 10, 'storage_gb' => 1]]]);
        $this->owner = $this->member($this->salon, 'owner');
        $this->worker = $this->member($this->salon);
    }

    /** @param array<string, mixed> $more */
    private function bill(array $more, ?Member $by = null): TestResponse
    {
        return $this->by($by ?? $this->owner, 'POST', 'bills', $more + ['uuid' => (string) Str::uuid(), 'payments' => []]);
    }

    /** @param array<string, mixed> $more @return array<string, mixed> */
    private function work(int $service, array $more = []): array
    {
        return $more + ['service_id' => $service, 'staff' => [['member_id' => $this->worker->id]]];
    }

    private function plan(array $more): int
    {
        return $this->by($this->owner, 'POST', 'plans', $more + ['is_active' => true])->assertOk()->json('id');
    }

    private function set(array $settings): void
    {
        $this->by($this->owner, 'PUT', 'settings', $settings)->assertOk();
    }

    /** @return array<string, int> what the ledger says, without what is zero */
    private function accounts(): array
    {
        return Tenant::for($this->salon, fn () => LedgerLine::groupBy('account')->selectRaw('account, sum(amount) as total')->pluck('total', 'account')->map(fn ($v) => (int) $v)->filter()->sortKeys()->all());
    }

    /** Five facials for ৳6,000, bought and paid by this customer. @return array{0: int, 1: int, 2: int} customer, service and the line of the package */
    private function five(): array
    {
        $facial = $this->service($this->salon, ['name' => 'Facial', 'price' => 150000]);
        $who = $this->customer($this->salon);
        $plan = $this->plan(['kind' => 'pass', 'name' => 'Five facials', 'price' => 600000, 'days' => 180, 'items' => [['service_id' => $facial->id, 'qty' => 5]]]);
        $this->bill(['customer_id' => $who->id, 'sell' => [['plan_id' => $plan]], 'payments' => [['method' => 'cash', 'amount' => 600000]]])->assertCreated();

        return [$who->id, $facial->id, $this->by($this->owner, 'GET', "customers/{$who->id}/wallet")->assertOk()->json('wallet.passes.0.items.0.id')];
    }

    /** Acceptance test 2. */
    public function test_one_of_five_facials_is_1200_of_income_and_4800_stays_a_debt(): void
    {
        [$who, $facial, $item] = $this->five();
        $this->assertSame(['cash' => 600000, 'passes' => -600000], $this->accounts());       // not a single taka of income yet

        $bill = $this->bill(['customer_id' => $who, 'items' => [$this->work($facial, ['pass_item_id' => $item])]])->assertCreated()->json('bill');
        $this->assertSame([120000, 0], [$bill['total'], $bill['due']]);
        $this->assertSame(['cash' => 600000, 'passes' => -480000, 'service_income' => -120000], $this->accounts());
        $wallet = $this->by($this->owner, 'GET', "customers/$who/wallet")->json('wallet.passes.0');
        $this->assertSame([480000, 4, 480000], [$wallet['left'], $wallet['items'][0]['left'], $wallet['items'][0]['worth']]);
        $this->by($this->owner, 'GET', 'club')->assertOk()->assertJsonPath('owed.pass', 480000);

        // The other four on one bill, and then there is nothing left.
        $this->bill(['customer_id' => $who, 'items' => array_fill(0, 4, $this->work($facial, ['pass_item_id' => $item]))])->assertCreated();
        $this->assertSame(['cash' => 600000, 'service_income' => -600000], $this->accounts());
        $this->bill(['customer_id' => $who, 'items' => [$this->work($facial, ['pass_item_id' => $item])]])->assertStatus(409)->assertJsonPath('error.code', 'PASS_EMPTY');
    }

    public function test_a_package_belongs_to_one_customer_one_service_and_its_days(): void
    {
        [$who, $facial, $item] = $this->five();
        $other = $this->customer($this->salon, ['phone' => '01799999999'])->id;
        $cut = $this->service($this->salon)->id;
        $this->bill(['customer_id' => $other, 'items' => [$this->work($facial, ['pass_item_id' => $item])]])->assertStatus(409)->assertJsonPath('error.code', 'PASS');
        $this->bill(['customer_id' => $who, 'items' => [$this->work($cut, ['pass_item_id' => $item])]])->assertStatus(409);
        $this->bill(['customer_id' => $who, 'discount' => 1000, 'items' => [$this->work($facial, ['pass_item_id' => $item])]])->assertStatus(422)->assertJsonPath('error.code', 'DISCOUNT');
        $this->bill(['sell' => [['plan_id' => Tenant::for($this->salon, fn () => Pass::first()->plan_id)]]])->assertStatus(422)->assertJsonPath('error.code', 'WHO');

        $this->on(Carbon::parse(self::NOW)->addDays(180));
        $this->bill(['customer_id' => $who, 'items' => [$this->work($facial, ['pass_item_id' => $item])]])->assertStatus(409);
        $this->artisan('salon:night')->assertSuccessful();
        $this->artisan('salon:night')->assertSuccessful();                                   // twice changes nothing
        $this->assertSame(['cash' => 600000, 'club_income' => -600000], $this->accounts());
    }

    public function test_voiding_gives_the_facial_back_and_a_used_package_cannot_be_voided(): void
    {
        [$who, $facial, $item] = $this->five();
        $use = $this->bill(['customer_id' => $who, 'items' => [$this->work($facial, ['pass_item_id' => $item])]])->json('bill.id');
        $sale = Tenant::for($this->salon, fn () => Pass::first()->bill_id);
        $this->by($this->owner, 'POST', "bills/$sale/void", ['reason' => 'mistake'])->assertStatus(409)->assertJsonPath('error.code', 'PASS_USED');
        $this->by($this->owner, 'POST', "bills/$use/void", ['reason' => 'mistake'])->assertOk();
        $this->assertSame(['cash' => 600000, 'passes' => -600000], $this->accounts());
        $this->by($this->owner, 'POST', "bills/$sale/void", ['reason' => 'mistake'])->assertOk();
        $this->assertSame([], $this->accounts());
        $this->by($this->owner, 'GET', "customers/$who/wallet")->assertJsonCount(0, 'wallet.passes');
    }

    public function test_a_package_is_given_back_by_the_owner_and_not_by_reception(): void
    {
        [$who, $facial, $item] = $this->five();
        $this->bill(['customer_id' => $who, 'items' => [$this->work($facial, ['pass_item_id' => $item])]])->assertCreated();
        $pass = Tenant::for($this->salon, fn () => Pass::first()->id);
        $data = ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => 450000, 'reason' => 'moved away'];
        $this->by($this->member($this->salon, 'reception'), 'POST', "passes/$pass/return", $data)->assertStatus(403);
        $this->by($this->owner, 'POST', "passes/$pass/return", ['amount' => 480001] + $data)->assertStatus(422);
        $this->by($this->owner, 'POST', "passes/$pass/return", $data)->assertOk();
        $this->by($this->owner, 'POST', "passes/$pass/return", $data)->assertOk();          // the same request again
        $this->assertSame(['cash' => 150000, 'club_income' => -30000, 'service_income' => -120000], $this->accounts());
    }

    public function test_a_membership_is_earned_day_by_day_and_gives_its_discount(): void
    {
        $cut = $this->service($this->salon, ['price' => 100000])->id;
        $who = $this->customer($this->salon)->id;
        $plan = $this->plan(['kind' => 'member', 'name' => 'Gold', 'price' => 300000, 'days' => 30, 'discount' => 1000]);
        $this->bill(['customer_id' => $who, 'sell' => [['plan_id' => $plan]], 'payments' => [['method' => 'bkash', 'amount' => 300000]]])->assertCreated();
        $this->assertSame(-300000, $this->accounts()['memberships']);

        // Reception may give at most a small discount, but a rule needs nobody's permission.
        $bill = $this->bill(['customer_id' => $who, 'items' => [$this->work($cut)], 'payments' => [['method' => 'cash', 'amount' => 90000]]], $this->member($this->salon, 'reception'))->assertCreated()->json('bill');
        $this->assertSame([90000, 'member', 10000], [$bill['total'], $bill['offers'][0]['kind'], $bill['offers'][0]['amount']]);
        // Without internet the counter took the full price, or knew of the membership and says so.
        $away = ['customer_id' => $who, 'items' => [$this->work($cut)], 'offline' => true];
        $this->bill($away + ['payments' => [['method' => 'cash', 'amount' => 100000]]])->assertCreated()->assertJsonPath('bill.total', 100000);
        $this->bill($away + ['member' => true, 'payments' => [['method' => 'cash', 'amount' => 90000]]])->assertCreated()->assertJsonPath('bill.total', 90000);

        $this->on(Carbon::parse(self::NOW)->addDays(10));
        $this->artisan('salon:night')->assertSuccessful();
        $this->assertSame([-200000, -100000], [$this->accounts()['memberships'], $this->accounts()['club_income']]);
        $this->on(Carbon::parse(self::NOW)->addDays(45));
        $this->artisan('salon:night')->assertSuccessful();
        $this->assertSame(-300000, $this->accounts()['club_income']);
        $this->assertArrayNotHasKey('memberships', $this->accounts());
        $this->bill(['customer_id' => $who, 'items' => [$this->work($cut)]])->assertCreated()->assertJsonPath('bill.total', 100000);
    }

    public function test_a_gift_card_is_a_debt_until_somebody_uses_it(): void
    {
        $cut = $this->service($this->salon, ['price' => 70000])->id;
        $sale = $this->bill(['sell' => [['gift' => 100000, 'to_name' => 'Mitu']], 'payments' => [['method' => 'cash', 'amount' => 100000]]])->assertCreated()->json('bill');
        $code = $sale['cards'][0]['code'];
        $this->assertSame(['cash' => 100000, 'gifts' => -100000], $this->accounts());
        $this->by($this->owner, 'GET', 'gift-card?code='.strtolower(substr($code, 0, 5)).'-'.substr($code, 5))->assertOk()->assertJsonPath('card.left', 100000);

        $this->bill(['items' => [$this->work($cut)], 'payments' => [['method' => 'gift', 'code' => $code, 'amount' => 70000]]])->assertCreated();
        $this->assertSame(['cash' => 100000, 'gifts' => -30000, 'service_income' => -70000], $this->accounts());
        $this->bill(['items' => [$this->work($cut)], 'payments' => [['method' => 'gift', 'code' => $code, 'amount' => 70000]]])->assertStatus(409)->assertJsonPath('error.code', 'CARD_LEFT');
        $this->by($this->owner, 'POST', "bills/{$sale['id']}/void", ['reason' => 'mistake'])->assertStatus(409)->assertJsonPath('error.code', 'CARD_USED');

        // Another salon does not find the card.
        $stranger = $this->member($this->salon(2), 'owner');
        $this->by($stranger, 'GET', "gift-card?code=$code")->assertStatus(404);

        $this->on(Carbon::parse(self::NOW)->addMonths(13));
        $this->artisan('salon:night')->assertSuccessful();
        $this->assertSame(-30000, $this->accounts()['club_income']);
        $this->assertSame('ended', Tenant::for($this->salon, fn () => GiftCard::first()->status));
    }

    public function test_points_are_earned_used_and_taken_back(): void
    {
        $this->set(['points' => ['on' => true, 'per' => 10000, 'refer' => 100, 'referred' => 50], 'topups' => [['from' => 500000, 'points' => 300]]]);
        $cut = $this->service($this->salon, ['price' => 100000])->id;
        $aunt = $this->customer($this->salon, ['name' => 'Aunt', 'phone' => '01799999999'])->id;
        $who = $this->customer($this->salon, ['referred_by' => $aunt])->id;
        $first = $this->bill(['customer_id' => $who, 'items' => [$this->work($cut)], 'payments' => [['method' => 'cash', 'amount' => 100000]]])->json('bill');
        $points = fn (int $id): int => $this->by($this->owner, 'GET', "customers/$id/wallet")->json('wallet.points');
        $this->assertSame([60, 100], [$points($who), $points($aunt)]);                       // 10 for ৳1,000 and 50 for coming

        $this->bill(['customer_id' => $who, 'items' => [$this->work($cut)], 'points' => 61])->assertStatus(409);
        $second = $this->bill(['customer_id' => $who, 'items' => [$this->work($cut)], 'points' => 60, 'payments' => [['method' => 'cash', 'amount' => 94000]]])->assertCreated()->json('bill');
        $this->assertSame([94000, 9], [$second['total'], $points($who)]);
        $this->by($this->owner, 'POST', "bills/{$second['id']}/void", ['reason' => 'mistake'])->assertOk();
        $this->assertSame(60, $points($who));
        $this->by($this->owner, 'POST', "bills/{$first['id']}/refund", ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'reason' => 'not happy', 'lines' => [['bill_item_id' => $first['items'][0]['id'], 'amount' => 50000]]])->assertOk();
        $this->assertSame(55, $points($who));

        $top = ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => 500000];
        $this->by($this->owner, 'POST', "customers/$who/topup", $top)->assertOk()->assertJsonPath('points', 355);
        $this->by($this->owner, 'POST', "customers/$who/topup", $top)->assertOk()->assertJsonPath('points', 355)->assertJsonPath('advance', 500000);
        $this->by($this->owner, 'POST', "customers/$who/return-advance", ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => 250000, 'reason' => 'wants it back'])->assertOk();
        $this->assertSame(205, $points($who));
    }

    public function test_offers_know_their_day_hour_and_customer_and_the_better_one_counts(): void
    {
        $cut = $this->service($this->salon, ['price' => 100000])->id;
        $born = $this->customer($this->salon, ['birthday' => '12-28'])->id;
        $other = $this->customer($this->salon, ['phone' => '01799999999', 'birthday' => '06-01'])->id;
        $offer = fn (array $more): int => $this->by($this->owner, 'POST', 'offers', $more + ['name' => 'Offer', 'who' => 'all', 'is_online' => false, 'is_active' => true])->assertOk()->json('id');
        $birthday = $offer(['percent' => 2000, 'who' => 'birthday']);
        $this->bill(['customer_id' => $born, 'items' => [$this->work($cut)], 'offer_id' => $birthday])->assertCreated()->assertJsonPath('bill.total', 80000);
        $this->bill(['customer_id' => $other, 'items' => [$this->work($cut)], 'offer_id' => $birthday])->assertStatus(422)->assertJsonPath('error.code', 'OFFER');

        $quiet = $offer(['percent' => 1000, 'weekdays' => [4], 'from_min' => 600, 'to_min' => 780]);      // Thursday, 10 to 1
        $this->bill(['customer_id' => $other, 'items' => [$this->work($cut)], 'offer_id' => $quiet])->assertCreated()->assertJsonPath('bill.total', 90000);
        $this->on('2026-12-24 13:00:00');
        $this->bill(['customer_id' => $other, 'items' => [$this->work($cut)], 'offer_id' => $quiet])->assertStatus(422);

        $eid = $offer(['amount' => 30000, 'min_total' => 100000, 'from_day' => '2026-12-20', 'to_day' => '2026-12-24']);
        $gold = $this->plan(['kind' => 'member', 'name' => 'Gold', 'price' => 100000, 'days' => 30, 'discount' => 1000]);
        $this->bill(['customer_id' => $other, 'sell' => [['plan_id' => $gold]]])->assertCreated();
        $bill = $this->bill(['customer_id' => $other, 'items' => [$this->work($cut)], 'offer_id' => $eid])->assertCreated()->json('bill');
        $this->assertSame([70000, 1, 'offer'], [$bill['total'], count($bill['offers']), $bill['offers'][0]['kind']]);
        $this->on('2026-12-25 13:00:00');
        $this->bill(['customer_id' => $other, 'items' => [$this->work($cut)], 'offer_id' => $eid])->assertStatus(422);
        $this->by($this->member($this->salon, 'reception'), 'POST', 'offers', ['name' => 'Mine'])->assertStatus(403);
    }

    public function test_vat_is_off_until_the_owner_turns_it_on(): void
    {
        $cut = $this->service($this->salon, ['price' => 100000])->id;
        $who = $this->customer($this->salon)->id;
        $this->bill(['customer_id' => $who, 'items' => [$this->work($cut)]])->assertCreated()->assertJsonPath('bill.vat', 0)->assertJsonPath('bill.total', 100000);
        $this->assertArrayNotHasKey('vat_payable', $this->accounts());

        $this->set(['vat' => ['on' => true, 'rate' => 1500, 'inside' => false, 'bin' => '000123']]);
        $bill = $this->bill(['customer_id' => $who, 'items' => [$this->work($cut)], 'discount' => 20000, 'payments' => [['method' => 'cash', 'amount' => 92000]]])->assertCreated()->json('bill');
        $this->assertSame([92000, 12000, 0], [$bill['total'], $bill['vat'], $bill['due']]);
        $this->assertSame(-12000, $this->accounts()['vat_payable']);
        $this->by($this->owner, 'POST', "bills/{$bill['id']}/refund", ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'reason' => 'not happy', 'lines' => [['bill_item_id' => $bill['items'][0]['id'], 'amount' => 46000]]])->assertOk();
        $this->assertSame([-6000, 40000], [$this->accounts()['vat_payable'], $this->accounts()['refunds']]);

        $this->set(['vat' => ['on' => true, 'rate' => 1500, 'inside' => true, 'bin' => null]]);
        $this->bill(['customer_id' => $who, 'items' => [$this->work($cut)]])->assertCreated()->assertJsonPath('bill.total', 100000)->assertJsonPath('bill.vat', 13043);
        $this->assertSame(0, array_sum($this->accounts()));
    }

    // ------------------------------------------------------------------ what is private

    /** Acceptance test 8, the part about pictures. */
    public function test_a_picture_is_public_only_with_consent_and_as_long_as_it_lasts(): void
    {
        Storage::fake('local');
        $who = $this->customer($this->salon)->id;
        $desk = $this->member($this->salon, 'reception');
        $file = fn (): UploadedFile => UploadedFile::fake()->image('face.jpg', 400, 300);
        $this->by($desk, 'POST', "customers/$who/photos", ['file' => $file(), 'kind' => 'after', 'consent' => 'record'])->assertStatus(422);
        $record = $this->by($desk, 'POST', "customers/$who/photos", ['file' => $file(), 'kind' => 'after', 'consent' => 'record', 'agreed' => true])->assertCreated()->json('photo.uuid');
        $promo = $this->by($desk, 'POST', "customers/$who/photos", ['file' => $file(), 'kind' => 'after', 'consent' => 'promo', 'agreed' => true])->assertCreated()->json('photo.uuid');
        $this->assertStringNotContainsString('JFIF', Storage::disk('local')->get("photos/{$this->salon->uuid}/$promo"));       // encrypted on the disk

        $page = "/api/public/{$this->salon->slug}";
        $shown = fn (): array => array_column($this->getJson($page)->assertOk()->json('gallery'), 'uuid');
        $this->by($desk, 'GET', 'gallery')->assertOk()->assertJsonCount(1, 'photos')->assertJsonPath('photos.0.uuid', $promo);
        $this->assertSame([], $shown());                                                    // allowed, but the salon has not chosen it
        $this->by($desk, 'PUT', "photos/$record", ['is_shown' => true])->assertStatus(403)->assertJsonPath('error.code', 'CONSENT');
        $this->by($desk, 'PUT', "photos/$promo", ['is_shown' => true])->assertOk();
        $this->assertSame([$promo], $shown());
        $this->get("$page/gallery/$promo")->assertOk();
        $this->get("$page/gallery/$record")->assertNotFound();

        $this->by($desk, 'PUT', "photos/$promo", ['consent' => 'record'])->assertOk()->assertJsonPath('photo.is_shown', false);
        $this->assertSame([], $shown());
        $this->get("$page/gallery/$promo")->assertNotFound();
        $this->by($this->worker, 'GET', "photos/$promo")->assertStatus(404);
        $this->by($this->worker, 'GET', 'gallery')->assertStatus(403);
        $this->by($this->member($this->salon(2), 'owner'), 'GET', "photos/$promo")->assertStatus(404);
        $this->by($desk, 'DELETE', "photos/$promo")->assertOk();
        Storage::disk('local')->assertMissing("photos/{$this->salon->uuid}/$promo");
        $this->assertSame(1, Tenant::for($this->salon, fn () => Photo::count()));
    }

    public function test_what_is_known_of_the_skin_is_encrypted_and_shown_only_to_whom_works_on_her(): void
    {
        $colour = $this->service($this->salon, ['name' => 'Colour', 'patch_test' => true]);
        $who = $this->customer($this->salon)->id;
        $desk = $this->member($this->salon, 'reception');
        $this->by($desk, 'PUT', "customers/$who/care", ['allergy' => 'PPD, call 01712345678', 'skin' => 'dry'])->assertOk();
        $this->by($desk, 'POST', "customers/$who/formulas", ['service_id' => $colour->id, 'day' => '2026-11-01', 'text' => '6.35 + 20 vol'])->assertCreated();
        $this->by($desk, 'POST', "customers/$who/tests", ['what' => 'Colour', 'day' => '2026-12-22', 'result' => 'ok', 'note' => 'nothing seen'])->assertOk();
        $raw = json_encode([DB::table('customers')->get(), DB::table('formulas')->get(), DB::table('patch_tests')->get()]);
        foreach (['PPD', 'dry', '6.35', 'nothing seen'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }

        $this->book($desk, [['service_id' => $colour->id, 'member_id' => $this->worker->id]], '2026-12-24T14:00', ['customer_id' => $who])->assertCreated();
        $booking = Tenant::for($this->salon, fn () => DB::table('bookings')->value('id'));
        $this->by($desk, 'GET', "bookings/$booking")->assertOk()->assertJsonPath('booking.allergy', 'PPD, call 01712345678')->assertJsonPath('booking.test', 'ok');
        $other = $this->member($this->salon);
        $mine = $this->by($this->worker, 'GET', 'my/day?day=2026-12-24')->assertOk();
        $this->assertStringContainsString('6.35 + 20 vol', $mine->getContent());
        $this->assertStringContainsString('PPD', $mine->getContent());
        $this->assertStringNotContainsString('01712345678', $mine->getContent());            // not even inside a note
        $this->assertStringNotContainsString('PPD', $this->by($other, 'GET', 'my/day?day=2026-12-24')->assertOk()->getContent());
        foreach (["customers/$who", "customers/$who/wallet", 'customers', 'comeback?kind=away', 'club'] as $path) {
            $this->by($this->worker, 'GET', $path)->assertStatus(403);
        }
    }

    public function test_who_has_not_come_for_long_and_for_whom_it_is_time_again(): void
    {
        $colour = $this->service($this->salon, ['name' => 'Colour', 'again_days' => 40])->id;
        $cut = $this->service($this->salon)->id;
        [$long, $soon, $quiet, $coming] = array_map(fn (int $n): int => $this->customer($this->salon, ['name' => "C$n", 'phone' => "0171234567$n", 'wants_offers' => $n !== 3, 'birthday' => $n === 1 ? '12-30' : null])->id, [1, 2, 3, 4]);
        foreach ([[$long, $cut, 70], [$soon, $colour, 39], [$quiet, $cut, 70], [$coming, $cut, 70]] as [$who, $service, $ago]) {
            $this->on(Carbon::parse(self::NOW)->subDays($ago));
            $this->bill(['customer_id' => $who, 'items' => [$this->work($service)]])->assertCreated();
        }
        $this->on(self::NOW);
        $this->book($this->owner, [['service_id' => $cut, 'member_id' => $this->worker->id]], '2026-12-26T14:00', ['customer_id' => $coming])->assertCreated();
        $list = fn (string $kind): array => $this->by($this->owner, 'GET', "comeback?kind=$kind")->assertOk()->json('rows');
        $this->assertSame([$long], array_column(array_column($list('away'), 'customer'), 'id'));
        $again = $list('again');
        $this->assertSame([$soon, 'Colour', '2026-12-25', null], [$again[0]['customer']['id'], $again[0]['service'], $again[0]['due_on'], $again[0]['asked_on']]);
        $this->assertCount(1, $again);
        $this->assertSame([$long], array_column(array_column($list('birthday'), 'customer'), 'id'));
        $this->by($this->owner, 'POST', 'comeback', ['kind' => 'again', 'customer_id' => $soon, 'service_id' => $colour])->assertCreated();
        $this->assertSame('2026-12-24', $list('again')[0]['asked_on']);
    }

    public function test_the_books_of_the_club_cannot_be_rewritten(): void
    {
        $this->five();
        $this->assertSame(['pass' => 'passes', 'member' => 'memberships', 'gift' => 'gifts'], Club::ACCOUNTS);
        foreach (['update pass_moves set amount = 0', 'delete from pass_moves'] as $sql) {
            try {
                DB::unprepared($sql);
                $this->fail('it was changed');
            } catch (\Throwable $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
    }
}
