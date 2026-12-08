<?php

declare(strict_types=1);

use App\Http\Controllers\APIs\Boda\RiderCommissionPaymentsController;
use App\Http\Controllers\APIs\Boda\RiderController;
use App\Http\Controllers\APIs\Boda\RiderDaysController;
use App\Http\Controllers\APIs\Boda\RiderRidesController;
use App\Http\Controllers\APIs\Boda\RideSafetyController;
use App\Http\Controllers\APIs\Boda\SafetyContactsController;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

// Boda rider. Required inside $mobileApi's user_status_api group, once per prefix: no ->name().
$bodaWrite = ['auth:sanctum', 'user_status_api', 'idempotent'];

Route::get('boda/rider/me', [RiderController::class, 'me'])->middleware('auth:sanctum');
Route::post('boda/rider/intro/seen', [RiderController::class, 'introSeen'])->middleware(array_map(
    static fn (string $middleware): string => $middleware === 'idempotent' ? 'idempotent:brand' : $middleware,
    $bodaWrite,
));
Route::post('boda/rider/online', [RiderController::class, 'online'])->middleware('auth:sanctum');
Route::post('boda/rider/offline', [RiderController::class, 'offline'])->middleware('auth:sanctum');
// Pings every few seconds: own bucket, off the shared 60/min api limiter.
Route::post('boda/rider/location', [RiderController::class, 'location'])
    ->middleware(['auth:sanctum', 'throttle:30,1,boda-ping'])
    ->withoutMiddleware(ThrottleRequests::class.':api');
Route::get('boda/rider/earnings', [RiderController::class, 'earnings'])->middleware('auth:sanctum');
Route::get('boda/rider/days', [RiderDaysController::class, 'index'])->middleware('auth:sanctum');
Route::post('boda/rider/commission/payments', [RiderCommissionPaymentsController::class, 'store'])->middleware([...$bodaWrite, 'throttle:6,1,boda-pay']);
Route::get('boda/rider/commission/payments/{payment}', [RiderCommissionPaymentsController::class, 'show'])->middleware('auth:sanctum')->whereNumber('payment');
Route::get('boda/rider/days/{date}', [RiderDaysController::class, 'show'])->middleware('auth:sanctum')->where('date', '\d{4}-\d{2}-\d{2}');

Route::get('boda/rider/offer', [RiderRidesController::class, 'offer'])->middleware('auth:sanctum');
Route::get('boda/rider/offers/{offer}', [RiderRidesController::class, 'showOffer'])->middleware('auth:sanctum')->whereNumber('offer');
Route::post('boda/rider/offers/{offer}/accept', [RiderRidesController::class, 'accept'])->middleware($bodaWrite)->whereNumber('offer');
Route::post('boda/rider/offers/{offer}/decline', [RiderRidesController::class, 'decline'])->middleware($bodaWrite)->whereNumber('offer');

Route::get('boda/rider/rides', [RiderRidesController::class, 'index'])->middleware('auth:sanctum');
Route::get('boda/rider/rides/{ride}', [RiderRidesController::class, 'show'])->middleware('auth:sanctum')->whereNumber('ride');
foreach (['arrived', 'start', 'complete', 'cancel', 'rate'] as $bodaStep) {
    Route::post("boda/rider/rides/{ride}/{$bodaStep}", [RiderRidesController::class, $bodaStep])->middleware($bodaWrite)->whereNumber('ride');
}

// Safety: the same contacts list as the passenger's (a rider profile required), trip share and SOS.
// Share and SOS replies carry the link: their idempotency copy is sealed.
$bodaSealed = ['auth:sanctum', 'user_status_api', 'idempotent:sealed'];
Route::get('boda/rider/contacts', [SafetyContactsController::class, 'index'])->middleware('auth:sanctum')->defaults('side', 'rider');
Route::post('boda/rider/contacts', [SafetyContactsController::class, 'store'])->middleware([...$bodaWrite, 'throttle:20,1,boda-contacts'])->defaults('side', 'rider');
Route::put('boda/rider/contacts/{contact}', [SafetyContactsController::class, 'update'])
    ->middleware(['auth:sanctum', 'user_status_api', 'throttle:20,1,boda-contacts'])->defaults('side', 'rider')->whereNumber('contact');
Route::delete('boda/rider/contacts/{contact}', [SafetyContactsController::class, 'destroy'])
    ->middleware(['auth:sanctum', 'user_status_api', 'throttle:20,1,boda-contacts'])->defaults('side', 'rider')->whereNumber('contact');
Route::post('boda/rider/rides/{ride}/share', [RideSafetyController::class, 'riderShare'])->middleware([...$bodaSealed, 'throttle:10,1,boda-share'])->whereNumber('ride');
Route::delete('boda/rider/rides/{ride}/share', [RideSafetyController::class, 'riderUnshare'])->middleware(['auth:sanctum', 'user_status_api'])->whereNumber('ride');
Route::post('boda/rider/rides/{ride}/sos', [RideSafetyController::class, 'riderSos'])->middleware([...$bodaSealed, 'throttle:10,1,boda-sos'])->whereNumber('ride');
