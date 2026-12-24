<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Container;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\StockBatch;
use App\Models\StockMove;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Support\Audits;
use App\Support\Counter;
use App\Support\Split;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What is bought from whom, and what is still to be paid for it. */
class Purchasing
{
    public function __construct(private readonly Stock $stock) {}

    /** @param array<string, mixed> $in uuid, supplier_id, day, invoice, extra, note, items: [{product_id, packs, cost, code, expires_on}], paid: {method, amount, trx} */
    public function buy(array $in): Purchase
    {
        return DB::transaction(function () use ($in): Purchase {
            if ($same = Purchase::where('uuid', $in['uuid'])->first()) {
                return $same;
            }
            $products = Product::findMany(array_column($in['items'], 'product_id'))->keyBy('id');
            $costs = array_map(fn (array $i): int => $i['cost'], $in['items']);
            $extra = (int) ($in['extra'] ?? 0);
            $total = array_sum($costs) + $extra;
            if ($total < 0) {
                throw new Refused('DISCOUNT', 'ছাড় চালানের চেয়ে বেশি।', 'The discount is more than the invoice.');
            }
            $branch = Tenant::branch()->id;
            $purchase = Purchase::create(['uuid' => $in['uuid'], 'branch_id' => $branch, 'supplier_id' => $in['supplier_id'], 'number' => Counter::next('purchase'), 'day' => $in['day'], 'invoice' => $in['invoice'] ?? null, 'extra' => $extra, 'total' => $total, 'note' => $in['note'] ?? null,
                'status' => 'live', 'created_by' => Tenant::member()?->id]);
            Journal::post($branch, $in['day'], 'purchase', $purchase->id, ['stock' => $total, 'payables' => -$total]);
            // Transport and discount belong to the goods, or the cost of the work would be wrong.
            $shares = Split::by(abs($extra), array_sum($costs) > 0 ? $costs : array_fill(0, count($costs), 1));
            foreach ($in['items'] as $n => $item) {
                $product = $products[$item['product_id']];
                $this->stock->receive($product, $branch, 1000 * $product->pack * $item['packs'], $costs[$n] + ($extra <=> 0) * $shares[$n], $in['day'], ['purchase_id' => $purchase->id, 'code' => $item['code'] ?? null, 'expires_on' => $item['expires_on'] ?? null]);
            }
            if (($in['paid']['amount'] ?? 0) > 0) {
                $this->pay(Supplier::findOrFail($in['supplier_id']), ['uuid' => (string) Str::uuid(), 'day' => $in['day']] + $in['paid'], $purchase);
            }

            return $purchase;
        }, 4);
    }

    /** Only while nothing of it was sold, used or opened. Money that was paid stays with the supplier. */
    public function void(Purchase $purchase, string $reason): void
    {
        DB::transaction(function () use ($purchase, $reason): void {
            $purchase = Purchase::with('batches.product')->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($purchase->status === 'void') {
                return;
            }
            $batches = $purchase->batches->modelKeys();
            if (StockMove::whereIn('batch_id', $batches)->where('kind', '!=', 'in')->exists() || Container::whereIn('batch_id', $batches)->exists()) {
                throw new Refused('USED', 'এই চালানের পণ্য বিক্রি বা ব্যবহার হয়ে গেছে। পরিমাণ ঠিক করতে স্টক গুনে লিখুন।', 'Goods of this purchase were sold or used. Correct the quantity by counting the stock.', 409);
            }
            foreach (StockMove::whereIn('batch_id', $batches)->get() as $move) {
                StockMove::create(['branch_id' => $move->branch_id, 'product_id' => $move->product_id, 'batch_id' => $move->batch_id, 'qty' => -$move->qty, 'cost' => -$move->cost, 'kind' => 'void', 'ref_type' => 'purchase', 'ref_id' => $purchase->id, 'note' => Str::limit($reason, 190), 'created_by' => Tenant::member()?->id]);
            }
            Journal::post($purchase->branch_id, today()->format('Y-m-d'), 'purchase', $purchase->id, ['stock' => -$purchase->total, 'payables' => $purchase->total]);
            $purchase->update(['status' => 'void', 'void_reason' => $reason]);
            Audits::note('purchase.void', $purchase->supplier->name, ['number' => $purchase->number, 'total' => $purchase->total, 'reason' => $reason]);
        }, 4);
    }

    /** @param array{uuid: string, method: string, amount: int, trx?: ?string, note?: ?string, day?: string} $in */
    public function pay(Supplier $supplier, array $in, ?Purchase $purchase = null): SupplierPayment
    {
        return DB::transaction(function () use ($supplier, $in, $purchase): SupplierPayment {
            if ($same = SupplierPayment::where('uuid', $in['uuid'])->first()) {
                return $same;
            }
            $day = $in['day'] ?? today()->format('Y-m-d');
            $payment = SupplierPayment::create(['uuid' => $in['uuid'], 'branch_id' => Tenant::branch()->id, 'supplier_id' => $supplier->id, 'purchase_id' => $purchase?->id, 'method' => $in['method'], 'amount' => $in['amount'], 'trx' => $in['trx'] ?? null, 'note' => $in['note'] ?? null,
                'day' => $day, 'created_by' => Tenant::member()?->id]);
            Journal::post($payment->branch_id, $day, 'supplier', $payment->id, ['payables' => $in['amount'], $in['method'] === 'goods' ? 'stock' : $in['method'] => -$in['amount']]);

            return $payment;
        }, 4);
    }

    public function undo(SupplierPayment $payment, string $reason): void
    {
        DB::transaction(function () use ($payment, $reason): void {
            Supplier::whereKey($payment->supplier_id)->lockForUpdate()->first();
            if ($payment->undoes !== null || $payment->method === 'goods' || SupplierPayment::where('undoes', $payment->id)->exists()) {
                throw new Refused('UNDONE', 'এটি ফিরিয়ে নেওয়া যাবে না।', 'This cannot be taken back.', 409);
            }
            $day = today()->format('Y-m-d');
            $back = SupplierPayment::create(['uuid' => (string) Str::uuid(), 'undoes' => $payment->id, 'amount' => -$payment->amount, 'note' => Str::limit($reason, 190), 'day' => $day, 'created_by' => Tenant::member()?->id] + $payment->only('branch_id', 'supplier_id', 'purchase_id', 'method'));
            Journal::post($back->branch_id, $day, 'supplier', $back->id, ['payables' => -$payment->amount, $payment->method => $payment->amount]);
            Audits::note('supplier.undo', $payment->supplier->name, ['amount' => $payment->amount, 'reason' => $reason]);
        }, 4);
    }

    /** Goods that go back to whom they came from: worth what was paid for them. */
    public function giveBack(StockBatch $batch, int $qty, string $note): void
    {
        $supplier = $batch->purchase?->supplier ?? throw new Refused('NO_SUPPLIER', 'এই ব্যাচ কোনো সাপ্লায়ারের চালানে নেই।', 'This batch did not come with a purchase.');
        DB::transaction(function () use ($batch, $qty, $note, $supplier): void {
            $cost = $this->stock->waste($batch, null, $qty, 'supplier: '.$note, today()->format('Y-m-d'), false);
            $cost > 0 && $this->pay($supplier, ['uuid' => (string) Str::uuid(), 'method' => 'goods', 'amount' => $cost, 'note' => $batch->product->name.', '.$batch->product->amount($qty)], $batch->purchase);
        }, 4);
    }

    /** What the salon owes, by supplier. A minus is money they hold. @return array<int, int> */
    public static function owed(?int $supplier = null): array
    {
        $one = fn ($q) => $supplier ? $q->where('supplier_id', $supplier) : $q;
        $bought = $one(Purchase::where('status', 'live'))->groupBy('supplier_id')->selectRaw('supplier_id, sum(total) as total')->pluck('total', 'supplier_id');
        $paid = $one(SupplierPayment::query())->groupBy('supplier_id')->selectRaw('supplier_id, sum(amount) as total')->pluck('total', 'supplier_id');

        return $bought->keys()->merge($paid->keys())->unique()->mapWithKeys(fn (int $id): array => [$id => (int) ($bought[$id] ?? 0) - (int) ($paid[$id] ?? 0)])->all();
    }
}
