<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\HomeVisit;
use App\Models\Member;
use App\Models\Place;
use App\Models\Service;
use App\Models\TimeBlock;
use App\Support\Audits;
use App\Support\Phone;
use App\Support\Tenant;
use App\Support\Texts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Writes bookings. Whoever is second for the same person or chair is refused by the database, and hears it as Refused::busy(). */
class Bookings
{
    private const NEXT = [
        'requested' => ['confirmed', 'cancelled'],
        'confirmed' => ['serving', 'done', 'cancelled', 'no_show'],
        'serving' => ['done', 'confirmed'],
        'done' => ['serving'],
        'cancelled' => ['confirmed'],
        'no_show' => ['confirmed'],
    ];

    /** @param bool $file whether the bridal file itself is at work. Nobody else changes what was agreed in one. */
    public function __construct(private readonly bool $file = false) {}

    /**
     * @param  array{uuid?: string, branch: Branch, customer?: ?Customer, source: string, status: string, start: Carbon, want_gender?: ?string, note?: ?string, series?: ?string, home?: ?array<string, mixed>}  $head
     * @param  list<array<string, mixed>>  $items  service_id, and as chosen: member_id, place_id, length, price, start
     */
    public function create(array $head, array $items): Booking
    {
        if (isset($head['uuid']) && $same = Booking::where('uuid', $head['uuid'])->first()) {
            return $same;                                           // sent twice, after a lost connection
        }

        return $this->write(function () use ($head, $items): Booking {
            $rows = $this->rows($head['branch'], $head['start'], $items, $head['want_gender'] ?? null, $head['status'] === 'requested', $head['source'] !== 'online', $head['home']['travel_min'] ?? null);
            $booking = Booking::create([
                'branch_id' => $head['branch']->id, 'customer_id' => ($head['customer'] ?? null)?->id, 'source' => $head['source'], 'status' => $head['status'],
                'want_gender' => $head['want_gender'] ?? null, 'note' => $head['note'] ?? null, 'series' => $head['series'] ?? null, 'created_by' => Tenant::member()?->id,
            ] + (isset($head['uuid']) ? ['uuid' => $head['uuid']] : []) + $this->span($rows));
            foreach ($rows as $row) {
                $booking->items()->create($row);
            }
            isset($head['home']) && $this->visit($booking, $head['home']);
            $booking->load('items', 'visit');
            $booking->holds() && $this->hold($booking);
            $this->tell($booking, []);

            return $booking;
        });
    }

    /**
     * The same booking again and again. A date that is taken or closed is left out and told.
     *
     * @param  array{unit: string, every: int, times: int}  $repeat
     * @return array{0: list<Booking>, 1: list<string>}
     */
    public function createSeries(array $head, array $items, array $repeat): array
    {
        [$made, $left, $series, $first] = [[], [], (string) Str::uuid(), $head['start']];
        for ($i = 0; $i < $repeat['times']; $i++) {
            $start = $repeat['unit'] === 'month' ? $first->copy()->addMonthsNoOverflow($i * $repeat['every']) : $first->copy()->addWeeks($i * $repeat['every']);
            $moved = array_map(fn (array $item): array => isset($item['start']) ? ['start' => $start->copy()->addMinutes((int) $first->diffInMinutes($item['start']))] + $item : $item, $items);
            try {
                if ($i > 0 && Planner::open($head['branch'], $start) === null) {
                    throw Refused::busy();
                }
                // The first one is what was asked for, so it is not left out silently.
                $made[] = $this->create(['start' => $start, 'series' => $series] + ($i > 0 ? array_diff_key($head, ['uuid' => 1]) : $head), $moved);
            } catch (Refused $e) {
                if ($i === 0) {
                    throw $e;
                }
                $left[] = $start->format('Y-m-d');
            }
        }

        return [$made, $left];
    }

    /**
     * Changes services, people, places or time, all at once.
     *
     * @param  array<string, mixed>  $head
     * @param  list<array<string, mixed>>|null  $items
     */
    public function change(Booking $booking, array $head, ?array $items, ?int $version = null): Booking
    {
        return $this->write(function () use ($booking, $head, $items, $version): Booking {
            $booking = $this->lock($booking, $version);
            if (in_array($booking->status, ['done', 'cancelled', 'no_show'], true)) {
                throw new Refused('CLOSED', 'শেষ বা বাতিল হওয়া বুকিং বদলানো যায় না।', 'A finished or cancelled booking cannot be changed.');
            }
            ($items !== null || (isset($head['customer_id']) && $head['customer_id'] !== $booking->customer_id)) && $this->notFromFile($booking);
            $jobs = $this->jobs($booking);
            if ($items !== null) {
                $home = array_key_exists('home', $head) ? $head['home'] : $booking->visit?->only('travel_min');
                $rows = $this->rows(Branch::findOrFail($booking->branch_id), $head['start'] ?? $booking->starts_at, $items, $head['want_gender'] ?? $booking->want_gender, $booking->status === 'requested', true, $home['travel_min'] ?? null);
                $this->release($booking);
                $booking->items()->delete();
                foreach ($rows as $row) {
                    $booking->items()->create($row);
                }
                $booking->fill($this->span($rows));
                array_key_exists('home', $head) && $this->visit($booking, $head['home']);
            }
            $booking->fill(array_intersect_key($head, array_flip(['customer_id', 'note', 'want_gender'])));
            $booking->version++;
            $booking->save();
            $booking->load('items', 'visit');
            $items !== null && $booking->holds() && $this->hold($booking);
            $this->tell($booking, $jobs);

            return $booking;
        });
    }

    /** Dragged on the board: one service to another time, person or place. The other services of the booking stay. */
    public function moveItem(BookingItem $item, Carbon $start, ?int $member, ?int $place, ?int $version): Booking
    {
        return $this->write(function () use ($item, $start, $member, $place, $version): Booking {
            $booking = $this->lock($item->booking, $version);
            if (! in_array($booking->status, ['requested', 'confirmed', 'serving'], true)) {
                throw new Refused('CLOSED', 'শেষ বা বাতিল হওয়া বুকিং সরানো যায় না।', 'A finished or cancelled booking cannot be moved.');
            }
            $start->isSameDay($booking->day) || $this->notFromFile($booking);
            $jobs = $this->jobs($booking);
            $next = $member === null ? $item->member : Member::findOrFail($member);
            $this->mayServe($item->service, $next, $next?->id === $item->member_id && $start->isSameDay($item->starts_at) ? null : $start);
            // The price of the list follows the level of the person. A price somebody typed stays.
            $price = $item->price === $item->service->priceFor($item->length, $item->member->level ?? '') ? $item->service->priceFor($item->length, $next->level ?? '') : $item->price;
            DB::table('busy_slots')->where('booking_item_id', $item->id)->delete();
            $seat = $place === null ? $item->place_id : Place::findOrFail($place)->id;
            // Moved between people: another free chair will do when the old one is taken then. A chair that was pointed at stays.
            if ($place === null && $seat !== null && $next !== null && $booking->holds()) {
                $planner = new Planner(Branch::findOrFail($booking->branch_id), $start);
                $ask = fn (?int $at): ?array => $planner->plan($start, [['service' => $item->service, 'member' => $next->id, 'gender' => null, 'place' => $at]], false);
                $seat = $ask($seat) === null ? $ask(null)[0]['place']->id ?? $seat : $seat;
            }
            $item->update(['starts_at' => $start, 'member_id' => $next?->id, 'place_id' => $seat, 'price' => $price]);
            $booking->load('items');
            if ($booking->items->contains(fn (BookingItem $i) => ! $i->starts_at->isSameDay($start))) {
                throw new Refused('ONE_DAY', 'একটি বুকিংয়ের সব সার্ভিস একই দিনে হতে হবে।', 'All services of a booking must be on the same day.');
            }
            $booking->fill($this->span($booking->items->map(fn (BookingItem $i) => $i->getAttributes())->all()) + ['version' => $booking->version + 1])->save();
            if ($booking->visit) {
                $this->release($booking);                           // the way there and back depends on all services together
                $booking->holds() && $this->hold($booking);
            } elseif ($booking->holds()) {
                $this->hold($booking, $item->id);
            }
            $this->tell($booking, $jobs);

            return $booking;
        });
    }

    public function to(Booking $booking, string $status, ?string $reason = null, ?int $version = null): Booking
    {
        return $this->write(function () use ($booking, $status, $reason, $version): Booking {
            $booking = $this->lock($booking, $version);
            if ($booking->status === $status) {
                return $booking;
            }
            if (! in_array($status, self::NEXT[$booking->status] ?? [], true)) {
                throw new Refused('NOT_NOW', 'বুকিংয়ের এই অবস্থায় কাজটি করা যায় না।', 'That is not possible for a booking in this state.');
            }
            if ($status === 'serving' && $booking->day->isAfter(today())) {
                throw new Refused('TOO_EARLY', 'আগামী দিনের বুকিং এখন শুরু করা যায় না।', 'A booking of a later day cannot start now.');
            }
            if ($booking->status === 'done' && $booking->bills()->where('status', 'issued')->exists()) {
                throw new Refused('BILLED', 'এই বুকিংয়ের বিল হয়ে গেছে।', 'This booking already has a bill.');
            }
            in_array($status, ['cancelled', 'no_show'], true) && $this->notFromFile($booking);
            [$held, $jobs] = [$booking->holds(), $this->jobs($booking)];
            // Somebody chosen by nobody is found now, when an online request is accepted.
            if ($booking->status === 'requested' && $status === 'confirmed' && $booking->items->contains(fn (BookingItem $i) => $i->member_id === null)) {
                $this->fillIn($booking);
            }
            $before = $booking->status;
            $booking->fill(['status' => $status, 'version' => $booking->version + 1] + ($reason === null ? [] : ['cancel_reason' => Str::limit($reason, 190)]))->save();
            if ($booking->holds() && (! $held || $before === 'done')) {
                $this->release($booking);                           // opened again: the time that was freed is needed back
                $this->hold($booking);
            } elseif (! $booking->holds()) {
                $this->release($booking);
            } elseif ($status === 'done') {
                // Finished early: what is left of the time is free for somebody else.
                DB::table('busy_slots')->whereIn('booking_item_id', $booking->items->modelKeys())->where('slot', '>', intdiv(now()->timestamp + 60 * ($booking->visit->travel_min ?? 0), Planner::PIECE))->delete();
            }
            in_array($status, ['cancelled', 'no_show'], true) && Audits::note("booking.$status", $booking->customer->name ?? $booking->code, ['from' => $before, 'reason' => $reason]);
            $this->tell($booking, $jobs);

            return $booking;
        });
    }

    /** Who does what and when. @return array<int, array<string, string>> by person: service => time */
    private function jobs(Booking $booking): array
    {
        $jobs = [];
        foreach ($booking->holds() ? $booking->items : [] as $item) {
            $item->member_id && $jobs[$item->member_id][$item->name] = $item->starts_at->format('Y-m-d H:i');
        }

        return $jobs;
    }

    /** Whoever gets, loses or has to move a job of today or tomorrow hears it on their phone. @param array<int, array<string, string>> $before */
    private function tell(Booking $booking, array $before): void
    {
        $after = $this->jobs($booking);
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $id) {
            [$was, $is] = [$before[$id] ?? [], $after[$id] ?? []];
            $time = Carbon::parse(min($is ?: $was));
            if ($was == $is || $id === Tenant::member()?->id || $time->isPast() || $time->gt(now()->addDay()->endOfDay())) {
                continue;
            }
            Pushes::later([$id], $was === [] ? 'নতুন কাজ' : ($is === [] ? 'একটি কাজ বাতিল হয়েছে' : 'কাজ বদলেছে'), ($time->isToday() ? 'আজ' : 'আগামীকাল').' '.Texts::clock($time).': '.implode(', ', array_keys($is ?: $was)), '', "job-{$booking->id}");
        }
    }

    /** A break, a leave or a broken chair. */
    public function block(array $row): TimeBlock
    {
        return $this->write(function () use ($row): TimeBlock {
            $block = TimeBlock::create($row);
            $slots = Planner::pieces($block->starts_at, (int) $block->starts_at->diffInMinutes($block->ends_at));
            $kind = $block->member_id ? 'm' : 'p';
            foreach (array_chunk($slots, 200) as $some) {
                DB::table('busy_slots')->insert(array_map(fn (int $slot): array => ['kind' => $kind, 'target_id' => $block->member_id ?? $block->place_id, 'slot' => $slot, 'salon_id' => Tenant::id(), 'time_block_id' => $block->id], $some));
            }

            return $block;
        });
    }

    /** Finds or makes the customer of a booking or bill. A number the salon knows brings the customer it belongs to. */
    public function customer(?int $id, ?string $name, ?string $phone, ?string $gender = null): ?Customer
    {
        if ($id !== null) {
            return Customer::findOrFail($id);
        }
        $clean = Phone::clean($phone);
        if (filled($phone) && $clean === null) {
            throw new Refused('PHONE', 'মোবাইল নম্বরটি ঠিক নেই। ১১ সংখ্যার নম্বর দিন।', 'The mobile number is not right. Enter 11 digits.');
        }
        if ($clean !== null && $known = Customer::where('phone', $clean)->first()) {
            return $known;
        }

        return blank($name) && $clean === null ? null : Customer::create(['name' => filled($name) ? trim((string) $name) : $clean, 'phone' => $clean, 'gender' => $gender]);
    }

    // ------------------------------------------------------------------ inside

    /**
     * The services with people, places and times filled in where nobody chose them.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(Branch $branch, Carbon $start, array $items, ?string $gender, bool $request, bool $trusted, ?int $travel = null): array
    {
        if ($items === []) {
            throw new Refused('NO_SERVICE', 'অন্তত একটি সার্ভিস বাছুন।', 'Choose at least one service.');
        }
        $services = Service::with('prices')->findMany(array_column($items, 'service_id'))->keyBy('id');
        $members = Member::with('services:id')->findMany(array_filter(array_column($items, 'member_id')))->keyBy('id');
        $places = Place::findMany(array_filter(array_column($items, 'place_id')))->keyBy('id');
        $planner = $request ? null : new Planner($branch, $start);
        [$rows, $at] = [[], $start->copy()];
        foreach ($items as $item) {
            $service = $services[$item['service_id']] ?? throw new Refused('GONE', 'সার্ভিসটি আর নেই।', 'That service is no longer there.');
            $member = isset($item['member_id']) ? ($members[$item['member_id']] ?? throw new Refused('GONE', 'স্টাফ পাওয়া যায়নি।', 'That person was not found.')) : null;
            $place = $travel === null && isset($item['place_id']) ? ($places[$item['place_id']] ?? throw new Refused('GONE', 'চেয়ার বা রুম পাওয়া যায়নি।', 'That chair or room was not found.')) : null;
            $begin = $item['start'] ?? $at;
            $this->mayServe($service, $member, $begin);
            if ($planner !== null && ($member === null || ($place === null && $travel === null && $service->place !== 'none'))) {
                // Outside the working hours too: whoever stands at the counter decides that.
                $plan = $planner->plan($begin, [['service' => $service, 'member' => $member?->id, 'gender' => $member ? null : $gender, 'place' => $place?->id, 'travel' => $travel, 'work' => $trusted ? (int) ($item['work_min'] ?? $service->work_min) : $service->work_min]], ! $trusted);
                if ($plan === null) {
                    throw Refused::busy(['service' => $service->name]);
                }
                $planner->take($plan);
                [$member, $place] = [$plan[0]['member'], $plan[0]['place']];
            }
            $length = in_array($service->price_by, ['length', 'both'], true) ? (string) ($item['length'] ?? '') : '';
            $rows[] = [
                'service_id' => $service->id, 'member_id' => $member?->id, 'place_id' => $place?->id, 'name' => $service->name, 'length' => $length,
                'price' => $trusted && isset($item['price']) ? (int) $item['price'] : $service->priceFor($length, $member->level ?? ''),
                'starts_at' => $begin->copy(), 'work_min' => $trusted ? (int) ($item['work_min'] ?? $service->work_min) : $service->work_min, 'wait_min' => $service->wait_min, 'finish_min' => $service->finish_min,
            ];
            $last = end($rows);
            $at = $begin->copy()->addMinutes($last['work_min'] + $last['wait_min'] + $last['finish_min']);
        }

        return $rows;
    }

    /** @param Carbon|null $day null when it is not asked whether they are at work */
    private function mayServe(Service $service, ?Member $member, ?Carbon $day): void
    {
        if ($member !== null && $day !== null && (Duty::away($day)[$member->id] ?? null) === 'leave') {
            throw new Refused('ON_LEAVE', $member->name.' সেদিন ছুটিতে আছেন।', $member->name.' is on leave that day.', 409);
        }
        if ($member !== null && (! $member->is_active || ($member->services->isNotEmpty() && ! $member->services->contains('id', $service->id)))) {
            throw new Refused('CANNOT_DO', $member->name.' এই সার্ভিসটি করেন না।', $member->name.' does not do this service.');
        }
    }

    /** Finds people and places for a request that left the choice to the salon. */
    private function fillIn(Booking $booking): void
    {
        $planner = new Planner(Branch::findOrFail($booking->branch_id), $booking->starts_at);
        $plan = $planner->plan($booking->starts_at, $booking->items->map(fn (BookingItem $i): array => ['service' => $i->service, 'member' => $i->member_id, 'gender' => $i->member_id ? null : $booking->want_gender, 'place' => $i->place_id, 'work' => $i->work_min])->all(), false)
            ?? throw Refused::busy();
        foreach ($booking->items as $n => $item) {
            $member = $plan[$n]['member'];
            $item->update(['member_id' => $member->id, 'place_id' => $plan[$n]['place']?->id, 'price' => $item->service->priceFor($item->length, $member->level)]);
        }
    }

    /** @param list<array<string, mixed>> $rows @return array{day: string, starts_at: Carbon, ends_at: Carbon} */
    private function span(array $rows): array
    {
        $all = collect($rows)->map(fn (array $r): array => [Carbon::parse($r['starts_at']), Carbon::parse($r['starts_at'])->addMinutes($r['work_min'] + $r['wait_min'] + $r['finish_min'])]);
        $start = $all->min(fn (array $one) => $one[0]);

        return ['day' => $start->format('Y-m-d'), 'starts_at' => $start, 'ends_at' => $all->max(fn (array $one) => $one[1])];
    }

    /** Takes the people and places. Two services of one booking can also not have the same person at the same time. */
    private function hold(Booking $booking, ?int $only = null): void
    {
        $rows = [];
        foreach ($booking->items as $item) {
            if ($only !== null && $item->id !== $only) {
                continue;
            }
            $needs = Planner::needs($item->starts_at, $item->work_min, $item->wait_min, $item->finish_min);
            foreach (['m' => [$item->member_id, $needs['member']], 'p' => [$item->place_id, $needs['place']]] as $kind => [$target, $slots]) {
                foreach ($target === null ? [] : $slots as $slot) {
                    $rows[] = ['kind' => $kind, 'target_id' => $target, 'slot' => $slot, 'salon_id' => Tenant::id(), 'booking_item_id' => $item->id];
                }
            }
        }
        // Whoever goes to a home is also away on the way there and back.
        foreach ($booking->visit?->travel_min ? $booking->items->whereNotNull('member_id')->groupBy('member_id') : [] as $member => $own) {
            [$first, $last, $busy] = [$own->sortBy('starts_at')->first(), $own->sortBy(fn (BookingItem $i) => $i->endsAt())->last(), collect($rows)->where('kind', 'm')->where('target_id', $member)->pluck('slot')->flip()];
            $way = $booking->visit->travel_min;
            foreach ([[$first, $first->starts_at->copy()->subMinutes($way)], [$last, $last->endsAt()]] as [$item, $from]) {
                foreach (Planner::pieces($from, $way) as $slot) {
                    $busy->has($slot) || $rows[] = ['kind' => 'm', 'target_id' => $member, 'slot' => $slot, 'salon_id' => Tenant::id(), 'booking_item_id' => $item->id];
                }
            }
        }
        // Always in the same order, so two devices do not lock each other out.
        usort($rows, fn (array $a, array $b): int => [$a['kind'], $a['target_id'], $a['slot']] <=> [$b['kind'], $b['target_id'], $b['slot']]);
        foreach (array_chunk($rows, 200) as $some) {
            DB::table('busy_slots')->insert($some);
        }
    }

    /** Where it is, when it is not in the salon. The things to take along keep their ticks. @param array<string, mixed>|null $home */
    private function visit(Booking $booking, ?array $home): void
    {
        if ($home === null) {
            $booking->visit()->delete();

            return;
        }
        $visit = HomeVisit::firstOrNew(['booking_id' => $booking->id]);
        $visit->kit ??= array_map(fn (string $text): array => ['text' => $text, 'done' => false], Tenant::salon()->setting('home_kit'));
        $visit->fill($home)->save();
    }

    private function notFromFile(Booking $booking): void
    {
        if (! $this->file && $booking->event()->exists()) {
            throw new Refused('BRIDAL_FILE', 'এটি একটি ব্রাইডাল ফাইলের বুকিং। তারিখ, সার্ভিস বদলানো বা বাতিল ব্রাইডাল ফাইল থেকে করুন।', 'This booking belongs to a bridal file. Change the date or services, or cancel, in that file.');
        }
    }

    private function release(Booking $booking): void
    {
        DB::table('busy_slots')->whereIn('booking_item_id', BookingItem::where('booking_id', $booking->id)->pluck('id'))->delete();
    }

    private function lock(Booking $booking, ?int $version): Booking
    {
        $fresh = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
        if ($version !== null && $version !== $fresh->version) {
            throw new Refused('CHANGED', 'অন্য ডিভাইস থেকে বুকিংটি এইমাত্র বদলানো হয়েছে। নতুন অবস্থা দেখে আবার চেষ্টা করুন।', 'Another device just changed this booking. Look at it again and retry.', 409);
        }

        return $fresh->load('items.service', 'visit');
    }

    private function write(callable $work): mixed
    {
        try {
            return DB::transaction($work, 4);
        } catch (UniqueConstraintViolationException $e) {
            throw str_contains($e->getMessage(), 'busy_slots') ? Refused::busy() : $e;
        }
    }

    /** What two devices see at the same time. @return Collection<int, Booking> */
    public static function ofDay(Branch $branch, Carbon $day): Collection
    {
        return Booking::with(['items', 'customer', 'deposits' => fn ($q) => $q->where('status', 'waiting'), 'visit.area', 'visit.checks', 'event'])->where('branch_id', $branch->id)->whereDate('day', $day)->orderBy('starts_at')->get();
    }
}
