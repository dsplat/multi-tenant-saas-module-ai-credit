<?php

use Illuminate\Support\Facades\Route;
use MultiTenantSaas\Modules\AiCredit\Http\Controllers\PlatformController;

Route::get('ai-credit', [PlatformController::class, 'show'])->middleware('rbac.permission:platform.commerce.view');
Route::put('ai-credit/pricing', [PlatformController::class, 'pricing'])->middleware('rbac.permission:platform.commerce.manage');
