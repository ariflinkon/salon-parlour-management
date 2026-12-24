<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Attendance;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Branch;
use App\Models\Leave;
use App\Models\Member;
use App\Models\Roster;
use App\Support\Audits;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Who should be at work, who is, and who is away. */
class Duty
{
    /** Leaving a little after the shift is not overtime yet. */
    private const GRACE = 15;

    /** @return Collection<int, Roster> by person: the shifts that were set for this very day */
    public static function rosters(Carbon $day): Collection
    {
        return Roster::whereDate('day', $day)->get()->keyBy('member_id');
    }

    /** People nobody can book now: on leave, or marked absent. @return array<int, string> person => leave or absent */
    public static function away(Carbon $day): array
    {
        return Leave::where('status', 'approved')->whereDate('from_day', '<=', $day)->whereDate('to_day', '>=', $day)->pluck('member_id')->mapWithKeys(fn (int $id): array => [$id => 'leave'])->all()
            + Attendance::whereDate('day', $day)->where('status', 'absent')->pluck('member_id')->mapWithKeys(fn (int $id): array => [$id => 'absent'])->all();
    }

    /** The shift of the day, else their own week, else the hours of the salon. @return array{from: int, to: int}|null */
    public static function hours(Member $member, Branch $branch, Carbon $day, ?Roster $roster): ?array
    {
        if ($roster !== null) {
            return $roster->shift_id === null ? null : ['from' => $roster->from, 'to' => $roster->to];
        }
        $open = Planner::open($branch, $day);

        return $open === null || $member->hours === null ? $open : ($member->hours[$day->dayOfWeek] ?? null);
    }

    /** "I am here" and "I am leaving". */
    public function clock(Member $member, string $kind): Attendance
    {
        $row = Attendance::where('member_id', $member->id)->whereDate('day', today())->first();
        if ($kind === 'in') {
            // Marked absent in the morning, and here after all.
            $row ??= new Attendance(['member_id' => $member->id, 'day' => today()->format('Y-m-d')]);
            if ($row->in_at !== null) {
                return $row;
            }
            $row->fill(['status' => 'present', 'in_at' => now(), 'noted_by' => $member->id])->save();

            return $row;
        }
        // Work that went past midnight belongs to the day it began.
        $row = $row?->in_at ? $row : Attendance::where('member_id', $member->id)->whereDate('day', today()->subDay())->whereNotNull('in_at')->whereNull('out_at')->where('in_at', '>', now()->subHours(20))->first();
        if ($row === null) {
            throw new Refused('NOT_IN', 'আগে আসার সময় দিন।', 'Say first when you came.');
        }
        $row->update(['out_at' => now(), 'overtime_min' => null]);

        return $row;
    }

    /** Written by the owner or the manager. @param array<string, mixed> $data status, in, out, overtime_min, note */
    public function mark(Member $member, Carbon $day, array $data): ?Attendance
    {
        $old = Attendance::where('member_id', $member->id)->whereDate('day', $day)->first();
        if (($data['status'] ?? null) === null) {
            $old?->delete();
            $old && Audits::note('attendance.clear', $member->name, ['day' => $day->format('Y-m-d')]);

            return null;
        }
        $at = fn (?string $time): ?Carbon => $time === null ? null : $day->copy()->setTimeFromTimeString($time);
        $row = $old ?? new Attendance(['member_id' => $member->id, 'day' => $day->format('Y-m-d')]);
        $absent = $data['status'] === 'absent';
        [$in, $out] = $absent ? [null, null] : [$at($data['in'] ?? null), $at($data['out'] ?? null)];
        $in && $out && $out->lt($in) && $out->addDay();
        $before = $old?->only('status', 'overtime_min');
        $row->fill(['status' => $data['status'], 'in_at' => $in, 'out_at' => $out, 'overtime_min' => $absent ? null : ($data['overtime_min'] ?? null), 'note' => $data['note'] ?? null, 'noted_by' => Tenant::member()?->id])->save();
        $before !== null && $before !== $row->only('status', 'overtime_min') && Audits::note('attendance.change', $member->name, ['day' => $day->format('Y-m-d'), 'from' => $before['status'], 'to' => $row->status, 'overtime' => $row->overtime_min]);

        return $row;
    }

    /** Minutes at work after the shift, as a proposal. Nothing is paid for them before somebody agrees. */
    public static function beyond(Attendance $row, ?array $hours): int
    {
        if ($row->in_at === null || $row->out_at === null) {
            return 0;
        }
        $end = $hours ? $row->day->copy()->startOfDay()->addMinutes($hours['to']) : $row->in_at;
        $minutes = (int) max($end, $row->in_at)->diffInMinutes($row->out_at, false);

        return $minutes >= self::GRACE ? $minutes : 0;
    }

    public static function late(Attendance $row, ?array $hours): int
    {
        return $row->in_at && $hours ? max(0, (int) $row->day->copy()->startOfDay()->addMinutes($hours['from'])->diffInMinutes($row->in_at, false)) : 0;
    }

    /** Services that are booked with somebody on days they would be away. @return Collection<int, BookingItem> */
    public static function booked(int $member, Carbon $from, Carbon $to): Collection
    {
        return BookingItem::with('booking.customer')->where('member_id', $member)->whereDate('starts_at', '>=', max($from, today()))->whereDate('starts_at', '<=', $to)
            ->whereHas('booking', fn ($q) => $q->whereIn('status', Booking::HOLDS))->where('starts_at', '>', now())->orderBy('starts_at')->get();
    }

    public static function overlaps(int $member, string $from, string $to, ?int $not = null): bool
    {
        return Leave::where('member_id', $member)->whereIn('status', ['asked', 'approved'])->when($not, fn ($q) => $q->whereKeyNot($not))->whereDate('from_day', '<=', $to)->whereDate('to_day', '>=', $from)->exists();
    }
}
