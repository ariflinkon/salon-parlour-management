<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Attendance;
use App\Models\BillTip;
use App\Models\CommissionLine;
use App\Models\Leave;
use App\Models\LedgerLine;
use App\Models\Member;
use App\Models\PayEntry;
use App\Models\PaySlip;
use App\Models\PayTerm;
use App\Models\Roster;
use App\Models\StaffPayment;
use App\Models\TargetPlan;
use App\Support\Audits;
use App\Support\Counter;
use App\Support\Split;
use App\Support\Tenant;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Wages by the month. A slip takes the salary of its month, and of commission, tips and bonuses everything until the end of the month
 * that no slip has had yet. So whatever comes late, a refund or a bill made offline, is simply in the next slip.
 */
class Payroll
{
    /** What a month comes to right now, before anybody approves it. @return array<string, mixed> the parts of a slip, with facts, owed and net */
    public function figure(Member $member, string $month, ?int $advance = null): array
    {
        [$start, $end] = self::month($month);
        $slips = PaySlip::where('member_id', $member->id)->where('live', true)->where('month', '!=', $month)->get();
        $terms = PayTerm::where('member_id', $member->id)->whereDate('starts_on', '<=', $end)->orderBy('starts_on')->orderBy('id')->get();
        $days = $this->days($member, $start, $end, $terms);

        $lines = CommissionLine::where('member_id', $member->id)->whereDate('day', '<=', $end);
        $commission = (int) (clone $lines)->sum('amount') - (int) $slips->sum('commission');
        $now = (clone $lines)->whereDate('day', '>=', $start)->selectRaw('coalesce(sum(sale), 0) as sale, coalesce(sum(amount), 0) as amount')->toBase()->first();
        $target = $this->target($member, $start, (int) $now->sale);
        $entries = PayEntry::where('member_id', $member->id)->where('month', '<=', $month)->groupBy('kind')->selectRaw('kind, sum(amount) as total')->pluck('total', 'kind');

        $parts = ['salary' => $days['salary'], 'absent' => $days['absent'], 'overtime' => $days['overtime'], 'commission' => $commission, 'target' => $target['amount'], 'tips' => $this->tips($member, $end, $slips), 'board' => $days['board']];
        foreach (['bonus', 'extra', 'cut'] as $kind) {
            $parts[$kind] = (int) ($entries[$kind] ?? 0) - (int) $slips->sum($kind);
        }
        $gross = self::sum($parts);
        $owed = $this->owed($member, $slips);
        $parts['advance'] = max(0, min($advance ?? $owed, $owed, $gross));
        // More was taken off than earned: the rest is owed by them, like an advance.
        $parts['carried'] = max(0, -$gross);

        return $parts + ['net' => self::sum($parts), 'owed' => $owed, 'facts' => $days['facts'] + ['commission_now' => (int) $now->amount, 'commission_before' => $commission - (int) $now->amount, 'sales' => (int) $now->sale, 'target' => $target]];
    }

    public function approve(Member $member, string $month, string $uuid, ?int $advance): PaySlip
    {
        return DB::transaction(function () use ($member, $month, $uuid, $advance): PaySlip {
            if ($same = PaySlip::where('uuid', $uuid)->first()) {
                return $same;
            }
            Member::whereKey($member->id)->lockForUpdate()->first();
            if ($month > now()->format('Y-m')) {
                throw new Refused('TOO_EARLY', 'সামনের মাসের বেতন এখনো অনুমোদন করা যায় না।', 'The wages of a month to come cannot be approved yet.');
            }
            $live = PaySlip::where('member_id', $member->id)->where('live', true)->where('month', '>=', $month)->orderBy('month')->first();
            if ($live) {
                throw $live->month === $month ? new Refused('APPROVED', 'এই মাসের বেতন আগেই অনুমোদন হয়েছে।', 'This month was already approved.', 409)
                    : new Refused('LATER', 'পরের মাসের স্লিপ আগেই হয়েছে। আগে সেটি বাতিল করুন।', 'A later month already has a slip. Void that one first.', 409);
            }
            $figure = $this->figure($member, $month, $advance);
            $parts = array_intersect_key($figure, PaySlip::PARTS);
            if (array_filter($parts) === []) {
                throw new Refused('EMPTY', 'এই মাসে দেওয়ার মতো কিছু নেই। আগে বেতন ঠিক করুন।', 'There is nothing to pay for this month. Set the salary first.');
            }
            $slip = PaySlip::create(['uuid' => $uuid, 'branch_id' => $member->branch_id, 'member_id' => $member->id, 'number' => Counter::next('slip'), 'month' => $month, 'live' => true, 'net' => $figure['net'], 'facts' => $figure['facts'], 'created_by' => Tenant::member()?->id] + $parts);
            $day = min(today(), self::month($month)[1])->format('Y-m-d');
            Journal::post($slip->branch_id, $day, 'slip', $slip->id, [
                'wages' => $slip->net - $slip->tips + $slip->advance - $slip->carried, 'tips_payable' => $slip->tips, 'staff_advances' => $slip->carried - $slip->advance, 'wages_payable' => -$slip->net,
            ]);
            Audits::note('slip.approve', $member->name, ['month' => $month, 'net' => $slip->net]);

            return $slip->refresh();
        }, 4);
    }

    public function void(PaySlip $slip, string $reason): PaySlip
    {
        return DB::transaction(function () use ($slip, $reason): PaySlip {
            Member::whereKey($slip->member_id)->lockForUpdate()->first();
            $slip = PaySlip::with('payments')->findOrFail($slip->id);
            if (! $slip->live) {
                return $slip;
            }
            if ((int) $slip->payments->sum('amount') !== 0) {
                throw new Refused('PAID', 'এই স্লিপের টাকা দেওয়া হয়েছে। আগে পেমেন্টটি ফিরিয়ে নিন।', 'Money was paid on this slip. Take the payment back first.', 409);
            }
            if (PaySlip::where('member_id', $slip->member_id)->where('live', true)->where('month', '>', $slip->month)->exists()) {
                throw new Refused('LATER', 'পরের মাসের স্লিপ আগেই হয়েছে। আগে সেটি বাতিল করুন।', 'A later month already has a slip. Void that one first.', 409);
            }
            $this->turn('slip', $slip->id, $slip->branch_id, today()->format('Y-m-d'));
            $slip->update(['live' => null, 'voided_by' => Tenant::member()?->id, 'voided_at' => now(), 'void_reason' => $reason]);
            Audits::note('slip.void', $slip->member->name, ['month' => $slip->month, 'net' => $slip->net, 'reason' => $reason]);

            return $slip;
        }, 4);
    }

    // ------------------------------------------------------------------ money that goes out

    /** @param array{uuid: string, method: string, amount: int, trx?: ?string, note?: ?string} $in */
    public function pay(PaySlip $slip, array $in): StaffPayment
    {
        return $this->give($slip->member, 'salary', $in, 'wages_payable', function () use ($slip, $in): PaySlip {
            $slip = PaySlip::with('payments')->findOrFail($slip->id);
            if ($in['amount'] > $slip->due()) {
                throw new Refused('TOO_MUCH', 'স্লিপের বাকির চেয়ে বেশি দেওয়া যায় না।', 'That is more than what is left on the slip.');
            }

            return $slip;
        });
    }

    /** Money before the wages, or with a minus what they bring back. */
    public function advance(Member $member, array $in): StaffPayment
    {
        return $this->give($member, 'advance', $in, 'staff_advances', function () use ($member, $in): void {
            if ($in['amount'] < 0 && -$in['amount'] > $this->owed($member)) {
                throw new Refused('TOO_MUCH', 'এত টাকা অগ্রিম নেওয়া নেই।', 'They do not have that much in advance.');
            }
        });
    }

    /** The tips of customers, handed over before the slip. */
    public function giveTips(Member $member, array $in): StaffPayment
    {
        return $this->give($member, 'tips', $in, 'tips_payable', function () use ($member, $in): void {
            if ($in['amount'] <= 0 || $in['amount'] > $this->tips($member)) {
                throw new Refused('TOO_MUCH', 'তাঁর এত টিপস জমা নেই।', 'They do not have that much in tips.');
            }
        });
    }

    /** A payment typed wrong is taken back with a row of its own. */
    public function undo(StaffPayment $payment, string $reason): StaffPayment
    {
        $account = ['salary' => 'wages_payable', 'advance' => 'staff_advances', 'tips' => 'tips_payable'][$payment->kind];

        return $this->give(Member::findOrFail($payment->member_id), $payment->kind, ['uuid' => (string) Str::uuid(), 'method' => $payment->method, 'amount' => -$payment->amount, 'note' => $reason], $account, function () use ($payment): ?PaySlip {
            if ($payment->undoes !== null || StaffPayment::where('undoes', $payment->id)->exists()) {
                throw new Refused('UNDONE', 'এই পেমেন্ট আগেই ফিরিয়ে নেওয়া হয়েছে।', 'This payment was already taken back.', 409);
            }
            if ($payment->kind === 'advance' && $payment->amount > $this->owed(Member::findOrFail($payment->member_id))) {
                throw new Refused('USED', 'এই অগ্রিম বেতন থেকে কাটা হয়ে গেছে।', 'This advance was already taken off the wages.', 409);
            }

            return $payment->slip;
        }, $payment->id);
    }

    private function give(Member $member, string $kind, array $in, string $account, Closure $check, ?int $undoes = null): StaffPayment
    {
        return DB::transaction(function () use ($member, $kind, $in, $account, $check, $undoes): StaffPayment {
            if ($same = StaffPayment::where('uuid', $in['uuid'])->first()) {
                return $same;
            }
            Member::whereKey($member->id)->lockForUpdate()->first();
            $slip = $check();
            $day = today()->format('Y-m-d');
            $payment = StaffPayment::create(['uuid' => $in['uuid'], 'branch_id' => Tenant::branch()->id, 'member_id' => $member->id, 'pay_slip_id' => $slip?->id, 'kind' => $kind, 'method' => $in['method'], 'amount' => $in['amount'], 'trx' => $in['trx'] ?? null,
                'day' => $day, 'note' => $in['note'] ?? null, 'undoes' => $undoes, 'created_by' => Tenant::member()?->id]);
            Journal::post($payment->branch_id, $day, 'staff', $payment->id, [$account => $in['amount'], $in['method'] => -$in['amount']]);
            Audits::note($undoes ? 'staff.undo' : "staff.$kind", $member->name, ['amount' => $in['amount'], 'reason' => $in['note'] ?? null]);

            return $payment;
        }, 4);
    }

    // ------------------------------------------------------------------ what stands open

    /** Advances that no slip has taken off yet. @param Collection<int, PaySlip>|null $slips */
    public function owed(Member $member, ?Collection $slips = null): int
    {
        $slips ??= PaySlip::where('member_id', $member->id)->where('live', true)->get();

        return (int) StaffPayment::where('member_id', $member->id)->where('kind', 'advance')->sum('amount') + (int) $slips->sum('carried') - (int) $slips->sum('advance');
    }

    /** Tips that are still with the salon. Until a day: what is paid out counts for the oldest first. */
    public function tips(Member $member, ?Carbon $end = null, ?Collection $slips = null): int
    {
        $slips ??= PaySlip::where('member_id', $member->id)->where('live', true)->get();
        $got = fn (?Carbon $until): int => (int) BillTip::where('member_id', $member->id)->whereIn('bill_id', DB::table('bills')->where('salon_id', Tenant::id())->where('status', 'issued')->when($until, fn ($q) => $q->whereDate('day', '<=', $until))->select('id'))->sum('amount');
        $given = (int) StaffPayment::where('member_id', $member->id)->where('kind', 'tips')->sum('amount') + (int) $slips->sum('tips');
        $all = $got(null) - $given;

        return $end === null ? $all : max($got($end) - $given, min(0, $all));
    }

    /** The first and the last day. @return array{0: Carbon, 1: Carbon} */
    public static function month(string $month): array
    {
        $start = Carbon::parse("$month-01")->startOfDay();

        return [$start, $start->copy()->endOfMonth()->startOfDay()];
    }

    /** The steps that hold for somebody in a month: their own plan before the one for everybody. */
    public static function plan(int $member, Carbon $start): ?TargetPlan
    {
        $plans = TargetPlan::whereDate('starts_on', '<=', $start)->where(fn ($q) => $q->whereNull('member_id')->orWhere('member_id', $member))->orderBy('starts_on')->orderBy('id')->get();
        $own = $plans->where('member_id', $member)->last();

        return $own && $own->slabs !== [] ? $own : $plans->whereNull('member_id')->last();
    }

    /** @return array{amount: int, reached: ?int, next: ?int, whole: bool} */
    private function target(Member $member, Carbon $start, int $sales): array
    {
        $plan = self::plan($member->id, $start);
        $slabs = collect($plan->slabs ?? [])->sortBy('from')->values();
        $amount = 0;
        foreach ($slabs as $n => $slab) {
            if ($sales <= $slab['from']) {
                break;
            }
            $upTo = min($sales, $slabs[$n + 1]['from'] ?? $sales);
            $amount = $plan->whole ? Split::part($sales, $slab['percent']) : $amount + Split::part($upTo - $slab['from'], $slab['percent']);
        }

        return ['amount' => $amount, 'reached' => $slabs->where('from', '<', $sales)->last()['from'] ?? null, 'next' => $slabs->where('from', '>=', $sales)->first()['from'] ?? null, 'whole' => (bool) $plan?->whole];
    }

    /** Salary, days and hours of a month. @param Collection<int, PayTerm> $terms @return array{salary: int, absent: int, overtime: int, board: int, facts: array<string, mixed>} */
    private function days(Member $member, Carbon $start, Carbon $end, Collection $terms): array
    {
        $range = fn ($q) => $q->whereDate('day', '>=', $start)->whereDate('day', '<=', $end);
        $marks = $range(Attendance::where('member_id', $member->id))->get()->keyBy(fn (Attendance $a) => $a->day->format('Y-m-d'));
        $rosters = $range(Roster::where('member_id', $member->id))->get()->keyBy(fn (Roster $r) => $r->day->format('Y-m-d'));
        $leaves = Leave::where('member_id', $member->id)->where('status', 'approved')->whereDate('from_day', '<=', $end)->whereDate('to_day', '>=', $start)->get();
        $length = $start->daysInMonth;
        [$salary, $board, $absent, $overtime] = [0, 0, 0, 0];       // sums before dividing, so rounding happens once
        $facts = ['days' => $length, 'worked' => 0, 'absent' => 0, 'half' => 0, 'leave' => 0, 'unpaid' => 0, 'overtime_min' => 0, 'undecided' => 0, 'unmarked' => 0, 'employed' => 0];
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $term = $terms->last(fn (PayTerm $t): bool => $t->starts_on->lte($day));
            $facts['employed'] += $term && $term->salary > 0 ? 1 : 0;
            $salary += $term->salary ?? 0;
            $board += $term->board ?? 0;
            $key = $day->format('Y-m-d');
            $mark = $marks[$key] ?? null;
            $hours = Duty::hours($member, $member->branch, $day, $rosters[$key] ?? null);
            $leave = $leaves->first(fn (Leave $l): bool => $l->from_day->lte($day) && $l->to_day->gte($day));
            $lost = 0;                                              // in halves of a day
            if ($mark) {
                $facts[['present' => 'worked', 'half' => 'half', 'absent' => 'absent'][$mark->status]]++;
                $lost = ['present' => 0, 'half' => 1, 'absent' => 2][$mark->status];
                $facts['overtime_min'] += $mark->overtime_min ?? 0;
                $overtime += ($mark->overtime_min ?? 0) * ($term->overtime ?? 0);
                $facts['undecided'] += $mark->overtime_min === null && Duty::beyond($mark, $hours) > 0 ? 1 : 0;
            } elseif ($leave && $hours !== null) {
                $facts[$leave->is_paid ? 'leave' : 'unpaid']++;
                $lost = $leave->is_paid ? 0 : 2;
            } elseif ($hours !== null && $term && $day->lt(today())) {
                $facts['unmarked']++;
            }
            $absent += $term?->cut_absent ? $lost * $term->salary : 0;
        }
        $round = fn (int $n, int $by): int => (int) (intdiv(abs($n) * 2 + $by, 2 * $by) * ($n <=> 0));
        $salary = $round($salary, $length);
        $last = $terms->last();

        // A day away costs a thirtieth of the salary, in every month.
        return ['salary' => $salary, 'board' => $round($board, $length), 'absent' => min($salary, $round($absent, 60)), 'overtime' => $round($overtime, 60),
            'facts' => $facts + ['salary' => $last->salary ?? 0, 'overtime_rate' => $last->overtime ?? 0]];
    }

    /** @param array<string, int> $parts */
    private static function sum(array $parts): int
    {
        return array_sum(array_map(fn (string $part): int => PaySlip::PARTS[$part] * ($parts[$part] ?? 0), array_keys(PaySlip::PARTS)));
    }

    /** Turns around everything that was posted for something. */
    private function turn(string $type, int $id, int $branch, string $day): void
    {
        $sums = LedgerLine::where(['ref_type' => $type, 'ref_id' => $id])->groupBy('account')->selectRaw('account, sum(amount) as total')->pluck('total', 'account');
        Journal::post($branch, $day, $type, $id, $sums->map(fn ($sum): int => -(int) $sum)->all());
    }
}
