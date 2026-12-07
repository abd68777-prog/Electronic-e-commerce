<?php

use App\Http\Controllers\Api\V1\Store\AuthController;
use Illuminate\Support\Facades\Route;

/*
| Store API — mounted under /api/v1 (see bootstrap/app.php).
| Admin panel routes live in routes/admin.php under /api/v1/admin.
|
| Protected store routes use the `store.auth` middleware group (store token, customer or trader,
| not blocked). Public routes that price for the viewer use `store.optional`.
*/

// Temporary health check for T01; remove once real store routes exist.
Route::get('__ping', fn () => response()->json(['data' => ['pong' => true]]))->name('ping');

Route::prefix('auth')->name('store.auth.')->controller(AuthController::class)->group(function () {
    Route::post('register', 'register')->middleware('throttle:store-auth')->name('register');
    Route::post('login', 'login')->name('login');
    Route::post('forgot-password', 'forgotPassword')->middleware('throttle:store-auth')->name('forgot-password');
    Route::post('reset-password', 'resetPassword')->middleware('throttle:store-auth')->name('reset-password');

    Route::post('logout', 'logout')->middleware('store.auth')->name('logout');
});
