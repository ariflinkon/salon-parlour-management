<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Bill;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Deposit;
use App\Models\Member;
use App\Models\PatchTest;
use App\Models\Roster;
use App\Models\Service;
use App\Models\TimeBlock;
use App\Models\Waiting;
use App\Services\Billing;
use App\Services\Bookings;
use App\Services\Bridal;
use App\Services\Duty;
use App\Services\Messenger;
use App\Services\Planner;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class BookingController extends Controller
{
    public function __construct(private readonly Bookings $bookings) {}

    /** The board of one day. */
    public function day(Request $request): JsonResponse
    {
        $day = Carbon::parse($request->validate(['day' => 'required|date_format:Y-m-d'])['day']);
        $branch = Tenant::branch();
        $bookings = Bookings::ofDay($branch, $day);
        $billed = Bill::whereIn('booking_id', $bookings->modelKeys())->where('status', 'issued')->pluck('id', 'booking_id');

        return response()->json([
            'day' => $day->format('Y-m-d'), 'open' => Planner::open($branch, $day), 'away' => (object) Duty::away($day),
            'duty' => (object) Duty::rosters($day)->map(fn (Roster $r): ?array => $r->shift_id === null ? null : ['from' => $r->from, 'to' => $r->to])->all(),
            'bookings' => $bookings->map(fn (Booking $b): array => Show::booking($b) + ['bill_id' => $billed[$b->id] ?? null])->all(),
            'blocks' => TimeBlock::whereIn('member_id', Member::where('branch_id', $branch->id)->select('id'))->where('starts_at', '<', $day->copy()->addDay())->where('ends_at', '>', $day)->get()->map(fn (TimeBlock $b): array => ['id' => $b->id, 'member_id' => $b->member_id, 'place_id' => $b->place_id,
                'starts_at' => $b->starts_at->format('Y-m-d\TH:i'), 'ends_at' => $b->ends_at->format('Y-m-d\TH:i'), 'reason' => $b->reason])->all(),
        ]);
    }

    /** What waits for an answer: requests from the web, and TrxIDs to look up. The app asks this often. */
    public function requests(): JsonResponse
    {
        $rows = Booking::with('items', 'customer', 'deposits', 'visit', 'event')->where('branch_id', Tenant::branch()->id)->where(fn ($q) => $q->where('status', 'requested')->where('ends_at', '>', now()))
            ->orWhereHas('deposits', fn ($q) => $q->where('status', 'waiting'))->orderBy('starts_at')->limit(200)->get();

        return response()->json(['bookings' => $rows->map(Show::booking(...))->all()]);
    }

    public function show(Booking $booking): JsonResponse
    {
        $booking->load('items', 'customer', 'deposits');

        return response()->json(['booking' => Show::booking($booking) + ['bill_id' => $booking->bills()->where('status', 'issued')->value('id'), 'advance' => $booking->customer?->advance($booking->event?->bridal_file_id) ?? 0, 'agreed' => $this->agreed($booking),
            'allergy' => $booking->customer?->care['allergy'] ?? null, 'test' => PatchTest::needed($booking->customer, $booking->items->pluck('service_id')->all()),
            'no_shows' => $booking->customer ? $booking->customer->bookings()->where('status', 'no_show')->count() : 0]]);
    }

    /** Free times for these services, for the form at the counter. */
    public function times(Request $request): JsonResponse
    {
        $data = $request->validate(['day' => 'required|date_format:Y-m-d', 'services' => 'required|array|min:1|max:12', 'services.*' => ['integer', self::own('services')], 'member_id' => ['nullable', 'integer', self::own('members')], 'gender' => 'nullable|in:female,male', 'travel' => 'nullable|integer|between:0,480']);
        $day = Carbon::parse($data['day']);
        $services = Service::findMany($data['services'])->keyBy('id');
        $wanted = array_map(fn ($id): array => ['service' => $services[$id], 'member' => $data['member_id'] ?? null, 'gender' => $data['gender'] ?? null, 'travel' => $data['travel'] ?? null], $data['services']);

        return response()->json(['times' => array_map(fn (Carbon $t): string => $t->format('H:i'), (new Planner(Tenant::branch(), $day))->times($wanted, (int) Tenant::salon()->setting('step'), $day->isToday() ? now()->subMinutes(5) : null))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules() + [
            'uuid' => 'required|uuid', 'repeat' => 'nullable|array', 'repeat.unit' => 'required_with:repeat|in:week,month', 'repeat.every' => 'required_with:repeat|integer|between:1,12', 'repeat.times' => 'required_with:repeat|integer|between:2,26',
            'waiting_id' => ['nullable', 'integer', self::own('waitlist')],
        ]);
        $customer = $this->bookings->customer($data['customer_id'] ?? null, $data['name'] ?? null, $data['phone'] ?? null, $data['gender'] ?? null);
        $head = ['uuid' => $data['uuid'], 'branch' => Tenant::branch(), 'customer' => $customer, 'source' => 'counter', 'status' => 'confirmed', 'start' => Carbon::parse($data['start']), 'want_gender' => $data['want_gender'] ?? null, 'note' => $data['note'] ?? null, 'home' => $this->home($data)];
        [$made, $left] = isset($data['repeat']) ? $this->bookings->createSeries($head, self::items($data['items']), $data['repeat']) : [[$this->bookings->create($head, self::items($data['items']))], []];
        isset($data['waiting_id']) && Waiting::whereKey($data['waiting_id'])->update(['status' => 'booked']);
        $made[0]->wasRecentlyCreated && app(Messenger::class)->auto('confirm', $made[0]);

        return response()->json(['booking' => Show::booking($made[0]->load('items', 'customer', 'deposits')), 'made' => count($made), 'left_out' => $left], 201);
    }

    public function update(Request $request, Booking $booking): JsonResponse
    {
        $data = $request->validate($this->rules(false) + ['version' => 'nullable|integer']);
        $head = array_intersect_key($data, array_flip(['note', 'want_gender']));
        if (isset($data['customer_id']) || filled($data['name'] ?? null) || filled($data['phone'] ?? null)) {
            $head['customer_id'] = $this->bookings->customer($data['customer_id'] ?? null, $data['name'] ?? null, $data['phone'] ?? null)?->id;
        }
        array_key_exists('home', $data) && $head['home'] = $this->home($data);
        isset($data['start']) && $head['start'] = Carbon::parse($data['start']);

        return $this->one($this->bookings->change($booking, $head, isset($data['items']) ? self::items($data['items']) : null, $data['version'] ?? null));
    }

    /** One service dragged on the board. */
    public function move(Request $request, BookingItem $item): JsonResponse
    {
        $data = $request->validate(['start' => 'required|date', 'member_id' => ['nullable', 'integer', self::own('members')], 'place_id' => ['nullable', 'integer', self::own('places')], 'version' => 'nullable|integer']);

        return $this->one($this->bookings->moveItem($item, Carbon::parse($data['start']), $data['member_id'] ?? null, $data['place_id'] ?? null, $data['version'] ?? null));
    }

    public function status(Request $request, Booking $booking): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:confirmed,serving,done,cancelled,no_show', 'reason' => 'nullable|string|max:190', 'version' => 'nullable|integer']);
        $wasRequest = $booking->status === 'requested';
        $booking = $this->bookings->to($booking, $data['status'], $data['reason'] ?? null, $data['version'] ?? null);
        $wasRequest && $booking->status === 'confirmed' && app(Messenger::class)->auto('confirm', $booking);

        return $this->one($booking);
    }

    public function advance(Request $request, Booking $booking, Billing $billing): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'method' => 'required|in:cash,bkash,nagad,rocket,card,bank', 'amount' => 'required|integer|min:100|max:100000000', 'trx' => 'nullable|string|max:60']);
        abort_if($booking->customer === null, 422, 'A customer is needed.');
        if ($booking->event()->exists()) {
            throw new Refused('BRIDAL_FILE', 'এই বুকিংয়ের টাকা ব্রাইডাল ফাইল থেকে নিন।', 'Take the money of this booking in the bridal file.');
        }
        $billing->advance($booking->customer, $booking, $data['uuid'], $data['method'], $data['amount'], $data['trx'] ?? null);

        return response()->json(['advance' => $booking->customer->advance()]);
    }

    public function deposit(Request $request, Deposit $deposit, Billing $billing): JsonResponse
    {
        $data = $request->validate(['accept' => 'required|boolean', 'amount' => 'nullable|integer|min:100|max:100000000']);
        $billing->checkDeposit($deposit, $data['accept'], $data['amount'] ?? null);

        return $this->one($deposit->booking->refresh());
    }

    /** "Remind today": the bookings of tomorrow. */
    public function reminders(Request $request): JsonResponse
    {
        $day = Carbon::parse($request->validate(['day' => 'nullable|date_format:Y-m-d'])['day'] ?? 'tomorrow');
        $rows = Booking::with('items', 'customer', 'deposits', 'visit.area', 'visit.checks', 'event')->where('branch_id', Tenant::branch()->id)->where('status', 'confirmed')->whereDate('day', $day)->orderBy('starts_at')->get();

        return response()->json(['day' => $day->format('Y-m-d'), 'bookings' => $rows->map(Show::booking(...))->all()]);
    }

    public function reminded(Booking $booking): JsonResponse
    {
        $booking->update(['reminded_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function block(Request $request): JsonResponse
    {
        $data = $request->validate(['member_id' => ['nullable', 'integer', 'required_without:place_id', 'prohibits:place_id', self::own('members')], 'place_id' => ['nullable', 'integer', self::own('places')],
            'starts_at' => 'required|date', 'ends_at' => 'required|date|after:starts_at|before:'.Carbon::parse($request->input('starts_at', 'now'))->addDays(31)->toIso8601String(), 'reason' => 'nullable|string|max:120']);

        return response()->json(['id' => $this->bookings->block(['starts_at' => Carbon::parse($data['starts_at']), 'ends_at' => Carbon::parse($data['ends_at'])] + $data)->id], 201);
    }

    public function unblock(TimeBlock $block): JsonResponse
    {
        $block->delete();

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function rules(bool $new = true): array
    {
        $need = $new ? 'required' : 'sometimes';

        return [
            'customer_id' => ['nullable', 'integer', self::own('customers')], 'name' => 'nullable|string|max:120', 'phone' => 'nullable|string|max:20', 'gender' => 'nullable|in:female,male',
            'start' => "$need|date", 'want_gender' => 'nullable|in:female,male', 'note' => 'nullable|string|max:500',
            'items' => "$need|array|min:1|max:12", 'items.*.service_id' => ['required', 'integer', self::own('services')], 'items.*.member_id' => ['nullable', 'integer', self::own('members')],
            'items.*.place_id' => ['nullable', 'integer', self::own('places')], 'items.*.length' => 'nullable|in:short,medium,long,extra', 'items.*.price' => 'nullable|integer|min:0|max:100000000',
            'home' => 'sometimes|nullable|array', 'home.area_id' => ['nullable', 'integer', self::own('areas')], 'home.address' => 'required_with:home|string|min:5|max:400', 'home.contact' => 'nullable|string|max:120', 'home.travel_min' => 'nullable|integer|between:0,480', 'home.charge' => 'nullable|integer|min:0|max:100000000',
            'items.*.start' => 'nullable|date', 'items.*.work_min' => 'nullable|integer|between:5,720',
        ];
    }

    /** Where the work is, when it is at the home of the customer. @return array<string, mixed>|null */
    private function home(array $data): ?array
    {
        $home = $data['home'] ?? null;
        if ($home === null) {
            return null;
        }
        if (! isset($data['items'])) {
            throw new Refused('NO_SERVICE', 'অন্তত একটি সার্ভিস বাছুন।', 'Choose at least one service.');
        }
        if (! Tenant::salon()->has('bridal')) {
            throw Refused::package();
        }
        $area = isset($home['area_id']) ? Area::findOrFail($home['area_id']) : null;

        return ['area_id' => $area?->id, 'address' => $home['address'], 'contact' => $home['contact'] ?? null, 'travel_min' => $home['travel_min'] ?? $area?->travel_min ?? 0, 'charge' => $home['charge'] ?? $area?->charge ?? 0];
    }

    /** What a bride agreed to for this booking, so the bill shows the same sums before it is made. @return array<string, int>|null */
    private function agreed(Booking $booking): ?array
    {
        return $booking->event ? Bridal::amounts(Bridal::load($booking->event->file))[$booking->event->id] : null;
    }

    /** @return list<array<string, mixed>> */
    private static function items(array $items): array
    {
        return array_map(fn (array $item): array => array_filter(['start' => isset($item['start']) ? Carbon::parse($item['start']) : null] + $item, fn ($value) => $value !== null), array_values($items));
    }

    private function one(Booking $booking): JsonResponse
    {
        return response()->json(['booking' => Show::booking($booking->load('items', 'customer', 'deposits')) + ['bill_id' => $booking->bills()->where('status', 'issued')->value('id')]]);
    }
}
