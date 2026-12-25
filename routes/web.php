<?php

use App\Http\Controllers\EntryController;
use Illuminate\Support\Facades\Route;

Route::controller(EntryController::class)->group(function (): void {
    Route::get('login', 'login')->name('login');
    Route::get('sso', 'sso')->middleware('throttle:30,1');
    Route::get('demo/{kind}', 'demo')->whereIn('kind', ['ladies', 'gents']);
    Route::get('manifest.webmanifest', 'manifest');
    Route::get('brand/{file}', 'brand')->where('file', '[0-9a-f]{32}\.(png|svg)');
    Route::get('mark/{colour}.svg', 'mark')->where('colour', '[0-9a-fA-F]{6}');
    Route::get('media/{salon}/{file}', 'media')->whereUuid('salon')->where('file', '[0-9a-f]{32}\.png');
    // Every other address is a page of the app: /b/{slug} is the booking page of a salon, /tv/{key} its waiting room.
    Route::get('{any?}', 'app')->where('any', '(?!api/|site/|build/).*');
});
