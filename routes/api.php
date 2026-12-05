<?php

use Illuminate\Support\Facades\Route;

/*
| Store API — mounted under /api/v1 (see bootstrap/app.php).
| Admin panel routes live in routes/admin.php under /api/v1/admin.
*/

// Temporary health check for T01; remove once real store routes exist.
Route::get('__ping', fn () => response()->json(['data' => ['pong' => true]]))->name('ping');
