<?php

namespace Tests\Feature;

use App\Console\Commands\Backup;
use App\Models\Bill;
use App\Models\Branch;
use App\Models\LedgerLine;
use App\Models\Member;
use App\Models\Notice;
use App\Models\Product;
use App\Models\PushSub;
use App\Models\Salon;
use App\Models\StockBatch;
use App\Support\Sheet;
use App\Support\Tenant;
use App\Support\Vault;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Minishlink\WebPush\VAPID;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

class BranchTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private Member $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salon = $this->salon(more: ['access' => ['plan' => 'business', 'status' => 'active', 'ends_at' => now()->addYear()->timestamp, 'entitlements' => ['max_staff' => null, 'max_branches' => 2]]]);
        $this->owner = $this->member($this->salon, 'owner');
    }

    private function second(): int
    {
        return $this->by($this->owner, 'POST', 'branches', ['name' => 'Uttara', 'address' => 'Sector 7', 'is_active' => true])->assertOk()->json('id');
    }

    /** @return array<string, mixed> */
    private function bill(Member $by, Member $worker, array $more = [], int $price = 100000): array
    {
        return $this->sell($by, [['service_id' => $this->service($this->salon, ['price' => $price])->id, 'staff' => [['member_id' => $worker->id]]]], [['method' => 'cash', 'amount' => $price - ($more['discount'] ?? 0)]], $more)->assertCreated()->json('bill');
    }

    public function test_each_branch_has_its_own_day_and_the_owner_goes_from_one_to_the_other(): void
    {
        $two = $this->second();
        $this->by($this->owner, 'POST', 'branches', ['name' => 'Third', 'is_active' => true])->assertStatus(403)->assertJsonPath('error.code', 'BRANCH_LIMIT');
        $worker = $this->member($this->salon);
        $other = $this->member($this->salon, 'staff', ['branch_id' => $two]);
        $desk = $this->member($this->salon, 'reception', ['branch_id' => $two]);
        $boss = $this->member($this->salon, 'manager', ['branch_id' => $two]);
        $bill = $this->bill($this->owner, $worker);

        $this->by($desk, 'GET', 'day')->assertOk()->assertJsonPath('received', 0);
        $this->assertSame([], $this->by($desk, 'GET', 'bills')->json('bills'));
        $seen = array_column($this->by($desk, 'GET', 'boot')->assertOk()->json('members'), 'id');
        $this->assertContains($other->id, $seen);
        $this->assertNotContains($worker->id, $seen);
        $this->assertSame([], $this->by($desk, 'GET', 'boot')->json('branches'));
        $this->by($boss, 'POST', "bills/{$bill['id']}/void", ['reason' => 'not my branch'])->assertStatus(404);
        $this->by($boss, 'POST', "branches/$two/enter")->assertStatus(403);

        $this->by($this->owner, 'POST', "branches/$two/enter")->assertOk();
        $this->by($this->owner, 'GET', 'boot')->assertJsonPath('branch.id', $two)->assertJsonCount(2, 'branches');
        $this->by($this->owner, 'GET', 'day')->assertJsonPath('received', 0);
        $this->by($this->owner, 'GET', 'profit?from=2026-12-24&to=2026-12-24')->assertJsonPath('sheet.sales', 0);
        $this->by($this->owner, 'GET', 'profit?from=2026-12-24&to=2026-12-24&all=1')->assertJsonPath('sheet.sales', 100000);
        // The other salon cannot enter it.
        $this->by($this->member($this->salon(2), 'owner'), 'POST', "branches/$two/enter")->assertStatus(404);

        $page = "/api/public/{$this->salon->slug}";
        $this->getJson("$page?branch=$two")->assertOk()->assertJsonPath('salon.address', 'Sector 7')->assertJsonPath('people.0.id', $other->id)->assertJsonCount(1, 'people');
    }

    public function test_people_go_to_another_branch_only_without_bookings_ahead(): void
    {
        $two = $this->second();
        $worker = $this->member($this->salon);
        $booking = $this->book($this->owner, [['service_id' => $this->service($this->salon)->id, 'member_id' => $worker->id]])->assertCreated()->json('booking.id');
        $this->by($this->owner, 'POST', "members/{$worker->id}/branch", ['branch_id' => $two])->assertStatus(409)->assertJsonPath('error.code', 'BOOKED');
        $this->by($this->owner, 'POST', "bookings/$booking/status", ['status' => 'cancelled'])->assertOk();
        $this->by($this->owner, 'POST', "members/{$worker->id}/branch", ['branch_id' => $two])->assertOk();
        $this->book($this->owner, [['service_id' => $this->service($this->salon)->id, 'member_id' => $worker->id]])->assertStatus(409);
        $this->by($this->owner, 'PUT', "branches/$two", ['name' => 'Uttara', 'is_active' => false])->assertStatus(409);
    }

    public function test_goods_go_to_another_branch_with_what_they_cost_and_when_they_expire(): void
    {
        $two = $this->second();
        $product = Tenant::for($this->salon, fn () => Product::create(['name' => 'Tube', 'price' => 0, 'purpose' => 'work', 'unit' => 'g', 'pack' => 100]));
        $this->by($this->owner, 'POST', "stock/{$product->id}/add", ['packs' => 5, 'cost' => 250000, 'expires_on' => '2027-06-30'])->assertCreated();
        $batch = Tenant::for($this->salon, fn () => StockBatch::first()->id);
        $data = ['uuid' => (string) Str::uuid(), 'branch_id' => $two, 'packs' => 2];
        $this->by($this->owner, 'POST', "batches/$batch/branch", ['packs' => 6] + $data)->assertStatus(422);
        $this->by($this->owner, 'POST', "batches/$batch/branch", $data)->assertCreated();
        $this->by($this->owner, 'POST', "batches/$batch/branch", $data)->assertCreated();       // the same request again
        $sums = Tenant::for($this->salon, fn () => LedgerLine::where('account', 'stock')->groupBy('branch_id')->orderBy('branch_id')->selectRaw('sum(amount) as total')->pluck('total')->map(fn ($n) => (int) $n)->all());
        $this->assertSame([150000, 100000], $sums);
        $this->assertSame(0, Tenant::for($this->salon, fn () => (int) LedgerLine::where('account', 'between')->sum('amount')));
        $this->assertSame('2027-06-30', Tenant::for($this->salon, fn () => StockBatch::where('branch_id', $two)->first()->expires_on->format('Y-m-d')));
        $this->by($this->owner, 'GET', 'branches/people')->assertOk()->assertJsonPath('moves.0.packs', 2);
    }

    public function test_the_owner_is_told_of_voids_and_large_discounts_of_others(): void
    {
        $worker = $this->member($this->salon);
        $boss = $this->member($this->salon, 'manager');
        $this->bill($boss, $worker, ['discount' => 10000]);
        $this->bill($this->owner, $worker, ['discount' => 90000]);                          // their own doing
        $this->assertSame(0, $this->told());
        $big = $this->bill($boss, $worker, ['discount' => 25000, 'discount_reason' => 'a friend']);
        $this->by($boss, 'POST', "bills/{$big['id']}/void", ['reason' => 'wrong customer'])->assertOk();
        $rows = $this->by($this->owner, 'GET', 'notices')->assertOk()->json('rows');
        $this->assertSame(['void', 'discount'], array_column($rows, 'kind'));
        $this->assertSame([25000, 100000, 'a friend'], [$rows[1]['data']['amount'], $rows[1]['data']['of'], $rows[1]['data']['reason']]);
        $this->by($this->owner, 'GET', 'boot')->assertJsonPath('alerts.notices', 2);
        $this->by($this->owner, 'POST', 'notices/read')->assertOk();
        $this->by($this->owner, 'GET', 'boot')->assertJsonPath('alerts.notices', 0);
        $this->by($boss, 'GET', 'notices')->assertStatus(403);
    }

    private function told(): int
    {
        return Tenant::for($this->salon, fn () => Notice::count());
    }

    public function test_a_notice_reaches_the_phone_sealed_and_a_phone_that_left_is_forgotten(): void
    {
        // What a browser makes when it says yes.
        $browser = VAPID::createVapidKeys();
        $keys = ['p256dh' => $browser['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')];
        $this->by($this->owner, 'POST', 'push', ['endpoint' => 'https://evil.example/fcm.googleapis.com/', 'keys' => $keys])->assertStatus(422)->assertJsonPath('error.code', 'BROWSER');
        $this->by($this->owner, 'POST', 'push', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => $keys])->assertCreated();
        $this->by($this->owner, 'POST', 'push', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/gone', 'keys' => $keys])->assertCreated();
        $post = new class implements ClientInterface
        {
            /** @var list<RequestInterface> */
            public array $sent = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->sent[] = $request;

                return new Response(str_ends_with((string) $request->getUri(), 'gone') ? 410 : 201);
            }
        };
        $this->app->instance('push.client', $post);
        config(['salon.push_in_tests' => true]);
        $this->by($this->member($this->salon, 'manager'), 'POST', "bills/{$this->bill($this->owner, $this->member($this->salon))['id']}/void", ['reason' => 'secret words'])->assertOk();
        $this->assertCount(2, $post->sent);
        $this->assertStringNotContainsString('secret', (string) $post->sent[0]->getBody());
        $this->assertStringStartsWith('vapid ', $post->sent[0]->getHeaderLine('Authorization'));
        $this->assertSame(1, Tenant::for($this->salon, fn () => PushSub::count()));
    }

    // ------------------------------------------------------------------ Excel and backups

    public function test_only_the_owner_takes_the_data_out(): void
    {
        $worker = $this->member($this->salon);
        $who = $this->customer($this->salon, ['name' => '=HYPERLINK("http://x")'])->id;
        $this->bill($this->owner, $worker, ['customer_id' => $who]);
        foreach (['manager', 'reception', 'staff'] as $role) {
            $this->by($this->member($this->salon, $role), 'GET', 'export/customers')->assertStatus(403);
        }
        $file = $this->by($this->owner, 'GET', 'export/customers')->assertOk()->baseResponse->getFile()->getPathname();
        $rows = Sheet::read($file);
        $this->assertSame(['=HYPERLINK("http://x")', '01712345678', '', '1', '1000.00'], array_slice($rows[1], 0, 5));
        $zip = new \ZipArchive;
        $zip->open($file);
        $this->assertStringNotContainsString('<f>', $zip->getFromName('xl/worksheets/sheet1.xml'));       // never a formula
        $zip->close();
        $this->by($this->owner, 'GET', 'export/all')->assertOk();
        $this->by($this->owner, 'GET', 'export/members')->assertStatus(404);
    }

    public function test_customers_services_and_products_come_in_from_excel(): void
    {
        $this->customer($this->salon);
        $file = function (array $head, array $rows): UploadedFile {
            $path = tempnam(sys_get_temp_dir(), 'in');
            Sheet::write($path, ['One' => [$head, $rows]]);

            return new UploadedFile($path, 'in.xlsx', null, null, true);
        };
        $people = fn () => $file(['নাম', 'মোবাইল', 'জন্মদিন'], [['Rina', 1812345678, '15-08'], ['Known', '01712345678', ''], ['Twice', '+8801812345678', ''], ['', '01911111111', ''], ['Bad', '12', ''], ['মিতু', '০১৯১১১১১১১২', 45000]]);
        $look = $this->by($this->owner, 'POST', 'import/customers', ['file' => $people()])->assertOk();
        $look->assertJsonPath('good', 2)->assertJsonPath('bad_count', 4)->assertJsonPath('saved', false)->assertJsonPath('bad.0.line', 3);
        $this->assertSame(1, DB::table('customers')->count());
        $this->by($this->owner, 'POST', 'import/customers', ['file' => $people(), 'save' => true])->assertOk()->assertJsonPath('saved', true);
        $this->assertSame(['01712345678' => null, '01812345678' => '08-15', '01911111112' => '03-15'], DB::table('customers')->orderBy('phone')->pluck('birthday', 'phone')->all());

        $this->by($this->owner, 'POST', 'import/services', ['file' => $file(['ক্যাটাগরি', 'সার্ভিস', 'মিনিট', 'দাম'], [['নতুন', 'লেয়ার কাট', 43, '1,200'], ['নতুন', 'Bad', 9999, 1]]), 'save' => true])->assertOk()->assertJsonPath('good', 1);
        $this->assertDatabaseHas('services', ['name' => 'লেয়ার কাট', 'work_min' => 45, 'price' => 120000]);
        $this->by($this->owner, 'POST', 'import/products', ['file' => $file(['পণ্য', 'স্টকে কত প্যাক', 'প্রতি প্যাকের কেনা দাম', 'মেয়াদ', 'দাম'], [['Serum', 3, 420, '2027-06-30', 650]]), 'save' => true])->assertOk();
        $this->assertDatabaseHas('products', ['name' => 'Serum', 'unit' => 'piece']);
        $this->assertSame(126000, Tenant::for($this->salon, fn () => (int) LedgerLine::where('account', 'stock')->sum('amount')));

        $csv = tempnam(sys_get_temp_dir(), 'in');
        file_put_contents($csv, "\xEF\xBB\xBFName;Phone\nKona;01612345678\n");
        $this->by($this->owner, 'POST', 'import/customers', ['file' => new UploadedFile($csv, 'in.csv', null, null, true), 'save' => true])->assertOk()->assertJsonPath('good', 1);
        file_put_contents($csv, 'no table at all');
        $this->by($this->owner, 'POST', 'import/customers', ['file' => new UploadedFile($csv, 'in.csv', null, null, true)])->assertStatus(422)->assertJsonPath('error.code', 'HEADING');
        $this->by($this->owner, 'GET', 'import/customers')->assertOk();
    }

    public function test_a_backup_is_sealed_and_comes_back_whole(): void
    {
        $this->bill($this->owner, $this->member($this->salon), ['customer_id' => $this->customer($this->salon)->id]);
        array_map(unlink(...), glob(Backup::folder().'/salon-2026-12-24-*.backup') ?: []);
        $this->artisan('salon:backup')->assertSuccessful();
        [$file] = glob(Backup::folder().'/salon-2026-12-24-*.backup');
        $this->assertStringNotContainsString('01712345678', file_get_contents($file));
        $this->artisan('salon:restore', ['file' => $file])->assertFailed();                 // there is data already

        $lines = iterator_to_array(Vault::read($file), false);
        $kept = collect($lines)->map(fn (string $l) => json_decode($l, true))->where('t', 'bills')->pluck('r.total')->all();
        $this->assertSame([100000], array_map(intval(...), $kept));
        $this->assertSame(Tenant::for($this->salon, fn () => LedgerLine::count()), collect($lines)->filter(fn (string $l) => str_starts_with($l, '{"t":"ledger"'))->count());

        // One byte is changed on the way.
        $broken = substr_replace(file_get_contents($file), 'x', 200, 1);
        file_put_contents("$file.broken", $broken);
        try {
            iterator_to_array(Vault::read("$file.broken"), false);
            $this->fail('a broken backup was read');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('damaged', $e->getMessage());
        } finally {
            unlink("$file.broken");
            unlink($file);
        }
        $this->assertSame(1, Tenant::for($this->salon, fn () => Bill::count()));
        $this->assertSame(1, Tenant::for($this->salon, fn () => Branch::count()));
    }
}
