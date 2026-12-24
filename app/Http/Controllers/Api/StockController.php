<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\BillItem;
use App\Models\Container;
use App\Models\Product;
use App\Models\ProductUse;
use App\Models\RecipeItem;
use App\Models\Service;
use App\Models\StockBatch;
use App\Models\StockMove;
use App\Services\Materials;
use App\Services\Purchasing;
use App\Services\Stock;
use App\Support\Audits;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The shelf: what is there, until when it is good, what services took of it. For the owner and the manager. */
class StockController extends Controller
{
    public function __construct(private readonly Stock $stock) {}

    public function index(): JsonResponse
    {
        $branch = Tenant::branch()->id;
        $all = Stock::all($branch);
        $loose = StockMove::where('branch_id', $branch)->whereNull('batch_id')->groupBy('product_id')->selectRaw('product_id, sum(qty) as qty')->pluck('qty', 'product_id');
        $soon = today()->addDays((int) Tenant::salon()->setting('expiry_days'));
        [$rows, $watch] = [[], []];
        foreach (Product::orderBy('name')->get() as $p) {
            $sources = $all[$p->id] ?? collect();
            [$old, $good] = $sources->partition(fn (array $s): bool => $s['until'] !== null && $s['until']->lt(today()));
            $qty = (int) $good->sum('left') + min(0, (int) ($loose[$p->id] ?? 0));
            $rows[] = self::product($p) + ['qty' => $qty, 'opened' => (int) $good->whereNotNull('container')->sum('left'), 'expired' => (int) $old->sum('left'), 'worth' => (int) $sources->sum('worth'), 'low' => $p->is_active && $p->min_qty !== null && $qty < $p->min_qty];
            foreach ($sources as $s) {
                if ($s['until'] !== null && $s['until']->lte($soon)) {
                    $watch[] = ['product_id' => $p->id, 'name' => $p->name, 'unit' => $p->unit, 'qty' => $s['left'], 'until' => $s['until']->format('Y-m-d'), 'expired' => $s['until']->lt(today()), 'batch_id' => $s['batch']->id, 'code' => $s['batch']->code, 'container_id' => $s['container']?->id, 'number' => $s['container']?->number];
                }
            }
        }

        return response()->json(['products' => $rows, 'watch' => collect($watch)->sortBy('until')->values()]);
    }

    public function show(Product $product): JsonResponse
    {
        $sources = $this->stock->sources($product, Tenant::branch()->id);

        return response()->json([
            'product' => self::product($product),
            'sources' => $sources->map(fn (array $s): array => ['batch_id' => $s['batch']?->id, 'code' => $s['batch']?->code, 'expires_on' => $s['batch']?->expires_on?->format('Y-m-d'), 'came_on' => ($s['batch']?->purchase?->day ?? $s['batch']?->created_at)?->format('Y-m-d'), 'supplier' => $s['batch']?->purchase?->supplier->name,
                'left' => $s['left'], 'worth' => $s['worth'], 'container' => $s['container'] ? self::container($s['container']) : null])->values(),
            'missing' => max(0, -(int) StockMove::where(['product_id' => $product->id, 'branch_id' => Tenant::branch()->id])->whereNull('batch_id')->sum('qty')),
            'moves' => StockMove::with('maker')->where('product_id', $product->id)->where('branch_id', Tenant::branch()->id)->orderByDesc('id')->limit(80)->get()->map(fn (StockMove $m): array => $m->only('id', 'qty', 'cost', 'kind', 'ref_type', 'ref_id', 'note') + ['who' => $m->maker?->name, 'at' => $m->created_at->format(Show::TIME)]),
            'services' => RecipeItem::where('product_id', $product->id)->distinct()->pluck('service_id'),
        ]);
    }

    /** @return array<string, mixed> */
    public static function product(Product $p): array
    {
        return $p->only('id', 'name', 'barcode', 'price', 'is_active', 'purpose', 'unit', 'pack', 'open_days', 'min_qty', 'brand', 'importer', 'country', 'approval');
    }

    /** @return array<string, mixed> */
    private static function container(Container $c): array
    {
        return ['id' => $c->id, 'number' => $c->number, 'opened_on' => $c->opened_on->format('Y-m-d'), 'use_by' => $c->use_by?->format('Y-m-d'), 'by' => $c->opener?->name];
    }

    // ------------------------------------------------------------------ products

    public function save(Request $request, ?Product $product = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'barcode' => 'nullable|string|max:60', 'price' => 'required|integer|between:0,100000000', 'is_active' => 'required|boolean', 'purpose' => 'sometimes|in:sale,work,both', 'unit' => 'sometimes|in:piece,g,ml', 'pack' => 'sometimes|integer|between:1,100000',
            'open_days' => 'nullable|integer|between:1,3650', 'min_qty' => 'nullable|integer|between:0,1000000000', 'brand' => 'nullable|string|max:80', 'importer' => 'nullable|string|max:160', 'country' => 'nullable|string|max:60', 'approval' => 'nullable|string|max:80']);
        $product = DB::transaction(function () use ($product, $data): Product {
            if (! $product?->exists) {
                return Product::create($data);
            }
            $product->fill($data);
            // Numbers that were written in grams cannot become pieces afterwards.
            if ($product->isDirty(['unit', 'pack']) && $product->moves()->exists()) {
                throw new Refused('IN_USE', 'এই পণ্যের স্টক লেখা হয়ে গেছে, তাই একক বা প্যাকের মাপ বদলানো যাবে না। নতুন পণ্য হিসেবে যোগ করুন।', 'Stock of this product was entered, so its unit and pack size stay. Add it as a new product.', 409);
            }
            $product->isDirty('price') && Audits::note('product.price', $product->name, ['from' => $product->getOriginal('price'), 'to' => $product->price]);
            $product->save();

            return $product;
        });

        return response()->json(['id' => $product->id]);
    }

    /** What was there already, or came without a supplier. */
    public function add(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['packs' => 'required|integer|between:1,100000', 'cost' => 'required|integer|between:0,10000000000', 'code' => 'nullable|string|max:60', 'expires_on' => 'nullable|date_format:Y-m-d', 'note' => 'nullable|string|max:190']);
        $this->stock->receive($product, Tenant::branch()->id, 1000 * $product->pack * $data['packs'], $data['cost'], today()->format('Y-m-d'), ['code' => $data['code'] ?? null, 'expires_on' => $data['expires_on'] ?? null], 'in', $data['note'] ?? null);

        return response()->json(['ok' => true], 201);
    }

    public function count(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['qty' => 'required|integer|between:0,100000000000', 'note' => 'required|string|min:3|max:190']);
        $this->stock->count($product, Tenant::branch()->id, $data['qty'], $data['note'], today()->format('Y-m-d'));

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ batches and open packs

    /** The date or number on the pack was typed wrong. */
    public function batch(Request $request, StockBatch $batch): JsonResponse
    {
        $data = $request->validate(['code' => 'nullable|string|max:60', 'expires_on' => 'nullable|date_format:Y-m-d']);
        $from = $batch->expires_on?->format('Y-m-d');
        $batch->update($data);
        if ($batch->wasChanged('expires_on')) {
            foreach (Container::with('product')->where('batch_id', $batch->id)->whereNull('finished_on')->get() as $open) {
                $after = $open->product->open_days === null ? null : $open->opened_on->copy()->addDays($open->product->open_days);
                $open->update(['use_by' => collect([$after, $batch->expires_on])->filter()->sort()->first()?->format('Y-m-d')]);
            }
            Audits::note('stock.expiry', $batch->product->name, ['from' => $from, 'to' => $data['expires_on'] ?? null]);
        }

        return response()->json(['ok' => true]);
    }

    public function open(StockBatch $batch): JsonResponse
    {
        $container = DB::transaction(fn (): Container => $this->stock->open($batch->product, $batch, today()->format('Y-m-d')));

        return response()->json(['container' => self::container($container)], 201);
    }

    public function out(Request $request, StockBatch $batch, Purchasing $purchasing): JsonResponse
    {
        $data = $request->validate(['qty' => 'required|integer|between:1,100000000000', 'why' => 'required|in:expired,damaged,lost,tester,supplier', 'note' => 'nullable|string|max:150', 'container_id' => ['nullable', 'integer', self::own('containers', fn ($q) => $q->where('batch_id', $batch->id))]]);
        if ($data['why'] === 'supplier') {
            $purchasing->giveBack($batch, $data['qty'], $data['note'] ?? '');
        } else {
            $this->stock->waste($batch, isset($data['container_id']) ? Container::find($data['container_id']) : null, $data['qty'], trim($data['why'].': '.($data['note'] ?? ''), ': '), today()->format('Y-m-d'));
        }

        return response()->json(['ok' => true]);
    }

    public function finish(Request $request, Container $container): JsonResponse
    {
        $this->stock->finish($container, $request->validate(['thrown' => 'required|boolean'])['thrown'], today()->format('Y-m-d'));

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ recipes and what was used

    public function recipes(): JsonResponse
    {
        return response()->json(['recipes' => RecipeItem::orderBy('id')->get(['service_id', 'product_id', 'length', 'qty'])->groupBy('service_id')->map(fn ($rows) => $rows->map(fn ($r): array => $r->only('product_id', 'length', 'qty'))->values()), 'costs' => $this->unitCosts()]);
    }

    /** What a thousand units of each product cost last, to work out what a service costs. @return array<int, int> */
    private function unitCosts(): array
    {
        $last = StockMove::where('kind', 'in')->where('qty', '>', 0)->where('cost', '>', 0)->groupBy('product_id')->selectRaw('max(id) as id')->pluck('id');

        return StockMove::findMany($last)->mapWithKeys(fn (StockMove $m): array => [$m->product_id => Stock::share($m->cost, 1000000, $m->qty)])->all();
    }

    public function recipe(Request $request, Service $service): JsonResponse
    {
        $data = $request->validate(['rows' => 'present|array|max:80', 'rows.*.product_id' => ['required', 'integer', self::own('products', fn ($q) => $q->where('purpose', '!=', 'sale'))], 'rows.*.length' => 'nullable|in:short,medium,long,extra', 'rows.*.qty' => 'required|integer|between:0,100000000']);
        DB::transaction(function () use ($service, $data): void {
            RecipeItem::where('service_id', $service->id)->delete();
            foreach (collect($data['rows'])->keyBy(fn (array $r): string => $r['product_id'].'-'.($r['length'] ?? '')) as $row) {
                RecipeItem::create(['service_id' => $service->id, 'product_id' => $row['product_id'], 'length' => $row['length'] ?? '', 'qty' => $row['qty']]);
            }
        });
        Audits::note('recipe.change', $service->name);

        return response()->json(['ok' => true]);
    }

    public const USES = ['rows' => 'required|array|min:1|max:30', 'rows.*.used' => 'required|integer|between:0,100000000', 'rows.*.reason' => 'nullable|string|max:190'];

    /** Put right on a bill. */
    public function uses(Request $request, BillItem $item, Materials $materials): JsonResponse
    {
        $materials->forBillItem($item, $request->validate(self::USES + ['rows.*.product_id' => ['required', 'integer', self::own('products')]])['rows']);

        return response()->json(['ok' => true]);
    }

    /** What services really took and cost, and who takes more than planned. */
    public function used(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        $uses = ProductUse::with('product', 'service', 'member', 'billItem.bill')->where('branch_id', Tenant::branch()->id)->whereDate('day', '>=', Carbon::parse($data['from']))->whereDate('day', '<=', Carbon::parse($data['to']))->get();
        $limit = 10000 + (int) Tenant::salon()->setting('overuse');
        $over = $uses->filter(fn (ProductUse $u): bool => $u->planned > 0 && $u->used * 10000 > $u->planned * $limit);

        return response()->json([
            'products' => $uses->groupBy('product_id')->map(fn ($rows): array => ['product_id' => $rows[0]->product_id, 'name' => $rows[0]->product->name, 'unit' => $rows[0]->product->unit, 'planned' => (int) $rows->sum('planned'), 'used' => (int) $rows->sum('used'), 'cost' => (int) $rows->sum('cost')])->sortByDesc('cost')->values(),
            'services' => $uses->whereNotNull('bill_item_id')->groupBy('service_id')->map(function ($rows): array {
                $lines = $rows->pluck('billItem')->unique('id');

                return ['service_id' => $rows[0]->service_id, 'name' => $rows[0]->service->name, 'times' => $lines->count(), 'cost' => (int) $rows->sum('cost'), 'income' => (int) $lines->sum('total')];
            })->sortByDesc('cost')->values(),
            'over' => $over->sortByDesc('id')->take(100)->map(fn (ProductUse $u): array => ['id' => $u->id, 'day' => $u->day->format('Y-m-d'), 'who' => $u->member?->name, 'service' => $u->service->name, 'product' => $u->product->name, 'unit' => $u->product->unit, 'planned' => $u->planned, 'used' => $u->used, 'reason' => $u->reason, 'bill_id' => $u->billItem?->bill_id])->values(),
        ]);
    }
}
