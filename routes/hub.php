<?php

use App\Http\Controllers\Hub\HubController;
use Illuminate\Support\Facades\Route;

/** Signed calls of the shop. See docs/hub.md. */
Route::controller(HubController::class)->group(function (): void {
    Route::post('setup', 'setup');
    Route::post('setup/save', 'saveSetup');
    Route::post('access-changed', 'changed');
    Route::post('sign-out', 'signOut');
    Route::post('face', 'face');
    Route::post('admin/branding', 'branding');
    Route::post('admin/branding/save', 'saveBranding');
    Route::post('admin/branding/back', 'brandingBack');
    Route::post('admin/channels', 'channels');
    Route::post('admin/channels/save', 'saveChannels');
    Route::post('admin/report', 'report');
});
