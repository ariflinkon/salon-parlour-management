<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\StockBatch;
use App\Models\StockMove;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\Purchasing;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Suppliers, what was bought from them and what they are still to get. */
class SupplierController extends Controller
{
    private const MONEY = 'cash,bkash,nagad,rocket,card,bank';

    public function __construct(private readonly Purchasing $purchasing) {}

    public function index(): JsonResponse
    {
        $owed = Purchasing::owed();

        return response()->json(['suppliers' => Supplier::orderBy('name')->get()->map(fn (Supplier $s): array => self::one($s) + ['owed' => $owed[$s->id] ?? 0])]);
    }

    public function save(Request $request, ?Supplier $supplier = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'phone' => 'nullable|string|max:20', 'address' => 'nullable|string|max:200', 'note' => 'nullable|string|max:300', 'is_active' => 'required|boolean']);
        isset($data['phone']) && $data['phone'] = Phone::clean($data['phone']) ?? $data['phone'];
        $supplier?->exists ? $supplier->update($data) : $supplier = Supplier::create($data);

        return response()->json(['id' => $supplier->id]);
    }

    public function show(Supplier $supplier): JsonResponse
    {
        $undone = SupplierPayment::where('supplier_id', $supplier->id)->whereNotNull('undoes')->pluck('undoes')->all();

        return response()->json(['supplier' => self::one($supplier) + ['owed' => Purchasing::owed($supplier->id)[$supplier->id] ?? 0],
            'purchases' => Purchase::where('supplier_id', $supplier->id)->orderByDesc('day')->orderByDesc('id')->limit(100)->get()->map(self::head(...)),
            'payments' => SupplierPayment::where('supplier_id', $supplier->id)->orderByDesc('id')->limit(100)->get()->map(fn (SupplierPayment $p): array => $p->only('id', 'method', 'amount', 'trx', 'note', 'undoes') + ['day' => $p->day->format('Y-m-d'), 'undone' => in_array($p->id, $undone, true)])]);
    }

    public function pay(Request $request, Supplier $supplier): JsonResponse
    {
        $this->purchasing->pay($supplier, $request->validate(['uuid' => 'required|uuid', 'method' => 'required|in:'.self::MONEY, 'amount' => 'required|integer|between:1,100000000000', 'trx' => 'nullable|string|max:60', 'note' => 'nullable|string|max:190']));

        return response()->json(['ok' => true], 201);
    }

    public function undo(Request $request, SupplierPayment $payment): JsonResponse
    {
        $this->purchasing->undo($payment, $request->validate(['reason' => 'required|string|min:3|max:190'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function purchases(): JsonResponse
    {
        return response()->json(['purchases' => Purchase::with('supplier')->where('branch_id', Tenant::branch()->id)->orderByDesc('day')->orderByDesc('id')->limit(200)->get()->map(self::head(...))]);
    }

    public function buy(Request $request): JsonResponse
    {
        $purchase = $this->purchasing->buy($request->validate(['uuid' => 'required|uuid', 'supplier_id' => ['required', 'integer', self::own('suppliers')], 'day' => 'required|date_format:Y-m-d|before_or_equal:today|after:-400 days', 'invoice' => 'nullable|string|max:60', 'extra' => 'nullable|integer|between:-10000000000,10000000000', 'note' => 'nullable|string|max:300',
            'items' => 'required|array|min:1|max:100', 'items.*.product_id' => ['required', 'integer', self::own('products')], 'items.*.packs' => 'required|integer|between:1,100000', 'items.*.cost' => 'required|integer|between:0,10000000000', 'items.*.code' => 'nullable|string|max:60', 'items.*.expires_on' => 'nullable|date_format:Y-m-d',
            'paid' => 'nullable|array', 'paid.method' => 'required_with:paid|in:'.self::MONEY, 'paid.amount' => 'required_with:paid|integer|between:0,100000000000', 'paid.trx' => 'nullable|string|max:60']));

        return response()->json(['id' => $purchase->id], 201);
    }

    public function purchase(Purchase $purchase): JsonResponse
    {
        $purchase->load('supplier', 'batches.product', 'papers', 'maker');
        $in = StockMove::whereIn('batch_id', $purchase->batches->modelKeys())->where('kind', 'in')->get()->keyBy('batch_id');

        return response()->json(['purchase' => self::head($purchase) + ['extra' => $purchase->extra, 'note' => $purchase->note, 'void_reason' => $purchase->void_reason, 'made_by' => $purchase->maker?->name, 'paid' => (int) SupplierPayment::where('purchase_id', $purchase->id)->sum('amount'),
            'items' => $purchase->batches->map(fn (StockBatch $b): array => ['batch_id' => $b->id, 'product_id' => $b->product_id, 'name' => $b->product->name, 'unit' => $b->product->unit, 'pack' => $b->product->pack, 'qty' => $in[$b->id]->qty, 'cost' => $in[$b->id]->cost, 'code' => $b->code, 'expires_on' => $b->expires_on?->format('Y-m-d')]),
            'papers' => $purchase->papers->pluck('uuid')]]);
    }

    public function void(Request $request, Purchase $purchase): JsonResponse
    {
        $this->purchasing->void($purchase, $request->validate(['reason' => 'required|string|min:3|max:190'])['reason']);

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private static function one(Supplier $s): array
    {
        return $s->only('id', 'name', 'phone', 'address', 'note', 'is_active');
    }

    /** @return array<string, mixed> */
    private static function head(Purchase $p): array
    {
        return $p->only('id', 'number', 'supplier_id', 'invoice', 'total', 'status') + ['day' => $p->day->format('Y-m-d'), 'supplier' => $p->supplier->name];
    }
}
