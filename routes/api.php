<?php

use App\Http\Controllers\BillingController;
use App\Http\Controllers\UsageController;
use App\Http\Middleware\AuthenticateMerchant;
use App\Http\Middleware\ResolveBillingActor;
use App\Http\Middleware\ThrottleMerchantUsage;
use Illuminate\Support\Facades\Route;

Route::post('/usage', UsageController::class)
    ->middleware([AuthenticateMerchant::class, ThrottleMerchantUsage::class])
    ->name('usage.store');

Route::middleware([ResolveBillingActor::class, 'throttle:billing'])->group(function () {
    Route::get('/merchants/{merchant}/dashboard', [BillingController::class, 'dashboard'])->whereNumber('merchant');
    require __DIR__.'/billing.php';
});
