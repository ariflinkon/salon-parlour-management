<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Branch;
use App\Models\Device;
use App\Models\Login;
use App\Models\Member;
use App\Models\Salon;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Who is in. The owner comes from the shop's sign-in. Everybody else opens with a PIN, on a device the owner has let in.
 * The browser keeps the key in a cookie no script can read; the phone app sends it as a bearer token. Only hashes are stored.
 */
class Doors
{
    public const KEY = 'salon_key';

    public const DEVICE = 'salon_device';

    private const PIN_TRIES = 5;

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return array{0: Login, 1: string} the login and its key, which is shown only now */
    public function open(Member $member, Request $request, ?Device $device = null): array
    {
        $key = Str::random(48);
        // A PIN lasts for one working day, the account of the owner longer.
        $login = Login::create(['member_id' => $member->id, 'device_id' => $device?->id, 'branch_id' => $member->role === 'owner' ? $device?->branch_id : null, 'token' => self::hash($key), 'agent' => Str::limit((string) $request->userAgent(), 190, ''),
            'expires_at' => $device && $device->member_id === null ? now()->addHours(14) : now()->addDays(30), 'seen_at' => now()]);

        return [$login, $key];
    }

    /**
     * The owner signs in in the browser of the phone. What goes back to the app is a code that works once, for two minutes, and only together
     * with the secret whose hash (the challenge) the app sent along at the start. Another app that catches the address can do nothing with it.
     */
    public function code(Member $member, string $challenge): string
    {
        $code = Str::random(48);
        Cache::put('enter:'.self::hash($code), ['salon' => $member->salon_id, 'member' => $member->id, 'challenge' => $challenge], 120);

        return $code;
    }

    /** The person of a code, who becomes the one of this request. */
    public function redeem(string $code, string $secret): Member
    {
        $kept = Cache::pull('enter:'.self::hash($code));
        if ($kept === null || ! hash_equals($kept['challenge'], rtrim(strtr(base64_encode(hash('sha256', $secret, true)), '+/', '-_'), '='))) {
            throw new Refused('SIGN_IN', 'ঢোকা সম্পূর্ণ হয়নি। আবার চেষ্টা করুন।', 'Signing in was not finished. Try again.');
        }
        Tenant::use(Salon::findOrFail($kept['salon']));

        return Member::where('is_active', true)->findOrFail($kept['member']);
    }

    public function find(Request $request): ?Login
    {
        $key = $request->bearerToken() ?: $request->cookie(self::KEY);
        if (! is_string($key) || $key === '') {
            return null;
        }
        $login = Login::withoutGlobalScopes()->where('token', self::hash($key))->where('expires_at', '>', now())->first();
        if ($login === null || ! ($salon = Salon::find($login->salon_id))) {
            return null;
        }
        Tenant::use($salon);
        $member = Member::with('branch')->find($login->member_id);
        if ($member === null || ! $member->is_active) {
            Tenant::use(null);

            return null;
        }
        Tenant::use($salon, $member);
        if ($login->branch_id && $member->role === 'owner' && ($branch = Branch::where('is_active', true)->find($login->branch_id))) {
            Tenant::at($branch);
        }
        $login->seen_at?->gt(now()->subMinutes(5)) || $login->forceFill(['seen_at' => now()])->saveQuietly();

        return $login;
    }

    /** The device this request comes from, and its salon becomes the tenant. */
    public function device(Request $request): ?Device
    {
        $key = $request->header('X-Salon-Device') ?: $request->cookie(self::DEVICE);
        $device = is_string($key) && $key !== '' ? Device::withoutGlobalScopes()->where('token', self::hash($key))->first() : null;
        if ($device === null) {
            return null;
        }
        Tenant::use(Salon::findOrFail($device->salon_id));
        $device->seen_at?->gt(now()->subMinutes(5)) || $device->forceFill(['seen_at' => now()])->saveQuietly();

        return $device;
    }

    /** The people who may open with a PIN on this device. */
    public static function people(Device $device): Collection
    {
        return Member::where('is_active', true)->whereNotNull('pin')->when($device->member_id, fn ($q, $id) => $q->whereKey($id), fn ($q) => $q->when($device->branch_id, fn ($q, $id) => $q->where(fn ($q) => $q->where('branch_id', $id)->orWhere('role', 'owner'))))->orderBy('sort')->orderBy('id')->get(['id', 'name', 'role']);
    }

    public function pin(Device $device, int $id, string $pin): Member
    {
        $member = Member::whereKey($id)->where('is_active', true)->when($device->member_id, fn ($q, $own) => $q->whereKey($own))->first();
        // The tablet of one branch opens only for the people of that branch and the owner.
        $member = $member && ! $device->member_id && $device->branch_id && $member->role !== 'owner' && $member->branch_id !== $device->branch_id ? null : $member;
        if ($member?->pin === null) {
            throw new Refused('PIN', 'PIN ঠিক নেই।', 'The PIN is not right.');
        }
        if ($member->pin_locked_until?->isFuture()) {
            throw new Refused('PIN_LOCKED', 'অনেকবার ভুল PIN দেওয়া হয়েছে। ১০ মিনিট পরে আবার চেষ্টা করুন।', 'Too many wrong PINs. Try again in 10 minutes.', 429);
        }
        if (! Hash::check($pin, $member->pin)) {
            // Counted in the database, so guesses at the same moment all count.
            Member::whereKey($member->id)->increment('pin_misses');
            if ($member->fresh()->pin_misses >= self::PIN_TRIES) {
                $member->update(['pin_misses' => 0, 'pin_locked_until' => now()->addMinutes(10)]);
            }
            throw new Refused('PIN', 'PIN ঠিক নেই।', 'The PIN is not right.');
        }
        $member->update(['pin_misses' => 0, 'pin_locked_until' => null]);

        return $member;
    }
}
