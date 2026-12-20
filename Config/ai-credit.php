<?php

declare(strict_types=1);

return [
    // 专用平台网关，禁止复用允许用户自助取 Key 的命名空间。
    'gateway_url' => env('AI_CREDIT_GATEWAY_URL', ''),
    'admin_token' => env('AI_CREDIT_GATEWAY_ADMIN_TOKEN', ''),
    'model' => env('AI_CREDIT_MODEL', ''),
    'reconcile_tenants' => explode(',', (string) env('AI_CREDIT_RECONCILE_TENANTS', '')),
    'max_output' => 1024,
    'checkout_enabled' => (bool) env('AI_CREDIT_CHECKOUT_ENABLED', false),
];
