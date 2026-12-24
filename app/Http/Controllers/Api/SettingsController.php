<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Audit;
use App\Models\Device;
use App\Models\Login;
use App\Models\Message;
use App\Models\Salon;
use App\Services\Doors;
use App\Support\Audits;
use App\Support\Defaults;
use App\Support\Phone;
use App\Support\Picture;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The salon itself. Only the owner. */
class SettingsController extends Controller
{
    public function salon(Request $request): JsonResponse
    {
        $salon = Tenant::salon();
        $data = $request->validate(['name' => 'sometimes|required|string|max:120', 'phone' => 'sometimes|nullable|string|max:20', 'address' => 'sometimes|nullable|string|max:300', 'slug' => ['sometimes', 'required', 'string', 'min:3', 'max:40', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/']]);
        if (isset($data['slug']) && Salon::where('slug', $data['slug'])->whereKeyNot($salon->id)->exists()) {
            throw new Refused('SLUG_TAKEN', 'এই ঠিকানা আরেকজন নিয়েছেন।', 'Somebody else has this address.', 409);
        }
        isset($data['phone']) && $data['phone'] = Phone::clean($data['phone']) ?? $data['phone'];
        $salon->update($data);

        return response()->json(['ok' => true]);
    }

    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'receipt_size' => 'sometimes|in:58,80,a4', 'receipt_note' => 'sometimes|nullable|string|max:200', 'discount_limit' => 'sometimes|array:reception,manager', 'discount_limit.*' => 'integer|between:0,10000',
            'online' => 'sometimes|boolean', 'online_prices' => 'sometimes|boolean', 'online_staff' => 'sometimes|boolean', 'online_days' => 'sometimes|integer|between:1,90', 'online_notice' => 'sometimes|integer|between:0,2880',
            'online_note' => 'sometimes|nullable|string|max:500', 'deposit' => 'sometimes|integer|between:0,10000000', 'step' => 'sometimes|in:5,10,15,20,30,60', 'wallets' => 'sometimes|array:bkash,nagad', 'wallets.*' => 'nullable|string|max:20',
            'bridal_per_day' => 'sometimes|nullable|integer|between:1,50', 'bridal_advance' => 'sometimes|integer|between:0,10000', 'quote_days' => 'sometimes|integer|between:1,90', 'bridal_terms' => 'sometimes|array:cancel,change,refund', 'bridal_terms.*' => 'required|string|max:1000',
            'bridal_checks' => 'sometimes|array|max:30', 'bridal_checks.*' => 'required|string|max:160', 'home_kit' => 'sometimes|array|max:30', 'home_kit.*' => 'required|string|max:80', 'home_contact' => 'sometimes|array:name,phone', 'home_contact.name' => 'nullable|string|max:80', 'home_contact.phone' => 'nullable|string|max:20',
            'commission_on' => 'sometimes|in:net,gross', 'clock' => 'sometimes|in:counter,any,off', 'manager_pay' => 'sometimes|boolean', 'overuse' => 'sometimes|integer|between:0,10000', 'expiry_days' => 'sometimes|integer|between:1,365',
            'alerts' => 'sometimes|array:void,refund,discount,cash', 'alerts.void' => 'required_with:alerts|boolean', 'alerts.refund' => 'required_with:alerts|boolean', 'alerts.discount' => 'nullable|integer|between:1,10000', 'alerts.cash' => 'nullable|integer|between:0,100000000',
            'vat' => 'sometimes|array:on,rate,inside,bin', 'vat.on' => 'required_with:vat|boolean', 'vat.rate' => 'required_with:vat|integer|between:0,10000', 'vat.inside' => 'required_with:vat|boolean', 'vat.bin' => 'nullable|string|max:30',
            'points' => 'sometimes|array:on,per,refer,referred', 'points.on' => 'required_with:points|boolean', 'points.per' => 'required_with:points|integer|between:0,10000000', 'points.refer' => 'required_with:points|integer|between:0,10000', 'points.referred' => 'required_with:points|integer|between:0,10000',
            'topups' => 'sometimes|array|max:10', 'topups.*.from' => 'required|integer|between:10000,1000000000', 'topups.*.points' => 'required|integer|between:1,100000', 'gift_months' => 'sometimes|integer|between:0,120', 'away_days' => 'sometimes|integer|between:7,730',
        ]);
        $salon = Tenant::salon();
        if (filled($data['home_contact']['phone'] ?? null)) {
            $data['home_contact']['phone'] = Phone::clean($data['home_contact']['phone']) ?? throw new Refused('PHONE', 'মোবাইল নম্বরটি ঠিক নেই। ১১ সংখ্যার নম্বর দিন।', 'The mobile number is not right. Enter 11 digits.');
        }
        if (isset($data['wallets'])) {
            foreach ($data['wallets'] as $name => $number) {
                $data['wallets'][$name] = filled($number) ? (Phone::clean($number) ?? throw new Refused('PHONE', 'মোবাইল নম্বরটি ঠিক নেই। ১১ সংখ্যার নম্বর দিন।', 'The mobile number is not right. Enter 11 digits.')) : null;
            }
            // Money of customers goes to these numbers, so a change is written down.
            Audits::note('settings.wallets', null, $data['wallets']);
            $data['wallets'] += $salon->setting('wallets') + Defaults::SETTINGS['wallets'];
        }
        foreach (['commission_on', 'manager_pay', 'vat', 'points'] as $key) {
            isset($data[$key]) && $data[$key] !== $salon->setting($key) && Audits::note("settings.$key", null, ['to' => $data[$key]]);
        }
        $salon->update(['settings' => $data + $salon->settings]);

        return response()->json(['ok' => true]);
    }

    public function hours(Request $request): JsonResponse
    {
        $data = $request->validate(['hours' => 'required|array|size:7', 'hours.*' => 'nullable|array', 'hours.*.from' => 'required_with:hours.*|integer|between:0,1435', 'hours.*.to' => 'required_with:hours.*|integer|between:5,1440|gt:hours.*.from',
            'closed_dates' => 'present|array|max:100', 'closed_dates.*' => 'date_format:Y-m-d']);
        Tenant::branch()->update(['hours' => array_values($data['hours']), 'closed_dates' => array_values(array_unique($data['closed_dates']))]);

        return response()->json(['ok' => true]);
    }

    /** The logo of the salon, or the picture of its Bangla QR. */
    public function picture(Request $request, string $which): JsonResponse
    {
        $salon = Tenant::salon();
        $request->validate(['file' => 'nullable|file|max:4096']);
        $file = $request->file('file');
        $name = $file ? Picture::keep($file->get(), "salons/{$salon->uuid}", $which === 'logo' ? 600 : 1000) : null;
        if ($which === 'logo') {
            $salon->update(['logo' => $name]);
        } else {
            Audits::note('settings.qr', null, ['file' => $name]);
            $salon->update(['settings' => ['wallets' => ['qr' => $name] + $salon->setting('wallets')] + $salon->settings]);
        }

        return response()->json(['url' => $name ? url("media/{$salon->uuid}/$name") : null]);
    }

    // ------------------------------------------------------------------ devices

    public function devices(): JsonResponse
    {
        return response()->json(['devices' => Device::with('member', 'branch')->whereNotNull('token')->orderByDesc('seen_at')->get()->map(fn (Device $d): array => ['id' => $d->id, 'name' => $d->name, 'member' => $d->member?->name, 'branch' => $d->branch?->name, 'seen_at' => $d->seen_at?->format('Y-m-d\TH:i')])->all()]);
    }

    /** A code that lets one device in, for half an hour. */
    public function addDevice(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'member_id' => ['nullable', 'integer', self::own('members')]]);
        // Without letters and digits that look alike.
        $code = implode('', array_map(fn () => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'[random_int(0, 31)], range(1, 8)));
        Device::whereNull('token')->where('join_until', '<', now())->delete();
        Device::create($data + ['branch_id' => Tenant::branch()->id, 'join_code' => Doors::hash($code), 'join_until' => now()->addMinutes(30)]);
        Audits::note('device.add', $data['name']);

        return response()->json(['code' => $code, 'url' => url("join/$code")], 201);
    }

    public function dropDevice(Device $device): JsonResponse
    {
        Audits::note('device.remove', $device->name);
        Login::where('device_id', $device->id)->delete();
        $device->delete();

        return response()->json(['ok' => true]);
    }

    public function newTvKey(): JsonResponse
    {
        Tenant::salon()->update(['tv_key' => $key = Str::random(32)]);

        return response()->json(['tv_key' => $key]);
    }

    public function audits(): JsonResponse
    {
        return response()->json(['rows' => Audit::with('member')->orderByDesc('id')->limit(200)->get()->map(fn (Audit $a): array => ['id' => $a->id, 'at' => $a->created_at->format('Y-m-d\TH:i'), 'who' => $a->member?->name, 'action' => $a->action, 'subject' => $a->subject, 'details' => $a->details])->all()]);
    }

    /** Only for a salon that has an automatic channel. Without one this address does not exist. */
    public function messages(): JsonResponse
    {
        $allowed = array_diff_key(Platform::allowed(Tenant::salon()), ['share' => 1]);
        abort_if($allowed === [], 404);
        $month = now()->format('Y-m');

        return response()->json(['month' => $month, 'channels' => collect($allowed)->map(fn (array $rule, string $name): array => ['channel' => $name, 'quota' => $rule['quota'], 'used' => Message::where(['channel' => $name, 'month' => $month])->whereNotIn('state', ['failed', 'test'])->count()])->values()]);
    }
}
