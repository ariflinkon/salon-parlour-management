<?php

namespace Tests\Feature;

use App\Models\BillItem;
use App\Models\Container;
use App\Models\LedgerLine;
use App\Models\Login;
use App\Models\Member;
use App\Models\Paper;
use App\Models\Product;
use App\Models\Salon;
use App\Models\StockBatch;
use App\Models\StockMove;
use App\Services\Stock;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private Member $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salon = $this->salon(more: ['access' => ['plan' => 'pro', 'status' => 'active', 'ends_at' => now()->addYear()->timestamp, 'entitlements' => ['max_staff' => 10, 'storage_gb' => 1]]]);
        $this->owner = $this->member($this->salon, 'owner');
    }

    /** @param array<string, mixed> $more */
    private function good(array $more = []): Product
    {
        return Tenant::for($this->salon, fn () => Product::create($more + ['name' => 'Colour', 'price' => 0, 'purpose' => 'work', 'unit' => 'g', 'pack' => 100]));
    }

    /** @param array<string, mixed> $more */
    private function add(Product $product, int $packs, int $cost, array $more = []): void
    {
        $this->by($this->owner, 'POST', "stock/{$product->id}/add", $more + ['packs' => $packs, 'cost' => $cost])->assertCreated();
    }

    private function supplier(): int
    {
        return $this->by($this->owner, 'POST', 'suppliers', ['name' => 'Beauty House', 'phone' => '01811111111', 'is_active' => true])->assertOk()->json('id');
    }

    /** @return array<string, int> what the ledger says, without what is zero */
    private function accounts(): array
    {
        return Tenant::for($this->salon, fn () => LedgerLine::groupBy('account')->selectRaw('account, sum(amount) as total')->pluck('total', 'account')->map(fn ($v) => (int) $v)->filter()->sortKeys()->all());
    }

    /** What the shelf is worth must always be what the ledger says. @return array{0: int, 1: int} quantity and worth */
    private function shelf(Product $product): array
    {
        $sum = Tenant::for($this->salon, fn () => $product->moves()->selectRaw('sum(qty) as qty, sum(cost) as cost')->toBase()->first());
        $all = Tenant::for($this->salon, fn () => (int) LedgerLine::where('account', 'stock')->whereIn('ref_type', ['stock', 'purchase', 'supplier'])->sum('amount'));
        $worth = (int) Tenant::for($this->salon, fn () => (int) StockMove::sum('cost'));
        $this->assertSame($worth, $all, 'the ledger and the shelf differ');

        return [(int) $sum->qty, (int) $sum->cost];
    }

    /** Acceptance test 4. */
    public function test_sixty_grams_of_a_tube_cost_three_hundred_and_forty_are_left(): void
    {
        $colour = $this->good();
        $this->add($colour, 1, 50000);
        $service = $this->service($this->salon);
        $this->by($this->owner, 'PUT', "services/{$service->id}/recipe", ['rows' => [['product_id' => $colour->id, 'qty' => 60000]]])->assertOk();
        $staff = $this->member($this->salon);
        $bill = $this->sell($this->owner, [['service_id' => $service->id, 'staff' => [['member_id' => $staff->id]]]], [['method' => 'cash', 'amount' => 50000]])->assertCreated();

        $this->assertSame([40000, 20000], $this->shelf($colour));
        $this->assertSame(['capital' => -50000, 'cash' => 50000, 'materials' => 30000, 'service_income' => -50000, 'stock' => 20000], $this->accounts());
        $this->by($this->owner, 'GET', 'stock/used?from=2026-12-24&to=2026-12-24')->assertJsonPath('products.0.cost', 30000)->assertJsonPath('services.0.income', 50000);
        $this->by($this->owner, 'GET', "stock/{$colour->id}")->assertJsonPath('sources.0.left', 40000)->assertJsonPath('sources.0.container.number', 1);

        // Void: the colour is back in the open tube.
        $this->by($this->owner, 'POST', 'bills/'.$bill->json('bill.id').'/void', ['reason' => 'wrong customer'])->assertOk();
        $this->assertSame([100000, 50000], $this->shelf($colour));
    }

    /** Acceptance test 7. */
    public function test_what_has_expired_is_neither_sold_nor_used(): void
    {
        $cream = $this->good(['name' => 'Cream', 'purpose' => 'both', 'unit' => 'piece', 'pack' => 1, 'price' => 30000]);
        $colour = $this->good();
        $this->add($cream, 3, 30000, ['expires_on' => '2026-12-23', 'code' => 'B-1']);
        $this->add($colour, 1, 50000, ['expires_on' => '2026-12-23']);
        $sell = fn (array $more = []) => $this->sell($this->owner, [['product_id' => $cream->id, 'qty' => 1]], [['method' => 'cash', 'amount' => 30000]], $more);
        $sell()->assertStatus(409)->assertJsonPath('error.code', 'EXPIRED');
        $this->by($this->owner, 'GET', 'boot')->assertJsonPath('products.1.name', 'Cream')->assertJsonPath('products.1.stock', 0)->assertJsonPath('products.1.expired', true);

        $service = $this->service($this->salon);
        $staff = $this->member($this->salon);
        $this->by($this->owner, 'PUT', "services/{$service->id}/recipe", ['rows' => [['product_id' => $colour->id, 'qty' => 60000]]])->assertOk();
        $this->by($this->owner, 'GET', 'boot')->assertJsonPath("stopped.{$service->id}", 'Colour')->assertJsonPath('alerts.stock', 2);
        $this->sell($this->owner, [['service_id' => $service->id, 'staff' => [['member_id' => $staff->id]]]], [['method' => 'cash', 'amount' => 50000]])->assertStatus(409)->assertJsonPath('error.code', 'EXPIRED');
        $this->assertSame([['capital' => -80000, 'stock' => 80000], 0], [$this->accounts(), Tenant::for($this->salon, fn () => BillItem::count())]);

        // A good batch is there too: that one goes, the old one stays until it is thrown away.
        $this->add($cream, 1, 12000, ['expires_on' => '2027-06-01']);
        $sell()->assertCreated();
        $this->assertSame([3000, 30000], $this->shelf($cream));
        $sell()->assertStatus(409);
        $this->by($this->owner, 'GET', 'stock')->assertJsonCount(2, 'watch')->assertJsonPath('watch.0.expired', true);
        $batch = Tenant::for($this->salon, fn () => StockBatch::where('code', 'B-1')->value('id'));
        $this->by($this->owner, 'POST', "batches/$batch/out", ['qty' => 4000, 'why' => 'expired'])->assertStatus(422)->assertJsonPath('error.code', 'TOO_MUCH');
        $this->by($this->owner, 'POST', "batches/$batch/out", ['qty' => 3000, 'why' => 'expired'])->assertOk();
        $this->assertSame(30000, $this->accounts()['stock_loss']);
        $this->by($this->owner, 'GET', 'inspection')->assertJsonPath('thrown.0.qty', 3000);
        // Today is still a good day.
        $this->add($cream, 1, 10000, ['expires_on' => '2026-12-24']);
        $sell()->assertCreated();
    }

    public function test_an_open_pack_is_good_only_so_many_days(): void
    {
        $colour = $this->good(['open_days' => 30]);
        $this->add($colour, 2, 100000, ['expires_on' => '2028-01-01']);
        $batch = Tenant::for($this->salon, fn () => StockBatch::value('id'));
        $this->by($this->owner, 'POST', "batches/$batch/open")->assertCreated()->assertJsonPath('container.use_by', '2027-01-23');
        $service = $this->service($this->salon);
        $this->by($this->owner, 'PUT', "services/{$service->id}/recipe", ['rows' => [['product_id' => $colour->id, 'qty' => 60000]]])->assertOk();
        $staff = $this->member($this->salon);
        $sell = fn () => $this->sell($this->owner, [['service_id' => $service->id, 'staff' => [['member_id' => $staff->id]]]], [['method' => 'cash', 'amount' => 50000]])->assertCreated();
        Carbon::setTestNow('2027-01-22 12:00:00');
        $sell();
        Carbon::setTestNow('2027-01-24 12:00:00');
        Tenant::for($this->salon, fn () => Login::query()->update(['expires_at' => now()->addDay()]));   // a login lives 30 days
        $sell();                                                  // the 40 g of the first are too old: the second is opened
        $left = Tenant::for($this->salon, fn () => Container::orderBy('id')->get()->map(fn (Container $c): int => Stock::left($c))->all());
        $this->assertSame([40000, 40000], $left);
        $this->assertSame([80000, 40000], $this->shelf($colour));
        $first = Tenant::for($this->salon, fn () => Container::orderBy('id')->value('id'));
        $this->by($this->owner, 'POST', "containers/$first/finish", ['thrown' => true])->assertOk();
        $this->assertSame([40000, 20000], $this->shelf($colour));
        $this->assertSame(20000, $this->accounts()['stock_loss']);
    }

    public function test_staff_weigh_what_they_took_and_say_why_it_was_more(): void
    {
        $colour = $this->good();
        $this->add($colour, 3, 150000);
        $service = $this->service($this->salon, ['price_by' => 'length']);
        [$staff, $other] = [$this->member($this->salon), $this->member($this->salon)];
        $this->by($this->owner, 'PUT', "services/{$service->id}/recipe", ['rows' => [['product_id' => $colour->id, 'qty' => 60000], ['product_id' => $colour->id, 'length' => 'long', 'qty' => 100000]]])->assertOk();
        $booking = $this->book($this->owner, [['service_id' => $service->id, 'member_id' => $staff->id, 'length' => 'long']])->assertCreated()->json('booking.id');
        $day = $this->by($staff, 'GET', 'my/day')->assertJsonPath('items.0.uses.0.planned', 100000);
        $this->assertStringNotContainsString('cost', $day->getContent());
        $item = $day->json('items.0.id');
        $rows = fn (int $used, ?string $why = null): array => ['rows' => [['product_id' => $colour->id, 'used' => $used, 'reason' => $why]]];
        $this->by($other, 'POST', "my/work/$item/uses", $rows(90000))->assertStatus(404);
        $this->by($staff, 'POST', "my/work/$item/uses", $rows(121000))->assertStatus(422)->assertJsonPath('error.code', 'OVERUSE');
        $this->by($staff, 'POST', "my/work/$item/uses", $rows(120000))->assertOk();
        $this->by($staff, 'POST', "my/work/$item/uses", $rows(140000, 'very thick hair'))->assertOk();
        $this->assertSame([160000, 80000], $this->shelf($colour));

        // The bill takes nothing twice, and a void leaves what was really used.
        $bill = $this->sell($this->owner, [['service_id' => $service->id, 'staff' => [['member_id' => $staff->id]]]], [['method' => 'cash', 'amount' => 50000]], ['booking_id' => $booking])->assertCreated()->json('bill');
        $this->assertSame([160000, 80000], $this->shelf($colour));
        $desk = $this->member($this->salon, 'reception');
        $this->assertArrayNotHasKey('cost', $this->by($desk, 'GET', "bills/{$bill['id']}")->assertJsonPath('bill.items.0.uses.0.used', 140000)->json('bill.items.0.uses.0'));
        $this->by($this->owner, 'GET', 'stock/used?from=2026-12-01&to=2026-12-31')->assertJsonPath('over.0.reason', 'very thick hair')->assertJsonPath('over.0.used', 140000);
        // Put right at the counter.
        $this->by($desk, 'POST', "bill-items/{$bill['items'][0]['id']}/uses", $rows(110000))->assertOk();
        $this->assertSame([190000, 95000], $this->shelf($colour));
        $this->by($this->owner, 'POST', "bills/{$bill['id']}/void", ['reason' => 'wrong price'])->assertOk();
        $this->assertSame([190000, 95000], $this->shelf($colour));
    }

    public function test_a_purchase_is_owed_until_it_is_paid(): void
    {
        [$colour, $serum, $supplier] = [$this->good(), $this->product($this->salon), $this->supplier()];
        $in = ['uuid' => (string) Str::uuid(), 'supplier_id' => $supplier, 'day' => '2026-12-23', 'extra' => 10000, 'items' => [['product_id' => $colour->id, 'packs' => 2, 'cost' => 100000, 'expires_on' => '2028-01-01'], ['product_id' => $serum->id, 'packs' => 10, 'cost' => 100000]], 'paid' => ['method' => 'cash', 'amount' => 60000]];
        $id = $this->by($this->owner, 'POST', 'purchases', $in)->assertCreated()->json('id');
        $this->assertSame($id, $this->by($this->owner, 'POST', 'purchases', $in)->json('id'));                          // sent twice, bought once
        $this->assertSame(['cash' => -60000, 'payables' => -150000, 'stock' => 210000], $this->accounts());
        $this->assertSame([200000, 105000], $this->shelf($colour));                                                    // with its part of the transport
        $this->by($this->owner, 'GET', 'suppliers')->assertJsonPath('suppliers.0.owed', 150000);
        $this->by($this->owner, 'POST', "suppliers/$supplier/pay", ['uuid' => (string) Str::uuid(), 'method' => 'bkash', 'amount' => 50000, 'trx' => 'T1'])->assertCreated();
        $payment = $this->by($this->owner, 'GET', "suppliers/$supplier")->assertJsonPath('supplier.owed', 100000)->json('payments.0.id');
        $this->by($this->owner, 'POST', "supplier-payments/$payment/undo", ['reason' => 'wrong supplier'])->assertOk();
        $this->by($this->owner, 'POST', "supplier-payments/$payment/undo", ['reason' => 'wrong supplier'])->assertStatus(409);

        // Two of the ten go back: ৳105 each.
        $batch = $this->by($this->owner, 'GET', "purchases/$id")->assertJsonPath('purchase.paid', 60000)->json('purchase.items.1.batch_id');
        $this->by($this->owner, 'POST', "batches/$batch/out", ['qty' => 2000, 'why' => 'supplier', 'note' => 'leaking'])->assertOk();
        $this->assertSame(['cash' => -60000, 'payables' => -129000, 'stock' => 189000], $this->accounts());
        $this->shelf($serum);
        $this->by($this->owner, 'POST', "purchases/$id/void", ['reason' => 'mistake'])->assertStatus(409);

        $id = $this->by($this->owner, 'POST', 'purchases', ['uuid' => (string) Str::uuid(), 'paid' => null] + $in)->json('id');
        $this->by($this->owner, 'POST', "purchases/$id/void", ['reason' => 'mistake'])->assertOk();
        $this->assertSame(['cash' => -60000, 'payables' => -129000, 'stock' => 189000], $this->accounts());
        $this->assertSame([200000, 105000], $this->shelf($colour));
    }

    public function test_what_was_sold_before_it_was_entered_is_settled_later(): void
    {
        $serum = $this->product($this->salon);
        $this->sell($this->owner, [['product_id' => $serum->id, 'qty' => 2]], [['method' => 'cash', 'amount' => 60000]])->assertCreated();
        $this->by($this->owner, 'GET', "stock/{$serum->id}")->assertJsonPath('missing', 2000);
        $this->add($serum, 5, 50000);
        $this->assertSame([3000, 30000], $this->shelf($serum));
        $this->assertSame(20000, $this->accounts()['cost_of_goods']);
        $this->by($this->owner, 'GET', "stock/{$serum->id}")->assertJsonPath('missing', 0);
        // Counted: one is missing, then two too many.
        $this->by($this->owner, 'POST', "stock/{$serum->id}/count", ['qty' => 2000, 'note' => 'counted'])->assertOk();
        $this->assertSame([[2000, 20000], 10000], [$this->shelf($serum), $this->accounts()['stock_diff']]);
        $this->by($this->owner, 'POST', "stock/{$serum->id}/count", ['qty' => 4000, 'note' => 'counted'])->assertOk();
        $this->assertSame([4000, 40000], $this->shelf($serum));
        $data = ['name' => 'Serum', 'price' => 30000, 'is_active' => true, 'purpose' => 'sale'];
        $this->by($this->owner, 'PUT', "products/{$serum->id}", $data + ['unit' => 'ml', 'pack' => 50])->assertStatus(409)->assertJsonPath('error.code', 'IN_USE');
        $this->by($this->owner, 'PUT', "products/{$serum->id}", $data + ['min_qty' => 5000])->assertOk();
        $this->by($this->owner, 'GET', 'stock')->assertJsonPath('products.0.low', true);
        // A bottle of 50 ml is sold whole.
        $oil = $this->good(['name' => 'Oil', 'purpose' => 'both', 'unit' => 'ml', 'pack' => 50, 'price' => 20000]);
        $this->add($oil, 2, 20000);
        $this->sell($this->owner, [['product_id' => $oil->id, 'qty' => 1]], [['method' => 'cash', 'amount' => 20000]])->assertCreated();
        $this->assertSame([50000, 10000], $this->shelf($oil));
    }

    public function test_jewellery_goes_out_once_a_day_and_the_deposit_is_not_income(): void
    {
        $desk = $this->member($this->salon, 'reception');
        $data = ['kind' => 'jewellery', 'name' => 'Necklace', 'price' => 200000, 'deposit' => 500000, 'value' => 2000000, 'is_active' => true];
        $this->by($desk, 'POST', 'rental-items', $data)->assertStatus(403);
        $item = $this->by($this->owner, 'POST', 'rental-items', $data)->assertOk()->json('id');
        $rent = fn (string $from, string $to) => $this->by($desk, 'POST', 'rentals', ['uuid' => (string) Str::uuid(), 'name' => 'Karima', 'phone' => '01712345678', 'from_day' => $from, 'to_day' => $to, 'deposit' => 500000, 'items' => [['rental_item_id' => $item, 'price' => 200000]]]);
        $id = $rent('2026-12-24', '2026-12-26')->assertCreated()->json('rental.id');
        $rent('2026-12-26', '2026-12-28')->assertStatus(409)->assertJsonPath('error.code', 'RENTED');
        $later = $rent('2026-12-27', '2026-12-28')->assertCreated()->json('rental.id');
        $this->by($desk, 'GET', 'rental-items?from=2026-12-25&to=2026-12-25')->assertJsonPath('items.0.taken', '2026-12-25');
        $this->by($desk, 'GET', 'rental-items?from=2026-12-29&to=2026-12-29')->assertJsonPath('items.0.taken', null);

        $this->by($desk, 'POST', "rentals/$id/out", ['payments' => [['method' => 'cash', 'amount' => 200000]], 'deposit' => ['method' => 'cash', 'amount' => 500000]])->assertOk()->assertJsonPath('rental.held', 500000);
        $this->assertSame(['cash' => 700000, 'other_income' => -200000, 'rental_deposits' => -500000], $this->accounts());
        $this->by($desk, 'POST', "rentals/$id/out")->assertStatus(409);
        $this->by($desk, 'PUT', "rentals/$id", ['from_day' => '2026-12-24', 'to_day' => '2026-12-27'])->assertStatus(409);
        $this->by($desk, 'POST', "rentals/$later/cancel")->assertOk();
        $this->by($desk, 'PUT', "rentals/$id", ['from_day' => '2026-12-24', 'to_day' => '2026-12-27'])->assertOk()->assertJsonPath('rental.to_day', '2026-12-27');
        $line = $this->by($desk, 'GET', "rentals/$id")->json('rental.lines.0.id');
        $this->by($desk, 'POST', "rentals/$id/back", ['lines' => [['id' => $line, 'state' => 'damaged', 'note' => 'stone missing']], 'charge' => 100000, 'method' => 'cash'])->assertOk()->assertJsonPath('rental.kept', 100000)->assertJsonPath('rental.held', 0);
        $this->assertSame(['cash' => 300000, 'other_income' => -300000], $this->accounts());
        $rent('2026-12-25', '2026-12-26')->assertCreated();                                                          // free again from tomorrow
        $this->by($desk, 'GET', 'day?day=2026-12-24')->assertJsonPath('more.0.amount', 100000);
    }

    public function test_more_damage_than_deposit_is_a_bill_that_is_due(): void
    {
        $item = $this->by($this->owner, 'POST', 'rental-items', ['kind' => 'dress', 'name' => 'Lehenga', 'price' => 0, 'deposit' => 100000, 'value' => 900000, 'is_active' => true])->json('id');
        $id = $this->by($this->owner, 'POST', 'rentals', ['uuid' => (string) Str::uuid(), 'name' => 'Karima', 'phone' => '01712345678', 'from_day' => '2026-12-24', 'to_day' => '2026-12-24', 'deposit' => 100000, 'items' => [['rental_item_id' => $item, 'price' => 0]]])->json('rental.id');
        $line = $this->by($this->owner, 'POST', "rentals/$id/out", ['deposit' => ['method' => 'bkash', 'amount' => 100000]])->assertOk()->json('rental.lines.0.id');
        $this->by($this->owner, 'POST', "rentals/$id/back", ['lines' => [['id' => $line, 'state' => 'lost']], 'charge' => 900000, 'method' => 'cash'])->assertOk();
        $this->assertSame(['bkash' => 100000, 'other_income' => -900000, 'receivable' => 800000], $this->accounts());
        $this->by($this->owner, 'GET', 'rental-items')->assertJsonPath('items.0.is_active', false);
    }

    public function test_papers_are_private_and_the_inspection_file_has_everything(): void
    {
        Storage::fake('local');
        [$colour, $supplier] = [$this->good(['importer' => 'Importer Ltd', 'approval' => 'BSTI-1']), $this->supplier()];
        $id = $this->by($this->owner, 'POST', 'purchases', ['uuid' => (string) Str::uuid(), 'supplier_id' => $supplier, 'day' => '2026-12-20', 'items' => [['product_id' => $colour->id, 'packs' => 1, 'cost' => 50000, 'code' => 'L7', 'expires_on' => '2027-01-10']]])->json('id');
        $this->by($this->owner, 'POST', "purchases/$id/receipt", ['file' => UploadedFile::fake()->image('receipt.jpg', 600, 800)])->assertCreated();
        $paper = $this->by($this->owner, 'POST', 'papers', ['kind' => 'trade', 'number' => 'TL-55', 'expires_on' => '2027-01-20', 'file' => UploadedFile::fake()->image('licence.jpg', 600, 800)])->assertOk()->json('id');
        $this->by($this->owner, 'GET', 'papers')->assertJsonCount(1, 'papers')->assertJsonPath('papers.0.days', 27)->assertJsonPath('papers.0.picture', true);
        $this->by($this->owner, 'GET', 'inspection')->assertJsonPath('papers.0.number', 'TL-55')->assertJsonPath('batches.0.code', 'L7')->assertJsonPath('products.0.importer', 'Importer Ltd')->assertJsonCount(1, 'purchases.0.papers')->assertJsonPath('purchases.0.supplier', 'Beauty House');

        $uuid = Tenant::for($this->salon, fn () => Paper::find($paper)->uuid);
        $this->by($this->owner, 'GET', "papers/$uuid/picture")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        foreach (Storage::disk('local')->allFiles() as $file) {
            $this->assertStringStartsNotWith("\xFF\xD8", Storage::disk('local')->get($file));
        }
        $theirs = $this->salon(2);
        $stranger = $this->member($theirs, 'owner');
        foreach ([['GET', "papers/$uuid/picture"], ['DELETE', "papers/$paper"], ['GET', "purchases/$id"], ['GET', "stock/{$colour->id}"], ['GET', "suppliers/$supplier"], ['POST', "stock/{$colour->id}/count"], ['POST', "suppliers/$supplier/pay"]] as [$method, $path]) {
            $this->by($stranger, $method, $path)->assertStatus(404);
        }
        $this->by($this->member($this->salon, 'reception'), 'GET', 'inspection')->assertStatus(403);
        $this->by($this->owner, 'DELETE', "papers/$paper")->assertOk();
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }
}
