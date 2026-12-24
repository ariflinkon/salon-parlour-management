<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\BookingItem;
use App\Models\Leave;
use App\Models\Member;
use App\Models\Roster;
use App\Models\Shift;
use App\Services\Duty;
use App\Services\Payroll;
use App\Support\Audits;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Attendance, shifts and leave, for the owner and the manager. */
class DutyController extends Controller
{
    public function __construct(private readonly Duty $duty) {}

    /** One day: who should come, who came, and when. */
    public function day(Request $request): JsonResponse
    {
        $day = Carbon::parse($request->validate(['day' => 'nullable|date_format:Y-m-d'])['day'] ?? 'today');
        $rosters = Duty::rosters($day);
        $marks = Attendance::whereDate('day', $day)->get()->keyBy('member_id');
        $leaves = Leave::where('status', 'approved')->whereDate('from_day', '<=', $day)->whereDate('to_day', '>=', $day)->get()->keyBy('member_id');

        return response()->json(['day' => $day->format('Y-m-d'), 'rows' => $this->people()->map(function (Member $m) use ($day, $rosters, $marks, $leaves): array {
            $hours = Duty::hours($m, $m->branch, $day, $rosters[$m->id] ?? null);

            return ['member_id' => $m->id, 'name' => $m->name, 'hours' => $hours, 'leave' => isset($leaves[$m->id]) ? $leaves[$m->id]->only('id', 'kind', 'is_paid') : null, 'mark' => isset($marks[$m->id]) ? self::markOf($marks[$m->id], $hours) : null];
        })]);
    }

    public function mark(Request $request, Member $member): JsonResponse
    {
        $data = $request->validate(['day' => 'required|date_format:Y-m-d|before_or_equal:today', 'status' => 'nullable|in:present,half,absent', 'in' => 'nullable|date_format:H:i', 'out' => 'nullable|date_format:H:i', 'overtime_min' => 'nullable|integer|between:0,960', 'note' => 'nullable|string|max:160']);
        $this->notMine($member);
        $this->duty->mark($member, Carbon::parse($data['day']), $data);

        return response()->json(['ok' => true]);
    }

    /** Everybody who should be here and has no mark yet was here. */
    public function allPresent(Request $request): JsonResponse
    {
        $day = Carbon::parse($request->validate(['day' => 'required|date_format:Y-m-d|before_or_equal:today'])['day']);
        [$rosters, $marks, $away, $n] = [Duty::rosters($day), Attendance::whereDate('day', $day)->pluck('member_id')->all(), Duty::away($day), 0];
        foreach ($this->people() as $m) {
            if ($m->id !== $this->me() && ! in_array($m->id, $marks, true) && ! isset($away[$m->id]) && Duty::hours($m, $m->branch, $day, $rosters[$m->id] ?? null) !== null) {
                $this->duty->mark($m, $day, ['status' => 'present']);
                $n++;
            }
        }

        return response()->json(['marked' => $n]);
    }

    /** A whole month at a glance, one letter a day. */
    public function month(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? now()->format('Y-m');
        [$start, $end] = Payroll::month($month);
        $range = fn ($q) => $q->whereDate('day', '>=', $start)->whereDate('day', '<=', $end);
        $marks = $range(Attendance::query())->get()->groupBy('member_id');
        $rosters = $range(Roster::query())->get()->groupBy('member_id');
        $leaves = Leave::where('status', 'approved')->whereDate('from_day', '<=', $end)->whereDate('to_day', '>=', $start)->get()->groupBy('member_id');

        return response()->json(['month' => $month, 'days' => $start->daysInMonth, 'rows' => $this->people()->map(function (Member $m) use ($start, $end, $marks, $rosters, $leaves): array {
            [$own, $set, $days, $late, $overtime] = [($marks[$m->id] ?? collect())->keyBy(fn ($a) => $a->day->format('Y-m-d')), ($rosters[$m->id] ?? collect())->keyBy(fn ($r) => $r->day->format('Y-m-d')), [], 0, 0];
            for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                $key = $day->format('Y-m-d');
                $hours = Duty::hours($m, $m->branch, $day, $set[$key] ?? null);
                $mark = $own[$key] ?? null;
                $days[] = match (true) {
                    $mark !== null => $mark->status, ($leaves[$m->id] ?? collect())->contains(fn (Leave $l) => $l->from_day->lte($day) && $l->to_day->gte($day)) => 'leave', $hours === null => 'off', default => null,
                };
                $late += $mark && Duty::late($mark, $hours) > 10 ? 1 : 0;
                $overtime += $mark->overtime_min ?? 0;
            }

            return ['member_id' => $m->id, 'name' => $m->name, 'days' => $days, 'late' => $late, 'overtime_min' => $overtime];
        })]);
    }

    // ------------------------------------------------------------------ shifts

    public function week(Request $request): JsonResponse
    {
        $from = Carbon::parse($request->validate(['from' => 'required|date_format:Y-m-d'])['from']);
        $days = collect(range(0, 6))->map(fn (int $n) => $from->copy()->addDays($n));
        $rosters = Roster::whereDate('day', '>=', $from)->whereDate('day', '<=', $days->last())->get()->keyBy(fn (Roster $r) => $r->member_id.':'.$r->day->format('Y-m-d'));
        $leaves = Leave::where('status', 'approved')->whereDate('from_day', '<=', $days->last())->whereDate('to_day', '>=', $from)->get();

        return response()->json(['shifts' => Shift::orderBy('from')->orderBy('id')->get(['id', 'name', 'from', 'to', 'is_active']), 'days' => $days->map(fn (Carbon $d) => $d->format('Y-m-d')),
            'rows' => $this->people()->map(fn (Member $m): array => ['member_id' => $m->id, 'name' => $m->name, 'days' => $days->map(function (Carbon $d) use ($m, $rosters, $leaves): array {
                $roster = $rosters[$m->id.':'.$d->format('Y-m-d')] ?? null;

                return ['set' => $roster !== null, 'shift_id' => $roster?->shift_id, 'hours' => Duty::hours($m, $m->branch, $d, $roster), 'leave' => $leaves->contains(fn (Leave $l) => $l->member_id === $m->id && $l->from_day->lte($d) && $l->to_day->gte($d))];
            })])]);
    }

    /** Gives people a shift for some days, a day off, or their usual hours again. */
    public function roster(Request $request): JsonResponse
    {
        $data = $request->validate(['member_ids' => 'required|array|min:1|max:300', 'member_ids.*' => ['integer', self::own('members')], 'days' => 'required|array|min:1|max:62', 'days.*' => 'date_format:Y-m-d|after_or_equal:today', 'what' => 'required|in:shift,off,usual', 'shift_id' => ['required_if:what,shift', 'nullable', 'integer', self::own('shifts')]]);
        $shift = $data['what'] === 'shift' ? Shift::findOrFail($data['shift_id']) : null;
        foreach ($data['member_ids'] as $member) {
            foreach (array_unique($data['days']) as $day) {
                Roster::where('member_id', $member)->whereDate('day', $day)->delete();
                $data['what'] === 'usual' || Roster::create(['member_id' => $member, 'day' => $day, 'shift_id' => $shift?->id, 'from' => $shift?->from, 'to' => $shift?->to]);
            }
        }

        return response()->json(['ok' => true]);
    }

    public function saveShift(Request $request, ?Shift $shift = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:60', 'from' => 'required|integer|between:0,1435', 'to' => 'required|integer|between:5,1440|gt:from', 'is_active' => 'required|boolean']);
        $shift?->exists ? $shift->update($data) : $shift = Shift::create($data);
        // Days to come go along with the shift. What is past stays as it was worked.
        Roster::where('shift_id', $shift->id)->whereDate('day', '>', today())->update(['from' => $shift->from, 'to' => $shift->to]);

        return response()->json(['id' => $shift->id]);
    }

    // ------------------------------------------------------------------ leave

    public function leaves(): JsonResponse
    {
        $rows = Leave::with('member')->whereHas('member', fn ($q) => $q->where('branch_id', Tenant::branch()->id))->where(fn ($q) => $q->where('status', 'asked')->orWhereDate('to_day', '>=', today()->subDays(60)))->where('status', '!=', 'dropped')->orderByRaw("case when status = 'asked' then 0 else 1 end")->orderByDesc('from_day')->limit(200)->get();
        // How many days somebody has had this year stands next to what they ask for.
        $year = Leave::where('status', 'approved')->whereDate('to_day', '>=', now()->startOfYear())->whereDate('from_day', '<=', now()->endOfYear())->get()->groupBy('member_id')
            ->map(fn ($all) => $all->sum(fn (Leave $l): int => 1 + (int) max($l->from_day, now()->startOfYear())->diffInDays(min($l->to_day, now()->endOfYear()->startOfDay()))));

        return response()->json(['leaves' => $rows->map(fn (Leave $l): array => Show::leave($l) + ['member_id' => $l->member_id, 'name' => $l->member->name, 'year' => (int) ($year[$l->member_id] ?? 0), 'booked' => $l->status === 'asked' ? Duty::booked($l->member_id, $l->from_day, $l->to_day)->count() : 0])]);
    }

    /** Written down for somebody who told it by word of mouth. */
    public function addLeave(Request $request): JsonResponse
    {
        $data = $request->validate(['member_id' => ['required', 'integer', self::own('members')]] + MyController::LEAVE + ['is_paid' => 'required|boolean']);
        $this->notMine(Member::findOrFail($data['member_id']));
        if (Duty::overlaps($data['member_id'], $data['from_day'], $data['to_day'])) {
            throw new Refused('HAVE_ONE', 'এই দিনগুলোতে আগে থেকেই ছুটি আছে।', 'There is already a leave on these days.', 409);
        }

        return $this->decided(Leave::create($data + ['status' => 'approved', 'decided_by' => $this->me(), 'decided_at' => now()]), 201);
    }

    public function decide(Request $request, Leave $leave): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:approved,refused,dropped', 'is_paid' => 'nullable|boolean']);
        $this->notMine($leave->member);
        $leave->update(['status' => $data['status'], 'is_paid' => $data['is_paid'] ?? $leave->is_paid, 'decided_by' => $this->me(), 'decided_at' => now()]);

        return $this->decided($leave);
    }

    /** With what is booked in those days, so somebody else can take it over. */
    private function decided(Leave $leave, int $status = 200): JsonResponse
    {
        Audits::note("leave.{$leave->status}", $leave->member->name, ['from' => $leave->from_day->format('Y-m-d'), 'to' => $leave->to_day->format('Y-m-d'), 'paid' => $leave->is_paid]);
        $booked = $leave->status === 'approved' ? Duty::booked($leave->member_id, $leave->from_day, $leave->to_day) : collect();

        return response()->json(['booked' => $booked->map(fn (BookingItem $i): array => ['booking_id' => $i->booking_id, 'name' => $i->name, 'customer' => $i->booking->customer?->name, 'starts_at' => $i->starts_at->format('Y-m-d\TH:i')])->values()], $status);
    }

    // ------------------------------------------------------------------ inside

    private function people()
    {
        return Member::with('branch')->where('branch_id', Tenant::branch()->id)->where('is_active', true)->where('role', '!=', 'owner')->orderBy('sort')->orderBy('id')->get();
    }

    /** @return array<string, mixed> */
    public static function markOf(Attendance $a, ?array $hours): array
    {
        return ['status' => $a->status, 'in' => $a->in_at?->format('H:i'), 'out' => $a->out_at?->format('H:i'), 'overtime_min' => $a->overtime_min, 'beyond' => Duty::beyond($a, $hours), 'late' => Duty::late($a, $hours), 'note' => $a->note];
    }

    private function me(): int
    {
        return Tenant::member()->id;
    }

    private function notMine(Member $member): void
    {
        if ($member->id === $this->me() && Tenant::member()->role !== 'owner') {
            throw new Refused('OWN_PAY', 'নিজের হাজিরা বা ছুটি নিজে অনুমোদন করা যায় না। মালিককে বলুন।', 'You cannot approve your own attendance or leave. Ask the owner.', 403);
        }
    }
}
