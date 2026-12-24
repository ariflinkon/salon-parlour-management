<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Paper;
use App\Models\Photo;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Service;
use App\Models\StockBatch;
use App\Models\StockMove;
use App\Services\Stock;
use App\Support\Audits;
use App\Support\Picture;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Licences and receipts, and the file that is shown when an inspector comes. */
class PaperController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['papers' => Paper::where('kind', '!=', 'receipt')->orderByRaw('expires_on is null')->orderBy('expires_on')->get()->map(self::one(...))]);
    }

    /** The picture is replaced only when a new one comes along. */
    public function save(Request $request, ?Paper $paper = null): JsonResponse
    {
        $data = $request->validate(['kind' => 'required|in:trade,vat,fire,other', 'name' => 'required_if:kind,other|nullable|string|max:120', 'number' => 'nullable|string|max:80', 'expires_on' => 'nullable|date_format:Y-m-d', 'file' => 'nullable|file|max:12288']);
        unset($data['file']);
        $paper = $paper?->exists ? $paper->fill($data) : new Paper($data + ['uuid' => (string) Str::uuid(), 'created_by' => Tenant::member()->id]);
        $this->keep($request, $paper);

        return response()->json(['id' => $paper->id]);
    }

    /** The picture of the receipt of a purchase. */
    public function receipt(Request $request, Purchase $purchase): JsonResponse
    {
        $request->validate(['file' => 'required|file|max:12288']);
        abort_if($purchase->papers()->count() >= 10, 422);
        $this->keep($request, new Paper(['uuid' => (string) Str::uuid(), 'purchase_id' => $purchase->id, 'kind' => 'receipt', 'number' => $purchase->invoice, 'created_by' => Tenant::member()->id]));

        return response()->json(['ok' => true], 201);
    }

    public function picture(Paper $paper): Response
    {
        abort_if($paper->bytes === 0, 404);

        return response(Picture::unlock(self::path($paper)))->header('Content-Type', 'image/jpeg')->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    public function destroy(Paper $paper): JsonResponse
    {
        Storage::disk('local')->delete(self::path($paper));
        Audits::note('paper.delete', $paper->name ?? $paper->kind, ['number' => $paper->number]);
        $paper->delete();

        return response()->json(['ok' => true]);
    }

    /** Everything an inspector asks for, at once. */
    public function inspection(): JsonResponse
    {
        $products = Product::where('is_active', true)->orderBy('name')->get();
        $all = Stock::all(Tenant::branch()->id);
        $rows = [];
        foreach ($products as $p) {
            foreach (($all[$p->id] ?? collect())->filter(fn (array $s): bool => $s['batch'] !== null) as $s) {
                $rows[] = ['product_id' => $p->id, 'code' => $s['batch']->code, 'expires_on' => $s['batch']->expires_on?->format('Y-m-d'), 'opened_on' => $s['container']?->opened_on->format('Y-m-d'), 'use_by' => $s['until']?->format('Y-m-d'), 'left' => $s['left'], 'expired' => $s['until'] !== null && $s['until']->lt(today())];
            }
        }
        $year = today()->subYear();

        return response()->json([
            'made_at' => now()->format(Show::TIME), 'papers' => Paper::where('kind', '!=', 'receipt')->orderBy('id')->get()->map(self::one(...)),
            'products' => $products->map(StockController::product(...)), 'batches' => $rows,
            'purchases' => Purchase::with('supplier', 'papers', 'batches.product')->where('status', 'live')->whereDate('day', '>=', $year)->orderByDesc('day')->get()->map(fn (Purchase $p): array => $p->only('id', 'number', 'invoice', 'total') + ['day' => $p->day->format('Y-m-d'), 'supplier' => $p->supplier->name, 'phone' => $p->supplier->phone,
                'address' => $p->supplier->address, 'items' => $p->batches->map(fn (StockBatch $b): string => $b->product->name)->unique()->values(), 'papers' => $p->papers->pluck('uuid')]),
            // Proof that what had expired was taken off the shelf.
            'thrown' => StockMove::where('branch_id', Tenant::branch()->id)->where('kind', 'waste')->where('note', 'like', 'expired%')->where('created_at', '>=', $year)->orderByDesc('id')->get()->map(fn (StockMove $m): array => ['product_id' => $m->product_id, 'day' => $m->created_at->format('Y-m-d'), 'qty' => -$m->qty]),
            'services' => Service::with('prices')->where('is_active', true)->orderBy('service_category_id')->orderBy('sort')->get()->map(Show::service(...)),
        ]);
    }

    private function keep(Request $request, Paper $paper): void
    {
        if ($request->file('file')) {
            Photo::checkRoom();
            $paper->bytes = Picture::lock($request->file('file')->get(), self::path($paper));
        }
        $paper->save();
    }

    private static function path(Paper $paper): string
    {
        return 'photos/'.Tenant::salon()->uuid.'/'.$paper->uuid;
    }

    /** @return array<string, mixed> */
    private static function one(Paper $p): array
    {
        return $p->only('id', 'uuid', 'kind', 'name', 'number') + ['expires_on' => $p->expires_on?->format('Y-m-d'), 'picture' => $p->bytes > 0, 'days' => $p->expires_on ? (int) today()->diffInDays($p->expires_on, false) : null];
    }
}
