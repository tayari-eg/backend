<?php

use App\Http\Controllers\Api\V1\Tayar\DeliveryController;
use App\Http\Controllers\Api\V1\Tayar\LocationController;
use App\Http\Controllers\Api\V1\Tayar\OfferController;
use App\Http\Controllers\Api\V1\Tayar\OrderController;
use App\Http\Controllers\Api\V1\Tayar\OrderMessageController;
use App\Http\Controllers\Api\V1\Tayar\OrderRatingController;
use App\Http\Controllers\Api\V1\Tayar\RankController;
use App\Http\Controllers\Api\V1\Tayar\RatingController;
use App\Http\Controllers\Api\V1\Tayar\WalletController;
use App\Http\Controllers\Api\V1\Tayar\WorkSessionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tayar'])->group(function (): void {
    Route::post('online', [WorkSessionController::class, 'online'])->name('online');
    Route::post('offline', [WorkSessionController::class, 'offline'])->name('offline');
    Route::post('location', LocationController::class)->middleware('throttle:tayar-location')->name('location');

    Route::get('offers', [OfferController::class, 'index'])->name('offers.index');
    Route::post('offers/{offer}/accept', [OfferController::class, 'accept'])->name('offers.accept');
    Route::post('offers/{offer}/reject', [OfferController::class, 'reject'])->name('offers.reject');

    Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('orders/{order}/pickup', [DeliveryController::class, 'pickup'])->name('orders.pickup');
    Route::post('orders/{order}/receiver-confirmed', [DeliveryController::class, 'receiverConfirmed'])->name('orders.receiver-confirmed');
    Route::middleware('throttle:delivery-codes')->group(function (): void {
        Route::post('orders/{order}/deliver', [DeliveryController::class, 'deliver'])->name('orders.deliver');
        Route::post('orders/{order}/not-delivered', [DeliveryController::class, 'notDelivered'])->name('orders.not-delivered');
    });

    Route::put('orders/{order}/rating', [OrderRatingController::class, 'update'])->name('orders.rating.update');

    Route::get('orders/{order}/messages', [OrderMessageController::class, 'index'])->name('orders.messages.index');
    Route::post('orders/{order}/messages', [OrderMessageController::class, 'store'])->middleware('throttle:order-messages')->name('orders.messages.store');
    Route::post('orders/{order}/messages/read', [OrderMessageController::class, 'markRead'])->name('orders.messages.read');

    Route::get('rank', RankController::class)->name('rank.show');
    Route::get('ratings', [RatingController::class, 'index'])->name('ratings.index');

    Route::get('wallet', [WalletController::class, 'show'])->name('wallet.show');
    Route::get('wallet/transactions', [WalletController::class, 'transactions'])->name('wallet.transactions');
});
