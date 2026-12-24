<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Formula;
use App\Models\PatchTest;
use App\Models\Photo;
use App\Support\Audits;
use App\Support\Picture;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Allergies, the colour that was mixed, tests on the skin and pictures of a customer. All of it is kept encrypted. */
class CareController extends Controller
{
    private const MOST_PICTURES = 60;

    public function care(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate(['allergy' => 'nullable|string|max:500', 'skin' => 'nullable|string|max:1000']);
        $data = array_filter($data, filled(...));
        $customer->update(['care' => $data ?: null]);
        Audits::note('customer.care', $customer->name);           // who changed it, not what it says

        return response()->json(['ok' => true]);
    }

    public function formula(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate(['service_id' => ['nullable', 'integer', self::own('services')], 'day' => 'required|date_format:Y-m-d|before_or_equal:today', 'text' => 'required|string|max:1000']);
        Formula::create($data + ['customer_id' => $customer->id, 'created_by' => Tenant::member()->id]);

        return response()->json(['ok' => true], 201);
    }

    public function dropFormula(Formula $formula): JsonResponse
    {
        $formula->delete();

        return response()->json(['ok' => true]);
    }

    public function test(Request $request, Customer $customer, ?PatchTest $test = null): JsonResponse
    {
        $data = $request->validate(['what' => 'required|string|max:120', 'day' => 'required|date_format:Y-m-d|before_or_equal:today', 'result' => 'required|in:waiting,ok,reaction', 'note' => 'nullable|string|max:500']);
        abort_if($test?->exists && $test->customer_id !== $customer->id, 404);
        $test?->exists ? $test->update($data) : PatchTest::create($data + ['customer_id' => $customer->id, 'created_by' => Tenant::member()->id]);

        return response()->json(['ok' => true]);
    }

    /** A picture before or after the work. Without the yes of the customer, and what for, it is not kept at all. */
    public function photo(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate(['file' => 'required|file|max:12288', 'kind' => 'required|in:before,after', 'consent' => 'required|in:record,promo', 'agreed' => 'required|accepted', 'service_id' => ['nullable', 'integer', self::own('services')], 'day' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'note' => 'nullable|string|max:200']);
        if (Photo::where('customer_id', $customer->id)->whereIn('kind', ['before', 'after'])->count() >= self::MOST_PICTURES) {
            throw new Refused('ENOUGH', 'একজন কাস্টমারের সর্বোচ্চ ৬০টি ছবি রাখা যায়। পুরোনোগুলো মুছুন।', 'At most 60 pictures of one customer. Delete old ones.');
        }
        Photo::checkRoom();
        $photo = new Photo(['uuid' => (string) Str::uuid(), 'customer_id' => $customer->id, 'kind' => $data['kind'], 'consent' => $data['consent'], 'consent_at' => now(), 'service_id' => $data['service_id'] ?? null, 'day' => $data['day'] ?? today(), 'note' => $data['note'] ?? null, 'created_by' => Tenant::member()->id]);
        $photo->bytes = Picture::lock($request->file('file')->get(), PhotoController::path($photo));
        $photo->save();
        Audits::note('photo.add', $customer->name, ['consent' => $data['consent']]);

        return response()->json(['photo' => self::one($photo)], 201);
    }

    /** The customer changed their mind, or the salon shows a picture on its booking page. */
    public function change(Request $request, Photo $photo): JsonResponse
    {
        $data = $request->validate(['consent' => 'sometimes|in:record,promo', 'agreed' => 'accepted_if:consent,promo', 'is_shown' => 'sometimes|boolean']);
        abort_unless(in_array($photo->kind, ['before', 'after'], true), 404);
        $consent = $data['consent'] ?? $photo->consent;
        if (($data['is_shown'] ?? false) && $consent !== 'promo') {
            throw new Refused('CONSENT', 'কাস্টমার এই ছবি প্রচারে দেওয়ার অনুমতি দেননি।', 'The customer has not allowed this picture for promotion.', 403);
        }
        if ($consent !== $photo->consent) {
            $photo->fill(['consent' => $consent, 'consent_at' => now()]);
            Audits::note('photo.consent', $photo->customer->name, ['to' => $consent]);
        }
        $photo->is_shown = $consent === 'promo' && ($data['is_shown'] ?? $photo->is_shown);
        $photo->save();

        return response()->json(['photo' => self::one($photo)]);
    }

    /** Every picture that may be used for promotion. */
    public function gallery(): JsonResponse
    {
        return response()->json(['photos' => Photo::with('customer')->whereIn('kind', ['before', 'after'])->where('consent', 'promo')->orderByDesc('id')->limit(300)->get()->map(fn (Photo $p): array => self::one($p) + ['customer' => Show::customer($p->customer)])->all()]);
    }

    /** @return array<string, mixed> */
    public static function one(Photo $p): array
    {
        return ['id' => $p->id, 'uuid' => $p->uuid, 'kind' => $p->kind, 'consent' => $p->consent, 'consent_at' => $p->consent_at?->format('Y-m-d'), 'service_id' => $p->service_id, 'day' => $p->day?->format('Y-m-d'), 'note' => $p->note, 'is_shown' => (bool) $p->is_shown];
    }
}
