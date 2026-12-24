<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Cheque;
use App\Models\Closing;
use App\Models\Expense;
use App\Models\ExpenseKind;
use App\Models\ExpensePlan;
use App\Models\Partner;
use App\Models\PartnerMove;
use App\Models\ProfitShare;
use App\Models\Transfer;
use App\Services\Accounts;
use App\Services\Reports;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** The books: the drawer, expenses, cheques, partners and the profit. */
class AccountController extends Controller
{
    private const MONEY = 'cash,bkash,nagad,rocket,card,bank';

    private const NOTES = [1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];

    public function __construct(private readonly Accounts $accounts) {}

    // ------------------------------------------------------------------ the drawer

    public function cash(): JsonResponse
    {
        $branch = Tenant::branch()->id;
        $last = Closing::with('maker')->where('branch_id', $branch)->orderByDesc('id')->limit(Tenant::member()->role === 'reception' ? 1 : 60)->get();

        return response()->json(['expected' => Accounts::balance($branch), 'closings' => $last->map(self::closing(...))->all(),
            'kinds' => ExpenseKind::where('is_active', true)->orderBy('sort')->orderBy('id')->get(['id', 'name', 'name_en']),
            'partners' => Tenant::member()->role === 'owner' ? Partner::where('is_active', true)->orderBy('name')->get(['id', 'name']) : []]);
    }

    public function close(Request $request): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'counted' => 'required|integer|between:0,100000000000', 'notes' => 'nullable|array:'.implode(',', self::NOTES), 'notes.*' => 'integer|between:0,100000', 'taken' => 'nullable|integer|min:0', 'taken_to' => 'nullable|required_with:taken|in:bank,owner',
            'partner_id' => ['nullable', 'integer', self::own('partners')], 'note' => 'nullable|string|max:190']);
        if (Tenant::member()->role !== 'owner') {
            unset($data['partner_id']);
        }

        return response()->json(['closing' => self::closing($this->accounts->close($data)->load('maker'))], 201);
    }

    public function transfer(Request $request): JsonResponse
    {
        $this->accounts->transfer($request->validate(['uuid' => 'required|uuid', 'from' => 'required|in:'.self::MONEY, 'to' => 'required|different:from|in:'.self::MONEY, 'amount' => 'required|integer|between:100,100000000000', 'fee' => 'nullable|integer|between:0,1000000000', 'day' => 'nullable|date_format:Y-m-d|before_or_equal:today|after:-60 days', 'note' => 'nullable|string|max:190']));

        return response()->json(['ok' => true], 201);
    }

    // ------------------------------------------------------------------ expenses

    public function expenses(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? today()->format('Y-m');
        $from = Carbon::parse("$month-01");
        $branch = Tenant::branch()->id;
        $rows = Expense::with('maker')->where('branch_id', $branch)->whereDate('day', '>=', $from)->whereDate('day', '<=', $from->copy()->endOfMonth())->orderByDesc('day')->orderByDesc('id')->get();
        $undone = Expense::whereIn('undoes', $rows->modelKeys())->pluck('undoes')->all();
        $moved = Transfer::where('branch_id', $branch)->whereDate('day', '>=', $from)->whereDate('day', '<=', $from->copy()->endOfMonth())->orderByDesc('id')->get();

        return response()->json(['month' => $month, 'kinds' => ExpenseKind::orderBy('sort')->orderBy('id')->get(['id', 'name', 'name_en', 'is_active']), 'plans' => self::plans($month),
            'rows' => $rows->map(fn (Expense $e): array => $e->only('id', 'expense_kind_id', 'expense_plan_id', 'month', 'is_vat', 'method', 'amount', 'to_name', 'trx', 'note', 'undoes') + ['day' => $e->day->format('Y-m-d'), 'undone' => in_array($e->id, $undone, true), 'by' => $e->maker?->name])->all(),
            'transfers' => $moved->map(fn (Transfer $t): array => $t->only('id', 'from', 'to', 'amount', 'fee', 'note') + ['day' => $t->day->format('Y-m-d')])->all(),
            'total' => (int) $rows->where('is_vat', false)->sum('amount') + (int) $moved->sum('fee')]);
    }

    /** The counter may write down small things paid from the drawer. */
    public function spend(Request $request): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'expense_kind_id' => ['nullable', 'required_without_all:expense_plan_id,is_vat', 'integer', self::own('expense_kinds')], 'expense_plan_id' => ['nullable', 'integer', self::own('expense_plans')], 'is_vat' => 'nullable|boolean', 'month' => 'nullable|date_format:Y-m', 'method' => 'required|in:'.self::MONEY,
            'amount' => 'required|integer|between:100,100000000000', 'day' => 'nullable|date_format:Y-m-d|before_or_equal:today|after:-400 days', 'to_name' => 'nullable|string|max:120', 'trx' => 'nullable|string|max:60', 'note' => 'nullable|string|max:190']);
        if (Tenant::member()->role === 'reception' && ($data['method'] !== 'cash' || isset($data['expense_plan_id']) || ($data['is_vat'] ?? false) || ($data['day'] ?? today()->format('Y-m-d')) !== today()->format('Y-m-d'))) {
            throw new Refused('NOT_ALLOWED', 'রিসেপশন শুধু আজকের নগদ খরচ লিখতে পারে।', 'The reception can only write down cash that was spent today.', 403);
        }

        return response()->json(['id' => $this->accounts->spend($data)->id], 201);
    }

    public function undoExpense(Request $request, Expense $expense): JsonResponse
    {
        $this->accounts->undo($expense, $request->validate(['reason' => 'required|string|min:3|max:190'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function saveKind(Request $request, ?ExpenseKind $kind = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'is_active' => 'required|boolean']);
        $kind?->exists ? $kind->update($data + ($kind->name === $data['name'] ? [] : ['name_en' => null])) : $kind = ExpenseKind::create($data + ['sort' => 100]);

        return response()->json(['id' => $kind->id]);
    }

    public function savePlan(Request $request, ?ExpensePlan $plan = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'expense_kind_id' => ['required', 'integer', self::own('expense_kinds')], 'amount' => 'nullable|integer|between:100,100000000000', 'due_day' => 'required|integer|between:1,28', 'is_active' => 'required|boolean']);
        $plan?->exists ? $plan->update($data) : $plan = ExpensePlan::create($data + ['branch_id' => Tenant::branch()->id]);

        return response()->json(['id' => $plan->id]);
    }

    // ------------------------------------------------------------------ cheques

    public function cheques(): JsonResponse
    {
        $rows = Cheque::with('customer', 'supplier', 'kind')->where('branch_id', Tenant::branch()->id)->orderByRaw("case when status = 'waiting' then 0 else 1 end")->orderBy('due_on')->limit(300)->get();

        return response()->json(['kinds' => ExpenseKind::where('is_active', true)->orderBy('sort')->orderBy('id')->get(['id', 'name', 'name_en']), 'cheques' => $rows->map(fn (Cheque $c): array => $c->only('id', 'way', 'bank', 'number', 'amount', 'status', 'note', 'expense_kind_id') + [
            'who' => $c->customer?->name ?? $c->supplier?->name ?? $c->to_name ?? $c->kind?->name, 'due_on' => $c->due_on->format('Y-m-d'), 'done_on' => $c->done_on?->format('Y-m-d')])->all()]);
    }

    public function addCheque(Request $request): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'way' => 'required|in:in,out', 'customer_id' => ['nullable', 'required_if:way,in', 'integer', self::own('customers')], 'supplier_id' => ['nullable', 'integer', self::own('suppliers')], 'expense_kind_id' => ['nullable', 'integer', self::own('expense_kinds')], 'to_name' => 'nullable|string|max:120',
            'bank' => 'nullable|string|max:80', 'number' => 'required|string|max:40', 'amount' => 'required|integer|between:100,100000000000', 'due_on' => 'required|date_format:Y-m-d|after:-400 days', 'note' => 'nullable|string|max:190']);
        if ($data['way'] === 'out' && empty($data['supplier_id']) === empty($data['expense_kind_id'])) {
            throw new Refused('WHAT', 'সাপ্লায়ার অথবা খরচের ধরন, একটি বাছুন।', 'Choose either a supplier or a kind of expense.');
        }
        $data = $data['way'] === 'in' ? ['supplier_id' => null, 'expense_kind_id' => null] + $data : ['customer_id' => null] + $data;
        $cheque = Cheque::where('uuid', $data['uuid'])->first() ?? Cheque::create($data + ['branch_id' => Tenant::branch()->id, 'created_by' => Tenant::member()->id]);

        return response()->json(['id' => $cheque->id], 201);
    }

    public function chequeDone(Request $request, Cheque $cheque): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:cleared,bounced,cancelled', 'day' => 'nullable|date_format:Y-m-d|before_or_equal:today|after:-60 days', 'note' => 'nullable|required_if:status,cancelled|string|max:190']);
        $data['status'] === 'cleared' ? $this->accounts->clear($cheque, $data['day'] ?? today()->format('Y-m-d')) : $this->accounts->drop($cheque, $data['status'], $data['note'] ?? null);

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ partners

    public function partners(): JsonResponse
    {
        $sums = PartnerMove::groupBy('partner_id', 'kind')->selectRaw('partner_id, kind, sum(amount) as total')->toBase()->get()->groupBy('partner_id');
        $moves = PartnerMove::orderByDesc('id')->limit(200)->get();
        $undone = PartnerMove::whereIn('undoes', $moves->modelKeys())->pluck('undoes')->all();
        $last = today()->startOfMonth()->subMonthNoOverflow();

        return response()->json([
            'partners' => Partner::orderBy('id')->get()->map(fn (Partner $p): array => $p->only('id', 'name', 'phone', 'share', 'is_active') + ['in' => (int) ($sums[$p->id] ?? collect())->where('kind', 'in')->sum('total'), 'out' => -(int) ($sums[$p->id] ?? collect())->where('kind', 'out')->sum('total'), 'profit' => (int) ($sums[$p->id] ?? collect())->where('kind', 'share')->sum('total'), 'balance' => (int) ($sums[$p->id] ?? collect())->sum('total')])->all(),
            'moves' => $moves->map(fn (PartnerMove $m): array => $m->only('id', 'partner_id', 'kind', 'method', 'amount', 'note', 'undoes') + ['day' => $m->day->format('Y-m-d'), 'undone' => in_array($m->id, $undone, true)])->all(),
            'shares' => ProfitShare::where('live', true)->orderByDesc('month')->limit(24)->get(['id', 'month', 'profit']),
            'last' => ['month' => $last->format('Y-m'), 'profit' => Reports::pnl($last, $last->copy()->endOfMonth())['net'], 'shared' => ProfitShare::where(['month' => $last->format('Y-m'), 'live' => true])->exists()],
        ]);
    }

    public function savePartner(Request $request, ?Partner $partner = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'phone' => 'nullable|string|max:20', 'share' => 'required|integer|between:0,10000', 'is_active' => 'required|boolean']);
        isset($data['phone']) && $data['phone'] = Phone::clean($data['phone']) ?? $data['phone'];
        if ($data['is_active'] && $data['share'] + (int) Partner::where('is_active', true)->when($partner?->id, fn ($q, $id) => $q->whereKeyNot($id))->sum('share') > 10000) {
            throw new Refused('SHARES', 'সব পার্টনারের ভাগ মিলে ১০০%-এর বেশি হয়ে যাচ্ছে।', 'All shares together would be more than 100%.');
        }
        $partner?->exists ? $partner->update($data) : $partner = Partner::create($data);

        return response()->json(['id' => $partner->id]);
    }

    public function partnerMoney(Request $request, Partner $partner): JsonResponse
    {
        $this->accounts->partner($partner, $request->validate(['uuid' => 'required|uuid', 'kind' => 'required|in:in,out', 'method' => 'required|in:'.self::MONEY, 'amount' => 'required|integer|between:100,100000000000', 'note' => 'nullable|string|max:190']));

        return response()->json(['ok' => true], 201);
    }

    public function undoPartner(Request $request, PartnerMove $move): JsonResponse
    {
        $this->accounts->undoPartner($move, $request->validate(['reason' => 'required|string|min:3|max:190'])['reason']);

        return response()->json(['ok' => true]);
    }

    public function share(Request $request): JsonResponse
    {
        return response()->json(['id' => $this->accounts->share($request->validate(['month' => 'required|date_format:Y-m'])['month'])->id], 201);
    }

    public function unshare(Request $request, ProfitShare $share): JsonResponse
    {
        $this->accounts->unshare($share, $request->validate(['reason' => 'required|string|min:3|max:190'])['reason']);

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ the profit

    public function profit(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from', 'all' => 'nullable|boolean']);
        [$from, $to] = [Carbon::parse($data['from']), Carbon::parse($data['to'])];
        if ($from->diffInDays($to) > 400) {
            throw new Refused('LONG', 'একবারে সর্বোচ্চ এক বছরের হিসাব দেখা যায়।', 'At most one year at a time.');
        }
        $branch = self::reach($data);

        return response()->json(['sheet' => Reports::pnl($from, $to, $branch), 'standing' => Reports::standing($branch), 'months' => Reports::months(6, $branch)]);
    }

    public function by(Request $request): JsonResponse
    {
        $data = $request->validate(['what' => 'required|in:service,product,member,place,branch', 'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from', 'all' => 'nullable|boolean']);
        [$from, $to] = [Carbon::parse($data['from']), Carbon::parse($data['to'])];
        abort_if($from->diffInDays($to) > 400, 422);

        return response()->json(['rows' => Reports::by($data['what'], $from, $to, $data['what'] === 'branch' && Tenant::member()->role === 'owner' ? null : self::reach($data))]);
    }

    // ------------------------------------------------------------------ inside

    /** The owner may look at all branches together, everybody else at their own. @param array<string, mixed> $data */
    private static function reach(array $data): ?int
    {
        return ($data['all'] ?? false) && Tenant::member()->role === 'owner' ? null : Tenant::branch()->id;
    }

    /** What comes every month, and whether it was paid. @return list<array<string, mixed>> */
    public static function plans(string $month): array
    {
        return ExpensePlan::where('branch_id', Tenant::branch()->id)->orderBy('due_day')->get()->map(fn (ExpensePlan $p): array => $p->only('id', 'name', 'expense_kind_id', 'amount', 'due_day', 'is_active') + ['paid' => Accounts::spent($p->id, $month)])->all();
    }

    /** @return array<string, mixed> */
    private static function closing(Closing $c): array
    {
        return $c->only('id', 'expected', 'counted', 'diff', 'is_first', 'notes', 'taken', 'taken_to', 'note') + ['day' => $c->day->format('Y-m-d'), 'at' => $c->created_at->format('Y-m-d\TH:i'), 'by' => $c->maker?->name];
    }
}
