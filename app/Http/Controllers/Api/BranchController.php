<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Branch;
use App\Models\Login;
use App\Models\Member;
use App\Models\Place;
use App\Models\StockBatch;
use App\Models\StockTransfer;
use App\Services\Stock;
use App\Support\Audits;
use App\Support\Defaults;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The branches of a salon, and people and goods that go from one to another. */
class BranchController extends Controller
{
    /** The owner looks at another branch from now on, on this device only. */
    public function enter(Request $request, Branch $branch): JsonResponse
    {
        abort_unless($branch->is_active, 404);
        $request->attributes->get('login')->update(['branch_id' => $branch->id]);

        return response()->json(['ok' => true]);
    }

    public function save(Request $request, ?Branch $branch = null): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'address' => 'nullable|string|max:200', 'phone' => 'nullable|string|max:20', 'is_active' => 'required|boolean']);
        $data['phone'] = Phone::clean($data['phone'] ?? null) ?? ($data['phone'] ?? null);
        $most = Tenant::salon()->allows('max_branches');
        if ($most !== null && $data['is_active'] && ! $branch?->is_active && Branch::where('is_active', true)->count() >= $most) {
            throw new Refused('BRANCH_LIMIT', "আপনার প্যাকেজে সর্বোচ্চ {$most}টি শাখা রাখা যায়।", "Your package allows at most {$most} branches.", 403);
        }
        if ($branch?->exists && ! $data['is_active'] && $branch->is_active) {
            $why = match (true) {
                Branch::where('is_active', true)->count() < 2 => ['একমাত্র শাখাটি বন্ধ করা যায় না।', 'The only branch cannot be closed.'],
                Member::where('branch_id', $branch->id)->where('is_active', true)->exists() => ['আগে এই শাখার সবাইকে অন্য শাখায় বদলি করুন।', 'Move everybody of this branch to another one first.'],
                Booking::where('branch_id', $branch->id)->whereIn('status', Booking::HOLDS)->where('ends_at', '>', now())->exists() => ['এই শাখায় সামনে বুকিং আছে।', 'This branch has bookings ahead.'],
                default => null,
            };
            if ($why) {
                throw new Refused('IN_USE', ...[...$why, 409]);
            }
        }
        if ($branch?->exists) {
            $branch->update($data);
        } else {
            $branch = DB::transaction(function () use ($data): Branch {
                $made = Branch::create($data + ['hours' => Tenant::branch()->hours, 'sort' => 1 + (int) Branch::max('sort')]);
                foreach (Defaults::places(Tenant::salon()->kind) as $n => [$place, $type]) {
                    Place::create(['branch_id' => $made->id, 'name' => $place, 'kind' => $type, 'sort' => $n]);
                }

                return $made;
            });
        }
        Audits::note('branch.save', $branch->name, ['is_active' => $branch->is_active]);

        return response()->json(['id' => $branch->id]);
    }

    /** Somebody works in another branch from now on. */
    public function moveMember(Request $request, Member $member): JsonResponse
    {
        $to = Branch::where('is_active', true)->findOrFail($request->validate(['branch_id' => ['required', 'integer', self::own('branches')]])['branch_id']);
        $ahead = BookingItem::where('member_id', $member->id)->where('starts_at', '>', now())->whereHas('booking', fn ($q) => $q->whereIn('status', Booking::HOLDS))->count();
        if ($ahead > 0) {
            throw new Refused('BOOKED', "{$member->name}-এর সামনে {$ahead}টি বুকিং আছে। আগে সেগুলো অন্য কাউকে দিন।", "{$member->name} has {$ahead} bookings ahead. Give those to somebody else first.", 409);
        }
        $from = $member->branch;
        if ($from->id !== $to->id) {
            $member->update(['branch_id' => $to->id]);
            Login::where('member_id', $member->id)->whereNotNull('device_id')->delete();
            Audits::note('member.transfer', $member->name, ['from' => $from->name, 'to' => $to->name]);
        }

        return response()->json(['ok' => true]);
    }

    public function moveStock(Request $request, StockBatch $batch, Stock $stock): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'branch_id' => ['required', 'integer', self::own('branches')], 'packs' => 'required|integer|between:1,100000', 'note' => 'nullable|string|max:190']);
        $stock->transfer($batch, Branch::where('is_active', true)->findOrFail($data['branch_id']), 1000 * $batch->product->pack * $data['packs'], $data['uuid'], $data['note'] ?? null);

        return response()->json(['ok' => true], 201);
    }

    /** Everybody in every branch, and what went between them lately. */
    public function people(): JsonResponse
    {
        $names = Branch::pluck('name', 'id');

        return response()->json(['members' => Member::where('is_active', true)->orderBy('sort')->orderBy('id')->get(['id', 'name', 'role', 'branch_id']),
            'moves' => StockTransfer::with('product', 'maker')->orderByDesc('id')->limit(60)->get()->map(fn (StockTransfer $t): array => ['id' => $t->id, 'product' => $t->product->name, 'packs' => intdiv($t->qty, 1000 * $t->product->pack), 'cost' => $t->cost, 'from' => $names[$t->from_branch] ?? '', 'to' => $names[$t->to_branch] ?? '', 'by' => $t->maker?->name, 'at' => $t->created_at->format('Y-m-d\TH:i')])->all()]);
    }
}
