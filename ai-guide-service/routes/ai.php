<?php

use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\BusinessController;
use App\Http\Controllers\Api\PublicConfigController;
use App\Http\Controllers\Api\FeedbackController;
use App\Http\Controllers\Api\UserProfileController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| 机汤AI 路由（无 api 前缀,直接暴露 /ai/v1/...）
|--------------------------------------------------------------------------
*/

Route::prefix('ai/v1')->group(function () {
    Route::post('/chat', [ChatController::class, 'chat']);
    Route::post('/chat/stream', [ChatController::class, 'stream']);
    Route::get('/sessions', [ChatController::class, 'sessions']);
    Route::get('/session/{session_id}', [ChatController::class, 'session'])
         ->where('session_id', '[A-Za-z0-9\-]+');
    Route::get('/tools', [ChatController::class, 'tools']);
    Route::get('/config', [PublicConfigController::class, 'show']);
    Route::post('/feedback', [FeedbackController::class, 'store']);
    Route::get('/profile', [UserProfileController::class, 'show']);
    Route::post('/profile', [UserProfileController::class, 'update']);
    Route::get('/products/history', [UserProfileController::class, 'productHistory']);
    Route::get('/business/categories', [BusinessController::class, 'categories']);
    Route::get('/business/compare-products', [BusinessController::class, 'compareProducts']);
    Route::get('/business/orders', [BusinessController::class, 'orders']);
    Route::post('/business/coupons/receive', [BusinessController::class, 'receiveCoupon']);
    Route::get('/business/coupons/products', [BusinessController::class, 'couponProducts']);
    Route::get('/business/recommend-products', [BusinessController::class, 'recommendProducts']);
    Route::delete('/session/{session_id}', [ChatController::class, 'resetSession'])
         ->where('session_id', '[A-Za-z0-9\-]+');
});
