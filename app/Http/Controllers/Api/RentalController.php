<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Rental;
use App\Models\RentalItem;
use App\Models\RentalLine;
use App\Services\Bookings;
use App\Services\Renting;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Jewellery and dresses for rent, for the counter. What is for rent and for how much, the owner and the manager say. */
class RentalController extends Controller
{
    private const MONEY = 'cash,bkash,nagad,rocket,card,bank';

    public function __construct(private readonly Renting $renting) {}

    public function index(Request $request): JsonResponse
    {
        $old = $request->boolean('old');
        $rows = Rental::with('customer', 'lines.item', 'moves', 'bill.payments', 'bill.refunds')->where('branch_id', Tenant::branch()->id)->whereIn('status', $old ? ['back', 'cancelled'] : ['booked', 'out'])->orderBy($old ? 'id' : 'from_day', $old ? 'desc' : 'asc')->limit(200)->get();

        return response()->json(['rentals' => $rows->map(self::one(...))]);
    }

    /** What there is, and what is taken in these days. */
    public function items(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|required_with:from|date_format:Y-m-d|after_or_equal:from', 'but' => 'nullable|integer']);
        $taken = isset($data['from']) ? DB::table('rental_days')->join('rentals', 'rentals.id', '=', 'rental_days.rental_id')->where('rentals.salon_id', Tenant::id())->whereDate('day', '>=', $data['from'])->whereDate('day', '<=', $data['to'])
            ->when($data['but'] ?? null, fn ($q, $id) => $q->where('rentals.id', '!=', $id))->groupBy('rental_item_id')->selectRaw('rental_item_id, min(day) as day')->pluck('day', 'rental_item_id') : collect();

        return response()->json(['items' => RentalItem::where('branch_id', Tenant::branch()->id)->orderBy('kind')->orderBy('name')->get()->map(fn (RentalItem $i): array => $i->only('id', 'kind', 'name', 'code', 'size', 'price', 'deposit', 'value', 'note', 'is_active') + ['taken' => isset($taken[$i->id]) ? substr($taken[$i->id], 0, 10) : null])]);
    }

    public function saveItem(Request $request, ?RentalItem $item = null): JsonResponse
    {
        $data = $request->validate(['kind' => 'required|in:jewellery,dress,other', 'name' => 'required|string|max:120', 'code' => 'nullable|string|max:40', 'size' => 'nullable|string|max:40', 'price' => 'required|integer|between:0,1000000000', 'deposit' => 'required|integer|between:0,1000000000', 'value' => 'required|integer|between:0,10000000000',
            'note' => 'nullable|string|max:300', 'is_active' => 'required|boolean']);
        $item?->exists ? $item->update($data) : $item = RentalItem::create($data + ['branch_id' => Tenant::branch()->id]);

        return response()->json(['id' => $item->id]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'customer_id' => ['nullable', 'integer', self::own('customers')], 'name' => 'required_without:customer_id|nullable|string|max:120', 'phone' => 'required_without:customer_id|nullable|string|max:20', 'from_day' => 'required|date_format:Y-m-d|after_or_equal:today|before:+400 days',
            'to_day' => 'required|date_format:Y-m-d|after_or_equal:from_day|before:+430 days', 'deposit' => 'required|integer|between:0,1000000000', 'note' => 'nullable|string|max:300', 'items' => 'required|array|min:1|max:30', 'items.*.rental_item_id' => ['required', 'integer', 'distinct', self::own('rental_items', fn ($q) => $q->where('is_active', true))],
            'items.*.price' => 'required|integer|between:0,1000000000', 'bridal_file_id' => ['nullable', 'integer', self::own('bridal_files')]]);
        $customer = app(Bookings::class)->customer($data['customer_id'] ?? null, $data['name'] ?? null, $data['phone'] ?? null);

        return $this->answer($this->renting->book($customer, $data), 201);
    }

    public function show(Rental $rental): JsonResponse
    {
        return $this->answer($rental);
    }

    public function out(Request $request, Rental $rental): JsonResponse
    {
        return $this->answer($this->renting->handOut($rental, $request->validate(['payments' => 'nullable|array|max:5', 'payments.*.method' => 'required|in:advance,'.self::MONEY, 'payments.*.amount' => 'required|integer|between:0,1000000000', 'payments.*.trx' => 'nullable|string|max:60',
            'deposit' => 'nullable|array', 'deposit.method' => 'required_with:deposit|in:'.self::MONEY, 'deposit.amount' => 'required_with:deposit|integer|between:0,1000000000', 'deposit.trx' => 'nullable|string|max:60'])));
    }

    public function back(Request $request, Rental $rental): JsonResponse
    {
        return $this->answer($this->renting->takeBack($rental, $request->validate(['lines' => 'required|array', 'lines.*.id' => 'required|integer', 'lines.*.state' => 'required|in:ok,damaged,lost', 'lines.*.note' => 'nullable|string|max:190', 'charge' => 'required|integer|between:0,10000000000', 'method' => 'required|in:'.self::MONEY, 'trx' => 'nullable|string|max:60'])));
    }

    public function change(Request $request, Rental $rental): JsonResponse
    {
        $data = $request->validate(['from_day' => 'required|date_format:Y-m-d', 'to_day' => 'required|date_format:Y-m-d|after_or_equal:from_day|after_or_equal:today|before:+430 days']);

        return $this->answer($this->renting->change($rental, $data['from_day'], $data['to_day']));
    }

    public function cancel(Rental $rental): JsonResponse
    {
        return $this->answer($this->renting->cancel($rental));
    }

    private function answer(Rental $rental, int $status = 200): JsonResponse
    {
        return response()->json(['rental' => self::one($rental->refresh()->load('customer', 'lines.item', 'moves', 'bill.payments', 'bill.refunds'))], $status);
    }

    /** @return array<string, mixed> */
    private static function one(Rental $r): array
    {
        return $r->only('id', 'number', 'status', 'charge', 'deposit', 'note', 'bill_id', 'bridal_file_id') + ['customer' => Show::customer($r->customer), 'from_day' => $r->from_day->format('Y-m-d'), 'to_day' => $r->to_day->format('Y-m-d'), 'late' => $r->status === 'out' && $r->to_day->lt(today()),
            'held' => (int) $r->moves->sum('amount'), 'kept' => -(int) $r->moves->where('kind', 'keep')->sum('amount'), 'due' => $r->bill && $r->bill->status === 'issued' ? $r->bill->due() : 0, 'back_at' => $r->back_at?->format(Show::TIME),
            'lines' => $r->lines->map(fn (RentalLine $l): array => ['id' => $l->id, 'rental_item_id' => $l->rental_item_id, 'name' => $l->item->name, 'code' => $l->item->code, 'size' => $l->item->size, 'price' => $l->price, 'value' => $l->item->value, 'state' => $l->state, 'note' => $l->note])];
    }
}
