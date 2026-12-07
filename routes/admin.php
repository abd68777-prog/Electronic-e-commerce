<?php

use App\Http\Controllers\Api\V1\Admin\AuthController;
use Illuminate\Support\Facades\Route;

/*
| Admin panel API — mounted under /api/v1/admin with the "api" middleware group
| and route names prefixed with "admin." (see bootstrap/app.php).
*/

Route::prefix('auth')->name('auth.')->controller(AuthController::class)->group(function () {
    Route::post('login', 'login')->name('login');
    Route::post('forgot-password', 'forgotPassword')->middleware('throttle:admin-auth')->name('forgot-password');
    Route::post('reset-password', 'resetPassword')->middleware('throttle:admin-auth')->name('reset-password');

    Route::post('logout', 'logout')->middleware('admin.auth')->name('logout');
});

// Protected panel routes: `admin.auth` plus `can:<ability>` (see App\Auth\Abilities),
// except auth, me and notifications.
Route::middleware('admin.auth')->group(function () {
    Route::get('me', [AuthController::class, 'me'])->name('me');
});
