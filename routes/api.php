<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\BillController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\BridalController;
use App\Http\Controllers\Api\CareController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ClubController;
use App\Http\Controllers\Api\ComebackController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DutyController;
use App\Http\Controllers\Api\HelpController;
use App\Http\Controllers\Api\MyController;
use App\Http\Controllers\Api\NoticeController;
use App\Http\Controllers\Api\PaperController;
use App\Http\Controllers\Api\PayController;
use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\Api\PublicController;
use App\Http\Controllers\Api\PushController;
use App\Http\Controllers\Api\QualityController;
use App\Http\Controllers\Api\QueueController;
use App\Http\Controllers\Api\RentalController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\ShareController;
use App\Http\Controllers\Api\SheetController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\VisitController;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------- the door
Route::get('door', [SessionController::class, 'door']);
Route::post('join', [SessionController::class, 'join'])->middleware('throttle:10,10');
Route::post('pin', [SessionController::class, 'pin'])->middleware('throttle:20,1');
Route::post('enter', [SessionController::class, 'enter'])->middleware('throttle:20,1');
Route::post('demo', [SessionController::class, 'demo'])->middleware('throttle:20,1');

// ---------------------------------------------------------------- everybody: the booking page and the TV
Route::controller(PublicController::class)->prefix('public')->group(function (): void {
    Route::get('q/{code}', 'quote')->where('code', '[a-z0-9]{20}')->middleware('throttle:60,1');
    Route::post('q/{code}/accept', 'accept')->where('code', '[a-z0-9]{20}')->middleware('throttle:10,10');
    Route::get('r/{code}', 'rating')->where('code', '[a-z0-9]{20}')->middleware('throttle:60,1');
    Route::post('r/{code}', 'rate')->where('code', '[a-z0-9]{20}')->middleware('throttle:10,10');
    Route::get('tv/{key}', 'tv')->where('key', '[A-Za-z0-9]{32}')->middleware('throttle:60,1');
    Route::get('{slug}', 'salon')->middleware('throttle:60,1');
    Route::get('{slug}/gallery/{uuid}', 'photo')->whereUuid('uuid')->middleware('throttle:240,1');
    Route::get('{slug}/times', 'times')->middleware('throttle:60,1');
    Route::post('{slug}/requests', 'ask')->middleware('throttle:8,60');
    Route::get('{slug}/requests/{code}', 'status')->middleware('throttle:60,1');
    Route::post('{slug}/requests/{code}/deposit', 'deposit')->middleware('throttle:8,60');
});

Route::middleware(['signed-in', 'own-branch'])->group(function (): void {
    Route::get('boot', [SessionController::class, 'boot']);
    Route::post('leave', [SessionController::class, 'leave'])->name('session.leave');
    Route::get('push', [PushController::class, 'show']);
    Route::post('push', [PushController::class, 'join'])->name('session.push');
    Route::post('push/leave', [PushController::class, 'leave'])->name('session.unpush');
    Route::get('my/day', [MyController::class, 'day']);
    Route::post('my/bookings/{booking}/status', [MyController::class, 'status']);
    Route::post('my/visits/{visit}', [MyController::class, 'check']);
    Route::post('my/jobs/{check}', [MyController::class, 'job']);
    Route::post('my/work/{item}/uses', [MyController::class, 'uses']);
    Route::get('my/pay', [MyController::class, 'pay']);
    Route::post('my/clock', [MyController::class, 'clock']);
    Route::get('my/leaves', [MyController::class, 'leaves']);
    Route::post('my/leaves', [MyController::class, 'askLeave']);
    Route::delete('my/leaves/{leave}', [MyController::class, 'dropLeave']);
    Route::get('photos/{photo:uuid}', [PhotoController::class, 'show']);

    // -------------------------------------------------------------- the counter
    Route::middleware('role:owner,manager,reception')->group(function (): void {
        Route::controller(BookingController::class)->group(function (): void {
            Route::get('board', 'day');
            Route::get('times', 'times');
            Route::post('bookings/heard', [HelpController::class, 'heard'])->middleware('throttle:20,1');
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
        Route::controller(CareController::class)->group(function (): void {
            Route::put('customers/{customer}/care', 'care');
            Route::post('customers/{customer}/formulas', 'formula');
            Route::delete('formulas/{formula}', 'dropFormula');
            Route::post('customers/{customer}/tests', 'test');
            Route::put('customers/{customer}/tests/{test}', 'test');
            Route::post('customers/{customer}/photos', 'photo');
            Route::put('photos/{photo:uuid}', 'change');
            Route::get('gallery', 'gallery');
        });
        Route::controller(ClubController::class)->group(function (): void {
            Route::get('customers/{customer}/wallet', 'wallet');
            Route::post('customers/{customer}/topup', 'topUp');
            Route::get('gift-card', 'find');
        });
        Route::get('comeback', [ComebackController::class, 'index']);
        Route::get('cash', [AccountController::class, 'cash']);
        Route::post('cash/close', [AccountController::class, 'close']);
        Route::post('expenses', [AccountController::class, 'spend']);
        Route::post('comeback', [ComebackController::class, 'asked']);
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
        Route::post('bill-items/{item}/uses', [StockController::class, 'uses']);
        Route::controller(RentalController::class)->group(function (): void {
            Route::get('rental-items', 'items');
            Route::get('rentals', 'index');
            Route::post('rentals', 'store');
            Route::get('rentals/{rental}', 'show');
            Route::put('rentals/{rental}', 'change');
            Route::post('rentals/{rental}/out', 'out');
            Route::post('rentals/{rental}/back', 'back');
            Route::post('rentals/{rental}/cancel', 'cancel');
        });
        Route::post('bills/{bill}/rating-link', [QualityController::class, 'ask']);
        Route::post('bills/{bill}/rating', [QualityController::class, 'rate']);
        Route::post('share', [ShareController::class, 'count']);
        Route::post('messages', [ShareController::class, 'send']);
    });

    // -------------------------------------------------------------- owner and manager
    Route::middleware('role:owner,manager')->group(function (): void {
        Route::post('bills/{bill}/refund', [BillController::class, 'refund']);
        Route::post('bills/{bill}/void', [BillController::class, 'void']);
        Route::post('customers/{customer}/return-advance', [CustomerController::class, 'returnAdvance']);
        Route::controller(ClubController::class)->group(function (): void {
            Route::get('club', 'index');
            Route::post('plans', 'savePlan');
            Route::put('plans/{plan}', 'savePlan');
            Route::post('offers', 'saveOffer');
            Route::put('offers/{offer}', 'saveOffer');
            Route::post('customers/{customer}/points', 'fixPoints');
            Route::post('passes/{pass}/return', 'giveBack');
            Route::post('passes/{pass}/extend', 'extend');
        });
        Route::controller(CatalogController::class)->group(function (): void {
            Route::post('services', 'saveService');
            Route::put('services/{service}', 'saveService');
            Route::post('prices', 'prices');
            Route::post('members', 'saveMember');
            Route::put('members/{member}', 'saveMember');
            Route::post('members/sort', 'sortMembers');
            Route::post('places', 'savePlace');
            Route::put('places/{place}', 'savePlace');
            Route::post('areas', 'saveArea');
            Route::put('areas/{area}', 'saveArea');
            Route::post('packages', 'savePackage');
            Route::put('packages/{package}', 'savePackage');
            Route::post('bridal-services', 'bridalServices');
        });
    });

    // -------------------------------------------------------------- the shelf, suppliers and papers
    Route::middleware('role:owner,manager')->group(function (): void {
        Route::get('forecast', [HelpController::class, 'forecast']);
        Route::controller(StockController::class)->group(function (): void {
            Route::post('products', 'save');
            Route::put('products/{product}', 'save');
            Route::get('stock', 'index');
            Route::get('stock/recipes', 'recipes');
            Route::get('stock/used', 'used');
            Route::get('stock/{product}', 'show');
            Route::post('stock/{product}/add', 'add');
            Route::post('stock/{product}/count', 'count');
            Route::put('batches/{batch}', 'batch');
            Route::post('batches/{batch}/open', 'open');
            Route::post('batches/{batch}/out', 'out');
            Route::post('containers/{container}/finish', 'finish');
            Route::put('services/{service}/recipe', 'recipe');
        });
        Route::controller(SupplierController::class)->group(function (): void {
            Route::get('suppliers', 'index');
            Route::post('suppliers', 'save');
            Route::get('suppliers/{supplier}', 'show');
            Route::put('suppliers/{supplier}', 'save');
            Route::post('suppliers/{supplier}/pay', 'pay');
            Route::post('supplier-payments/{payment}/undo', 'undo');
            Route::get('purchases', 'purchases');
            Route::post('purchases', 'buy');
            Route::get('purchases/{purchase}', 'purchase');
            Route::post('purchases/{purchase}/void', 'void');
        });
        Route::controller(PaperController::class)->group(function (): void {
            Route::post('purchases/{purchase}/receipt', 'receipt');
            Route::get('papers', 'index');
            Route::post('papers', 'save');
            Route::post('papers/{paper}', 'save');                 // not PUT: PHP reads files only from a POST
            Route::delete('papers/{paper}', 'destroy');
            Route::get('papers/{paper:uuid}/picture', 'picture');
            Route::get('inspection', 'inspection');
        });
        Route::post('rental-items', [RentalController::class, 'saveItem']);
        Route::put('rental-items/{item}', [RentalController::class, 'saveItem']);
    });

    Route::middleware('role:owner,manager')->group(function (): void {
        Route::controller(DutyController::class)->prefix('duty')->group(function (): void {
            Route::get('/', 'day');
            Route::get('month', 'month');
            Route::get('week', 'week');
            Route::post('present', 'allPresent');
            Route::post('roster', 'roster');
            Route::post('shifts', 'saveShift');
            Route::put('shifts/{shift}', 'saveShift');
            Route::get('leaves', 'leaves');
            Route::post('leaves', 'addLeave');
            Route::post('leaves/{leave}', 'decide');
            Route::put('{member}', 'mark');
        });
        Route::controller(AccountController::class)->group(function (): void {
            Route::post('transfers', 'transfer');
            Route::get('expenses', 'expenses');
            Route::post('expenses/{expense}/undo', 'undoExpense');
            Route::post('expense-kinds', 'saveKind');
            Route::put('expense-kinds/{kind}', 'saveKind');
            Route::post('expense-plans', 'savePlan');
            Route::put('expense-plans/{plan}', 'savePlan');
            Route::get('cheques', 'cheques');
            Route::post('cheques', 'addCheque');
            Route::post('cheques/{cheque}', 'chequeDone');
        });
        Route::get('quality', [QualityController::class, 'report']);
        Route::post('bill-items/{item}/redo', [QualityController::class, 'redo']);
    });

    // -------------------------------------------------------------- wages: the owner, and a manager who may
    Route::middleware('pays')->prefix('pay')->controller(PayController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::get('rules', 'rules');
        Route::post('rates', 'rate');
        Route::post('targets', 'targets');
        Route::post('bonus', 'bonus');
        Route::post('slips/{slip}/pay', 'pay');
        Route::post('slips/{slip}/void', 'void');
        Route::post('entries/{entry}/undo', 'undoEntry');
        Route::post('payments/{payment}/undo', 'undoPayment');
        Route::get('{member}', 'show');
        Route::post('{member}/terms', 'terms');
        Route::post('{member}/entries', 'entry');
        Route::post('{member}/advance', 'advance');
        Route::post('{member}/tips', 'tips');
        Route::post('{member}/slip', 'approve');
    });

    // The profit shows what wages cost, so it is for whoever may see the wages.
    Route::middleware('pays')->controller(AccountController::class)->group(function (): void {
        Route::get('profit', 'profit');
        Route::get('profit/by', 'by');
    });
    Route::middleware('role:owner')->group(function (): void {
        Route::controller(BranchController::class)->group(function (): void {
            Route::post('branches', 'save');
            Route::put('branches/{branch}', 'save');
            Route::post('branches/{branch}/enter', 'enter')->name('session.branch');
            Route::get('branches/people', 'people');
            Route::post('members/{member}/branch', 'moveMember');
            Route::post('batches/{batch}/branch', 'moveStock');
        });
        Route::controller(NoticeController::class)->group(function (): void {
            Route::get('notices', 'index');
            Route::post('notices/read', 'read')->name('session.notices');
        });
        Route::controller(SheetController::class)->group(function (): void {
            Route::get('export/{what}', 'export');
            Route::get('import/{what}', 'template');
            Route::post('import/{what}', 'import');
        });
    });
    Route::middleware('role:owner')->controller(AccountController::class)->group(function (): void {
        Route::get('partners', 'partners');
        Route::post('partners', 'savePartner');
        Route::put('partners/{partner}', 'savePartner');
        Route::post('partners/{partner}/money', 'partnerMoney');
        Route::post('partner-moves/{move}/undo', 'undoPartner');
        Route::post('profit-shares', 'share');
        Route::post('profit-shares/{share}/undo', 'unshare');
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
