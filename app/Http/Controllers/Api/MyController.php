<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BridalCheck;
use App\Models\CommissionLine;
use App\Models\Formula;
use App\Models\HomeVisit;
use App\Models\Leave;
use App\Models\PatchTest;
use App\Models\PaySlip;
use App\Models\Product;
use App\Models\ProductUse;
use App\Models\Roster;
use App\Models\Service;
use App\Models\StaffPayment;
use App\Services\Bookings;
use App\Services\Duty;
use App\Services\Materials;
use App\Services\Payroll;
use App\Services\Visits;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** What a member of staff sees: their own work, with the first name of the customer and no number, no price, no list. */
class MyController extends Controller
{
    public function day(Request $request): JsonResponse
    {
        $day = Carbon::parse($request->validate(['day' => 'nullable|date_format:Y-m-d'])['day'] ?? 'today');
        $rows = BookingItem::with('booking.customer', 'booking.visit.area', 'booking.visit.checks', 'booking.event.file.photos', 'booking.items.member', 'place', 'bridal')->where('member_id', Tenant::member()->id)->whereDate('starts_at', $day)
            ->whereHas('booking', fn ($q) => $q->whereIn('status', Booking::HOLDS))->orderBy('starts_at')->get();

        $jobs = BridalCheck::with('file.events')->where('member_id', Tenant::member()->id)->whereNull('done_at')->whereHas('file', fn ($q) => $q->where('status', 'booked'))->get();

        $uses = ProductUse::whereIn('booking_item_id', $rows->modelKeys())->get()->groupBy('booking_item_id');
        $goods = Product::where('is_active', true)->where('purpose', '!=', 'sale')->orderBy('name')->get(['id', 'name', 'unit']);

        $mark = Attendance::where('member_id', Tenant::member()->id)->whereDate('day', today())->first();

        return response()->json(['goods' => $goods, 'clock' => ['may' => $this->mayClock($request), 'in' => $mark?->in_at?->format('H:i'), 'out' => $mark?->out_at?->format('H:i')], 'day' => $day->format('Y-m-d'), 'help' => Tenant::salon()->setting('home_contact'),
            'jobs' => $jobs->map(fn (BridalCheck $c): array => ['id' => $c->id, 'text' => $c->text, 'day' => $c->file->events->first(fn ($e) => $e->starts_at->gte(today()))?->starts_at->format('Y-m-d')])->all(), 'items' => $rows->map(fn (BookingItem $i): array => [
                'id' => $i->id, 'booking_id' => $i->booking_id, 'service' => $i->name, 'length' => $i->length, 'place' => $i->place?->name, 'starts_at' => $i->starts_at->format('Y-m-d\TH:i'), 'ends_at' => $i->endsAt()->format('Y-m-d\TH:i'),
                'work_min' => $i->work_min, 'wait_min' => $i->wait_min, 'finish_min' => $i->finish_min, 'status' => $i->booking->status, 'version' => $i->booking->version, 'note' => self::withoutNumbers($i->booking->note), 'customer' => self::shortName($i->booking->customer?->name),
                'for_whom' => self::withoutNumbers($i->bridal?->for_whom), 'event' => $i->booking->event ? ['kind' => $i->booking->event->kind, 'ready_at' => $i->booking->event->ready_at?->format('Y-m-d\TH:i'), 'photos' => $i->booking->event->file->photos->where('kind', 'idea')->pluck('uuid')->values()] : null,
                'care' => $this->care($i), 'visit' => $this->visit($i->booking), 'uses' => $this->materials($i, $uses[$i->id] ?? null),
            ])->all()]);
    }

    /** What the recipe says for this work and what they wrote down, without what it cost. @return list<array<string, mixed>> */
    private function materials(BookingItem $item, ?Collection $written): array
    {
        $rows = Materials::planned($item->service_id, $item->length)->map(fn (int $qty, int $product): array => ['product_id' => $product, 'planned' => $qty, 'used' => null, 'reason' => null]);
        foreach ($written ?? [] as $use) {
            $rows[$use->product_id] = ['product_id' => $use->product_id, 'planned' => $use->planned, 'used' => $use->by_recipe ? null : $use->used, 'reason' => $use->reason];
        }

        return $rows->values()->all();
    }

    /** What they must know before they touch the skin or mix the colour: only on the day, only about whom they work on. @return array<string, mixed>|null */
    private function care(BookingItem $item): ?array
    {
        $customer = $item->booking->customer;
        if ($customer === null || ! $item->starts_at->isToday()) {
            return null;
        }
        $formula = Formula::where('customer_id', $customer->id)->when($item->service_id, fn ($q) => $q->where(fn ($q) => $q->whereNull('service_id')->orWhere('service_id', $item->service_id)))->orderByDesc('day')->orderByDesc('id')->first();
        $tested = Service::whereKey($item->service_id)->value('patch_test') ? PatchTest::where('customer_id', $customer->id)->orderByDesc('day')->orderByDesc('id')->value('result') ?? 'none' : null;
        $all = array_filter(['allergy' => self::withoutNumbers($customer->care['allergy'] ?? null), 'skin' => self::withoutNumbers($customer->care['skin'] ?? null), 'formula' => $formula ? ['day' => $formula->day->format('Y-m-d'), 'text' => self::withoutNumbers($formula->text)] : null, 'test' => $tested]);

        return $all ?: null;
    }

    /** "I took so much of it." */
    public function uses(Request $request, BookingItem $item, Materials $materials): JsonResponse
    {
        if ($item->member_id !== Tenant::member()->id) {
            throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        }
        $data = $request->validate(StockController::USES + ['rows.*.product_id' => ['required', 'integer', self::own('products')]]);
        if (! in_array($item->booking->status, ['confirmed', 'serving', 'done'], true) || $item->starts_at->lt(now()->subDays(2)) || $item->starts_at->isAfter(today()->endOfDay())) {
            throw new Refused('NOT_NOW', 'আজকের বা গতকালের কাজের জন্য লেখা যায়।', 'Only for the work of today or yesterday.');
        }
        $materials->forWork($item, $data['rows']);

        return response()->json(['ok' => true]);
    }

    /** Where to go. The address is told from the day before to the day after, not months ahead and not for ever. @return array<string, mixed>|null */
    private function visit(Booking $booking): ?array
    {
        if ($booking->visit === null) {
            return null;
        }
        $near = abs((int) today()->diffInDays($booking->day)) <= 1;

        return ['id' => $booking->visit->id, 'area' => $booking->visit->area?->name, 'address' => $near ? self::withoutNumbers($booking->visit->address) : null, 'travel_min' => $booking->visit->travel_min, 'kit' => $booking->visit->kit,
            'team' => $booking->items->pluck('member.name')->filter()->unique()->values()] + collect(['arrived', 'back'])->mapWithKeys(fn (string $kind): array => [$kind => $booking->visit->checks->where('member_id', Tenant::member()->id)->firstWhere('kind', $kind)?->at->format('H:i')])->all();
    }

    /** "I am there", "I am back", and the ticks of what goes along. */
    public function check(Request $request, HomeVisit $visit, Visits $visits): JsonResponse
    {
        $data = $request->validate(['kind' => 'required|in:arrived,back,kit', 'kit' => 'required_if:kind,kit|array', 'kit.*' => 'boolean']);
        if (! $visit->booking->items()->where('member_id', Tenant::member()->id)->exists()) {
            throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        }
        $data['kind'] === 'kit' ? $visits->kit($visit, $data['kit']) : $visits->check($visit, Tenant::member(), $data['kind']);

        return response()->json(['ok' => true]);
    }

    /** A job of a bridal file that was given to them. */
    public function job(BridalCheck $check): JsonResponse
    {
        if ($check->member_id !== Tenant::member()->id) {
            throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        }
        $check->update(['done_at' => now(), 'done_by' => Tenant::member()->id]);

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ their own hours, leave and money

    public const LEAVE = ['from_day' => 'required|date_format:Y-m-d|after_or_equal:-60 days', 'to_day' => 'required|date_format:Y-m-d|after_or_equal:from_day|before:+400 days', 'kind' => 'required|in:casual,sick,festival,other', 'reason' => 'nullable|string|max:200'];

    /** "I am here", "I am leaving". By default only on the device at the counter, so nobody does it from home. */
    public function clock(Request $request, Duty $duty): JsonResponse
    {
        $data = $request->validate(['kind' => 'required|in:in,out']);
        if (! $this->mayClock($request)) {
            throw new Refused('NOT_HERE', 'হাজিরা কাউন্টারের ডিভাইস থেকে দিতে হবে।', 'Attendance is given on the device at the counter.', 403);
        }
        $duty->clock(Tenant::member(), $data['kind']);

        return response()->json(['ok' => true]);
    }

    private function mayClock(Request $request): bool
    {
        $device = $request->attributes->get('login')->device;

        return Tenant::member()->role !== 'owner' && match (Tenant::salon()->setting('clock')) {
            'any' => true, 'counter' => $device !== null && $device->member_id === null, default => false,
        };
    }

    /** What they earned in a month and what they had in advance. The work is named, not the customer and not the price. */
    public function pay(Request $request, Payroll $payroll): JsonResponse
    {
        $me = Tenant::member();
        $month = $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? now()->format('Y-m');
        [$start, $end] = Payroll::month($month);
        $lines = CommissionLine::with('item')->where('member_id', $me->id)->where('amount', '!=', 0)->whereDate('day', '>=', $start)->whereDate('day', '<=', $end)->orderByDesc('day')->orderByDesc('id')->get();
        $slip = PaySlip::with('payments')->where(['member_id' => $me->id, 'month' => $month])->where('live', true)->first();
        $figure = $slip ? null : $payroll->figure($me, $month);
        $target = ($slip ?? (object) $figure)->facts['target'];
        $paper = $slip ? Show::slip($slip) : null;
        unset($paper['facts']['sales'], $paper['facts']['target']);

        return response()->json([
            'month' => $month, 'commission' => (int) $lines->sum('amount'), 'lines' => $lines->map(fn (CommissionLine $l): array => ['id' => $l->id, 'day' => $l->day->format('Y-m-d'), 'name' => $l->item->name, 'kind' => $l->kind, 'amount' => $l->amount])->all(),
            // How far to the next step, in percent: the sum of the sales would tell what customers pay.
            'target' => $target['reached'] === null && $target['next'] === null ? null : ['amount' => $target['amount'], 'reached' => $target['reached'], 'next' => $target['next'], 'percent' => $target['next'] ? min(99, max(0, intdiv(100 * ($slip ?? (object) $figure)->facts['sales'], max(1, $target['next'])))) : 100],
            'tips' => $payroll->tips($me), 'owed' => $payroll->owed($me), 'salary' => $figure['salary'] ?? null, 'slip' => $paper,
            'advances' => StaffPayment::where('member_id', $me->id)->where('kind', 'advance')->orderByDesc('id')->limit(30)->get()->map(fn (StaffPayment $p): array => ['id' => $p->id, 'day' => $p->day->format('Y-m-d'), 'method' => $p->method, 'amount' => $p->amount])->all(),
            'slips' => PaySlip::with('payments')->where('member_id', $me->id)->where('live', true)->orderByDesc('month')->limit(24)->get()->map(fn (PaySlip $s): array => ['month' => $s->month, 'net' => $s->net, 'due' => $s->due()])->all(),
        ]);
    }

    /** Their own days: when to come in the next two weeks, and the leave they asked for. */
    public function leaves(): JsonResponse
    {
        $me = Tenant::member();
        $rosters = Roster::where('member_id', $me->id)->whereDate('day', '>=', today())->get()->keyBy(fn (Roster $r) => $r->day->format('Y-m-d'));
        $all = Leave::where('member_id', $me->id)->where('status', '!=', 'dropped')->orderByDesc('from_day')->limit(40)->get();

        return response()->json(['leaves' => $all->map(Show::leave(...))->all(), 'days' => collect(range(0, 13))->map(function (int $n) use ($me, $rosters, $all): array {
            $day = today()->addDays($n);

            return ['day' => $day->format('Y-m-d'), 'hours' => Duty::hours($me, $me->branch, $day, $rosters[$day->format('Y-m-d')] ?? null), 'leave' => $all->contains(fn (Leave $l) => $l->status === 'approved' && $l->from_day->lte($day) && $l->to_day->gte($day))];
        })->all()]);
    }

    public function askLeave(Request $request): JsonResponse
    {
        $data = $request->validate(self::LEAVE);
        if (Duty::overlaps(Tenant::member()->id, $data['from_day'], $data['to_day'])) {
            throw new Refused('HAVE_ONE', 'এই দিনগুলোর ছুটি আগেই চাওয়া হয়েছে।', 'Leave for these days was already asked for.', 409);
        }

        return response()->json(['leave' => Show::leave(Leave::create($data + ['member_id' => Tenant::member()->id, 'status' => 'asked', 'is_paid' => true]))], 201);
    }

    public function dropLeave(Leave $leave): JsonResponse
    {
        if ($leave->member_id !== Tenant::member()->id || $leave->status !== 'asked') {
            throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        }
        $leave->update(['status' => 'dropped']);

        return response()->json(['ok' => true]);
    }

    /** Begins or finishes a booking they work on. */
    public function status(Request $request, Booking $booking, Bookings $bookings): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:serving,done', 'version' => 'nullable|integer']);
        if (! $booking->items()->where('member_id', Tenant::member()->id)->exists()) {
            throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        }
        $bookings->to($booking, $data['status'], null, $data['version'] ?? null);

        return response()->json(['ok' => true]);
    }

    /** Whoever books may have typed a number into the note. */
    private static function withoutNumbers(?string $note): ?string
    {
        return $note === null ? null : preg_replace('/\+?[0-9০-৯](?:[\s().-]*[0-9০-৯]){6,}/u', '…', $note);
    }

    /** A name that is only a number is the number of a customer. */
    private static function shortName(?string $name): ?string
    {
        return $name === null || preg_match('/[0-9০-৯](?:[\s().-]*[0-9০-৯]){4}/u', $name) ? null : $name;
    }
}
