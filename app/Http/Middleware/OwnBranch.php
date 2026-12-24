<?php

namespace App\Http\Middleware;

use App\Models\Pass;
use App\Support\Tenant;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Everybody but the owner changes only what belongs to their own branch. What another branch did can be read, for example an old bill of a customer. */
class OwnBranch
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && Tenant::member()?->role !== 'owner') {
            foreach ($request->route()->parameters() as $one) {
                // A package or a gift card is good in every branch.
                abort_if($one instanceof Model && ! $one instanceof Pass && isset($one->branch_id) && $one->branch_id !== Tenant::branch()->id, 404);
            }
        }

        return $next($request);
    }
}
