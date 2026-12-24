<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Branch;
use App\Models\Leave;
use App\Models\Member;
use App\Models\Roster;
use App\Support\Feasts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How full the coming days will be. What is booked already, plus what usually still came in from this far ahead on the same weekday in
 * the last eight weeks, the latest weeks counting more. Reckoned here from the salon's own bookings; nothing goes to anybody.
 */
class Forecast
{
    private const WEEKS = 8;

    /** Fewer weekdays than this to look back on, and there is no forecast. */
    private const ENOUGH = 3;

    /** @var Collection<string, Collection<int, array{made: int, start: int, minutes: int}>> by day */
    private Collection $rows;

    private readonly ?string $first;

    public function __construct(private readonly Branch $branch)
    {
        // The check of the last four weeks looks back eight weeks from each of them.
        $since = today()->subWeeks(self::WEEKS + 4);
        $this->rows = Booking::where('branch_id', $branch->id)->whereIn('status', Booking::HOLDS)->whereDate('day', '>=', $since)->withSum('items as work', 'work_min')->withSum('items as finish', 'finish_min')->get(['id', 'day', 'starts_at', 'created_at'])
            ->groupBy(fn (Booking $b): string => $b->day->format('Y-m-d'))->map(fn (Collection $day): Collection => $day->map(fn (Booking $b): array => ['made' => $b->created_at->timestamp, 'start' => $b->starts_at->hour * 60 + $b->starts_at->minute, 'minutes' => (int) $b->work + (int) $b->finish])->toBase()->values())->toBase();
        $this->first = $this->rows->keys()->filter(fn (string $day): bool => $day < today()->format('Y-m-d'))->min();
    }

    /** @return array{days: list<array<string, mixed>>, usual: ?float, off: ?float, checked: int} */
    public function ahead(int $days = 14): array
    {
        $past = collect(range(1, self::WEEKS * 7))->map(fn (int $n): Carbon => today()->subDays($n))->filter(fn (Carbon $d): bool => $this->counts($d));
        $usual = $past->isEmpty() ? null : $past->avg(fn (Carbon $d): int => $this->on($d)->count());
        [$from, $to] = [today(), today()->addDays($days - 1)];
        $members = Member::where('branch_id', $this->branch->id)->where('is_active', true)->where('takes_bookings', true)->orderBy('sort')->get();
        $rosters = Roster::whereIn('member_id', $members->modelKeys())->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->get()->groupBy(fn (Roster $r): string => $r->day->format('Y-m-d'));
        $leaves = Leave::where('status', 'approved')->whereIn('member_id', $members->modelKeys())->whereDate('from_day', '<=', $to)->whereDate('to_day', '>=', $from)->get();
        $list = [];
        for ($n = 0; $n < $days; $n++) {
            $day = today()->addDays($n);
            $key = $day->format('Y-m-d');
            $line = ['day' => $key, 'open' => Planner::open($this->branch, $day) !== null, 'booked' => $this->on($day)->count(), 'feast' => Feasts::near($day)];
            if (! $line['open']) {
                $list[] = $line + ['guess' => null];

                continue;
            }
            $away = $leaves->filter(fn (Leave $l): bool => $l->from_day->format('Y-m-d') <= $key && $l->to_day->format('Y-m-d') >= $key)->pluck('member_id');
            $shifts = ($rosters[$key] ?? collect())->keyBy('member_id');
            $here = $members->whereNotIn('id', $away)->map(fn (Member $m): ?array => Duty::hours($m, $this->branch, $day, $shifts[$m->id] ?? null))->filter();
            $guess = $this->guess($day, now());
            $list[] = $line + ['guess' => $guess === null ? null : [
                'visits' => (int) round($guess['visits']),
                // Of the time that people have, how much will be worked.
                'load' => $here->isEmpty() ? null : (int) round(100 * $guess['minutes'] / max(1, $here->sum(fn (array $h): int => $h['to'] - $h['from']))),
                'peak' => $guess['peak'],
                'level' => ! $usual ? 'usual' : ($guess['visits'] >= $usual * 1.2 ? 'busy' : ($guess['visits'] <= $usual * 0.75 ? 'quiet' : 'usual')),
            ], 'people' => $here->count(), 'away' => $members->whereIn('id', $away)->pluck('name')->values()->all()];
        }

        return ['days' => $list, 'usual' => $usual === null ? null : round($usual, 1)] + $this->checked();
    }

    /** @return array{visits: float, minutes: float, peak: ?array{from: int, to: int}}|null */
    private function guess(Carbon $day, Carbon $now): ?array
    {
        $lead = (int) $now->copy()->startOfDay()->diffInDays($day->copy()->startOfDay());
        $already = $this->on($day)->where('made', '<=', $now->timestamp);
        [$weight, $visits, $minutes, $hours, $seen] = [0.0, 0.0, 0.0, array_fill(0, 24, 0.0), 0];
        for ($week = 1; $week <= self::WEEKS + 2 && $seen < self::WEEKS; $week++) {
            $before = $day->copy()->subWeeks($week);
            // Only days that are over at that moment are known in full.
            if ($before->copy()->startOfDay()->gte($now->copy()->startOfDay()) || ! $this->counts($before)) {
                continue;
            }
            $then = $before->copy()->subDays($lead)->setTimeFrom($now)->timestamp;
            $later = $this->on($before)->where('made', '>', $then);
            $w = 0.85 ** $week;
            $weight += $w;
            $visits += $w * $later->count();
            $minutes += $w * $later->sum('minutes');
            foreach ($later as $one) {
                $hours[intdiv($one['start'], 60)] += $w;
            }
            $seen++;
        }
        if ($seen < self::ENOUGH) {
            return null;
        }
        $hours = array_map(fn (float $n): float => $n / $weight, $hours);
        foreach ($already as $one) {
            $hours[intdiv($one['start'], 60)]++;
        }

        return ['visits' => $already->count() + $visits / $weight, 'minutes' => $already->sum('minutes') + $minutes / $weight, 'peak' => self::peak($hours)];
    }

    /** The three hours with the most people. @param array<int, float> $hours @return array{from: int, to: int}|null */
    private static function peak(array $hours): ?array
    {
        $best = [0.0, null];
        for ($h = 0; $h <= 21; $h++) {
            $sum = $hours[$h] + $hours[$h + 1] + $hours[$h + 2];
            $hours[$h] > 0.001 && $sum > $best[0] + 0.001 && $best = [$sum, ['from' => $h * 60, 'to' => ($h + 3) * 60]];
        }

        return $best[1];
    }

    /** How far off this would have been in the last four weeks, asked each evening before. @return array{off: ?float, checked: int} */
    private function checked(): array
    {
        $off = [];
        for ($n = 1; $n <= 28; $n++) {
            $day = today()->subDays($n);
            $guess = $this->counts($day) ? $this->guess($day, $day->copy()->subDay()->setTime(20, 0)) : null;
            $guess !== null && $off[] = abs($guess['visits'] - $this->on($day)->count());
        }

        return ['off' => $off === [] ? null : round(array_sum($off) / count($off), 1), 'checked' => count($off)];
    }

    /** @return Collection<int, array{made: int, start: int, minutes: int}> */
    private function on(Carbon $day): Collection
    {
        return $this->rows[$day->format('Y-m-d')] ?? collect();
    }

    /** A day the salon was open and already kept its bookings here. */
    private function counts(Carbon $day): bool
    {
        return $this->first !== null && $day->format('Y-m-d') >= $this->first && Planner::open($this->branch, $day) !== null;
    }
}
