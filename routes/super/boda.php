<?php

declare(strict_types=1);

/*
| Super-admin boda domain routes. Prefix + middleware (brand, auth:sanctum,
| super) come from routes/api.php. Reads: permission:View Boda. Writes:
| permission:Manage Boda + throttle:30,1. Rider applications: Review Boda.
*/

use App\Http\Controllers\APIs\Super\Boda\ApplicationsController;
use App\Http\Controllers\APIs\Super\Boda\LedgerController;
use App\Http\Controllers\APIs\Super\Boda\ReportsController;
use App\Http\Controllers\APIs\Super\Boda\RidersController;
use App\Http\Controllers\APIs\Super\Boda\RidesController;
use App\Http\Controllers\APIs\Super\Boda\SosController;
use App\Http\Controllers\APIs\Super\Boda\TariffController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:View Boda')->group(function (): void {
    Route::get('boda/riders', [RidersController::class, 'index']);
    Route::get('boda/riders/{id}', [RidersController::class, 'show'])->whereNumber('id');
    Route::get('boda/rides', [RidesController::class, 'index']);
    Route::get('boda/rides/{id}', [RidesController::class, 'show'])->whereNumber('id');
    Route::get('boda/tariff', [TariffController::class, 'show']);
    Route::get('boda/ledger', [LedgerController::class, 'index']);
    Route::get('boda/sos', [SosController::class, 'index']);
    Route::get('boda/reports', [ReportsController::class, 'index']);
});

// Vetting, pricing and money: audited, and nothing legitimate needs them in bulk.
Route::middleware(['permission:Manage Boda', 'throttle:30,1'])->group(function (): void {
    Route::post('boda/riders/{id}/approve', [RidersController::class, 'approve'])->whereNumber('id');
    Route::post('boda/riders/{id}/reject', [RidersController::class, 'reject'])->whereNumber('id');
    Route::post('boda/riders/{id}/suspend', [RidersController::class, 'suspend'])->whereNumber('id');
    Route::post('boda/riders/{id}/reinstate', [RidersController::class, 'reinstate'])->whereNumber('id');
    Route::put('boda/tariff', [TariffController::class, 'update']);
    Route::post('boda/riders/{id}/payouts', [LedgerController::class, 'payout'])->whereNumber('id');
    Route::post('boda/riders/{id}/adjustments', [LedgerController::class, 'adjust'])->whereNumber('id');
    // A ride the app left open (e.g. in_progress, rider gone): closed by ops.
    Route::post('boda/rides/{id}/cancel', [RidesController::class, 'cancel'])->whereNumber('id');
    Route::post('boda/rides/{id}/complete', [RidesController::class, 'complete'])->whereNumber('id');
    Route::post('boda/sos/{id}/resolve', [SosController::class, 'resolve'])->whereNumber('id');
    Route::post('boda/reports/{id}/status', [ReportsController::class, 'status'])->whereNumber('id');
});

// Rider applications. Review Boda for all; writes throttled and audited. No route
// constraints: a bad uuid or key is the controller's 404, after the permission check.
Route::middleware('permission:Review Boda')->group(function (): void {
    Route::get('boda/applications', [ApplicationsController::class, 'index']);
    Route::get('boda/applications/{uuid}', [ApplicationsController::class, 'show']);
});

Route::middleware(['permission:Review Boda', 'throttle:30,1'])->group(function (): void {
    Route::post('boda/applications/{uuid}/items/{key}', [ApplicationsController::class, 'item']);
    Route::put('boda/applications/{uuid}/identity', [ApplicationsController::class, 'identity']);
    Route::put('boda/applications/{uuid}/documents', [ApplicationsController::class, 'documents']);
    Route::post('boda/applications/{uuid}/verify-documents', [ApplicationsController::class, 'verifyDocuments']);
    Route::post('boda/applications/{uuid}/decision', [ApplicationsController::class, 'decision']);
});
