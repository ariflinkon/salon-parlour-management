<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Service;
use App\Models\Token;
use App\Models\Waiting;
use App\Services\Bookings;
use App\Services\Planner;
use App\Services\Queue;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Walk-ins with a token, and people who wait for a free time on another day. */
class QueueController extends Controller
{
    public function __construct(private readonly Queue $queue, private readonly Bookings $bookings) {}

    public function index(): JsonResponse
    {
        $tokens = Queue::ofDay(Tenant::branch());
        $waits = Queue::waits(Tenant::branch(), $tokens);
        $billed = Bill::whereIn('booking_id', $tokens->pluck('booking_id')->filter())->where('status', 'issued')->pluck('id', 'booking_id');

        return response()->json(['tokens' => $tokens->map(fn (Token $t): array => Show::token($t, $waits[$t->id] ?? null) + ['full' => $t->status === 'waiting' && ! isset($waits[$t->id]),
            'served_by' => $t->booking?->items->pluck('member_id')->unique()->values()->all() ?? [], 'bill_id' => $billed[$t->booking_id] ?? null])->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'uuid' => 'required|uuid', 'customer_id' => ['nullable', 'integer', self::own('customers')], 'name' => 'nullable|string|max:120', 'phone' => 'nullable|string|max:20', 'services' => 'required|array|min:1|max:12',
            'services.*.id' => ['required', 'integer', self::own('services')], 'services.*.length' => 'nullable|in:short,medium,long,extra', 'member_id' => ['nullable', 'integer', self::own('members')], 'want_gender' => 'nullable|in:female,male',
        ]);
        // A name alone is enough for a token and does not fill the customer list.
        $customer = isset($data['customer_id']) || filled($data['phone'] ?? null) ? $this->bookings->customer($data['customer_id'] ?? null, $data['name'] ?? null, $data['phone'] ?? null) : null;
        $token = $this->queue->add(Tenant::branch(), $data['uuid'], ['customer_id' => $customer?->id, 'name' => $data['name'] ?? null, 'member_id' => $data['member_id'] ?? null, 'want_gender' => $data['want_gender'] ?? null,
            'services' => array_map(fn (array $one): array => ['id' => $one['id'], 'length' => $one['length'] ?? ''], $data['services'])]);

        return response()->json(['token' => Show::token($token->load('customer'))], 201);
    }

    public function start(Request $request, Token $token): JsonResponse
    {
        $data = $request->validate(['member_id' => ['nullable', 'integer', self::own('members')], 'place_id' => ['nullable', 'integer', self::own('places')]]);

        return response()->json(['token' => Show::token($this->queue->start($token, $data['member_id'] ?? null, $data['place_id'] ?? null)->load('customer'))]);
    }

    /** Went away without being served, or came back. */
    public function update(Request $request, Token $token): JsonResponse
    {
        $status = $request->validate(['status' => 'required|in:left,waiting'])['status'];
        if (! in_array($token->status, ['waiting', 'left'], true)) {
            throw new Refused('NOT_WAITING', 'এই টোকেন আর অপেক্ষায় নেই।', 'This token is no longer waiting.', 409);
        }
        $token->update(['status' => $status]);

        return response()->json(['token' => Show::token($token->load('customer'))]);
    }

    // ------------------------------------------------------------------ waitlist

    public function waiting(): JsonResponse
    {
        $rows = Waiting::with('customer', 'member')->where('branch_id', Tenant::branch()->id)->where('status', 'waiting')->whereDate('day', '>=', today())->orderBy('day')->orderBy('id')->limit(200)->get();
        $services = Service::findMany($rows->pluck('services')->flatten()->unique())->keyBy('id');
        $planners = [];

        return response()->json(['rows' => $rows->map(function (Waiting $row) use ($services, &$planners): array {
            $day = Carbon::parse($row->day);
            $planner = $planners[$day->format('Y-m-d')] ??= new Planner(Tenant::branch(), $day);
            $wanted = collect($row->services)->filter(fn ($id) => isset($services[$id]))->map(fn ($id): array => ['service' => $services[$id], 'member' => $row->member_id])->values()->all();
            $free = $planner->times($wanted, (int) Tenant::salon()->setting('step'), $day->isToday() ? now() : null, $row->from_min, $row->to_min);

            return ['id' => $row->id, 'customer' => Show::customer($row->customer), 'services' => $row->services, 'member_id' => $row->member_id, 'day' => $day->format('Y-m-d'), 'from_min' => $row->from_min, 'to_min' => $row->to_min, 'note' => $row->note,
                'free' => array_map(fn (Carbon $t): string => $t->format('H:i'), array_slice($free, 0, 4))];
        })->all()]);
    }

    public function wait(Request $request): JsonResponse
    {
        $data = $request->validate(['customer_id' => ['nullable', 'integer', self::own('customers')], 'name' => 'nullable|required_without:customer_id|string|max:120', 'phone' => 'nullable|required_without:customer_id|string|max:20', 'services' => 'required|array|min:1|max:12',
            'services.*' => ['integer', self::own('services')], 'member_id' => ['nullable', 'integer', self::own('members')], 'day' => 'required|date_format:Y-m-d|after_or_equal:today', 'from_min' => 'nullable|integer|between:0,1440', 'to_min' => 'nullable|integer|between:0,1440|gt:from_min', 'note' => 'nullable|string|max:300']);
        $customer = $this->bookings->customer($data['customer_id'] ?? null, $data['name'] ?? null, $data['phone'] ?? null);
        $row = Waiting::create(['branch_id' => Tenant::branch()->id, 'customer_id' => $customer->id] + array_intersect_key($data, array_flip(['services', 'member_id', 'day', 'from_min', 'to_min', 'note'])));

        return response()->json(['id' => $row->id], 201);
    }

    public function drop(Waiting $waiting): JsonResponse
    {
        $waiting->update(['status' => 'dropped']);

        return response()->json(['ok' => true]);
    }
}
