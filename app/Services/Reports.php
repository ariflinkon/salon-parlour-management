<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Branch;
use App\Models\CommissionLine;
use App\Models\Expense;
use App\Models\ExpenseKind;
use App\Models\LedgerLine;
use App\Models\Member;
use App\Models\Place;
use App\Models\Product;
use App\Models\ProductUse;
use App\Models\Refund;
use App\Models\Service;
use App\Models\StockMove;
use App\Models\Transfer;
use App\Support\Split;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** What was earned and what it cost. The whole salon comes from the ledger; services, people, chairs and branches from the lines of the bills. */
class Reports
{
    /** Accounts whose sum is income or a deduction from it. */
    private const INCOME = ['service_income' => 'service', 'product_income' => 'product', 'other_income' => 'other', 'club_income' => 'club', 'discounts' => 'discount', 'refunds' => 'refund', 'vat_inside' => 'vat'];

    private const COSTS = ['cost_of_goods' => 'goods', 'materials' => 'materials', 'stock_loss' => 'waste', 'stock_diff' => 'counted', 'wages' => 'wages', 'expenses' => 'expenses', 'cash_diff' => 'cash'];

    /** Profit and loss. @return array{income: array<string, int>, costs: array<string, int>, kinds: list<array{id: ?int, name: string, name_en: ?string, amount: int}>, sales: int, cost: int, net: int} */
    public static function pnl(Carbon $from, Carbon $to, ?int $branch = null): array
    {
        $within = fn ($q) => $q->when($branch, fn ($q) => $q->where('branch_id', $branch))->whereDate('day', '>=', $from)->whereDate('day', '<=', $to);
        $sums = $within(LedgerLine::query())->whereIn('account', [...array_keys(self::INCOME), ...array_keys(self::COSTS)])->groupBy('account')->selectRaw('account, sum(amount) as total')->pluck('total', 'account')->map(fn ($n): int => (int) $n);
        [$income, $costs] = [[], []];
        foreach (self::INCOME as $account => $name) {
            $income[$name] = -($sums[$account] ?? 0);               // what goes off is a minus here
        }
        foreach (self::COSTS as $account => $name) {
            $costs[$name] = $sums[$account] ?? 0;
        }
        $names = ExpenseKind::get()->keyBy('id');
        $kinds = $within(Expense::query())->where('is_vat', false)->groupBy('expense_kind_id')->selectRaw('expense_kind_id, sum(amount) as total')->toBase()->get()->map(fn ($r): array => ['id' => (int) $r->expense_kind_id, 'name' => $names[$r->expense_kind_id]->name, 'name_en' => $names[$r->expense_kind_id]->name_en, 'amount' => (int) $r->total]);
        $fees = (int) $within(Transfer::query())->sum('fee');
        $fees && $kinds->push(['id' => null, 'name' => 'টাকা পাঠানোর খরচ', 'name_en' => 'Fees for moving money', 'amount' => $fees]);
        [$sales, $cost] = [array_sum($income), array_sum($costs)];

        return ['income' => $income, 'costs' => $costs, 'kinds' => $kinds->filter(fn (array $k): bool => $k['amount'] !== 0)->sortByDesc('amount')->values()->all(), 'sales' => $sales, 'cost' => $cost, 'net' => $sales - $cost];
    }

    /** What the salon has and owes at this moment. @return array{has: array<string, int>, owes: array<string, int>} */
    public static function standing(?int $branch = null): array
    {
        $sums = LedgerLine::when($branch, fn ($q) => $q->where('branch_id', $branch))->groupBy('account')->selectRaw('account, sum(amount) as total')->pluck('total', 'account')->map(fn ($n): int => (int) $n);
        $has = collect([...Journal::MONEY, 'receivable', 'stock', 'staff_advances'])->mapWithKeys(fn (string $a): array => [$a => $sums[$a] ?? 0]);
        $owes = collect(['payables', 'advances', 'passes', 'memberships', 'gifts', 'rental_deposits', 'wages_payable', 'tips_payable', 'vat_payable', 'partners'])->mapWithKeys(fn (string $a): array => [$a => -($sums[$a] ?? 0)]);

        return ['has' => $has->filter()->all(), 'owes' => $owes->filter()->all()];
    }

    /**
     * What each service, product, person, chair or branch brought after its own costs: materials or goods, and commission. Rent and
     * salaries are not shared out, since any way of doing that would be a guess.
     *
     * @return list<array<string, mixed>>
     */
    public static function by(string $what, Carbon $from, Carbon $to, ?int $branch = null): array
    {
        $rows = [];
        Bill::where('status', 'issued')->when($branch, fn ($q) => $q->where('branch_id', $branch))->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->select('id', 'branch_id')->chunkById(300, function (Collection $bills) use (&$rows, $what): void {
            $branches = $bills->pluck('branch_id', 'id');
            $items = BillItem::with('shares')->whereIn('bill_id', $bills->modelKeys())->whereIn('kind', ['service', 'product', 'travel', 'fee', 'rental'])->get();
            $ids = $items->modelKeys();
            $back = Refund::whereIn('bill_item_id', $ids)->groupBy('bill_item_id')->selectRaw('bill_item_id, sum(amount) as total')->pluck('total', 'bill_item_id');
            $earned = CommissionLine::whereIn('bill_item_id', $ids)->groupBy('bill_item_id', 'member_id')->selectRaw('bill_item_id, member_id, sum(amount) as total')->toBase()->get()->groupBy('bill_item_id');
            $used = ProductUse::whereIn('bill_item_id', $ids)->groupBy('bill_item_id')->selectRaw('bill_item_id, sum(cost) as total')->pluck('total', 'bill_item_id');
            $goods = StockMove::where('ref_type', 'bill')->whereIn('ref_id', $bills->modelKeys())->whereIn('kind', ['sale', 'return', 'void'])->groupBy('ref_id', 'product_id')->selectRaw('ref_id, product_id, sum(cost) as total')->toBase()->get()->mapWithKeys(fn ($r): array => ["{$r->ref_id}:{$r->product_id}" => -(int) $r->total]);
            foreach ($items as $item) {
                $worth = $item->worth();
                $gone = (int) ($back[$item->id] ?? 0);
                // Without the VAT: that never belonged to the salon.
                $sale = $item->total + $item->added - $item->vat;
                $sale -= $worth > 0 ? intdiv($sale * $gone, $worth) : 0;
                $key = "{$item->bill_id}:{$item->product_id}";
                $cost = $item->product_id ? (int) ($goods[$key] ?? 0) : (int) ($used[$item->id] ?? 0);
                $goods[$key] = 0;                                   // two lines of one product: the cost is counted once
                $lines = collect($earned[$item->id] ?? []);
                $commission = (int) $lines->sum('total');
                if ($what === 'member') {
                    if ($item->shares->isEmpty()) {
                        continue;
                    }
                    $shares = $item->shares->pluck('share', 'member_id')->all();
                    [$sales, $costs] = [Split::by($sale, $shares), Split::by(max(0, $cost), $shares)];
                    foreach (array_keys($shares + $lines->pluck('total', 'member_id')->all()) as $member) {
                        self::add($rows, $member, isset($shares[$member]) ? 1 : 0, $sales[$member] ?? 0, $costs[$member] ?? 0, (int) $lines->where('member_id', $member)->sum('total'));
                    }

                    continue;
                }
                $group = match ($what) {
                    'service' => $item->kind === 'service' ? $item->service_id : null,
                    'product' => $item->kind === 'product' ? $item->product_id : null,
                    'place' => $item->place_id,
                    'branch' => $branches[$item->bill_id],
                };
                $group && self::add($rows, $group, $item->qty, $sale, $cost, $commission);
            }
        });
        $names = match ($what) {
            'service' => Service::pluck('name', 'id'), 'product' => Product::pluck('name', 'id'), 'member' => Member::pluck('name', 'id'), 'place' => Place::pluck('name', 'id'), 'branch' => Branch::pluck('name', 'id'),
        };

        return collect($rows)->map(fn (array $row, int $id): array => ['id' => $id, 'name' => $names[$id] ?? '-', 'profit' => $row['sale'] - $row['cost'] - $row['commission']] + $row)->sortByDesc('profit')->values()->all();
    }

    /** @param array<int, array<string, int>> $rows */
    private static function add(array &$rows, int $id, int $count, int $sale, int $cost, int $commission): void
    {
        $rows[$id] ??= ['count' => 0, 'sale' => 0, 'cost' => 0, 'commission' => 0];
        $rows[$id]['count'] += $count;
        $rows[$id]['sale'] += $sale;
        $rows[$id]['cost'] += $cost;
        $rows[$id]['commission'] += $commission;
    }

    /** Sales and profit month by month. @return list<array{month: string, sales: int, cost: int, net: int}> */
    public static function months(int $count, ?int $branch = null): array
    {
        return array_map(function (int $back) use ($branch): array {
            $from = today()->startOfMonth()->subMonthsNoOverflow($back);
            $sheet = self::pnl($from, $from->copy()->endOfMonth(), $branch);

            return ['month' => $from->format('Y-m')] + array_intersect_key($sheet, ['sales' => 1, 'cost' => 1, 'net' => 1]);
        }, range($count - 1, 0));
    }
}
