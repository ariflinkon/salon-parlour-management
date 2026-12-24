<?php

namespace App\Http\Middleware;

use App\Exceptions\Refused;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A part of the product that only some packages have. What was made with it before stays readable and can be finished. */
class HasPart
{
    public function handle(Request $request, Closure $next, string $part): Response
    {
        if (! Tenant::salon()->has($part)) {
            throw Refused::package();
        }

        return $next($request);
    }
}
