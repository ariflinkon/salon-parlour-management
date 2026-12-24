<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\BillItemMember;
use App\Models\Booking;
use App\Models\BridalFile;
use App\Models\Customer;
use App\Models\Formula;
use App\Models\Member;
use App\Models\PatchTest;
use App\Models\Photo;
use App\Services\Billing;
use App\Support\Phone;
use App\Support\Show;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $text = trim($request->validate(['q' => 'nullable|string|max:60', 'page' => 'nullable|integer|min:1'])['q'] ?? '');
        $digits = preg_replace('/\D/', '', strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']));
        $rows = Customer::withCount(['bookings as visits' => fn ($q) => $q->where('status', 'done')])->withMax(['bookings as last_visit' => fn ($q) => $q->where('status', 'done')], 'day')
            ->when($text !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', self::like($text))->when(strlen($digits) >= 3, fn ($q) => $q->orWhere('phone', 'like', self::like($digits)))))
            ->when($text === '', fn ($q) => $q->orderByDesc('id'))->when($text !== '', fn ($q) => $q->orderBy('name'))->paginate(30);

        return response()->json(['customers' => collect($rows->items())->map(fn (Customer $c): array => Show::customer($c) + ['visits' => $c->visits, 'last_visit' => $c->last_visit ? substr((string) $c->last_visit, 0, 10) : null])->all(), 'more' => $rows->hasMorePages()]);
    }

    public function show(Customer $customer): JsonResponse
    {
        $bills = $customer->bills()->with('payments', 'refunds')->where('status', 'issued')->orderByDesc('id')->get();
        $bookings = $customer->bookings()->with('items', 'customer', 'visit.area', 'visit.checks', 'event')->orderByDesc('starts_at')->limit(50)->get();

        return response()->json(['customer' => Show::customer($customer) + [
            'advance' => $customer->advance(), 'due' => $bills->sum(fn ($bill) => $bill->due()), 'spent' => $bills->sum(fn ($bill) => $bill->total - $bill->refunded()),
            'no_shows' => $customer->bookings()->where('status', 'no_show')->count(), 'files' => BridalFile::where('customer_id', $customer->id)->orderByDesc('id')->get(['id', 'number', 'status']), 'visits' => $customer->bookings()->where('status', 'done')->count(),
            'points' => $customer->points(), 'referred_by' => $customer->referred_by ? Customer::find($customer->referred_by, ['id', 'name']) : null, 'care' => $customer->care,
            'passes' => $customer->passes()->with('items.service', 'moves')->orderByDesc('id')->limit(30)->get()->map(ClubController::pass(...))->all(),
            'formulas' => Formula::with('maker')->where('customer_id', $customer->id)->orderByDesc('day')->orderByDesc('id')->limit(50)->get()->map(fn (Formula $f): array => ['id' => $f->id, 'service_id' => $f->service_id, 'day' => $f->day->format('Y-m-d'), 'text' => $f->text, 'by' => $f->maker->name])->all(),
            'tests' => PatchTest::with('maker')->where('customer_id', $customer->id)->orderByDesc('day')->orderByDesc('id')->limit(30)->get()->map(fn (PatchTest $t): array => ['id' => $t->id, 'what' => $t->what, 'day' => $t->day->format('Y-m-d'), 'result' => $t->result, 'note' => $t->note, 'by' => $t->maker->name])->all(),
            'photos' => Photo::where('customer_id', $customer->id)->whereIn('kind', ['before', 'after'])->orderByDesc('day')->orderByDesc('id')->get()->map(CareController::one(...))->all(), 'favourite' => $this->favourite($customer),
            'bookings' => $bookings->map(fn (Booking $b): array => Show::booking($b))->all(), 'bills' => $bills->take(50)->map(fn ($bill): array => Show::bill($bill, false))->values()->all(),
        ]]);
    }

    /** Who did most of the work for this customer. @return array{id: int, name: string, times: int}|null */
    private function favourite(Customer $customer): ?array
    {
        $top = BillItemMember::join('bill_items', 'bill_items.id', '=', 'bill_item_member.bill_item_id')->join('bills', 'bills.id', '=', 'bill_items.bill_id')->where('bills.customer_id', $customer->id)->where('bills.status', 'issued')->where('bill_items.kind', 'service')
            ->groupBy('bill_item_member.member_id')->selectRaw('bill_item_member.member_id, count(*) as times')->orderByDesc('times')->toBase()->first();

        return $top ? ['id' => $top->member_id, 'name' => (string) Member::whereKey($top->member_id)->value('name'), 'times' => (int) $top->times] : null;
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['customer' => Show::customer(Customer::create($this->data($request, null)))], 201);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        $customer->update($this->data($request, $customer));

        return response()->json(['customer' => Show::customer($customer)]);
    }

    public function returnAdvance(Request $request, Customer $customer, Billing $billing): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'method' => 'required|in:cash,bkash,nagad,rocket,card,bank', 'amount' => 'required|integer|min:1', 'reason' => 'required|string|min:3|max:190']);
        $billing->returnAdvance($customer, $data['uuid'], $data['method'], $data['amount'], $data['reason']);

        return response()->json(['advance' => $customer->advance()]);
    }

    /** @return array<string, mixed> */
    private function data(Request $request, ?Customer $customer): array
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'phone' => 'nullable|string|max:20', 'gender' => 'nullable|in:female,male', 'note' => 'nullable|string|max:500', 'is_blocked' => 'nullable|boolean',
            'birthday' => ['nullable', 'regex:/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/'], 'wants_offers' => 'nullable|boolean', 'referred_by' => ['nullable', 'integer', self::own('customers')]]);
        if (isset($data['referred_by']) && ($data['referred_by'] === $customer?->id || ($customer && $customer->referred_by !== $data['referred_by'] && $customer->bills()->where('status', 'issued')->exists()))) {
            throw new Refused('REFERRED', 'কে পাঠিয়েছেন তা প্রথম বিলের আগে লিখতে হয়।', 'Who sent them must be entered before the first bill.');
        }
        $phone = Phone::clean($data['phone'] ?? null);
        if (filled($data['phone'] ?? null) && $phone === null) {
            throw new Refused('PHONE', 'মোবাইল নম্বরটি ঠিক নেই। ১১ সংখ্যার নম্বর দিন।', 'The mobile number is not right. Enter 11 digits.');
        }
        if ($phone !== null && Customer::where('phone', $phone)->when($customer, fn ($q) => $q->whereKeyNot($customer->id))->exists()) {
            throw new Refused('PHONE_TAKEN', 'এই নম্বরে আরেকজন কাস্টমার আছেন।', 'Another customer has this number.', 409);
        }

        return ['phone' => $phone, 'is_blocked' => (bool) ($data['is_blocked'] ?? false), 'wants_offers' => (bool) ($data['wants_offers'] ?? $customer?->wants_offers ?? true)] + $data;
    }
}
