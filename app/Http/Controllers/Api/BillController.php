<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Services\Billing;
use App\Services\Bookings;
use App\Services\DaySheet;
use App\Services\Messenger;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class BillController extends Controller
{
    private const METHODS = 'cash,bkash,nagad,rocket,card,bank,advance';

    private const CARD = 'nullable|string|max:30';                  // the code of a gift card

    public function __construct(private readonly Billing $billing) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => 'nullable|string|max:60', 'day' => 'nullable|date_format:Y-m-d', 'due' => 'nullable|boolean', 'page' => 'nullable|integer|min:1']);
        $rows = Bill::with('customer', 'payments', 'refunds')->where('branch_id', Tenant::branch()->id)
            ->when($data['day'] ?? null, fn ($q, $day) => $q->whereDate('day', $day))
            ->when($data['q'] ?? null, fn ($q, $text) => $q->where(fn ($q) => $q->where('number', (int) preg_replace('/\D/', '', $text))->orWhereHas('customer', fn ($q) => $q->where('name', 'like', self::like($text))->orWhere('phone', 'like', self::like($text)))))
            // What is due: the total less refunds and less money for the bill itself.
            ->when($data['due'] ?? false, fn ($q) => $q->where('status', 'issued')->whereRaw('total > (select coalesce(sum(amount), 0) from refunds where refunds.bill_id = bills.id) + (select coalesce(sum(amount), 0) from payments where payments.bill_id = bills.id and payments.kind not in (?, ?))', ['tip', 'void']))
            ->orderByDesc('id')->paginate(40);

        return response()->json(['bills' => collect($rows->items())->map(fn (Bill $b): array => Show::bill($b, false))->all(), 'more' => $rows->hasMorePages()]);
    }

    public function show(Bill $bill): JsonResponse
    {
        return $this->one($bill);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'uuid' => 'required|uuid', 'customer_id' => ['nullable', 'integer', self::own('customers')], 'name' => 'nullable|string|max:120', 'phone' => 'nullable|string|max:20', 'booking_id' => ['nullable', 'integer', self::own('bookings')],
            'travel' => 'nullable|integer|min:0|max:100000000', 'items' => 'required_without:sell|array|max:60', 'sell' => 'nullable|array|max:10', 'sell.*.plan_id' => ['nullable', 'required_without:sell.*.gift', 'integer', self::own('plans')], 'sell.*.gift' => 'nullable|integer|between:10000,10000000', 'sell.*.to_name' => 'nullable|string|max:120', 'sell.*.message' => 'nullable|string|max:200',
            'offer_id' => ['nullable', 'integer', self::own('offers')], 'member' => 'nullable|boolean', 'points' => 'nullable|integer|min:0|max:1000000', 'items.*.pass_item_id' => ['nullable', 'integer', self::own('pass_items')], 'items.*.service_id' => ['nullable', 'required_without:items.*.product_id', 'integer', self::own('services')], 'items.*.product_id' => ['nullable', 'integer', self::own('products')],
            'items.*.qty' => 'nullable|integer|between:1,1000', 'items.*.unit_price' => 'nullable|integer|between:0,100000000', 'items.*.length' => 'nullable|in:short,medium,long,extra',
            'items.*.staff' => 'nullable|array|max:8', 'items.*.staff.*.member_id' => ['required', 'integer', self::own('members')], 'items.*.staff.*.share' => 'nullable|integer|between:1,10000',
            'discount' => 'nullable|integer|min:0|max:100000000', 'discount_reason' => 'nullable|string|max:190', 'tips' => 'nullable|array|max:20', 'tips.*.member_id' => ['required', 'integer', self::own('members')], 'tips.*.amount' => 'required|integer|min:0|max:100000000',
            'payments' => 'nullable|array|max:8', 'payments.*.method' => 'required|in:gift,'.self::METHODS, 'payments.*.code' => self::CARD, 'payments.*.amount' => 'required|integer|min:0|max:1000000000', 'payments.*.trx' => 'nullable|string|max:60', 'issued_at' => 'nullable|date', 'offline' => 'nullable|boolean', 'token_uuid' => 'nullable|uuid',
        ]);
        $customer = app(Bookings::class)->customer($data['customer_id'] ?? null, $data['name'] ?? null, $data['phone'] ?? null);
        $bill = $this->billing->issue(Tenant::branch(), ['customer_id' => $customer?->id] + $data + ['items' => []]);
        $bill->wasRecentlyCreated && app(Messenger::class)->auto('receipt', $bill);

        return $this->one($bill, 201);
    }

    public function pay(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'method' => 'required|in:gift,'.self::METHODS, 'amount' => 'required|integer|min:1|max:1000000000', 'trx' => 'nullable|string|max:60', 'code' => self::CARD]);
        $this->billing->payDue($bill, $data['uuid'], $data['method'], $data['amount'], $data['trx'] ?? null, $data['code'] ?? null);

        return $this->one($bill->refresh());
    }

    public function refund(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'method' => 'required|in:'.self::METHODS, 'reason' => 'required|string|min:3|max:190', 'lines' => 'required|array|min:1', 'lines.*.bill_item_id' => 'required|integer|distinct', 'lines.*.amount' => 'required|integer|min:1', 'lines.*.qty' => 'nullable|integer|min:0', 'lines.*.restock' => 'nullable|boolean']);

        return $this->one($this->billing->refund($bill, $data['uuid'], $data['lines'], $data['method'], $data['reason']));
    }

    public function void(Request $request, Bill $bill): JsonResponse
    {
        return $this->one($this->billing->void($bill, $request->validate(['reason' => 'required|string|min:3|max:190'])['reason'])->refresh());
    }

    /** The account of a day. Reception sees only today. */
    public function day(Request $request): JsonResponse
    {
        $day = Carbon::parse($request->validate(['day' => 'nullable|date_format:Y-m-d'])['day'] ?? 'today');
        abort_if(Tenant::member()->role === 'reception' && ! $day->isToday(), 403);

        return response()->json(DaySheet::of($day, Tenant::member()->hasRole('owner', 'manager')));
    }

    private function one(Bill $bill, int $status = 200): JsonResponse
    {
        return response()->json(['bill' => Show::bill($bill->load('customer', 'offers', 'cards.moves', 'items.shares.member', 'items.redos.member', 'items.uses.product', 'rating.items', 'tipLines.member', 'payments', 'refunds', 'maker')) + ['advance' => $bill->customer?->advance($bill->bridal_file_id) ?? 0]], $status);
    }
}
