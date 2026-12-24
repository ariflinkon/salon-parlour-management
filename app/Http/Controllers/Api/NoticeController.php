<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Notice;
use App\Models\PushSub;
use App\Services\Notices;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the owner is told, and the phones it goes to. */
class NoticeController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = Notice::with('member', 'branch')->orderByDesc('id')->limit(100)->get();

        return response()->json(['key' => Notices::keys()['publicKey'], 'rows' => $rows->map(fn (Notice $n): array => $n->only('id', 'kind', 'data') + ['who' => $n->member?->name, 'branch' => $n->branch?->name, 'at' => $n->created_at->format('Y-m-d\TH:i'), 'new' => $n->read_at === null])->all()]);
    }

    public function read(): JsonResponse
    {
        Notice::whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function join(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => 'required|url:https|max:1000', 'keys.p256dh' => 'required|string|max:200', 'keys.auth' => 'required|string|max:100']);
        if (! preg_match(Notices::HOSTS, $data['endpoint'])) {
            throw new Refused('BROWSER', 'এই ব্রাউজারে নোটিফিকেশন পাঠানো যায় না।', 'Notifications cannot be sent to this browser.');
        }
        $hash = hash('sha256', $data['endpoint']);
        PushSub::withoutGlobalScopes()->where('hash', $hash)->delete();   // the browser may have belonged to somebody else before
        PushSub::create(['member_id' => Tenant::member()->id, 'hash' => $hash, 'endpoint' => $data['endpoint'], 'key' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth']]);

        return response()->json(['ok' => true], 201);
    }

    public function leave(Request $request): JsonResponse
    {
        PushSub::where(['hash' => hash('sha256', $request->validate(['endpoint' => 'required|string|max:1000'])['endpoint']), 'member_id' => Tenant::member()->id])->delete();

        return response()->json(['ok' => true]);
    }
}
