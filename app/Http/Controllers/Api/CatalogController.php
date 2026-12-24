<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\BridalPackage;
use App\Models\Login;
use App\Models\Member;
use App\Models\Place;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\StockMove;
use App\Services\Bridal;
use App\Services\Setup;
use App\Support\Audits;
use App\Support\Phone;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Services and prices, people, chairs and rooms, products. For the owner and the manager. */
class CatalogController extends Controller
{
    // ------------------------------------------------------------------ services

    public function saveService(Request $request, ?Service $service = null): JsonResponse
    {
        $data = $request->validate([
            'category_id' => ['required_without:category', 'nullable', 'integer', self::own('service_categories')], 'category' => 'nullable|string|max:80', 'name' => 'required|string|max:120', 'name_en' => 'nullable|string|max:120',
            'work_min' => 'required|integer|between:5,720|multiple_of:5', 'wait_min' => 'required|integer|between:0,360|multiple_of:5', 'finish_min' => 'required|integer|between:0,360|multiple_of:5', 'place' => 'required|in:chair,room,none',
            'price' => 'nullable|integer|between:0,100000000', 'price_by' => 'required|in:one,length,level,both', 'prices' => 'nullable|array|max:16', 'prices.*.length' => 'nullable|in:short,medium,long,extra', 'prices.*.level' => 'nullable|in:junior,senior,expert',
            'prices.*.price' => 'required|integer|between:0,100000000', 'is_online' => 'required|boolean', 'is_active' => 'required|boolean',
        ]);
        $service = DB::transaction(function () use ($data, $service): Service {
            $category = $data['category_id'] ?? ServiceCategory::firstOrCreate(['name' => trim($data['category'])], ['sort' => 1 + (int) ServiceCategory::max('sort')])->id;
            $row = ['service_category_id' => $category] + array_diff_key($data, array_flip(['category', 'category_id', 'prices']));
            $service?->exists ? $service->update($row) : $service = Service::create($row + ['sort' => 1 + (int) Service::where('service_category_id', $category)->max('sort')]);
            $service->prices()->delete();
            foreach ($data['price_by'] === 'one' ? [] : ($data['prices'] ?? []) as $price) {
                $service->prices()->create(['length' => $price['length'] ?? '', 'level' => $price['level'] ?? '', 'price' => $price['price']]);
            }

            return $service;
        });

        return response()->json(['service' => Show::service($service->refresh()->load('prices'))]);
    }

    /** Many prices at once, on the page where a new salon fills in its list. */
    public function prices(Request $request): JsonResponse
    {
        $data = $request->validate(['prices' => 'required|array|min:1|max:300', 'prices.*.id' => ['required', 'integer', self::own('services')], 'prices.*.price' => 'nullable|integer|between:0,100000000']);
        DB::transaction(function () use ($data): void {
            foreach ($data['prices'] as $row) {
                Service::whereKey($row['id'])->update(['price' => $row['price']]);
            }
        });

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ people

    public function saveMember(Request $request, ?Member $member = null): JsonResponse
    {
        $me = Tenant::member();
        $data = $request->validate([
            'name' => 'required|string|max:80', 'role' => 'required|in:owner,manager,reception,staff', 'gender' => 'nullable|in:female,male', 'level' => 'required|in:junior,senior,expert', 'phone' => 'nullable|string|max:20',
            'pin' => 'nullable|digits_between:4,6', 'takes_bookings' => 'required|boolean', 'is_active' => 'required|boolean', 'hours' => 'nullable|array|size:7', 'hours.*' => 'nullable|array', 'hours.*.from' => 'required_with:hours.*|integer|between:0,1435',
            'hours.*.to' => 'required_with:hours.*|integer|between:5,1440|gt:hours.*.from', 'service_ids' => 'nullable|array', 'service_ids.*' => ['integer', self::own('services')],
        ]);
        $before = $member?->exists ? $member->role : null;
        // Nobody gives a role as high as their own, and the owner stays the owner.
        if (($before === 'owner') !== ($data['role'] === 'owner') || ($me->role !== 'owner' && ($data['role'] === 'manager' || in_array($before, ['owner', 'manager'], true))) || ($before === 'owner' && ! $data['is_active'])) {
            throw new Refused('NOT_ALLOWED', 'এই ভূমিকা দেওয়ার বা বদলানোর অনুমতি নেই।', 'You may not give or change this role.', 403);
        }
        $limit = Tenant::salon()->allows('max_staff');
        if ($limit !== null && $data['is_active'] && ! ($member?->is_active) && Member::where('is_active', true)->where('role', '!=', 'owner')->count() >= $limit) {
            throw new Refused('STAFF_LIMIT', "আপনার প্যাকেজে সর্বোচ্চ {$limit} জন কর্মচারী রাখা যায়।", "Your package allows at most {$limit} staff.", 403);
        }
        $row = array_diff_key($data, array_flip(['pin', 'service_ids'])) + ['hours' => null];
        $row['phone'] = Phone::clean($data['phone'] ?? null);
        isset($data['pin']) && $row['pin'] = Hash::make($data['pin']);
        $member = DB::transaction(function () use ($member, $row, $data, $before): Member {
            $before !== null ? $member->update($row) : $member = Member::create($row + ['branch_id' => Tenant::branch()->id, 'sort' => 1 + (int) Member::max('sort')]);
            array_key_exists('service_ids', $data) && $member->services()->sync($data['service_ids'] ?? []);
            // A new PIN, another role or leaving the salon ends what is open.
            if ($before !== null && (isset($data['pin']) || $member->wasChanged(['role', 'is_active']))) {
                Login::where('member_id', $member->id)->whereNotNull('device_id')->delete();
            }

            return $member;
        });
        Audits::note($before === null ? 'member.add' : 'member.change', $member->name, ['role' => $member->role, 'active' => $member->is_active, 'pin' => isset($data['pin'])]);

        return response()->json(['member' => Show::member($member->load('services:id'), true)]);
    }

    /** The order of the columns on the board. */
    public function sortMembers(Request $request): JsonResponse
    {
        foreach ($request->validate(['ids' => 'required|array|max:200', 'ids.*' => ['integer', self::own('members')]])['ids'] as $n => $id) {
            Member::whereKey($id)->update(['sort' => $n]);
        }

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ places and products

    public function savePlace(Request $request, ?Place $place = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:60', 'kind' => 'required|in:chair,room', 'is_active' => 'required|boolean']);
        $place?->exists ? $place->update($data) : $place = Place::create($data + ['branch_id' => Tenant::branch()->id, 'sort' => 1 + (int) Place::max('sort')]);

        return response()->json(['place' => $place->only('id', 'name', 'kind', 'is_active', 'sort')]);
    }

    public function saveProduct(Request $request, ?Product $product = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'barcode' => 'nullable|string|max:60', 'price' => 'required|integer|between:0,100000000', 'is_active' => 'required|boolean', 'stock' => 'nullable|integer|between:0,1000000']);
        $row = array_diff_key($data, ['stock' => 1]);
        $product = DB::transaction(function () use ($product, $row, $data): Product {
            $new = ! $product?->exists;
            $new ? $product = Product::create($row) : $product->update($row);
            $new && ($data['stock'] ?? 0) > 0 && StockMove::create(['branch_id' => Tenant::branch()->id, 'product_id' => $product->id, 'qty' => 1000 * $data['stock'], 'kind' => 'in', 'note' => 'শুরুর স্টক', 'created_by' => Tenant::member()->id]);

            return $product;
        });

        return response()->json(['id' => $product->id]);
    }

    // ------------------------------------------------------------------ home service and bridal packages

    public function saveArea(Request $request, ?Area $area = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'charge' => 'required|integer|between:0,100000000', 'travel_min' => 'required|integer|between:0,480', 'is_active' => 'required|boolean']);
        $area?->exists ? $area->update($data) : $area = Area::create($data);

        return response()->json(['id' => $area->id]);
    }

    public function savePackage(Request $request, ?BridalPackage $package = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'note' => 'nullable|string|max:500', 'is_active' => 'required|boolean', 'items' => 'required|array|min:1|max:40', 'items.*.event' => 'required|in:'.implode(',', array_keys(Bridal::KINDS)),
            'items.*.service_id' => ['required', 'integer', self::own('services')], 'items.*.for_whom' => 'nullable|string|max:80', 'items.*.price' => 'required|integer|between:0,100000000']);
        $data['items'] = array_map(fn (array $i): array => ['event' => $i['event'], 'service_id' => (int) $i['service_id'], 'for_whom' => $i['for_whom'] ?? null, 'price' => (int) $i['price']], array_values($data['items']));
        $package?->exists ? $package->update($data) : $package = BridalPackage::create($data);

        return response()->json(['id' => $package->id]);
    }

    /** The ready list of bridal services, for a salon that started without it. */
    public function bridalServices(Setup $setup): JsonResponse
    {
        $setup->services('artist');

        return response()->json(['ok' => true]);
    }

    /** Pieces that came in, or a correction after counting. */
    public function stock(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['qty' => 'required|integer|between:-100000,100000|not_in:0', 'note' => 'required_if:kind,adjust|nullable|string|max:190', 'kind' => 'required|in:in,adjust']);
        StockMove::create(['branch_id' => Tenant::branch()->id, 'product_id' => $product->id, 'qty' => 1000 * $data['qty'], 'kind' => $data['kind'], 'note' => $data['note'] ?? null, 'created_by' => Tenant::member()->id]);

        return response()->json(['stock' => (int) $product->moves()->sum('qty')]);
    }
}
