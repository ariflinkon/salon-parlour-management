<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillItem;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Nudge;
use App\Models\Service;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Whom to invite: who has not come for long, for whom it is time again, and whose birthday it is. */
class ComebackController extends Controller
{
    private const MOST = 150;

    public function index(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => 'required|in:away,again,birthday'])['kind'];
        $rows = match ($kind) {
            'away' => $this->away(), 'again' => $this->again(), 'birthday' => $this->birthday(),
        };
        $asked = Nudge::where('kind', $kind)->whereDate('day', '>=', today()->subDays(30))->orderBy('id')->get()->keyBy(fn (Nudge $n): string => $n->customer_id.':'.($n->service_id ?? 0));

        return response()->json(['days' => (int) Tenant::salon()->setting('away_days'), 'rows' => $rows->map(fn (array $row): array => ['customer' => Show::customer($row['customer']), 'asked_on' => ($asked[$row['customer']->id.':'.($row['service_id'] ?? 0)] ?? null)?->day->format('Y-m-d')] + $row)->values()->all()]);
    }

    /** The share button was pressed for this person. */
    public function asked(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => 'required|in:away,again,birthday', 'customer_id' => ['required', 'integer', self::own('customers')], 'service_id' => ['nullable', 'integer', self::own('services')]]);
        Nudge::create($data + ['day' => today(), 'created_by' => Tenant::member()->id]);

        return response()->json(['ok' => true], 201);
    }

    /** People who may be written to, and who have no booking ahead. @return Collection<int, Customer> */
    private function reachable(array $ids): Collection
    {
        $coming = Booking::whereIn('customer_id', $ids)->whereIn('status', ['requested', 'confirmed', 'serving'])->where('starts_at', '>=', now())->pluck('customer_id')->all();

        return Customer::whereKey(array_diff($ids, $coming))->whereNotNull('phone')->where('wants_offers', true)->where('is_blocked', false)->get()->keyBy('id');
    }

    private function away(): Collection
    {
        $limit = today()->subDays((int) Tenant::salon()->setting('away_days'));
        $last = BillItem::join('bills', 'bills.id', '=', 'bill_items.bill_id')->where('bills.status', 'issued')->whereNotNull('bills.customer_id')->groupBy('bills.customer_id')
            ->selectRaw('bills.customer_id, max(bills.day) as day, sum(bill_items.total) as spent, count(distinct bills.id) as visits')->havingRaw('max(bills.day) < ?', [$limit->format('Y-m-d')])->orderByDesc('spent')->limit(self::MOST)->toBase()->get();
        $people = $this->reachable($last->pluck('customer_id')->all());

        return $last->filter(fn ($r): bool => isset($people[$r->customer_id]))->map(fn ($r): array => ['customer' => $people[$r->customer_id], 'day' => substr((string) $r->day, 0, 10), 'spent' => (int) $r->spent, 'visits' => (int) $r->visits]);
    }

    private function again(): Collection
    {
        $services = Service::whereNotNull('again_days')->where('is_active', true)->get()->keyBy('id');
        $last = BillItem::join('bills', 'bills.id', '=', 'bill_items.bill_id')->where('bills.status', 'issued')->whereNotNull('bills.customer_id')->whereIn('bill_items.service_id', $services->keys())
            ->whereDate('bills.day', '>=', today()->subDays(400))->groupBy('bills.customer_id', 'bill_items.service_id')->selectRaw('bills.customer_id, bill_items.service_id, max(bills.day) as day')->toBase()->get()
            ->map(function ($r) use ($services): array {
                $day = Carbon::parse(substr((string) $r->day, 0, 10));

                return ['customer_id' => $r->customer_id, 'service_id' => (int) $r->service_id, 'service' => $services[$r->service_id]->name, 'day' => $day->format('Y-m-d'), 'due_on' => $day->addDays($services[$r->service_id]->again_days)->format('Y-m-d')];
            })
            // Three days ahead, so that there is time to book. After two more rounds it is "has not come for long".
            ->filter(fn (array $r): bool => $r['due_on'] <= today()->addDays(3)->format('Y-m-d') && $r['due_on'] >= today()->subDays(2 * $services[$r['service_id']]->again_days)->format('Y-m-d'))->sortBy('due_on')->take(self::MOST);
        $people = $this->reachable($last->pluck('customer_id')->unique()->all());

        return $last->filter(fn (array $r): bool => isset($people[$r['customer_id']]))->map(fn (array $r): array => ['customer' => $people[$r['customer_id']]] + array_diff_key($r, ['customer_id' => 1]));
    }

    private function birthday(): Collection
    {
        $days = collect(range(-3, 14))->mapWithKeys(fn (int $n): array => [today()->addDays($n)->format('m-d') => today()->addDays($n)->format('Y-m-d')]);

        return Customer::whereIn('birthday', $days->keys())->whereNotNull('phone')->where('wants_offers', true)->where('is_blocked', false)->limit(self::MOST)->get()->map(fn (Customer $c): array => ['customer' => $c, 'day' => $days[$c->birthday]])->sortBy('day');
    }
}
