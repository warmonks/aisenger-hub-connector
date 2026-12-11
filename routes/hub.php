<?php

use Illuminate\Support\Facades\Route;
use Aisenger\HubConnector\Http\Controllers\HubController;
use Aisenger\HubConnector\Http\Middleware\VerifyHubSignature;

Route::prefix(config('hub.route_prefix', 'hub/v1'))
    ->middleware(VerifyHubSignature::class)
    ->group(function () {
        Route::get('ping', [HubController::class, 'ping']);
        Route::get('products', [HubController::class, 'products']);
        Route::get('products/{id}', [HubController::class, 'product']);
        Route::get('stock', [HubController::class, 'stock']);
        Route::post('checkout-link', [HubController::class, 'checkoutLink']);
        Route::get('checkout-fields', [HubController::class, 'checkoutFields']);
        Route::post('delivery-check', [HubController::class, 'deliveryCheck']);
        Route::post('order-quote', [HubController::class, 'orderQuote']);
        Route::post('orders', [HubController::class, 'placeOrder']);
        Route::get('orders', [HubController::class, 'orders']);
        Route::get('orders/{id}', [HubController::class, 'order']);
        Route::post('orders/{id}/confirm-cod', [HubController::class, 'confirmCod']);
        Route::post('orders/{id}/cancel', [HubController::class, 'cancel']);
    });
