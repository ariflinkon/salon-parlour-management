<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\CommissionLine;
use App\Models\CommissionRate;
use App\Models\Member;
use App\Models\PayEntry;
use App\Models\PaySlip;
use App\Models\PayTerm;
use App\Models\StaffPayment;
use App\Models\TargetPlan;
use App\Services\Commission;
use App\Services\Payroll;
use App\Support\Audits;
use App\Support\Show;
use App\Support\Split;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/** Commission, salaries, advances and pay slips. */
class PayController extends Controller
{
    private const METHODS = 'cash,bkash,nagad,rocket,card,bank';

    public function __construct(private readonly Payroll $payroll) {}

    /** Everybody in one month. */
    public function index(Request $request): JsonResponse
    {
        $month = $this->monthOf($request);
        $slips = PaySlip::with('payments')->where('month', $month)->where('live', true)->get()->keyBy('member_id');
        $rows = Member::with('branch')->where('branch_id', Tenant::branch()->id)->orderBy('sort')->orderBy('id')->get()->map(function (Member $m) use ($month, $slips): ?array {
            $slip = $slips[$m->id] ?? null;
            $now = $slip ? $slip->only([...array_keys(PaySlip::PARTS), 'net']) + ['owed' => $this->payroll->owed($m)] : array_diff_key($this->payroll->figure($m, $month), ['facts' => 1]);

            // Somebody who has left, or an owner who draws nothing, is listed only when there is something to settle.
            return ! $slip && ($m->role === 'owner' || ! $m->is_active) && array_filter($now) === [] ? null
                : ['member_id' => $m->id, 'name' => $m->name, 'slip' => $slip ? ['id' => $slip->id, 'number' => $slip->number, 'due' => $slip->due()] : null] + $now;
        })->filter()->values();

        return response()->json(['month' => $month, 'rows' => $rows]);
    }

    public function show(Request $request, Member $member): JsonResponse
    {
        $month = $this->monthOf($request);
        [$start, $end] = Payroll::month($month);
        $slip = PaySlip::with('payments')->where(['member_id' => $member->id, 'month' => $month])->where('live', true)->first();
        $undone = StaffPayment::where('member_id', $member->id)->whereNotNull('undoes')->pluck('undoes')->all();
        $back = PayEntry::where('member_id', $member->id)->whereNotNull('undoes')->pluck('undoes')->all();

        return response()->json([
            'month' => $month, 'name' => $member->name, 'role' => $member->role, 'figure' => $slip ? null : $this->payroll->figure($member, $month), 'slip' => $slip ? Show::slip($slip) : null, 'owed' => $this->payroll->owed($member), 'tips' => $this->payroll->tips($member),
            'terms' => PayTerm::where('member_id', $member->id)->orderByDesc('starts_on')->orderByDesc('id')->get(['id', 'starts_on', 'salary', 'overtime', 'board', 'cut_absent']),
            'entries' => PayEntry::where('member_id', $member->id)->where('month', $month)->whereNull('undoes')->orderBy('id')->get()->map(fn (PayEntry $e): array => $e->only('id', 'kind', 'amount', 'reason') + ['undone' => in_array($e->id, $back, true)]),
            'payments' => StaffPayment::where('member_id', $member->id)->orderByDesc('id')->limit(40)->get()->map(fn (StaffPayment $p): array => Show::staffPayment($p) + ['undone' => in_array($p->id, $undone, true)]),
            'commission' => CommissionLine::with('item', 'bill')->where('member_id', $member->id)->whereDate('day', '>=', $start)->whereDate('day', '<=', $end)->orderByDesc('day')->orderByDesc('id')->limit(300)->get()
                ->map(fn (CommissionLine $l): array => $l->only('id', 'kind', 'bill_id', 'base', 'basis', 'percent', 'flat', 'amount') + ['day' => $l->day->format('Y-m-d'), 'number' => $l->bill->number, 'name' => $l->item->name]),
            'slips' => PaySlip::with('payments')->where('member_id', $member->id)->where('live', true)->orderByDesc('month')->limit(24)->get()->map(fn (PaySlip $s): array => ['month' => $s->month, 'net' => $s->net, 'due' => $s->due()]),
        ]);
    }

    // ------------------------------------------------------------------ rules

    public function rules(Commission $commission): JsonResponse
    {
        $rates = CommissionRate::orderBy('starts_on')->orderBy('id')->get();
        $now = $commission->ofDay(today())->modelKeys();

        return response()->json([
            // What holds today, what is to come, and what was.
            'rates' => $rates->map(fn (CommissionRate $r): array => $r->only('id', 'member_id', 'kind', 'service_category_id', 'service_id', 'product_id', 'percent', 'flat') + ['starts_on' => $r->starts_on->format('Y-m-d'), 'state' => in_array($r->id, $now, true) ? 'now' : ($r->starts_on->gt(today()) ? 'next' : 'past')])->reverse()->values(),
            'targets' => TargetPlan::orderByDesc('starts_on')->orderByDesc('id')->get()->map(fn (TargetPlan $p): array => $p->only('id', 'member_id', 'slabs', 'whole') + ['starts_on' => $p->starts_on->format('Y-m-d')]),
            'commission_on' => Tenant::salon()->setting('commission_on'),
        ]);
    }

    public function rate(Request $request, Commission $commission): JsonResponse
    {
        $data = $request->validate(['member_id' => ['nullable', 'integer', self::own('members')], 'kind' => 'required|in:service,product', 'service_category_id' => ['nullable', 'integer', self::own('service_categories')], 'service_id' => ['nullable', 'integer', self::own('services')],
            'product_id' => ['nullable', 'integer', self::own('products')], 'percent' => 'nullable|integer|between:0,10000', 'flat' => 'nullable|integer|between:0,100000000', 'starts_on' => 'required|date_format:Y-m-d']);
        $this->notMine($data['member_id'] ?? null);
        if (isset($data['percent'], $data['flat']) || ($data['kind'] === 'service' ? isset($data['product_id']) : isset($data['service_id']) || isset($data['service_category_id'])) || (isset($data['service_id']) && isset($data['service_category_id']))) {
            throw new Refused('RATE', 'হার ঠিকভাবে দিন: শতাংশ অথবা টাকা, একটি সার্ভিস অথবা একটি ধরন।', 'Give either a percent or an amount, for one service or one category.');
        }
        $from = $this->notTooOld($data['starts_on']);
        $added = DB::transaction(function () use ($data, $from, $commission): int {
            CommissionRate::create($data + ['created_by' => Tenant::member()->id]);

            return $from->lte(today()) ? $commission->again($from) : 0;
        }, 3);
        Audits::note('commission.rate', isset($data['member_id']) ? Member::find($data['member_id'])->name : null, ['percent' => $data['percent'] ?? null, 'flat' => $data['flat'] ?? null, 'from' => $data['starts_on'], 'bills' => $added]);

        return response()->json(['changed' => $added], 201);
    }

    public function targets(Request $request): JsonResponse
    {
        $data = $request->validate(['member_id' => ['nullable', 'integer', self::own('members')], 'month' => 'required|date_format:Y-m', 'whole' => 'required|boolean', 'slabs' => 'present|array|max:8', 'slabs.*.from' => 'required|integer|between:0,100000000000|distinct', 'slabs.*.percent' => 'required|integer|between:1,10000']);
        $this->notMine($data['member_id'] ?? null);
        if ($data['month'] < now()->format('Y-m')) {
            throw new Refused('TOO_OLD', 'টার্গেট চলতি বা সামনের মাস থেকে দেওয়া যায়।', 'A target starts this month or later.');
        }
        TargetPlan::create(['member_id' => $data['member_id'] ?? null, 'starts_on' => $data['month'].'-01', 'whole' => $data['whole'], 'created_by' => Tenant::member()->id,
            'slabs' => collect($data['slabs'])->map(fn (array $s): array => ['from' => (int) $s['from'], 'percent' => (int) $s['percent']])->sortBy('from')->values()->all()]);
        Audits::note('commission.target', isset($data['member_id']) ? Member::find($data['member_id'])->name : null, ['month' => $data['month']]);

        return response()->json(['ok' => true], 201);
    }

    public function terms(Request $request, Member $member): JsonResponse
    {
        $data = $request->validate(['starts_on' => 'required|date_format:Y-m-d|after:2000-01-01', 'salary' => 'required|integer|between:0,1000000000', 'overtime' => 'required|integer|between:0,100000000', 'board' => 'required|integer|between:-100000000,100000000', 'cut_absent' => 'required|boolean']);
        PayTerm::create($data + ['member_id' => $member->id, 'created_by' => Tenant::member()->id]);
        Audits::note('pay.terms', $member->name, ['salary' => $data['salary'], 'from' => $data['starts_on']]);

        return response()->json(['ok' => true], 201);
    }

    // ------------------------------------------------------------------ a month

    public function entry(Request $request, Member $member): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'kind' => 'required|in:bonus,extra,cut', 'month' => 'required|date_format:Y-m', 'amount' => 'required|integer|between:1,1000000000', 'reason' => 'required|string|min:2|max:160']);
        PayEntry::where('uuid', $data['uuid'])->exists() || $this->addEntry($member, $data);

        return response()->json(['ok' => true], 201);
    }

    /** A festival bonus for several people at once: a part of the salary, or the same for everybody. */
    public function bonus(Request $request): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'month' => 'required|date_format:Y-m', 'reason' => 'required|string|min:2|max:160', 'percent' => 'nullable|required_without:amount|integer|between:1,30000', 'amount' => 'nullable|integer|between:1,1000000000',
            'member_ids' => 'required|array|min:1|max:300', 'member_ids.*' => ['integer', 'distinct', self::own('members')]]);
        $end = Payroll::month($data['month'])[1];
        $given = DB::transaction(function () use ($data, $end): int {
            $given = 0;
            foreach (Member::findMany($data['member_ids']) as $member) {
                $this->notMine($member->id);
                // One key for each person, so sending it twice gives it once.
                $uuid = Uuid::uuid5($data['uuid'], (string) $member->id)->toString();
                $salary = (int) (PayTerm::where('member_id', $member->id)->whereDate('starts_on', '<=', $end)->orderByDesc('starts_on')->orderByDesc('id')->value('salary') ?? 0);
                $amount = $data['amount'] ?? Split::part($salary, $data['percent']);
                if ($amount > 0 && ! PayEntry::where('uuid', $uuid)->exists()) {
                    $this->addEntry($member, ['uuid' => $uuid, 'kind' => 'bonus', 'month' => $data['month'], 'amount' => $amount, 'reason' => $data['reason']]);
                    $given++;
                }
            }

            return $given;
        }, 3);

        return response()->json(['given' => $given], 201);
    }

    public function undoEntry(PayEntry $entry): JsonResponse
    {
        if ($entry->undoes !== null || PayEntry::where('undoes', $entry->id)->exists()) {
            throw new Refused('UNDONE', 'এটি আগেই বাদ দেওয়া হয়েছে।', 'This was already taken back.', 409);
        }
        $this->addEntry(Member::findOrFail($entry->member_id), ['uuid' => (string) Str::uuid(), 'undoes' => $entry->id, 'amount' => -$entry->amount] + $entry->only('kind', 'month', 'reason'));

        return response()->json(['ok' => true]);
    }

    public function approve(Request $request, Member $member): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'month' => 'required|date_format:Y-m', 'advance' => 'nullable|integer|min:0']);
        $slip = $this->payroll->approve($member, $data['month'], $data['uuid'], $data['advance'] ?? null);

        return response()->json(['slip' => Show::slip($slip->load('payments'))], 201);
    }

    public function pay(Request $request, PaySlip $slip): JsonResponse
    {
        $this->payroll->pay($slip, $this->money($request));

        return response()->json(['slip' => Show::slip($slip->load('payments'))]);
    }

    public function void(Request $request, PaySlip $slip): JsonResponse
    {
        $this->payroll->void($slip, $request->validate(['reason' => 'required|string|min:3|max:190'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function advance(Request $request, Member $member): JsonResponse
    {
        $data = $this->money($request);
        // "back" is said, not typed as a minus.
        $request->boolean('back') && $data['amount'] = -$data['amount'];
        $this->payroll->advance($member, $data);

        return response()->json(['owed' => $this->payroll->owed($member)], 201);
    }

    public function tips(Request $request, Member $member): JsonResponse
    {
        $this->payroll->giveTips($member, $this->money($request));

        return response()->json(['tips' => $this->payroll->tips($member)], 201);
    }

    public function undoPayment(Request $request, StaffPayment $payment): JsonResponse
    {
        $this->payroll->undo($payment, $request->validate(['reason' => 'required|string|min:3|max:190'])['reason']);

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ inside

    /** @return array{uuid: string, method: string, amount: int, trx: ?string, note: ?string} */
    private function money(Request $request): array
    {
        return $request->validate(['uuid' => 'required|uuid', 'method' => 'required|in:'.self::METHODS, 'amount' => 'required|integer|between:1,1000000000', 'trx' => 'nullable|string|max:60', 'note' => 'nullable|string|max:190', 'back' => 'nullable|boolean']) + ['trx' => null, 'note' => null];
    }

    /** @param array<string, mixed> $row */
    private function addEntry(Member $member, array $row): void
    {
        PayEntry::create($row + ['member_id' => $member->id, 'created_by' => Tenant::member()->id]);
        Audits::note('pay.'.$row['kind'], $member->name, ['month' => $row['month'], 'amount' => $row['amount'], 'reason' => $row['reason']]);
    }

    private function monthOf(Request $request): string
    {
        return $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? now()->format('Y-m');
    }

    /** For addresses that name the person inside and not in the path. */
    private function notMine(?int $member): void
    {
        if ($member === Tenant::member()->id && Tenant::member()->role !== 'owner') {
            throw new Refused('OWN_PAY', 'নিজের বেতনের হিসাব নিজে বদলানো যায় না। মালিককে বলুন।', 'You cannot change your own wages. Ask the owner.', 403);
        }
    }

    private function notTooOld(string $day): Carbon
    {
        $from = Carbon::parse($day);
        if ($from->lt(today()->startOfMonth()->subMonthNoOverflow())) {
            throw new Refused('TOO_OLD', 'গত মাসের শুরুর আগে থেকে হার দেওয়া যায় না।', 'A rate cannot start before the beginning of last month.');
        }

        return $from;
    }
}
