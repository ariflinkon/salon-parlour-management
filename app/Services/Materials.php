<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Product;
use App\Models\ProductUse;
use App\Models\RecipeItem;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What a service takes of the products on the shelf: as planned in its recipe, and as somebody weighed it. */
class Materials
{
    public function __construct(private readonly Stock $stock) {}

    /** @return Collection<int, int> product => thousandths of a unit, for this length of hair */
    public static function planned(int $service, ?string $length): Collection
    {
        return RecipeItem::where('service_id', $service)->whereIn('length', array_unique(['', (string) $length]))->orderBy('length')->get()->pluck('qty', 'product_id');
    }

    /** Written down when the work of a booking is done, before or after the bill. @param list<array{product_id: int, used: int, reason?: ?string}> $rows */
    public function forWork(BookingItem $item, array $rows): void
    {
        DB::transaction(fn () => $this->write(['booking_item_id' => $item->id], ['branch_id' => $item->booking->branch_id, 'service_id' => $item->service_id, 'member_id' => $item->member_id, 'bill_item_id' => ProductUse::where('booking_item_id', $item->id)->max('bill_item_id')], $item->length, $rows, today()->format('Y-m-d')), 4);
    }

    /** Put right on the bill. @param list<array{product_id: int, used: int, reason?: ?string}> $rows */
    public function forBillItem(BillItem $item, array $rows): void
    {
        if ($item->kind !== 'service' || $item->bill->status !== 'issued') {
            throw new Refused('VOID', 'শুধু চালু বিলের সার্ভিসে লেখা যায়।', 'Only for a service of a standing bill.');
        }
        DB::transaction(function () use ($item, $rows): void {
            $work = $item->bill->booking_id ? ProductUse::where('bill_item_id', $item->id)->max('booking_item_id') : null;
            $this->write(['bill_item_id' => $item->id], ['branch_id' => $item->bill->branch_id, 'service_id' => $item->service_id, 'member_id' => $item->shares()->orderBy('id')->value('member_id'), 'booking_item_id' => $work], null, $rows, today()->format('Y-m-d'));
        }, 4);
    }

    /**
     * With the bill every service has taken its products: as they were weighed, or else as the recipe says.
     *
     * @param  list<array{0: BillItem, 1: ?string, 2: ?int}>  $items  line, length of hair, who did it
     */
    public function forBill(Bill $bill, array $items, ?Booking $booking): void
    {
        $work = $booking ? $booking->items()->orderBy('starts_at')->orderBy('id')->get()->all() : [];
        foreach ($items as [$line, $length, $member]) {
            $mine = null;
            foreach ($work as $n => $one) {
                if ($one->service_id === $line->service_id) {
                    $mine = $one;
                    unset($work[$n]);
                    break;
                }
            }
            if ($mine && ProductUse::where('booking_item_id', $mine->id)->exists()) {
                ProductUse::where('booking_item_id', $mine->id)->update(['bill_item_id' => $line->id]);

                continue;
            }
            $rows = self::planned($line->service_id, $length ?: $mine?->length)->map(fn (int $qty, int $product): array => ['product_id' => $product, 'used' => $qty])->values()->all();
            $rows && $this->write(['bill_item_id' => $line->id], ['branch_id' => $bill->branch_id, 'service_id' => $line->service_id, 'member_id' => $member, 'booking_item_id' => $mine?->id, 'by_recipe' => true], $length ?: $mine?->length, $rows, $bill->day->format('Y-m-d'));
        }
    }

    /** The bill is void. What somebody weighed for a booking was really used and waits for the next bill; the rest goes back. */
    public function void(Bill $bill, string $day): void
    {
        foreach (ProductUse::with('product')->whereIn('bill_item_id', $bill->items->modelKeys())->get() as $use) {
            if ($use->booking_item_id && ! $use->by_recipe) {
                $use->update(['bill_item_id' => null]);
            } else {
                $use->used > 0 && $this->stock->putBack($use->product, $use->branch_id, $use->used, 'unuse', 'use', $use->id, $day);
                $use->delete();
            }
        }
    }

    /** @param array<string, int> $key @param array<string, mixed> $more @param list<array{product_id: int, used: int, reason?: ?string}> $rows */
    private function write(array $key, array $more, ?string $length, array $rows, string $day): void
    {
        $limit = 10000 + (int) Tenant::salon()->setting('overuse');
        $planned = self::planned($more['service_id'], $length);
        $products = Product::findMany(array_column($rows, 'product_id'))->keyBy('id');
        foreach ($rows as $row) {
            $product = $products[$row['product_id']] ?? throw new Refused('GONE', 'পণ্যটি আর নেই।', 'That product is no longer there.');
            if ($product->purpose === 'sale') {
                throw new Refused('NOT_FOR_WORK', "\"{$product->name}\" শুধু বিক্রির পণ্য।", "\"{$product->name}\" is only for sale.");
            }
            $use = ProductUse::where($key)->where('product_id', $product->id)->lockForUpdate()->first();
            $plan = $use->planned ?? (int) ($planned[$product->id] ?? 0);
            $reason = $row['reason'] ?? $use?->reason;
            if ($plan > 0 && $plan * $limit < $row['used'] * 10000 && blank($reason)) {
                throw new Refused('OVERUSE', "\"{$product->name}\" লাগার কথা {$product->amount($plan)}, লেখা হয়েছে {$product->amount($row['used'])}। কারণ লিখুন।",
                    "\"{$product->name}\" should take {$product->amount($plan, false)}, you wrote {$product->amount($row['used'], false)}. Say why.", 422, ['product_id' => $product->id]);
            }
            if ($use === null && $row['used'] === 0 && $plan === 0) {
                continue;
            }
            $use ??= ProductUse::create($key + $more + ['product_id' => $product->id, 'planned' => $plan, 'used' => 0, 'cost' => 0, 'day' => $day]);
            $more += ['by_recipe' => false];
            $change = $row['used'] - $use->used;
            $cost = match (true) {
                $change > 0 => $this->stock->take($product, $use->branch_id, $change, 'use', 'use', $use->id, $day),
                $change < 0 => -$this->stock->putBack($product, $use->branch_id, -$change, 'unuse', 'use', $use->id, $day),
                default => 0,
            };
            $use->update(['used' => $row['used'], 'cost' => $use->cost + $cost, 'reason' => $reason, 'by_recipe' => $more['by_recipe']]);
        }
    }
}
