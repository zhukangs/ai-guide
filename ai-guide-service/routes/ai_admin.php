<?php

use App\Http\Controllers\Admin\ConfigController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\PromptController;
use App\Http\Controllers\Admin\ShortcutController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\ConversationController;
use App\Http\Controllers\Admin\FeedbackController;
use Illuminate\Support\Facades\Route;

Route::prefix('ai/admin/v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::middleware('admin.api')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('admin.permission:dashboard.view');
        Route::post('/dashboard/ai-summary', [DashboardController::class, 'aiSummary'])->middleware('admin.permission:dashboard.view');
        Route::get('/config', [ConfigController::class, 'index'])->middleware('admin.permission:config.view');
        Route::put('/config/{group}', [ConfigController::class, 'update'])->middleware('admin.permission:config.update');
        Route::post('/config/model/test', [ConfigController::class, 'testModelConnection'])->middleware('admin.permission:config.update');
        Route::post('/config/quick-question/suggest', [ConfigController::class, 'suggestQuickQuestion'])->middleware('admin.permission:config.update');
        Route::post('/config/guide-tag/suggest', [ConfigController::class, 'suggestGuideTag'])->middleware('admin.permission:config.update');
        Route::post('/config/ai-generate', [ConfigController::class, 'generateContent'])->middleware('admin.permission:config.update');
        Route::post('/config/banner-image/suggest', [ConfigController::class, 'suggestBannerImage'])->middleware('admin.permission:config.update');
        Route::get('/shortcuts', [ShortcutController::class, 'index'])->middleware('admin.permission:shortcut.manage');
        Route::post('/shortcuts', [ShortcutController::class, 'store'])->middleware('admin.permission:shortcut.manage');
        Route::put('/shortcuts/{shortcut}', [ShortcutController::class, 'update'])->middleware('admin.permission:shortcut.manage');
        Route::delete('/shortcuts/{shortcut}', [ShortcutController::class, 'destroy'])->middleware('admin.permission:shortcut.manage');
        Route::get('/prompts', [PromptController::class, 'index'])->middleware('admin.permission:prompt.manage');
        Route::post('/prompts', [PromptController::class, 'store'])->middleware('admin.permission:prompt.manage');
        Route::post('/prompts/generate', [PromptController::class, 'generate'])->middleware('admin.permission:prompt.manage');
        Route::put('/prompts/{prompt}', [PromptController::class, 'update'])->middleware('admin.permission:prompt.manage');
        Route::post('/prompts/{prompt}/publish', [PromptController::class, 'publish'])->middleware('admin.permission:prompt.publish');
        Route::post('/prompts/{prompt}/rollback', [PromptController::class, 'rollback'])->middleware('admin.permission:prompt.publish');
        Route::post('/prompts/{prompt}/archive', [PromptController::class, 'archive'])->middleware('admin.permission:prompt.publish');
        Route::delete('/prompts/{prompt}', [PromptController::class, 'destroy'])->middleware('admin.permission:prompt.manage');
        Route::get('/admins', [AdminUserController::class, 'index'])->middleware('admin.permission:admin.manage');
        Route::post('/admins', [AdminUserController::class, 'store'])->middleware('admin.permission:admin.manage');
        Route::put('/admins/{admin}', [AdminUserController::class, 'update'])->middleware('admin.permission:admin.manage');
        Route::get('/conversations/summary', [ConversationController::class, 'summary'])->middleware('admin.permission:conversation.view');
        Route::get('/conversations', [ConversationController::class, 'index'])->middleware('admin.permission:conversation.view');
        Route::get('/conversations/{conversation}', [ConversationController::class, 'show'])->middleware('admin.permission:conversation.view');
        Route::get('/feedback', [FeedbackController::class, 'index'])->middleware('admin.permission:conversation.view');
        Route::post('/feedback/read-all', [FeedbackController::class, 'readAll'])->middleware('admin.permission:conversation.view');
        Route::post('/feedback/{feedback}/read', [FeedbackController::class, 'read'])->middleware('admin.permission:conversation.view');
    });
});
