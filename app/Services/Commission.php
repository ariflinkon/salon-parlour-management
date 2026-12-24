<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\CommissionLine;
use App\Models\CommissionRate;
use App\Models\Service;
use App\Support\Split;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the people who did the work earn by it. The commission is worked out once, with the rates of the day of the bill, and written
 * into a ledger that only grows: a refund, a void or work done again adds rows, so nothing that was true yesterday changes today.
 */
class Commission
{
    /** @var array<string, Collection<int, CommissionRate>> the rates that hold on a day */
    private array $rates = [];

    public function issue(Bill $bill): void
    {
        $basis = Tenant::salon()->setting('commission_on');
        foreach ($bill->items()->with('shares.member')->get() as $item) {
            foreach ($this->expected($item, $bill->day, $basis) as $member => $line) {
                $this->write($bill, $item->id, $member, 'bill', $bill->day->format('Y-m-d'), $line);
            }
        }
    }

    /** Goes down with what is given back, in the same proportion. @param int $before what the line was worth until now */
    public function refund(Bill $bill, BillItem $item, int $before, int $back, string $day): void
    {
        foreach ($this->standing($item->id) as $member => $now) {
            $less = fn (int $n): int => $before > 0 ? intdiv($n * ($before - $back), $before) - $n : 0;
            $this->write($bill, $item->id, $member, 'refund', $day, ['sale' => $less($now['sale']), 'base' => $less($now['base']), 'amount' => $less($now['amount'])] + $now);
        }
    }

    public function void(Bill $bill, string $day): void
    {
        foreach ($bill->items as $item) {
            foreach ($this->standing($item->id) as $member => $now) {
                $this->write($bill, $item->id, $member, 'void', $day, self::minus($now));
            }
        }
    }

    /** Somebody else had to do the work again: what it earned goes to them. */
    public function move(BillItem $item, int $to, string $day): bool
    {
        $now = $this->standing($item->id);
        if ($now === [] || array_keys($now) === [$to]) {
            return false;
        }
        foreach ($now as $member => $line) {
            $this->write($item->bill, $item->id, $member, 'redo', $day, self::minus($line));
        }
        $all = collect($now);
        $this->write($item->bill, $item->id, $to, 'redo', $day, ['sale' => $all->sum('sale'), 'base' => $all->sum('base'), 'amount' => $all->sum('amount'), 'percent' => null, 'flat' => null, 'basis' => $all->first()['basis']]);

        return true;
    }

    /** A rate that counts from a day in the past: the bills since then get the difference. @return int how many lines were added */
    public function again(Carbon $from): int
    {
        $this->rates = [];
        $added = 0;
        Bill::with('items.shares.member', 'refunds')->where('status', 'issued')->whereDate('day', '>=', $from)->chunkById(200, function (Collection $bills) use (&$added): void {
            $lines = CommissionLine::whereIn('bill_id', $bills->modelKeys())->get()->groupBy('bill_item_id');
            foreach ($bills as $bill) {
                foreach ($bill->items as $item) {
                    $old = $lines[$item->id] ?? collect();
                    if ($old->contains('kind', 'redo')) {
                        continue;                                   // was given to somebody by hand
                    }
                    $back = (int) $bill->refunds->where('bill_item_id', $item->id)->sum('amount');
                    // A bill keeps the choice "before or after the discount" of its day.
                    $expected = $this->expected($item, $bill->day, $old->first()->basis ?? Tenant::salon()->setting('commission_on'));
                    foreach ($expected as $member => $line) {
                        foreach (['sale', 'base', 'amount'] as $part) {
                            $line[$part] = $back > 0 && $item->total > 0 ? intdiv($line[$part] * ($item->worth() - $back), $item->worth()) : $line[$part];
                            $line[$part] -= (int) $old->where('member_id', $member)->sum($part);
                        }
                        $added += (int) $this->write($bill, $item->id, $member, 'rate', $bill->day->format('Y-m-d'), $line);
                    }
                }
            }
        });

        return $added;
    }

    /** @return array<int, array{sale: int, base: int, basis: string, percent: ?int, flat: ?int, amount: int}> by person */
    private function expected(BillItem $item, Carbon $day, string $basis): array
    {
        if (! in_array($item->kind, ['service', 'product'], true) || $item->shares->isEmpty()) {
            return [];
        }
        $shares = $item->shares->pluck('share', 'member_id')->all();
        $sales = Split::by($item->total, $shares);
        // Selling below the list is a discount too, so "before the discount" goes by the price of the list.
        $bases = $basis === 'gross' ? Split::by($item->qty * max($item->unit_price, $item->list_price ?? 0), $shares) : $sales;
        $lines = [];
        foreach ($shares as $member => $share) {
            $rate = $this->rate($item, $member, $day);
            $amount = match (true) {
                $rate?->percent !== null => Split::part($bases[$member], $rate->percent),
                $rate?->flat !== null => Split::part($rate->flat * $item->qty, $share),
                default => 0,
            };
            $lines[$member] = ['sale' => $sales[$member], 'base' => $bases[$member], 'basis' => $basis, 'percent' => $rate?->percent, 'flat' => $rate?->flat, 'amount' => $amount];
        }

        return $lines;
    }

    /** The rate made for this person goes before one for everybody, and one for this service before one for its kind. */
    private function rate(BillItem $item, int $member, Carbon $day): ?CommissionRate
    {
        $category = $item->service_id ? $this->category($item->service_id) : null;

        return $this->ofDay($day)
            ->filter(fn (CommissionRate $r): bool => $r->kind === $item->kind && in_array($r->member_id, [null, $member], true) && in_array($r->service_id, [null, $item->service_id], true)
                && in_array($r->product_id, [null, $item->product_id], true) && in_array($r->service_category_id, [null, $category], true) && ($r->percent !== null || $r->flat !== null))
            ->sortByDesc(fn (CommissionRate $r): int => 4 * (int) ($r->member_id !== null) + 2 * (int) ($r->service_id !== null || $r->product_id !== null) + (int) ($r->service_category_id !== null))->first();
    }

    /** The last word on each target until this day. @return Collection<int, CommissionRate> */
    public function ofDay(Carbon $day): Collection
    {
        return $this->rates[$day->format('Y-m-d')] ??= CommissionRate::whereDate('starts_on', '<=', $day)->orderBy('starts_on')->orderBy('id')->get()->keyBy(self::key(...))->values();
    }

    public static function key(CommissionRate $r): string
    {
        return implode(':', [$r->kind, $r->member_id ?? 0, $r->service_category_id ?? 0, $r->service_id ?? 0, $r->product_id ?? 0]);
    }

    /** @var array<int, int> */
    private array $categories = [];

    private function category(int $service): ?int
    {
        $this->categories = $this->categories ?: Service::pluck('service_category_id', 'id')->all();

        return $this->categories[$service] ?? null;
    }

    /** What a line of a bill has earned each person until now. @return array<int, array<string, mixed>> */
    private function standing(int $item): array
    {
        return CommissionLine::where('bill_item_id', $item)->orderBy('id')->get()->groupBy('member_id')
            ->map(fn (Collection $rows): array => ['sale' => (int) $rows->sum('sale'), 'base' => (int) $rows->sum('base'), 'amount' => (int) $rows->sum('amount'), 'percent' => $rows->last()->percent, 'flat' => $rows->last()->flat, 'basis' => $rows->last()->basis])
            ->filter(fn (array $one): bool => $one['sale'] !== 0 || $one['base'] !== 0 || $one['amount'] !== 0)->all();
    }

    /** @param array<string, mixed> $line @return array<string, mixed> */
    private static function minus(array $line): array
    {
        return ['sale' => -$line['sale'], 'base' => -$line['base'], 'amount' => -$line['amount']] + $line;
    }

    /** @param array<string, mixed> $line */
    private function write(Bill $bill, int $item, int $member, string $kind, string $day, array $line): bool
    {
        if ($line['sale'] === 0 && $line['base'] === 0 && $line['amount'] === 0) {
            return false;
        }
        CommissionLine::create(['branch_id' => $bill->branch_id, 'bill_id' => $bill->id, 'bill_item_id' => $item, 'member_id' => $member, 'kind' => $kind, 'day' => $day] + $line);

        return true;
    }
}
