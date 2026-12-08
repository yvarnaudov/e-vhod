<?php

use App\Http\Controllers\EpayController;
use Illuminate\Support\Facades\Route;

// The address given to ePay.bg is https://<host>/epay (for Billing they append /pay/init and /pay/confirm). No middleware group:
// ePay has no session, no cookies and no CSRF token, and every call is authenticated by its signature instead.
Route::get('pay/init', [EpayController::class, 'init'])->name('epay.init');
Route::get('pay/confirm', [EpayController::class, 'confirm'])->name('epay.confirm');
// WEB API («Плати с ePay» in the portal): ePay POSTs its notifications to the address itself, so one address serves both.
Route::post('/', [EpayController::class, 'notify'])->name('epay.notify');
