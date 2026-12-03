<?php

declare(strict_types=1);

use App\Http\Controllers\APIs\Boda\PassengerRidesController;
use Illuminate\Support\Facades\Route;

// Boda passenger. Required inside $mobileApi's user_status_api group, once per prefix: no ->name().
Route::get('boda/quote', [PassengerRidesController::class, 'quote'])->middleware('auth:sanctum');
Route::get('boda/rides/current', [PassengerRidesController::class, 'current'])->middleware('auth:sanctum');
Route::get('boda/rides', [PassengerRidesController::class, 'index'])->middleware('auth:sanctum');
Route::get('boda/rides/{ride}', [PassengerRidesController::class, 'show'])->middleware('auth:sanctum')->whereNumber('ride');
// Each request pushes a nearby rider: its own small per-user bucket. Cancel is never throttled.
Route::post('boda/rides', [PassengerRidesController::class, 'store'])
    ->middleware(['auth:sanctum', 'user_status_api', 'throttle:10,1,boda-request', 'idempotent']);
Route::post('boda/rides/{ride}/cancel', [PassengerRidesController::class, 'cancel'])
    ->middleware(['auth:sanctum', 'user_status_api', 'idempotent'])->whereNumber('ride');
Route::post('boda/rides/{ride}/rate', [PassengerRidesController::class, 'rate'])
    ->middleware(['auth:sanctum', 'user_status_api', 'idempotent'])->whereNumber('ride');
