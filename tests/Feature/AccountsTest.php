<?php

namespace Tests\Feature;

use App\Models\LedgerLine;
use App\Models\Member;
use App\Models\Place;
use App\Models\Product;
use App\Models\Salon;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AccountsTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private Member $owner;

    private Member $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salon = $this->salon();
        $this->owner = $this->member($this->salon, 'owner');
        $this->worker = $this->member($this->salon);
    }

    /** @param array<string, mixed> $data */
    private function send(string $path, array $data, ?Member $by = null): TestResponse
    {
        return $this->by($by ?? $this->owner, 'POST', $path, $data + ['uuid' => (string) Str::uuid()]);
    }

    /** @return array<string, int> */
    private function accounts(): array
    {
        $all = Tenant::for($this->salon, fn () => LedgerLine::groupBy('account')->selectRaw('account, sum(amount) as total')->pluck('total', 'account')->map(fn ($v) => (int) $v)->filter()->sortKeys()->all());
        $this->assertSame(0, array_sum($all));

        return $all;
    }

    private function kind(string $name): int
    {
        return collect($this->by($this->owner, 'GET', 'expenses')->assertOk()->json('kinds'))->firstWhere('name_en', $name)['id'];
    }

    /** One service of ৳1,000 paid in cash. @return array<string, mixed> */
    private function earn(int $amount = 100000, array $more = []): array
    {
        return $this->sell($this->owner, [['service_id' => $this->service($this->salon, ['price' => $amount])->id, 'staff' => [['member_id' => $this->worker->id]]]], [['method' => 'cash', 'amount' => $amount]], $more)->assertCreated()->json('bill');
    }

    public function test_the_first_count_is_the_opening_money_and_later_ones_show_what_is_missing(): void
    {
        $desk = $this->member($this->salon, 'reception');
        $this->send('cash/close', ['counted' => 200000], $desk)->assertCreated()->assertJsonPath('closing.is_first', true);
        $this->assertSame(['capital' => -200000, 'cash' => 200000], $this->accounts());

        $this->earn();
        $this->send('expenses', ['expense_kind_id' => $this->kind('Tea and snacks'), 'method' => 'cash', 'amount' => 15000], $desk)->assertCreated();
        $this->by($desk, 'GET', 'cash')->assertOk()->assertJsonPath('expected', 285000);
        $data = ['uuid' => (string) Str::uuid(), 'counted' => 280000, 'notes' => ['1000' => 2, '500' => 1, '100' => 3], 'taken' => 200000, 'taken_to' => 'bank'];
        $this->send('cash/close', $data, $desk)->assertCreated()->assertJsonPath('closing.diff', -5000);
        $this->send('cash/close', $data, $desk)->assertCreated();                           // the same request again
        $this->assertSame(['bank' => 200000, 'capital' => -200000, 'cash' => 80000, 'cash_diff' => 5000, 'expenses' => 15000, 'service_income' => -100000], $this->accounts());
        $this->send('cash/close', ['counted' => 10000, 'taken' => 10001, 'taken_to' => 'bank'], $desk)->assertStatus(422);
        $this->by($this->worker, 'GET', 'cash')->assertStatus(403);
    }

    public function test_reception_writes_only_small_cash_and_a_wrong_expense_is_undone(): void
    {
        $desk = $this->member($this->salon, 'reception');
        $tea = $this->kind('Tea and snacks');
        $this->send('expenses', ['expense_kind_id' => $tea, 'method' => 'bank', 'amount' => 15000], $desk)->assertStatus(403);
        $this->by($desk, 'GET', 'expenses')->assertStatus(403);
        $id = $this->send('expenses', ['expense_kind_id' => $tea, 'method' => 'cash', 'amount' => 15000], $desk)->assertCreated()->json('id');
        $this->send("expenses/$id/undo", ['reason' => 'typed twice'])->assertOk();
        $this->send("expenses/$id/undo", ['reason' => 'typed twice'])->assertStatus(409);
        $this->assertSame([], $this->accounts());
        $this->send('expenses', ['method' => 'cash', 'amount' => 15000])->assertStatus(422);
    }

    public function test_the_rent_is_paid_once_a_month(): void
    {
        $plan = $this->by($this->owner, 'POST', 'expense-plans', ['name' => 'Shop rent', 'expense_kind_id' => $this->kind('Rent'), 'amount' => 2500000, 'due_day' => 5, 'is_active' => true])->assertOk()->json('id');
        $this->send('expenses', ['expense_plan_id' => $plan, 'method' => 'bank', 'amount' => 2500000])->assertCreated();
        $this->send('expenses', ['expense_plan_id' => $plan, 'method' => 'bank', 'amount' => 2500000])->assertStatus(409)->assertJsonPath('error.code', 'PAID');
        $this->send('expenses', ['expense_plan_id' => $plan, 'method' => 'bank', 'amount' => 2500000, 'month' => '2027-01'])->assertCreated();
        $this->by($this->owner, 'GET', 'expenses')->assertJsonPath('plans.0.paid', 2500000)->assertJsonPath('total', 5000000);
    }

    public function test_a_cheque_is_money_only_when_the_bank_has_cleared_it(): void
    {
        $supplier = $this->by($this->owner, 'POST', 'suppliers', ['name' => 'Beauty House', 'is_active' => true])->json('id');
        $who = $this->customer($this->salon)->id;
        $bill = $this->earnDue($who, 100000);
        $this->send('cheques', ['way' => 'out', 'number' => '1', 'amount' => 50000, 'due_on' => '2027-01-05'])->assertStatus(422);
        $out = $this->send('cheques', ['way' => 'out', 'supplier_id' => $supplier, 'number' => '0012', 'amount' => 50000, 'due_on' => '2027-01-05'])->assertCreated()->json('id');
        $in = $this->send('cheques', ['way' => 'in', 'customer_id' => $who, 'number' => '991', 'amount' => 130000, 'due_on' => '2026-12-24'])->assertCreated()->json('id');
        $rent = $this->send('cheques', ['way' => 'out', 'expense_kind_id' => $this->kind('Rent'), 'to_name' => 'Landlord', 'number' => '0013', 'amount' => 70000, 'due_on' => '2026-12-24'])->json('id');
        $this->assertSame(['receivable' => 100000, 'service_income' => -100000], $this->accounts());

        $this->send("cheques/$in", ['status' => 'cleared'])->assertOk();
        $this->send("cheques/$in", ['status' => 'cleared'])->assertStatus(409);
        $this->send("cheques/$rent", ['status' => 'cleared'])->assertOk();
        $this->send("cheques/$out", ['status' => 'bounced'])->assertOk();
        $this->assertSame(['advances' => -30000, 'bank' => 60000, 'expenses' => 70000, 'service_income' => -100000], $this->accounts());
        $this->by($this->owner, 'GET', "bills/$bill")->assertJsonPath('bill.due', 0);
    }

    private function earnDue(int $who, int $amount): int
    {
        return $this->sell($this->owner, [['service_id' => $this->service($this->salon, ['price' => $amount])->id, 'staff' => [['member_id' => $this->worker->id]]]], [], ['customer_id' => $who])->assertCreated()->json('bill.id');
    }

    public function test_partners_put_in_take_out_and_share_the_profit_of_a_month_once(): void
    {
        $a = $this->by($this->owner, 'POST', 'partners', ['name' => 'Rina', 'share' => 6000, 'is_active' => true])->assertOk()->json('id');
        $this->by($this->owner, 'POST', 'partners', ['name' => 'Too much', 'share' => 4001, 'is_active' => true])->assertStatus(422);
        $b = $this->by($this->owner, 'POST', 'partners', ['name' => 'Salma', 'share' => 4000, 'is_active' => true])->json('id');
        $this->send("partners/$a/money", ['kind' => 'in', 'method' => 'bank', 'amount' => 1000000])->assertCreated();
        $this->send("partners/$b/money", ['kind' => 'out', 'method' => 'bank', 'amount' => 50000])->assertCreated();
        $this->earn(100001);
        $this->send('expenses', ['expense_kind_id' => $this->kind('Rent'), 'method' => 'cash', 'amount' => 30000])->assertCreated();
        $this->send('profit-shares', ['month' => '2026-12'])->assertStatus(422)->assertJsonPath('error.code', 'NOT_OVER');

        $this->on(Carbon::parse('2027-01-02 12:00:00'));
        $share = $this->send('profit-shares', ['month' => '2026-12'])->assertCreated()->json('id');
        $this->send('profit-shares', ['month' => '2026-12'])->assertStatus(409);
        $rows = $this->by($this->owner, 'GET', 'partners')->assertOk()->json('partners');
        $this->assertSame([42001, 28000], array_column($rows, 'profit'));                   // together exactly ৳700.01
        $this->assertSame([1042001, -22000], array_column($rows, 'balance'));
        // To share is not to earn less: the profit of the month stays what it was.
        $this->by($this->owner, 'GET', 'profit?from=2026-12-01&to=2026-12-31')->assertJsonPath('sheet.net', 70001);
        $this->by($this->owner, 'GET', 'profit?from=2027-01-01&to=2027-01-31')->assertJsonPath('sheet.net', 0);

        $this->send("profit-shares/$share/undo", ['reason' => 'a bill was missing'])->assertOk();
        $this->assertSame([0, 0], array_column($this->by($this->owner, 'GET', 'partners')->json('partners'), 'profit'));
        $this->send('profit-shares', ['month' => '2026-12'])->assertCreated();
        $this->accounts();
        $this->by($this->member($this->salon, 'manager'), 'GET', 'partners')->assertStatus(403);
    }

    public function test_the_profit_of_services_people_and_chairs_after_their_own_costs(): void
    {
        $this->by($this->owner, 'POST', 'pay/rates', ['kind' => 'service', 'percent' => 1000, 'starts_on' => '2026-12-01'])->assertSuccessful();
        $colour = $this->service($this->salon, ['name' => 'Colour', 'price' => 200000]);
        $tube = Tenant::for($this->salon, fn () => Product::create(['name' => 'Tube', 'price' => 0, 'purpose' => 'work', 'unit' => 'g', 'pack' => 100]));
        $this->by($this->owner, 'POST', "stock/{$tube->id}/add", ['packs' => 1, 'cost' => 50000])->assertCreated();
        $this->by($this->owner, 'PUT', "services/{$colour->id}/recipe", ['rows' => [['product_id' => $tube->id, 'length' => null, 'qty' => 60000]]])->assertOk();
        $serum = $this->product($this->salon, 90000);
        $this->by($this->owner, 'POST', "stock/{$serum->id}/add", ['packs' => 2, 'cost' => 40000])->assertCreated();

        $booking = $this->book($this->owner, [['service_id' => $colour->id, 'member_id' => $this->worker->id]])->assertCreated()->json('booking');
        $this->sell($this->owner, [['service_id' => $colour->id, 'staff' => [['member_id' => $this->worker->id]]], ['product_id' => $serum->id, 'qty' => 1]], [['method' => 'cash', 'amount' => 290000]], ['booking_id' => $booking['id']])->assertCreated();

        $by = fn (string $what): array => $this->by($this->owner, 'GET', "profit/by?what=$what&from=2026-12-24&to=2026-12-24")->assertOk()->json('rows');
        $facts = fn (array $r): array => [$r['name'], $r['sale'], $r['cost'], $r['commission'], $r['profit']];
        $this->assertSame(['Colour', 200000, 30000, 20000, 150000], $facts($by('service')[0]));
        $this->assertSame(['Serum', 90000, 20000, 0, 70000], $facts($by('product')[0]));
        $this->assertSame(150000, $by('member')[0]['profit']);
        $this->assertSame(Tenant::for($this->salon, fn () => Place::where('kind', 'chair')->first()->name), $by('place')[0]['name']);
        $this->assertSame(1, count($by('branch')));

        // Wages are not the business of a manager, and so neither is the profit.
        $this->by($this->member($this->salon, 'manager'), 'GET', 'profit?from=2026-12-01&to=2026-12-31')->assertStatus(403);
    }

    public function test_money_changes_its_place_and_vat_is_handed_over(): void
    {
        $this->by($this->owner, 'PUT', 'settings', ['vat' => ['on' => true, 'rate' => 500, 'inside' => false, 'bin' => null]])->assertOk();
        $service = $this->service($this->salon, ['price' => 100000])->id;
        $this->sell($this->owner, [['service_id' => $service, 'staff' => [['member_id' => $this->worker->id]]]], [['method' => 'bkash', 'amount' => 105000]])->assertCreated();
        $this->send('transfers', ['from' => 'bkash', 'to' => 'cash', 'amount' => 100000, 'fee' => 1850])->assertCreated();
        $this->send('expenses', ['is_vat' => true, 'method' => 'cash', 'amount' => 5000])->assertCreated();
        $this->assertSame(['bkash' => 3150, 'cash' => 95000, 'expenses' => 1850, 'service_income' => -100000], $this->accounts());
        $this->by($this->owner, 'GET', 'profit?from=2026-12-01&to=2026-12-31')->assertJsonPath('sheet.net', 98150)->assertJsonPath('sheet.kinds.0.amount', 1850);
    }

    public function test_the_accounts_of_another_salon_do_not_exist(): void
    {
        $id = $this->send('expenses', ['expense_kind_id' => $this->kind('Rent'), 'method' => 'cash', 'amount' => 15000])->json('id');
        $kind = $this->kind('Rent');
        $stranger = $this->member($this->salon(2), 'owner');
        $this->send("expenses/$id/undo", ['reason' => 'not mine'], $stranger)->assertStatus(404);
        $this->send('expenses', ['expense_kind_id' => $kind, 'method' => 'cash', 'amount' => 15000], $stranger)->assertStatus(422);
        $this->by($stranger, 'GET', 'profit?from=2026-12-01&to=2026-12-31&all=1')->assertOk()->assertJsonPath('sheet.net', 0);
    }
}
