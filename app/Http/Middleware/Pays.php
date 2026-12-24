<?php

namespace App\Http\Middleware;

use App\Exceptions\Refused;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Wages are the business of the owner, and of a manager only when the owner says so in the settings. Nobody settles their own. */
class Pays
{
    public function handle(Request $request, Closure $next): Response
    {
        $me = Tenant::member();
        if (! $me || ! self::may()) {
            throw new Refused('NOT_ALLOWED', 'বেতনের হিসাব দেখার অনুমতি আপনার নেই।', 'You are not allowed to see the wages.', 403);
        }
        $about = $request->route('member')?->id ?? $request->route('slip')?->member_id ?? $request->route('entry')?->member_id ?? $request->route('payment')?->member_id;
        if ($about === $me->id && $me->role !== 'owner' && ! $request->isMethodSafe()) {
            throw new Refused('OWN_PAY', 'নিজের বেতনের হিসাব নিজে বদলানো যায় না। মালিককে বলুন।', 'You cannot change your own wages. Ask the owner.', 403);
        }

        return $next($request);
    }

    public static function may(): bool
    {
        $me = Tenant::member();

        return $me !== null && ($me->role === 'owner' || ($me->role === 'manager' && Tenant::salon()->setting('manager_pay')));
    }
}
