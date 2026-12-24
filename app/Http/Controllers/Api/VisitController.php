<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\HomeVisit;
use App\Models\Member;
use App\Services\Visits;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Home service as the counter sees it. */
class VisitController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $day = Carbon::parse($request->validate(['day' => 'nullable|date_format:Y-m-d'])['day'] ?? 'today');
        $of = fn () => Booking::with('items', 'customer', 'deposits', 'visit.area', 'visit.checks', 'event')->where('branch_id', Tenant::branch()->id)->whereIn('status', Booking::HOLDS)->whereHas('visit')->orderBy('starts_at');

        return response()->json(['day' => $day->format('Y-m-d'), 'bookings' => $of()->whereDate('day', $day)->get()->map(Show::booking(...))->all(),
            'next' => $of()->whereDate('day', '>', $day)->limit(30)->get()->map(Show::booking(...))->all()]);
    }

    /** For somebody who called to say so. */
    public function check(Request $request, HomeVisit $visit, Visits $visits): JsonResponse
    {
        $data = $request->validate(['member_id' => ['required', 'integer', self::own('members')], 'kind' => 'required|in:arrived,back']);
        $visits->check($visit, Member::findOrFail($data['member_id']), $data['kind']);

        return response()->json(['ok' => true]);
    }

    public function kit(Request $request, HomeVisit $visit): JsonResponse
    {
        $data = $request->validate(['kit' => 'present|array|max:40', 'kit.*.text' => 'required|string|max:80', 'kit.*.done' => 'required|boolean']);
        $visit->update(['kit' => array_map(fn (array $one): array => ['text' => $one['text'], 'done' => (bool) $one['done']], array_values($data['kit']))]);

        return response()->json(['ok' => true]);
    }
}
