<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Bill;
use App\Models\Branch;
use App\Models\Cheque;
use App\Models\Closing;
use App\Models\Expense;
use App\Models\ExpensePlan;
use App\Models\LedgerLine;
use App\Models\Partner;
use App\Models\PartnerMove;
use App\Models\ProfitShare;
use App\Models\Transfer;
use App\Support\Audits;
use App\Support\Split;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The money that has no bill: counting the cash, expenses, cheques and the partners. */
class Accounts
{
    public function __construct(private readonly Billing $billing, private readonly Purchasing $purchasing) {}

    /** What there should be of one kind of money. */
    public static function balance(int $branch, string $method = 'cash'): int
    {
        return (int) LedgerLine::where(['branch_id' => $branch, 'account' => $method])->sum('amount');
    }

    /**
     * The cash was counted. What is missing or too much is written down on the day, and what leaves the drawer goes to the bank or the owner.
     *
     * @param  array{uuid: string, counted: int, notes?: ?array<string, int>, taken?: ?int, taken_to?: ?string, partner_id?: ?int, note?: ?string}  $in
     */
    public function close(array $in): Closing
    {
        return DB::transaction(function () use ($in): Closing {
            if ($same = Closing::where('uuid', $in['uuid'])->first()) {
                return $same;
            }
            $branch = Branch::whereKey(Tenant::branch()->id)->lockForUpdate()->firstOrFail();
            [$expected, $taken, $day] = [self::balance($branch->id), (int) ($in['taken'] ?? 0), today()->format('Y-m-d')];
            if ($taken > $in['counted']) {
                throw new Refused('TOO_MUCH', 'ক্যাশে যত আছে তার চেয়ে বেশি সরানো যায় না।', 'That is more than there is in the drawer.');
            }
            // Before the first count nobody knew what the drawer started with, so that is no mistake of anybody.
            $first = ! Closing::where('branch_id', $branch->id)->exists();
            $diff = $in['counted'] - $expected;
            $partner = $taken > 0 && ($in['taken_to'] ?? null) === 'owner' && isset($in['partner_id']) ? Partner::where('is_active', true)->findOrFail($in['partner_id']) : null;
            $closing = Closing::create(['uuid' => $in['uuid'], 'branch_id' => $branch->id, 'day' => $day, 'expected' => $expected, 'counted' => $in['counted'], 'diff' => $diff, 'is_first' => $first, 'notes' => $in['notes'] ?? null,
                'taken' => $taken, 'taken_to' => $taken > 0 ? $in['taken_to'] : null, 'partner_id' => $partner?->id, 'note' => $in['note'] ?? null, 'created_by' => Tenant::member()?->id]);
            Journal::post($branch->id, $day, 'closing', $closing->id, ['cash' => $diff, $first ? 'capital' : 'cash_diff' => -$diff]);
            if ($partner) {
                $this->partner($partner, ['uuid' => (string) Str::uuid(), 'kind' => 'out', 'method' => 'cash', 'amount' => $taken]);
            } elseif ($taken > 0) {
                Journal::post($branch->id, $day, 'closing', $closing->id, ['cash' => -$taken, $in['taken_to'] === 'bank' ? 'bank' : 'drawings' => $taken]);
            }
            $most = Tenant::salon()->setting('alerts')['cash'] ?? null;
            ! $first && $diff !== 0 && $most !== null && abs($diff) >= $most && Notices::tell('cash', ['diff' => $diff, 'counted' => $in['counted'], 'expected' => $expected]);
            Audits::note('cash.close', $branch->name, ['expected' => $expected, 'counted' => $in['counted'], 'diff' => $first ? 0 : $diff, 'taken' => $taken]);

            return $closing;
        }, 4);
    }

    // ------------------------------------------------------------------ expenses

    /** @param array<string, mixed> $in uuid, expense_kind_id, expense_plan_id, month, is_vat, method, amount, day, to_name, trx, note */
    public function spend(array $in, ?int $branch = null): Expense
    {
        return DB::transaction(function () use ($in, $branch): Expense {
            if ($same = Expense::where('uuid', $in['uuid'])->first()) {
                return $same;
            }
            $day = $in['day'] ?? today()->format('Y-m-d');
            $plan = isset($in['expense_plan_id']) ? ExpensePlan::whereKey($in['expense_plan_id'])->lockForUpdate()->firstOrFail() : null;
            $month = $in['month'] ?? substr($day, 0, 7);
            if ($plan && self::spent($plan->id, $month) > 0) {
                throw new Refused('PAID', "\"{$plan->name}\" এই মাসের জন্য আগেই দেওয়া হয়েছে।", "\"{$plan->name}\" was already paid for this month.", 409);
            }
            $vat = (bool) ($in['is_vat'] ?? false);
            $expense = Expense::create(['uuid' => $in['uuid'], 'branch_id' => $plan?->branch_id ?? $branch ?? Tenant::branch()->id, 'expense_kind_id' => $vat ? null : ($plan?->expense_kind_id ?? $in['expense_kind_id']), 'expense_plan_id' => $plan?->id, 'month' => $month, 'is_vat' => $vat, 'method' => $in['method'],
                'amount' => $in['amount'], 'day' => $day, 'to_name' => $in['to_name'] ?? null, 'trx' => $in['trx'] ?? null, 'note' => $in['note'] ?? null, 'created_by' => Tenant::member()?->id]);
            Journal::post($expense->branch_id, $day, 'expense', $expense->id, [$vat ? 'vat_payable' : 'expenses' => $expense->amount, $expense->method => -$expense->amount]);

            return $expense;
        }, 4);
    }

    /** What was paid of something that comes every month. */
    public static function spent(int $plan, string $month): int
    {
        return (int) Expense::where(['expense_plan_id' => $plan, 'month' => $month])->sum('amount');
    }

    public function undo(Expense $expense, string $reason): void
    {
        DB::transaction(function () use ($expense, $reason): void {
            if ($expense->undoes !== null || Expense::where('undoes', $expense->id)->lockForUpdate()->exists()) {
                throw new Refused('UNDONE', 'এটি আগেই বাতিল হয়েছে।', 'It was already undone.', 409);
            }
            $day = today()->format('Y-m-d');
            $back = Expense::create(['uuid' => (string) Str::uuid(), 'undoes' => $expense->id, 'amount' => -$expense->amount, 'day' => $day, 'note' => Str::limit($reason, 190), 'created_by' => Tenant::member()?->id] + $expense->only('branch_id', 'expense_kind_id', 'expense_plan_id', 'month', 'is_vat', 'method', 'to_name'));
            Journal::post($back->branch_id, $day, 'expense', $back->id, [$expense->is_vat ? 'vat_payable' : 'expenses' => $back->amount, $back->method => -$back->amount]);
            Tenant::salon()->setting('alerts')['refund'] && Notices::tell('expense', ['amount' => $expense->amount, 'reason' => $reason]);
            Audits::note('expense.undo', $expense->kind?->name ?? 'VAT', ['amount' => $expense->amount, 'reason' => $reason]);
        }, 4);
    }

    /** @param array{uuid: string, from: string, to: string, amount: int, fee?: ?int, day?: ?string, note?: ?string} $in */
    public function transfer(array $in): Transfer
    {
        return DB::transaction(function () use ($in): Transfer {
            if ($same = Transfer::where('uuid', $in['uuid'])->first()) {
                return $same;
            }
            $fee = (int) ($in['fee'] ?? 0);
            $row = Transfer::create(['branch_id' => Tenant::branch()->id, 'fee' => $fee, 'day' => $in['day'] ?? today()->format('Y-m-d'), 'created_by' => Tenant::member()?->id] + $in);
            Journal::post($row->branch_id, $row->day->format('Y-m-d'), 'transfer', $row->id, [$row->from => -$row->amount - $fee, $row->to => $row->amount, 'expenses' => $fee]);

            return $row;
        }, 4);
    }

    // ------------------------------------------------------------------ cheques

    /** The bank paid it: now it is money, for a supplier, for an expense or from a customer. */
    public function clear(Cheque $cheque, string $day): void
    {
        DB::transaction(function () use ($cheque, $day): void {
            $cheque = $this->waiting($cheque);
            $cheque->update(['status' => 'cleared', 'done_on' => $day]);
            $trx = "CHQ {$cheque->number}";
            if ($cheque->way === 'out') {
                $cheque->supplier_id ? $this->purchasing->pay($cheque->supplier, ['uuid' => $cheque->uuid, 'method' => 'bank', 'amount' => $cheque->amount, 'trx' => $trx, 'day' => $day])
                    : $this->spend(['uuid' => $cheque->uuid, 'expense_kind_id' => $cheque->expense_kind_id, 'method' => 'bank', 'amount' => $cheque->amount, 'day' => $day, 'to_name' => $cheque->to_name, 'trx' => $trx, 'note' => $cheque->note]);
            } else {
                // What the customer owes is paid first, the oldest bill before the others; the rest is an advance.
                $left = $cheque->amount;
                foreach (Bill::with('payments', 'refunds')->where(['customer_id' => $cheque->customer_id, 'status' => 'issued'])->whereNull('bridal_file_id')->orderBy('id')->get() as $bill) {
                    $part = min($left, $bill->due());
                    $part > 0 && $this->billing->payDue($bill, (string) Str::uuid(), 'bank', $part, null);
                    $left -= $part;
                }
                $left > 0 && $this->billing->advance($cheque->customer, null, (string) Str::uuid(), 'bank', $left, null, $trx);
            }
            Audits::note('cheque.clear', $cheque->number, ['way' => $cheque->way, 'amount' => $cheque->amount]);
        }, 4);
    }

    public function drop(Cheque $cheque, string $status, ?string $note): void
    {
        DB::transaction(function () use ($cheque, $status, $note): void {
            $cheque = $this->waiting($cheque);
            $cheque->update(['status' => $status, 'done_on' => today(), 'note' => $note ?? $cheque->note]);
            Audits::note("cheque.$status", $cheque->number, ['way' => $cheque->way, 'amount' => $cheque->amount, 'reason' => $note]);
        }, 4);
    }

    private function waiting(Cheque $cheque): Cheque
    {
        $cheque = Cheque::whereKey($cheque->id)->lockForUpdate()->firstOrFail();

        return $cheque->status === 'waiting' ? $cheque : throw new Refused('DONE', 'এই চেকের কাজ আগেই শেষ হয়েছে।', 'This cheque was already dealt with.', 409);
    }

    // ------------------------------------------------------------------ partners

    /** Puts money in or takes some out. @param array{uuid: string, kind: string, method: string, amount: int, note?: ?string} $in */
    public function partner(Partner $partner, array $in): PartnerMove
    {
        return DB::transaction(function () use ($partner, $in): PartnerMove {
            if ($same = PartnerMove::where('uuid', $in['uuid'])->first()) {
                return $same;
            }
            $day = today()->format('Y-m-d');
            $amount = $in['kind'] === 'out' ? -$in['amount'] : $in['amount'];
            $move = PartnerMove::create(['uuid' => $in['uuid'], 'branch_id' => Tenant::branch()->id, 'partner_id' => $partner->id, 'kind' => $in['kind'], 'method' => $in['method'], 'amount' => $amount, 'day' => $day, 'note' => $in['note'] ?? null, 'created_by' => Tenant::member()?->id]);
            Journal::post($move->branch_id, $day, 'partner', $move->id, [$in['method'] => $amount, 'partners' => -$amount]);
            Audits::note("partner.{$in['kind']}", $partner->name, ['amount' => $in['amount'], 'method' => $in['method']]);

            return $move;
        }, 4);
    }

    public function undoPartner(PartnerMove $move, string $reason): void
    {
        DB::transaction(function () use ($move, $reason): void {
            if ($move->undoes !== null || $move->kind === 'share' || PartnerMove::where('undoes', $move->id)->lockForUpdate()->exists()) {
                throw new Refused('UNDONE', 'এটি ফিরিয়ে নেওয়া যাবে না।', 'This cannot be taken back.', 409);
            }
            $day = today()->format('Y-m-d');
            $back = PartnerMove::create(['uuid' => (string) Str::uuid(), 'undoes' => $move->id, 'amount' => -$move->amount, 'day' => $day, 'note' => Str::limit($reason, 190), 'created_by' => Tenant::member()?->id] + $move->only('branch_id', 'partner_id', 'kind', 'method'));
            Journal::post($back->branch_id, $day, 'partner', $back->id, [$back->method => $back->amount, 'partners' => -$back->amount]);
            Audits::note('partner.undo', $move->partner->name, ['amount' => abs($move->amount), 'reason' => $reason]);
        }, 4);
    }

    /** Gives the profit of a month that is over to the partners, a loss too. */
    public function share(string $month): ProfitShare
    {
        return DB::transaction(function () use ($month): ProfitShare {
            $partners = Partner::where('is_active', true)->where('share', '>', 0)->orderBy('id')->lockForUpdate()->get();
            if ($partners->sum('share') !== 10000) {
                throw new Refused('SHARES', 'পার্টনারদের ভাগ মিলে ১০০% হতে হবে।', 'The shares of the partners must add up to 100%.');
            }
            if ($month >= today()->format('Y-m')) {
                throw new Refused('NOT_OVER', 'মাস শেষ হলে লাভ ভাগ করা যাবে।', 'The profit can be shared when the month is over.');
            }
            if (ProfitShare::where(['month' => $month, 'live' => true])->exists()) {
                throw new Refused('SHARED', 'এই মাসের লাভ আগেই ভাগ হয়েছে।', 'The profit of this month was already shared.', 409);
            }
            $from = Carbon::parse("$month-01");
            $profit = Reports::pnl($from, $from->copy()->endOfMonth())['net'];
            if ($profit === 0) {
                throw new Refused('NOTHING', 'এই মাসে লাভ বা ক্ষতি নেই।', 'There was neither profit nor loss in this month.');
            }
            $row = ProfitShare::create(['month' => $month, 'profit' => $profit, 'live' => true, 'created_by' => Tenant::member()?->id]);
            $sign = $profit < 0 ? -1 : 1;
            foreach (Split::by(abs($profit), $partners->pluck('share')->all()) as $n => $part) {
                $this->give($row, $partners[$n]->id, $sign * $part);
            }
            Audits::note('profit.share', $month, ['profit' => $profit]);

            return $row;
        }, 4);
    }

    public function unshare(ProfitShare $row, string $reason): void
    {
        DB::transaction(function () use ($row, $reason): void {
            $row = ProfitShare::whereKey($row->id)->lockForUpdate()->firstOrFail();
            if (! $row->live) {
                throw new Refused('UNDONE', 'এটি আগেই বাতিল হয়েছে।', 'It was already undone.', 409);
            }
            foreach (PartnerMove::where('profit_share_id', $row->id)->get() as $move) {
                $this->give($row, $move->partner_id, -$move->amount, $move->id);
            }
            $row->update(['live' => null]);
            Audits::note('profit.undo', $row->month, ['profit' => $row->profit, 'reason' => $reason]);
        }, 4);
    }

    private function give(ProfitShare $row, int $partner, int $amount, ?int $undoes = null): void
    {
        $day = today()->format('Y-m-d');
        $move = PartnerMove::create(['uuid' => (string) Str::uuid(), 'branch_id' => Tenant::branch()->id, 'partner_id' => $partner, 'profit_share_id' => $row->id, 'kind' => 'share', 'amount' => $amount, 'day' => $day, 'undoes' => $undoes, 'note' => $row->month, 'created_by' => Tenant::member()?->id]);
        Journal::post($move->branch_id, $day, 'partner', $move->id, ['shared_profit' => $amount, 'partners' => -$amount]);
    }
}
