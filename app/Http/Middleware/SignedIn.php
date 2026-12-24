<?php

namespace App\Http\Middleware;

use App\Exceptions\Refused;
use App\Services\Doors;
use App\Services\Hub;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Chooses the salon and the person of this request. Everything after it sees only that salon. */
class SignedIn
{
    public function __construct(private readonly Doors $doors, private readonly Hub $hub) {}

    public function handle(Request $request, Closure $next): Response
    {
        $login = $this->doors->find($request);
        if ($login === null) {
            throw new Refused('SIGNED_OUT', 'আবার ঢুকুন।', 'Please sign in again.', 401);
        }
        $request->attributes->set('login', $login);
        $this->hub->refresh(Tenant::salon());
        if (! $request->isMethodSafe() && ! $request->routeIs('session.*') && ! Tenant::salon()->isRunning()) {
            throw new Refused('PACKAGE_ENDED', 'প্যাকেজের মেয়াদ শেষ। আগের সব তথ্য দেখা যাবে, নতুন কাজের জন্য নবায়ন করুন।', 'The package has ended. You can still see everything; renew to add new work.', 402);
        }

        return $next($request);
    }

    public function terminate(): void
    {
        Tenant::use(null);
    }
}
