<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use Illuminate\Http\JsonResponse;

/** What the owner is told. */
class NoticeController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = Notice::with('member', 'branch')->orderByDesc('id')->limit(100)->get();

        return response()->json(['rows' => $rows->map(fn (Notice $n): array => $n->only('id', 'kind', 'data') + ['who' => $n->member?->name, 'branch' => $n->branch?->name, 'at' => $n->created_at->format('Y-m-d\TH:i'), 'new' => $n->read_at === null])->all()]);
    }

    public function read(): JsonResponse
    {
        Notice::whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
