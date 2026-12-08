<?php

use App\Http\Controllers\LandingController;
use App\Http\Controllers\ManifestController;
use Illuminate\Support\Facades\Route;

// The public face: the landing page (members are sent on into the app) and the PWA manifest.
Route::get('/', LandingController::class)->name('landing');
Route::get('/manifest.webmanifest', ManifestController::class)->name('manifest');

// The system itself: sign-in, sign-up, invitations, the organizations and the admin all live behind /app.
Route::prefix('app')->group(__DIR__.'/app.php');
