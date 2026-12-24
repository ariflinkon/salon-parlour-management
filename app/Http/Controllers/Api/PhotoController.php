<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BookingItem;
use App\Models\Photo;
use App\Support\Audits;
use App\Support\Picture;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/** Pictures of and for customers. They have no public address: each one is unlocked for somebody who may see it. */
class PhotoController extends Controller
{
    public function show(Photo $photo): Response
    {
        $member = Tenant::member();
        // Staff see what the bride likes when they work on her, and nothing else.
        abort_unless($member->hasRole('owner', 'manager', 'reception') || ($photo->kind === 'idea' && $photo->bridal_file_id
            && BookingItem::where('member_id', $member->id)->whereHas('booking.event', fn ($q) => $q->where('bridal_file_id', $photo->bridal_file_id))->exists()), 404);

        return response(Picture::unlock(self::path($photo)))->header('Content-Type', 'image/jpeg')->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    public function destroy(Photo $photo): JsonResponse
    {
        Storage::disk('local')->delete(self::path($photo));
        Audits::note('photo.delete', $photo->customer->name, ['kind' => $photo->kind]);
        $photo->delete();

        return response()->json(['ok' => true]);
    }

    public static function path(Photo $photo): string
    {
        return 'photos/'.Tenant::salon()->uuid.'/'.$photo->uuid;
    }
}
