<?php

use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::post('/orders', [OrderController::class, 'store']);
Route::get('/orders/active', [OrderController::class, 'active']);
Route::post('/orders/{order}/complete', [OrderController::class, 'complete'])->whereNumber('order');
