<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use MultiTenantSaas\Modules\AiCredit\Http\Controllers\OperationsController;

Route::prefix('ai-credit/operations')->middleware('operator.identify')->group(function () {
    Route::get('summary', [OperationsController::class, 'summary'])->middleware('capability:common.ai_credit.view');
    Route::put('policy', [OperationsController::class, 'policy'])->middleware('capability:common.ai_credit.campaign');
    Route::post('issue', [OperationsController::class, 'issue'])->middleware('capability:common.ai_credit.issue');
});
