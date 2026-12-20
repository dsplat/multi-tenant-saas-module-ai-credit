<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Console;

use Illuminate\Console\Command;
use MultiTenantSaas\Modules\AiCredit\Services\ManagedGateway;
use MultiTenantSaas\Modules\AiCredit\Services\ManagedInference;

final class CheckGateway extends Command
{
    protected $signature = 'ai-credit:check-gateway';

    protected $description = '只读检查平台 LLMProxy 管理接口、模型映射和成本价，不开户、不推理';

    public function handle(ManagedGateway $gateway, ManagedInference $inference): int
    {
        $model = (string) config('ai-credit.model');
        if (! $gateway->configured() || trim($model) === '') {
            $this->error('请配置 HTTPS 网关、管理令牌和模型');

            return self::INVALID;
        }
        try {
            $checks = $gateway->inspectPlatform($model);
        } catch (\Throwable) {
            // 不回显网关响应体、请求头、令牌或用户列表。
            $this->error('管理接口访问失败，请检查解析、证书和管理权限');

            return self::FAILURE;
        }
        $checks['cost_configured'] = $inference->minimumRates() !== null;
        $this->line(json_encode($checks, JSON_THROW_ON_ERROR));

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }
}
