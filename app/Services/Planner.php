<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Member;
use App\Models\Place;
use App\Models\Roster;
use App\Models\Service;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds free people and places. Time is cut in pieces of five minutes. A person is taken while working and while finishing, a chair
 * the whole time, so somebody whose client waits for the colour to set can serve another client in another chair.
 *
 * This only proposes. What really keeps two bookings apart is the primary key of busy_slots.
 */
class Planner
{
    public const PIECE = 300;

    /** @var array<string, true> "m12:5971234" => true */
    private array $taken = [];

    /** @var array<string, true> the part of it that belongs to the booking being planned */
    private array $own = [];

    /** @var Collection<int, Member> */
    private Collection $members;

    /** @var Collection<int, Place> */
    private Collection $places;

    /** @var Collection<int, Roster> by person: the shifts of this very day */
    private Collection $rosters;

    /** @var array<int, int> bookings of the day by person, so work is spread */
    private array $load = [];

    public function __construct(private readonly Branch $branch, private readonly Carbon $day)
    {
        $this->members = Member::with('services:id')->where('branch_id', $branch->id)->where('is_active', true)->where('takes_bookings', true)->whereKeyNot(array_keys(Duty::away($day)))->orderBy('sort')->orderBy('id')->get();
        $this->rosters = Duty::rosters($day);
        $this->places = Place::where('branch_id', $branch->id)->where('is_active', true)->orderBy('sort')->orderBy('id')->get();
        [$from, $to] = [intdiv($day->copy()->startOfDay()->timestamp, self::PIECE), intdiv($day->copy()->addDay()->startOfDay()->timestamp, self::PIECE)];
        foreach (['m' => $this->members, 'p' => $this->places] as $kind => $targets) {
            foreach (DB::table('busy_slots')->where('kind', $kind)->whereIn('target_id', $targets->modelKeys())->whereBetween('slot', [$from, $to])->get(['target_id', 'slot']) as $row) {
                $this->taken[$kind.$row->target_id.':'.$row->slot] = true;
                $kind === 'm' && $this->load[$row->target_id] = ($this->load[$row->target_id] ?? 0) + 1;
            }
        }
    }

    /** The pieces of time between two moments. @return list<int> */
    public static function pieces(Carbon $from, int $minutes): array
    {
        if ($minutes <= 0) {
            return [];
        }
        $first = intdiv($from->timestamp, self::PIECE);

        return range($first, intdiv($from->timestamp + $minutes * 60 - 1, self::PIECE));
    }

    /** @return array{member: list<int>, place: list<int>} */
    public static function needs(Carbon $start, int $work, int $wait, int $finish): array
    {
        return [
            'member' => [...self::pieces($start, $work), ...self::pieces($start->copy()->addMinutes($work + $wait), $finish)],
            'place' => self::pieces($start, $work + $wait + $finish),
        ];
    }

    /** @return array{from: int, to: int}|null minutes of the day, null when closed */
    public static function open(Branch $branch, Carbon $day): ?array
    {
        return in_array($day->format('Y-m-d'), $branch->closed_dates ?? [], true) ? null : ($branch->hours[$day->dayOfWeek] ?? null);
    }

    public function worksThen(Member $member, Carbon $start, int $minutes): bool
    {
        $hours = Duty::hours($member, $this->branch, $this->day, $this->rosters[$member->id] ?? null);
        $from = (int) $this->day->copy()->startOfDay()->diffInMinutes($start);

        return $hours !== null && $from >= $hours['from'] && $from + $minutes <= $hours['to'];
    }

    /** People who can do this service. @return Collection<int, Member> */
    public function able(Service $service, ?int $member = null, ?string $gender = null): Collection
    {
        return $this->members->filter(fn (Member $m) => ($member === null || $m->id === $member) && ($gender === null || $m->gender === $gender)
            && ($m->services->isEmpty() || $m->services->contains('id', $service->id)));
    }

    /**
     * One service after the other from this moment, each with somebody who is free and a free place.
     *
     * @param  list<array{service: Service, member?: ?int, gender?: ?string, place?: ?int, work?: int, travel?: ?int}>  $wanted  work: other minutes than the service has; travel: minutes to the home of the customer, where no chair of the salon is needed
     * @param  bool  $hours  whether the working hours count
     * @return list<array{service: Service, member: Member, place: ?Place, start: Carbon}>|null
     */
    public function plan(Carbon $start, array $wanted, bool $hours = true): ?array
    {
        [$found, $at, $before] = [[], $start->copy(), null];
        foreach ($wanted as $one) {
            $service = $one['service'];
            $work = $one['work'] ?? $service->work_min;
            $minutes = $work + $service->wait_min + $service->finish_min;
            $needs = self::needs($at, $work, $service->wait_min, $service->finish_min);
            $travel = $one['travel'] ?? null;
            $road = $travel ? [...self::pieces($at->copy()->subMinutes($travel), $travel), ...self::pieces($at->copy()->addMinutes($minutes), $travel)] : [];
            $member = $this->able($service, $one['member'] ?? null, $one['gender'] ?? null)
                ->filter(fn (Member $m) => (! $hours || $this->worksThen($m, $at, $minutes)) && $this->free('m', $m->id, $needs['member']) && $this->free('m', $m->id, $road, true))
                ->sortBy(fn (Member $m) => [$before?->id === $m->id ? 0 : 1, $this->load[$m->id] ?? 0, $m->sort, $m->id])->first();
            if ($member === null) {
                return null;
            }
            $place = null;
            if ($service->place !== 'none' && $travel === null) {
                $own = $this->places->where('kind', $service->place)->when($one['place'] ?? null, fn ($places, $id) => $places->where('id', $id));
                $place = $own->first(fn (Place $p) => $this->free('p', $p->id, $needs['place']));
                // A salon that has listed no place of this kind is not held up by it.
                if ($place === null && ($own->isNotEmpty() || isset($one['place']))) {
                    return null;
                }
            }
            $found[] = ['service' => $service, 'member' => $member, 'place' => $place, 'start' => $at->copy(), 'work' => $work];
            $before = $member;
            $at->addMinutes($minutes);
        }

        return $found;
    }

    /** Counts a plan as taken, to plan the next one after it. */
    public function take(array $plan): void
    {
        foreach ($plan as $one) {
            $needs = self::needs($one['start'], $one['work'], $one['service']->wait_min, $one['service']->finish_min);
            foreach ($needs['member'] as $slot) {
                $this->taken['m'.$one['member']->id.':'.$slot] = $this->own['m'.$one['member']->id.':'.$slot] = true;
            }
            foreach ($one['place'] ? $needs['place'] : [] as $slot) {
                $this->taken['p'.$one['place']->id.':'.$slot] = true;
            }
        }
    }

    /** @param list<int> $slots @param bool $own whether the time of the booking being planned counts as free */
    private function free(string $kind, int $id, array $slots, bool $own = false): bool
    {
        foreach ($slots as $slot) {
            if (isset($this->taken["$kind$id:$slot"]) && ! ($own && isset($this->own["$kind$id:$slot"]))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every time of the day that these services can start.
     *
     * @return list<Carbon>
     */
    public function times(array $wanted, int $step, ?Carbon $notBefore = null, ?int $from = null, ?int $to = null): array
    {
        $open = self::open($this->branch, $this->day);
        if ($open === null || $wanted === []) {
            return [];
        }
        $times = [];
        for ($minute = max($open['from'], $from ?? 0); $minute < min($open['to'], $to ?? 1440); $minute += $step) {
            $start = $this->day->copy()->startOfDay()->addMinutes($minute);
            if (($notBefore === null || $start->gte($notBefore)) && $this->plan($start, $wanted) !== null) {
                $times[] = $start;
            }
        }

        return $times;
    }

    /** The first moment from now on, for somebody who waits in the shop. @return array{0: Carbon, 1: list<array<string, mixed>>}|null */
    public function soonest(array $wanted, Carbon $now, bool $hours = false): ?array
    {
        $end = $this->day->copy()->addDay()->startOfDay();
        for ($at = self::round($now); $at->lt($end); $at->addMinutes(5)) {
            $plan = $this->plan($at, $wanted, $hours);
            if ($plan !== null) {
                return [$at, $plan];
            }
        }

        return null;
    }

    public static function round(Carbon $time): Carbon
    {
        return Carbon::createFromTimestamp(intdiv($time->timestamp, self::PIECE) * self::PIECE, $time->timezone);
    }
}
