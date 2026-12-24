<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\PushSub;
use App\Services\Pushes;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The browsers and phones that may be told something while the app is closed. Everybody decides for their own. */
class PushController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['key' => Pushes::keys()['publicKey'], 'fcm' => Pushes::ready('fcm'), 'apns' => Pushes::ready('apns')]);
    }

    public function join(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => 'nullable|in:web,fcm,apns', 'endpoint' => 'required|string|max:1000', 'keys.p256dh' => 'required_without:kind|nullable|string|max:200', 'keys.auth' => 'required_without:kind|nullable|string|max:100']);
        $kind = $data['kind'] ?? 'web';
        if (! preg_match(['web' => Pushes::HOSTS, 'fcm' => '/^[A-Za-z0-9_:.-]{20,}$/', 'apns' => '/^[0-9A-Fa-f]{64,200}$/'][$kind], $data['endpoint']) || ! Pushes::ready($kind) || ($kind === 'web' && ! isset($data['keys']['p256dh'], $data['keys']['auth']))) {
            throw new Refused('BROWSER', 'এখানে নোটিফিকেশন পাঠানো যায় না।', 'Notifications cannot be sent here.');
        }
        $hash = hash('sha256', $data['endpoint']);
        PushSub::withoutGlobalScopes()->where('hash', $hash)->delete();   // it may have belonged to somebody else before
        PushSub::create(['member_id' => Tenant::member()->id, 'device_id' => $request->attributes->get('login')->device_id, 'kind' => $kind, 'hash' => $hash, 'endpoint' => $data['endpoint'], 'key' => $data['keys']['p256dh'] ?? null, 'auth' => $data['keys']['auth'] ?? null]);

        return response()->json(['ok' => true], 201);
    }

    public function leave(Request $request): JsonResponse
    {
        PushSub::where(['hash' => hash('sha256', $request->validate(['endpoint' => 'required|string|max:1000'])['endpoint']), 'member_id' => Tenant::member()->id])->delete();

        return response()->json(['ok' => true]);
    }
}
