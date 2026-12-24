<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\BillItem;
use App\Services\Quality;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class QualityController extends Controller
{
    public function __construct(private readonly Quality $quality) {}

    public function report(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $to = Carbon::parse($data['to'] ?? 'today');
        $from = Carbon::parse($data['from'] ?? $to->copy()->subDays(89));
        if ($from->diffInDays($to) > 400) {
            throw new Refused('TOO_LONG', 'একবারে এক বছরের বেশি দেখা যায় না।', 'At most a year at a time.');
        }

        return response()->json(['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')] + $this->quality->report($from, $to));
    }

    /** The link that is shared with the customer. */
    public function ask(Bill $bill): JsonResponse
    {
        if (! Quality::open($bill)) {
            throw new Refused('TOO_OLD', 'এই বিলের জন্য আর মতামত নেওয়া যায় না।', 'This bill can no longer be rated.');
        }

        return response()->json(['code' => Quality::ask($bill)->code]);
    }

    /** What the customer said at the counter. */
    public function rate(Request $request, Bill $bill): JsonResponse
    {
        $data = $request->validate(PublicController::STARS);
        $this->quality->rate(Quality::ask($bill), $data['stars'], $data['comment'] ?? null, 'counter');

        return response()->json(['ok' => true], 201);
    }

    public function redo(Request $request, BillItem $item): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'member_id' => ['required', 'integer', self::own('members')], 'day' => 'required|date_format:Y-m-d|before_or_equal:today', 'reason' => 'required|string|min:3|max:200', 'move' => 'required|boolean']);
        $this->quality->redo($item, $data);

        return response()->json(['ok' => true], 201);
    }
}
