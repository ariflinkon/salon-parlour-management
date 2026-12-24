<?php

use App\Http\Middleware\FromApp;
use App\Http\Middleware\FromHub;
use App\Http\Middleware\HasPart;
use App\Http\Middleware\OwnBranch;
use App\Http\Middleware\Pays;
use App\Http\Middleware\Role;
use App\Http\Middleware\SignedIn;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('salon-api')->prefix('api')->group(base_path('routes/api.php'));
            Route::middleware(FromHub::class)->prefix('site')->group(base_path('routes/hub.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The tenant is chosen before a model of the address is looked up, or it could not be looked up at all.
        $middleware->group('salon-api', [EncryptCookies::class, AddQueuedCookiesToResponse::class, FromApp::class, SubstituteBindings::class]);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: SignedIn::class);
        $middleware->alias(['signed-in' => SignedIn::class, 'role' => Role::class, 'has' => HasPart::class, 'pays' => Pays::class, 'own-branch' => OwnBranch::class]);
        $middleware->trustProxies(at: '127.0.0.1');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*', 'site/*') || $request->expectsJson());
    })->create();
