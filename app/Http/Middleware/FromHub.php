<?php

namespace App\Http\Middleware;

use App\Services\Hub;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Only signed calls of the shop. */
class FromHub
{
    public function __construct(private readonly Hub $hub) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->hub->verify($request) ? $next($request) : response()->json(['message' => 'The signature is not right.'], 401);
    }
}
