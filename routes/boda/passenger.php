<?php

declare(strict_types=1);

use App\Http\Controllers\APIs\Boda\PassengerRidesController;
use App\Http\Controllers\APIs\Boda\RideSafetyController;
use App\Http\Controllers\APIs\Boda\SafetyContactsController;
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
Route::post('boda/rides/{ride}/reports', [PassengerRidesController::class, 'report'])
    ->middleware(['auth:sanctum', 'user_status_api', 'throttle:10,1,boda-report', 'idempotent'])->whereNumber('ride');

// Safety: emergency contacts (one list per user, shared with boda/rider/contacts), trip share and SOS.
// Share and SOS replies carry the link: their idempotency copy is sealed.
Route::get('boda/passenger/contacts', [SafetyContactsController::class, 'index'])->middleware('auth:sanctum')->defaults('side', 'passenger');
Route::post('boda/passenger/contacts', [SafetyContactsController::class, 'store'])
    ->middleware(['auth:sanctum', 'user_status_api', 'throttle:20,1,boda-contacts', 'idempotent'])->defaults('side', 'passenger');
Route::put('boda/passenger/contacts/{contact}', [SafetyContactsController::class, 'update'])
    ->middleware(['auth:sanctum', 'user_status_api', 'throttle:20,1,boda-contacts'])->defaults('side', 'passenger')->whereNumber('contact');
Route::delete('boda/passenger/contacts/{contact}', [SafetyContactsController::class, 'destroy'])
    ->middleware(['auth:sanctum', 'user_status_api', 'throttle:20,1,boda-contacts'])->defaults('side', 'passenger')->whereNumber('contact');
Route::post('boda/rides/{ride}/share', [RideSafetyController::class, 'passengerShare'])
    ->middleware(['auth:sanctum', 'user_status_api', 'throttle:10,1,boda-share', 'idempotent:sealed'])->whereNumber('ride');
Route::delete('boda/rides/{ride}/share', [RideSafetyController::class, 'passengerUnshare'])
    ->middleware(['auth:sanctum', 'user_status_api'])->whereNumber('ride');
Route::post('boda/rides/{ride}/sos', [RideSafetyController::class, 'passengerSos'])
    ->middleware(['auth:sanctum', 'user_status_api', 'throttle:10,1,boda-sos', 'idempotent:sealed'])->whereNumber('ride');
