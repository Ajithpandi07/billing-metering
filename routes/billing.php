<?php

use App\Http\Controllers\BillingController as Billing;
use Illuminate\Support\Facades\Route;

Route::get('plans', [Billing::class, 'plans']);
Route::get('customers', [Billing::class, 'customers']);
Route::get('me/usage', [Billing::class, 'usage']);
Route::get('customers/{customer}/usage', [Billing::class, 'usage'])->whereNumber('customer');
Route::get('me/plan-change-requests', [Billing::class, 'history']);
Route::post('me/plan-change-requests', [Billing::class, 'requestChange']);
Route::get('plan-change-requests', [Billing::class, 'history']);
Route::post('plan-change-requests/{change}/{action}', [Billing::class, 'decide'])
    ->whereNumber('change')->whereIn('action', ['approve', 'reject']);
Route::post('customers/{customer}/plan-changes', [Billing::class, 'direct'])->whereNumber('customer');
Route::get('invoices', [Billing::class, 'invoices']);
Route::get('invoices/{invoice}', [Billing::class, 'invoice'])->whereNumber('invoice');
Route::post('invoices/{invoice}/credits', [Billing::class, 'credit'])->whereNumber('invoice');
