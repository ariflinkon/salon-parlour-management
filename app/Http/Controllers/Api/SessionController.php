<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Http\Middleware\Pays;
use App\Models\Area;
use App\Models\Branch;
use App\Models\BridalFile;
use App\Models\BridalPackage;
use App\Models\Cheque;
use App\Models\Device;
use App\Models\Member;
use App\Models\Notice;
use App\Models\Offer;
use App\Models\Paper;
use App\Models\Place;
use App\Models\Plan;
use App\Models\Product;
use App\Models\PushSub;
use App\Models\RecipeItem;
use App\Models\Rental;
use App\Models\Salon;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\StockMove;
use App\Services\Doors;
use App\Services\Hub;
use App\Services\Stock;
use App\Support\Defaults;
use App\Support\Platform;
use App\Support\Show;
use App\Support\Tenant;
use App\Support\Texts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/** Who is here, what the app needs to start, and the PIN door. */
class SessionController extends Controller
{
    public function __construct(private readonly Doors $doors, private readonly Hub $hub) {}

    /** For the door: the brand, and the people of this device when it is known. */
    public function door(Request $request): JsonResponse
    {
        $device = $this->doors->device($request);

        return response()->json(['brand' => Platform::brand(), 'demo' => (bool) config('salon.demo'), 'device' => $device ? ['name' => $device->name, 'salon' => Tenant::salon()->name, 'logo' => Tenant::salon()->logoUrl(), 'people' => Doors::people($device)] : null]);
    }

    /** Lets this device in with the code the owner made. */
    public function join(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:40']);
        $device = Device::withoutGlobalScopes()->where('join_code', Doors::hash(strtoupper(trim($data['code']))))->where('join_until', '>', now())->first()
            ?? throw new Refused('JOIN', 'কোডটি ঠিক নেই বা মেয়াদ শেষ। মালিকের কাছ থেকে নতুন কোড নিন।', 'The code is wrong or too old. Ask the owner for a new one.');
        Tenant::use(Salon::findOrFail($device->salon_id));
        $key = Str::random(48);
        $device->update(['token' => Doors::hash($key), 'join_code' => null, 'join_until' => null, 'seen_at' => now()]);

        return $this->withKey($request, Doors::DEVICE, $key, 60 * 24 * 365, ['device' => ['name' => $device->name, 'salon' => Tenant::salon()->name, 'logo' => Tenant::salon()->logoUrl(), 'people' => Doors::people($device)]]);
    }

    public function pin(Request $request): JsonResponse
    {
        $device = $this->doors->device($request) ?? throw new Refused('DEVICE', 'এই ডিভাইস এখনো যুক্ত করা হয়নি।', 'This device has not been let in yet.', 401);
        $data = $request->validate(['member_id' => 'required|integer', 'pin' => 'required|digits_between:4,6']);
        $member = $this->doors->pin($device, $data['member_id'], $data['pin']);
        [, $key] = $this->doors->open($member, $request, $device);

        return $this->withKey($request, Doors::KEY, $key, 60 * 24 * 30, ['ok' => true]);
    }

    /** The phone app comes back from the browser with its code. Only the app gets keys this way, never a browser. */
    public function enter(Request $request): JsonResponse
    {
        abort_unless($request->header('X-Salon-App') === '1', 404);
        $data = $request->validate(['code' => 'required|string|size:48', 'secret' => 'required|string|between:43,128']);
        [, $key] = $this->doors->open($this->doors->redeem($data['code'], $data['secret']), $request);

        return $this->withKey($request, Doors::KEY, $key, 60 * 24 * 30, ['ok' => true]);
    }

    /** A demo salon in the phone app, only where SALON_DEMO is on. */
    public function demo(Request $request): JsonResponse
    {
        abort_unless(config('salon.demo') && $request->header('X-Salon-App') === '1', 404);
        $data = $request->validate(['kind' => 'required|in:ladies,gents', 'as' => 'required|in:owner,manager,reception,staff']);
        Tenant::use(Salon::where('is_demo', true)->where('kind', $data['kind'])->firstOrFail());
        [, $key] = $this->doors->open(Member::where('role', $data['as'])->where('is_active', true)->firstOrFail(), $request);

        return $this->withKey($request, Doors::KEY, $key, 60 * 24 * 30, ['ok' => true]);
    }

    public function leave(Request $request): JsonResponse
    {
        $member = Tenant::member();
        // This phone hears nothing more of the salon.
        $push = $request->validate(['push' => 'nullable|string|max:1000'])['push'] ?? null;
        $push && PushSub::where(['hash' => hash('sha256', $push), 'member_id' => $member->id])->delete();
        $request->attributes->get('login')->delete();
        Cookie::queue(Cookie::forget(Doors::KEY, $this->path()));

        // Somebody who came from the shop's sign-in is signed out there too, or one click would open the salon again.
        return response()->json(['next' => $member->hub_user_id && $this->hub->ready() && $request->attributes->get('login')->device_id === null ? $this->hub->closeUrl($member->hub_user_id) : null]);
    }

    /** Everything the app keeps to work with, also without internet. */
    public function boot(Request $request): JsonResponse
    {
        [$salon, $member] = [Tenant::salon(), Tenant::member()];
        $desk = $member->hasRole('owner', 'manager', 'reception');
        $all = [
            'me' => ['id' => $member->id, 'name' => $member->name, 'role' => $member->role, 'by_pin' => $request->attributes->get('login')->device_id !== null, 'pays' => Pays::may()],
            'brand' => Platform::brand(),
            'salon' => ['name' => $salon->name, 'kind' => $salon->kind, 'phone' => $salon->phone, 'address' => $salon->address, 'logo' => $salon->logoUrl(), 'demo' => $salon->is_demo],
            'running' => $salon->isRunning(),
            'branch' => ['id' => Tenant::branch()->id, 'name' => Tenant::branch()->name, 'hours' => Tenant::branch()->hours, 'closed_dates' => Tenant::branch()->closed_dates ?? [], 'address' => Tenant::branch()->address, 'phone' => Tenant::branch()->phone],
            'branches' => $member->role === 'owner' ? Branch::orderBy('sort')->orderBy('id')->get(['id', 'name', 'address', 'phone', 'is_active']) : [],
            'members' => Member::with('services:id')->where(fn ($q) => $q->where('branch_id', Tenant::branch()->id)->orWhereKey($member->id))->orderBy('sort')->orderBy('id')->get()->map(fn (Member $m) => $desk ? Show::member($m, $member->hasRole('owner', 'manager')) : ['id' => $m->id, 'name' => $m->name])->all(),
        ];
        if ($desk) {
            $allowed = Platform::allowed($salon);
            $all += [
                'settings' => collect(Defaults::SETTINGS)->keys()->mapWithKeys(fn (string $key): array => [$key => $salon->setting($key)])->all(),
                'slug' => $salon->slug, 'share' => isset($allowed['share']), 'texts' => Texts::ALL,
                'categories' => ServiceCategory::orderBy('sort')->orderBy('id')->get(['id', 'name', 'name_en', 'sort']),
                'services' => Service::with('prices')->orderBy('sort')->orderBy('id')->get()->map(Show::service(...))->all(),
                'bridal' => $salon->has('bridal'), 'bridal_files' => BridalFile::exists(), 'areas' => Area::orderBy('name')->get(['id', 'name', 'charge', 'travel_min', 'is_active']),
                'packages' => BridalPackage::orderBy('id')->get(['id', 'name', 'items', 'note', 'is_active']),
                'plans' => Plan::orderBy('id')->get(['id', 'kind', 'name', 'price', 'days', 'items', 'discount', 'products_too', 'is_active']),
                'offers' => Offer::orderBy('id')->get(['id', 'name', 'percent', 'amount', 'min_total', 'service_ids', 'who', 'from_day', 'to_day', 'weekdays', 'from_min', 'to_min', 'is_online', 'is_active']),
                'places' => Place::where('branch_id', Tenant::branch()->id)->orderBy('sort')->orderBy('id')->get(['id', 'name', 'kind', 'is_active', 'sort']),
            ] + $this->shelf($member->hasRole('owner', 'manager'));
            isset($all['settings']['wallets']['qr']) && $all['settings']['wallets']['qr'] = url("media/{$salon->uuid}/{$all['settings']['wallets']['qr']}");
            // Only a salon that has an automatic channel hears that there are any.
            $auto = array_values(array_diff(array_keys($allowed), ['share']));
            $auto && $all['auto'] = $auto;
            // The same for booking by voice and the forecast; the forecast is for who plans the shifts.
            $helps = array_values(array_filter(array_keys(Platform::helps($salon)), fn (string $help): bool => $help === 'voice' || $member->hasRole('owner', 'manager')));
            $helps && $all['helps'] = $helps;
        }
        if ($member->hasRole('owner')) {
            $all += ['tv_key' => $salon->tv_key, 'package' => $salon->is_demo ? null : ['name' => $salon->access['plan_name'] ?? null, 'trial' => $salon->access['trial'] ?? false, 'status' => $salon->access['status'] ?? null, 'ends_at' => $salon->access['ends_at'] ?? null, 'url' => $this->hub->page('plans')]];
        } elseif ($desk) {
            $all['tv_key'] = $salon->tv_key;
        }

        return response()->json($all);
    }

    /**
     * What can be sold is counted in whole packs that nobody has opened and that have not expired. A service whose recipe needs something
     * of which only expired stock is left cannot be billed; the counter knows it also without internet.
     *
     * @return array{products: list<array<string, mixed>>, stopped: array<int, string>, alerts: array<string, int>}
     */
    private function shelf(bool $boss): array
    {
        $branch = Tenant::branch()->id;
        $all = Stock::all($branch);
        $loose = StockMove::where('branch_id', $branch)->whereNull('batch_id')->groupBy('product_id')->selectRaw('product_id, sum(qty) as qty')->pluck('qty', 'product_id');
        $soon = today()->addDays((int) Tenant::salon()->setting('expiry_days'));
        [$rows, $only, $watch] = [[], [], 0];
        foreach (Product::orderBy('name')->get() as $p) {
            $sources = $all[$p->id] ?? collect();
            [$old, $good] = $sources->partition(fn (array $s): bool => $s['until'] !== null && $s['until']->lt(today()));
            $minus = min(0, (int) ($loose[$p->id] ?? 0));
            $rows[] = $p->only('id', 'name', 'barcode', 'price', 'is_active', 'purpose', 'unit', 'pack') + ['stock' => 1000 * (int) floor(((int) $good->whereNull('container')->sum('left') + $minus) / 1000 / $p->pack), 'expired' => $old->whereNull('container')->isNotEmpty()];
            $old->isNotEmpty() && $good->isEmpty() && $only[$p->id] = $p->name;
            $watch += $sources->contains(fn (array $s): bool => $s['until'] !== null && $s['until']->lte($soon)) || ($p->is_active && $p->min_qty !== null && $good->sum('left') + $minus < $p->min_qty) ? 1 : 0;
        }

        return ['products' => $rows, 'stopped' => RecipeItem::whereIn('product_id', array_keys($only))->where('qty', '>', 0)->get()->mapWithKeys(fn (RecipeItem $r): array => [$r->service_id => $only[$r->product_id]])->all(),
            'alerts' => ['rentals' => Rental::where('branch_id', $branch)->where('status', 'out')->whereDate('to_day', '<', today())->count()] + ($boss ? ['stock' => $watch, 'papers' => Paper::where('kind', '!=', 'receipt')->whereNotNull('expires_on')->whereDate('expires_on', '<=', today()->addDays(30))->count(), 'cheques' => Cheque::where('branch_id', $branch)->where('status', 'waiting')->whereDate('due_on', '<=', today()->addDays(2))->count()] : []) + (Tenant::member()->role === 'owner' ? ['notices' => Notice::whereNull('read_at')->count()] : [])];
    }

    /** A phone app keeps the key itself; a browser gets a cookie that scripts cannot read. @param array<string, mixed> $body */
    private function withKey(Request $request, string $name, string $key, int $minutes, array $body): JsonResponse
    {
        if ($request->header('X-Salon-App') === '1') {
            return response()->json($body + ['key' => $key]);
        }

        return response()->json($body)->withCookie(cookie($name, $key, $minutes, $this->path(), null, null, true, false, 'lax'));
    }

    private function path(): string
    {
        return parse_url((string) config('app.url'), PHP_URL_PATH) ?: '/';
    }
}
