<?php

namespace App\Http\Middleware;

use App\Exceptions\Refused;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Another website can make a browser send its cookie, but not this header. So a change must carry it. */
class FromApp
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && $request->header('X-Salon') !== '1') {
            throw new Refused('NOT_FROM_APP', 'অনুরোধটি গ্রহণ করা হয়নি।', 'The request was not accepted.', 419);
        }

        return $next($request);
    }
}
