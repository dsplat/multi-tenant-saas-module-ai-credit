<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use MultiTenantSaas\Modules\AiCredit\Http\Controllers\AccountController;
use MultiTenantSaas\Modules\UserAi\Http\Middleware\EnsureExternalActor;

Route::prefix('ai-credit')->middleware([EnsureExternalActor::class, 'throttle:user-ai'])->group(function () {
    Route::get('account', [AccountController::class, 'show'])->middleware('capability:common.ai_credit.balance');
    Route::post('activate', [AccountController::class, 'activate'])->middleware('capability:common.ai_credit.redeem');
    Route::post('ask', [AccountController::class, 'ask'])->middleware('capability:common.ai_credit.ask');
    Route::post('orders', [AccountController::class, 'place'])->middleware('capability:common.ai_credit.buy');
    Route::post('orders/{number}', [AccountController::class, 'order'])->whereAlphaNumeric('number')->middleware('capability:common.ai_credit.buy');
    Route::post('redeem', [AccountController::class, 'redeem'])->middleware('capability:common.ai_credit.redeem');
});
