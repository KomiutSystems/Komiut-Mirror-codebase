<?php

declare(strict_types=1);

use App\Http\Controllers\APIs\Boda\Onboarding\ApplicationController;
use App\Http\Controllers\APIs\Boda\Onboarding\OtpController;
use Illuminate\Support\Facades\Route;

// Boda rider onboarding: no account. Required in $mobileApi outside auth:sanctum and
// user_status_api, once per prefix: no ->name(). OTP limits live in PhoneVerification.
Route::post('boda/otp', [OtpController::class, 'send']);
Route::post('boda/otp/verify', [OtpController::class, 'verify']);

// A `bap_` applicant token, never a Sanctum one. boda.applicant before idempotent: it scopes the key.
Route::middleware('boda.applicant')->group(function (): void {
    Route::get('boda/application', [ApplicationController::class, 'show']);
    Route::put('boda/application', [ApplicationController::class, 'update']);
    Route::post('boda/application/photos/{kind}', [ApplicationController::class, 'photo']);
    Route::post('boda/application/submit', [ApplicationController::class, 'submit'])->middleware('idempotent');
    Route::post('boda/application/reopen', [ApplicationController::class, 'reopen']);
});
