<?php
declare(strict_types=1);
use App\Http\Controllers\APIs\Boda\TripTrackController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes — intentionally empty
|--------------------------------------------------------------------------
|
| This application is an API only. The Blade dashboard, the marketing pages
| and the Laravel-UI auth scaffolding were removed: the operator dashboard is
| a separate Next.js app, and the passenger/driver clients are the mobile
| apps — all of which consume routes/api.php exclusively.
|
| A minimal 'web' middleware group now exists in App\Http\Kernel, so a route here
| works — it was previously absent, and any route in this file died with
| "Target class [web] does not exist".
|
| Keep this file to a plain landing response, plus the boda trip page
| (/t/{token}, the link a share or SOS texts). API endpoints belong in
| routes/api.php, and so does the load-balancer health probe (/api/up) — it must
| stay out of the brand-scoped groups, which fail closed on an unknown Host.
|
*/
Route::get('/', function () {
    return 'This is an API-only application.';
});

// No session or cookies: the web group is dropped (the resolver expands the group name).
Route::get('t/{token}', [TripTrackController::class, 'page'])
    ->where('token', '[A-Za-z0-9_-]{43}')
    ->withoutMiddleware('web')
    ->middleware('throttle:30,1,boda-track');
