<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\GiftCard;
use App\Models\Offer;
use App\Models\Pass;
use App\Models\PassItem;
use App\Models\Plan;
use App\Models\PointMove;
use App\Services\Billing;
use App\Services\Club;
use App\Support\Audits;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Packages, memberships, gift cards, points and offers. */
class ClubController extends Controller
{
    public function __construct(private readonly Club $club) {}

    // ------------------------------------------------------------------ what is for sale

    public function savePlan(Request $request, ?Plan $plan = null): JsonResponse
    {
        $data = $request->validate(['kind' => 'required|in:pass,member', 'name' => 'required|string|max:120', 'price' => 'required|integer|between:100,100000000', 'days' => 'nullable|required_if:kind,member|integer|between:1,1100', 'discount' => 'nullable|required_if:kind,member|integer|between:0,10000',
            'products_too' => 'nullable|boolean', 'items' => 'nullable|required_if:kind,pass|array|min:1|max:20', 'items.*.service_id' => ['required', 'integer', 'distinct', self::own('services')], 'items.*.qty' => 'required|integer|between:1,100', 'is_active' => 'required|boolean']);
        if ($plan?->exists && $plan->kind !== $data['kind']) {
            throw new Refused('KIND', 'ধরন বদলানো যায় না। নতুন একটি বানান।', 'The kind cannot be changed. Make a new one.');
        }
        $data = ($data['kind'] === 'member' ? ['items' => null] : ['discount' => 0, 'products_too' => false]) + $data;
        $data['discount'] ??= 0;
        $data['products_too'] ??= false;
        $plan?->exists ? $plan->update($data) : $plan = Plan::create($data);

        return response()->json(['id' => $plan->id]);
    }

    public function saveOffer(Request $request, ?Offer $offer = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'percent' => 'nullable|required_without:amount|integer|between:1,10000', 'amount' => 'nullable|required_without:percent|integer|between:100,100000000', 'min_total' => 'nullable|integer|min:0|max:100000000',
            'service_ids' => 'nullable|array|min:1', 'service_ids.*' => ['integer', self::own('services')], 'who' => 'required|in:all,birthday,new', 'from_day' => 'nullable|date_format:Y-m-d', 'to_day' => 'nullable|date_format:Y-m-d'.($request->input('from_day') ? '|after_or_equal:from_day' : ''),
            'weekdays' => 'nullable|array|min:1|max:7', 'weekdays.*' => 'integer|between:0,6|distinct', 'from_min' => 'nullable|integer|between:0,1439', 'to_min' => 'nullable|integer|between:1,1440'.($request->input('from_min') !== null ? '|gt:from_min' : ''), 'is_online' => 'required|boolean', 'is_active' => 'required|boolean']);
        $data = array_map(fn ($v) => $v, $data) + array_fill_keys(['percent', 'amount', 'service_ids', 'from_day', 'to_day', 'weekdays', 'from_min', 'to_min'], null);
        $data['min_total'] = (int) ($data['min_total'] ?? 0);
        $data['percent'] && $data['amount'] = null;
        $offer?->exists ? $offer->update($data) : $offer = Offer::create($data);
        Audits::note('offer.save', $offer->name, ['percent' => $offer->percent, 'amount' => $offer->amount, 'is_active' => $offer->is_active]);

        return response()->json(['id' => $offer->id]);
    }

    /** What was sold and what the salon still owes for it. */
    public function index(): JsonResponse
    {
        $this->club->earn();
        $passes = Pass::with('customer', 'items.service', 'moves')->where('status', 'live')->orderByDesc('id')->get();
        $cards = GiftCard::with('moves', 'bill.customer')->whereIn('status', ['live'])->orderByDesc('id')->get();
        $points = PointMove::groupBy('customer_id')->selectRaw('customer_id, sum(points) as points')->pluck('points', 'customer_id')->map(fn ($n): int => (int) $n)->filter(fn (int $n): bool => $n > 0);

        return response()->json([
            'passes' => $passes->map(fn (Pass $p): array => self::pass($p) + ['customer' => Show::customer($p->customer)])->all(), 'cards' => $cards->map(self::card(...))->all(),
            'owed' => ['pass' => $passes->where('kind', 'pass')->sum(fn (Pass $p): int => $p->left()), 'member' => $passes->where('kind', 'member')->sum(fn (Pass $p): int => $p->left()), 'gift' => $cards->sum(fn (GiftCard $c): int => $c->left())],
            'points' => $points->sum(),
        ]);
    }

    // ------------------------------------------------------------------ what a customer has

    /** What the bill needs to know about a customer. */
    public function wallet(Customer $customer): JsonResponse
    {
        $day = today();
        $member = Club::membership($customer, $day);

        return response()->json(['wallet' => [
            'advance' => $customer->advance(), 'due' => $customer->bills()->with('payments', 'refunds')->where('status', 'issued')->get()->sum(fn ($bill): int => $bill->due()), 'points' => $customer->points(), 'member' => $member ? ['name' => $member->name, 'discount' => $member->discount, 'products_too' => $member->products_too, 'ends_on' => $member->ends_on->format('Y-m-d')] : null,
            'passes' => Pass::with('items.service', 'moves')->where(['customer_id' => $customer->id, 'kind' => 'pass', 'status' => 'live'])->orderBy('ends_on')->get()->filter(fn (Pass $p): bool => $p->isGood($day))->map(self::pass(...))->values()->all(),
            'birthday' => $customer->hasBirthday($day), 'new' => ! $customer->bills()->where('status', 'issued')->exists(), 'allergy' => $customer->care['allergy'] ?? null,
        ]]);
    }

    /** Looks a gift card up by its code. */
    public function find(Request $request): JsonResponse
    {
        return response()->json(['card' => self::card(Club::card($request->validate(['code' => 'required|string|max:30'])['code']))]);
    }

    /** Money paid in advance, with the present the owner has set for it. */
    public function topUp(Request $request, Customer $customer, Billing $billing): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'method' => 'required|in:cash,bkash,nagad,rocket,card,bank', 'amount' => 'required|integer|between:100,1000000000', 'trx' => 'nullable|string|max:60']);
        DB::transaction(function () use ($customer, $billing, $data): void {
            $made = $billing->advance($customer, null, $data['uuid'], $data['method'], $data['amount'], $data['trx'] ?? null);
            $present = collect(Tenant::salon()->setting('topups'))->filter(fn (array $t): bool => $t['from'] <= $data['amount'])->max('points');
            $made->wasRecentlyCreated && $present && Tenant::salon()->setting('points')['on'] && $this->club->points($customer->id, 'bonus', $present);
        });

        return response()->json(['advance' => $customer->advance(), 'points' => $customer->points()]);
    }

    public function fixPoints(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate(['points' => 'required|integer|not_in:0|between:-100000,100000', 'note' => 'required|string|min:3|max:190']);
        if ($customer->points() + $data['points'] < 0) {
            throw new Refused('POINTS', 'কাস্টমারের এত পয়েন্ট নেই।', 'The customer does not have that many points.', 409);
        }
        $this->club->points($customer->id, 'fix', $data['points'], null, $data['note']);
        Audits::note('points.fix', $customer->name, $data);

        return response()->json(['points' => $customer->points()]);
    }

    public function giveBack(Request $request, Pass $pass): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'method' => 'required|in:cash,bkash,nagad,rocket,card,bank', 'amount' => 'required|integer|min:0', 'reason' => 'required|string|min:3|max:190']);
        $this->club->giveBack($pass, $data['uuid'], $data['method'], $data['amount'], $data['reason']);

        return response()->json(['ok' => true]);
    }

    /** More time, for example after an illness. */
    public function extend(Request $request, Pass $pass): JsonResponse
    {
        $data = $request->validate(['ends_on' => 'required|date_format:Y-m-d|after_or_equal:today', 'reason' => 'required|string|min:3|max:190']);
        // The price of a membership is shared over its days, so only a package can be made longer.
        if ($pass->kind !== 'pass' || $pass->status !== 'live' || $pass->ends_on === null || Carbon::parse($data['ends_on'])->lte($pass->ends_on)) {
            throw new Refused('NOT_NOW', 'শুধু চালু প্যাকেজের মেয়াদ বাড়ানো যায়।', 'Only a running package can be made longer.');
        }
        Audits::note('pass.extend', $pass->customer->name, ['name' => $pass->name, 'from' => $pass->ends_on->format('Y-m-d'), 'to' => $data['ends_on'], 'reason' => $data['reason']]);
        $pass->update(['ends_on' => $data['ends_on']]);

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ inside

    /** @return array<string, mixed> */
    public static function pass(Pass $p): array
    {
        return ['id' => $p->id, 'kind' => $p->kind, 'name' => $p->name, 'price' => $p->price, 'discount' => $p->discount, 'products_too' => $p->products_too, 'status' => $p->status, 'bill_id' => $p->bill_id, 'starts_on' => $p->starts_on->format('Y-m-d'), 'ends_on' => $p->ends_on?->format('Y-m-d'), 'left' => $p->left(),
            'items' => $p->items->map(function (PassItem $i) use ($p): array {
                /** @var Collection $moves */
                $moves = $p->moves->where('pass_item_id', $i->id);

                return ['id' => $i->id, 'service_id' => $i->service_id, 'name' => $i->service->name, 'qty' => $i->qty, 'left' => (int) $moves->sum('qty'), 'worth' => (int) $moves->sum('amount')];
            })->all()];
    }

    /** @return array<string, mixed> */
    public static function card(GiftCard $c): array
    {
        return ['id' => $c->id, 'code' => $c->code, 'value' => $c->value, 'left' => $c->left(), 'to_name' => $c->to_name, 'message' => $c->message, 'ends_on' => $c->ends_on?->format('Y-m-d'), 'status' => $c->status === 'live' && $c->ends_on?->lt(today()) ? 'ended' : $c->status, 'bill_id' => $c->bill_id];
    }
}
