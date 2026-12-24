<?php

namespace App\Http\Middleware;

use App\Exceptions\Refused;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class Role
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        if (! Tenant::member()?->hasRole(...$roles)) {
            throw new Refused('NOT_ALLOWED', 'এই কাজের অনুমতি আপনার নেই।', 'You are not allowed to do that.', 403);
        }

        return $next($request);
    }
}
