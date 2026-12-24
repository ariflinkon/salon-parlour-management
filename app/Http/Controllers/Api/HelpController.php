<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Forecast;
use App\Services\Voice;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Booking by voice and the forecast. A salon that does not have one of them finds no such address. */
class HelpController extends Controller
{
    public function heard(Request $request, Voice $voice): JsonResponse
    {
        $limit = $this->limit('voice');
        $text = $request->validate(['text' => 'required|string|min:3|max:600'])['text'];

        return response()->json($voice->understand($text, $limit));
    }

    public function forecast(): JsonResponse
    {
        $this->limit('forecast');

        return response()->json((new Forecast(Tenant::branch()))->ahead());
    }

    private function limit(string $help): ?int
    {
        $helps = Platform::helps(Tenant::salon());
        abort_unless(array_key_exists($help, $helps), 404);

        return $helps[$help];
    }
}
