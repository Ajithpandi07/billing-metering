<?php

use App\Http\Controllers\BillingController;
use App\Http\Controllers\DemoDataController;
use App\Http\Controllers\PortalSessionController;
use App\Http\Middleware\ResolveBillingActor;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/portal');

Route::get('/demo-data/{merchant?}', DemoDataController::class)->whereNumber('merchant')->name('demo-data');

Route::view('/login', 'billing.login')->name('login');
Route::post('/login', [PortalSessionController::class, 'login'])->middleware('throttle:10,1');
Route::post('/logout', [PortalSessionController::class, 'logout'])->middleware('auth');
Route::prefix('portal')->middleware(['auth', ResolveBillingActor::class])->group(function () {
    Route::get('/', [BillingController::class, 'portal']);
    Route::get('dashboard', [BillingController::class, 'dashboard']);
    Route::post('token', [PortalSessionController::class, 'token']);
    require __DIR__.'/billing.php';
});
