<?php

use App\Http\Controllers\Api\BillController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\BridalController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\MyController;
use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\Api\PublicController;
use App\Http\Controllers\Api\QueueController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\ShareController;
use App\Http\Controllers\Api\VisitController;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------- the door
Route::get('door', [SessionController::class, 'door']);
Route::post('join', [SessionController::class, 'join'])->middleware('throttle:10,10');
Route::post('pin', [SessionController::class, 'pin'])->middleware('throttle:20,1');

// ---------------------------------------------------------------- everybody: the booking page and the TV
Route::controller(PublicController::class)->prefix('public')->group(function (): void {
    Route::get('q/{code}', 'quote')->where('code', '[a-z0-9]{20}')->middleware('throttle:60,1');
    Route::post('q/{code}/accept', 'accept')->where('code', '[a-z0-9]{20}')->middleware('throttle:10,10');
    Route::get('tv/{key}', 'tv')->where('key', '[A-Za-z0-9]{32}')->middleware('throttle:60,1');
    Route::get('{slug}', 'salon')->middleware('throttle:60,1');
    Route::get('{slug}/times', 'times')->middleware('throttle:60,1');
    Route::post('{slug}/requests', 'ask')->middleware('throttle:8,60');
    Route::get('{slug}/requests/{code}', 'status')->middleware('throttle:60,1');
    Route::post('{slug}/requests/{code}/deposit', 'deposit')->middleware('throttle:8,60');
});

Route::middleware('signed-in')->group(function (): void {
    Route::get('boot', [SessionController::class, 'boot']);
    Route::post('leave', [SessionController::class, 'leave'])->name('session.leave');
    Route::get('my/day', [MyController::class, 'day']);
    Route::post('my/bookings/{booking}/status', [MyController::class, 'status']);
    Route::post('my/visits/{visit}', [MyController::class, 'check']);
    Route::post('my/jobs/{check}', [MyController::class, 'job']);
    Route::get('photos/{photo:uuid}', [PhotoController::class, 'show']);

    // -------------------------------------------------------------- the counter
    Route::middleware('role:owner,manager,reception')->group(function (): void {
        Route::controller(BookingController::class)->group(function (): void {
            Route::get('board', 'day');
            Route::get('times', 'times');
            Route::get('requests', 'requests');
            Route::get('reminders', 'reminders');
            Route::post('bookings', 'store');
            Route::get('bookings/{booking}', 'show');
            Route::put('bookings/{booking}', 'update');
            Route::post('bookings/{booking}/status', 'status');
            Route::post('bookings/{booking}/advance', 'advance');
            Route::post('bookings/{booking}/reminded', 'reminded');
            Route::post('booking-items/{item}/move', 'move');
            Route::post('deposits/{deposit}', 'deposit');
            Route::post('blocks', 'block');
            Route::delete('blocks/{block}', 'unblock');
        });
        Route::controller(QueueController::class)->group(function (): void {
            Route::get('tokens', 'index');
            Route::post('tokens', 'store');
            Route::post('tokens/{token}/start', 'start');
            Route::put('tokens/{token}', 'update');
            Route::get('waitlist', 'waiting');
            Route::post('waitlist', 'wait');
            Route::delete('waitlist/{waiting}', 'drop');
        });
        Route::controller(BillController::class)->group(function (): void {
            Route::get('bills', 'index');
            Route::post('bills', 'store');
            Route::get('bills/{bill}', 'show');
            Route::post('bills/{bill}/pay', 'pay');
            Route::get('day', 'day');
        });
        Route::controller(CustomerController::class)->group(function (): void {
            Route::get('customers', 'index');
            Route::post('customers', 'store');
            Route::get('customers/{customer}', 'show');
            Route::put('customers/{customer}', 'update');
        });
        Route::controller(BridalController::class)->prefix('bridal')->group(function (): void {
            Route::get('/', 'index');
            Route::get('days', 'days');
            Route::post('/', 'store')->middleware('has:bridal');
            Route::get('{file}', 'show');
            Route::put('{file}', 'update');
            Route::post('{file}/accept', 'accept');
            Route::post('{file}/book', 'book')->middleware('has:bridal');
            Route::post('{file}/pay', 'pay');
            Route::post('{file}/cancel', 'cancel');
            Route::post('{file}/return', 'giveBack')->middleware('role:owner,manager');
            Route::post('{file}/checks', 'addCheck');
            Route::put('{file}/checks/{check}', 'check');
            Route::delete('{file}/checks/{check}', 'dropCheck');
            Route::post('{file}/photos', 'photo');
        });
        Route::delete('photos/{photo:uuid}', [PhotoController::class, 'destroy']);
        Route::controller(VisitController::class)->prefix('visits')->group(function (): void {
            Route::get('/', 'index');
            Route::post('{visit}/check', 'check');
            Route::post('{visit}/kit', 'kit');
        });
        Route::post('share', [ShareController::class, 'count']);
        Route::post('messages', [ShareController::class, 'send']);
    });

    // -------------------------------------------------------------- owner and manager
    Route::middleware('role:owner,manager')->group(function (): void {
        Route::post('bills/{bill}/refund', [BillController::class, 'refund']);
        Route::post('bills/{bill}/void', [BillController::class, 'void']);
        Route::post('customers/{customer}/return-advance', [CustomerController::class, 'returnAdvance']);
        Route::controller(CatalogController::class)->group(function (): void {
            Route::post('services', 'saveService');
            Route::put('services/{service}', 'saveService');
            Route::post('prices', 'prices');
            Route::post('members', 'saveMember');
            Route::put('members/{member}', 'saveMember');
            Route::post('members/sort', 'sortMembers');
            Route::post('places', 'savePlace');
            Route::put('places/{place}', 'savePlace');
            Route::post('products', 'saveProduct');
            Route::put('products/{product}', 'saveProduct');
            Route::post('products/{product}/stock', 'stock');
            Route::post('areas', 'saveArea');
            Route::put('areas/{area}', 'saveArea');
            Route::post('packages', 'savePackage');
            Route::put('packages/{package}', 'savePackage');
            Route::post('bridal-services', 'bridalServices');
        });
    });

    // -------------------------------------------------------------- owner
    Route::middleware('role:owner')->prefix('settings')->controller(SettingsController::class)->group(function (): void {
        Route::put('salon', 'salon');
        Route::put('/', 'save');
        Route::put('hours', 'hours');
        Route::post('pictures/{which}', 'picture')->whereIn('which', ['logo', 'qr']);
        Route::get('devices', 'devices');
        Route::post('devices', 'addDevice');
        Route::delete('devices/{device}', 'dropDevice');
        Route::post('tv-key', 'newTvKey');
        Route::get('audits', 'audits');
        Route::get('messages', 'messages');
    });
});
