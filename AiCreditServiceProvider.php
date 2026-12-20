<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use MultiTenantSaas\Authorization\CapabilityDefinition;
use MultiTenantSaas\Context\ExecutionIdentity;
use MultiTenantSaas\Contracts\AuthorizationCapabilityRegistryContract;
use MultiTenantSaas\Contracts\CapabilityRequirementResolverContract;
use MultiTenantSaas\Events\UserRegistered;
use MultiTenantSaas\Modules\AiCredit\Services\RetailHandler;
use MultiTenantSaas\Modules\AiCredit\Services\SupplyPackHandler;
use MultiTenantSaas\Modules\AiCredit\Services\WelcomeGrant;
use MultiTenantSaas\Modules\Commerce\Services\CommerceHandlerRegistry;
use MultiTenantSaas\Modules\Contracts\ModuleServiceProvider;
use MultiTenantSaas\Modules\Order\Services\FulfillmentRegistry;

/**
 * AI 额度经营
 *
 * 路由 / 迁移 / 视图 / 翻译由基类 ModuleServiceProvider 按约定自动加载：
 *   Routes/api.php     → api/v1        （api + auth:sanctum + tenant.identify + VerifyOperatorTenant）
 *   Routes/admin.php   → api/v1/admin  （api + auth:sanctum + tenant.permission）
 *   Routes/tenant.php  → api/v1        （api + auth:sanctum + tenant.identify + VerifyOperatorTenant）
 *   Routes/public.php  → api/v1        （api）
 *
 * 不要在此重写 loadModuleRoutes() / loadModuleViews()：基类已按上述约定加载，
 * 重复加载会对同一路由文件注册两次，并丢掉租户识别与 admin 域门禁中间件。
 * 这里只写模块自身需要的服务绑定与启动逻辑。
 */
class AiCreditServiceProvider extends ModuleServiceProvider
{
    protected string $moduleName = 'ai-credit';

    protected function registerModuleCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Console\Reconcile::class, Console\CheckGateway::class]);
            $this->callAfterResolving(Schedule::class, function ($schedule) {
                foreach (array_unique((array) config('ai-credit.reconcile_tenants', [])) as $id) {
                    $tenant = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($tenant) {
                        $schedule->command('ai-credit:reconcile', [$tenant, '--apply'])->hourly()->withoutOverlapping();
                    }
                }
            });
        }
    }

    protected function bootModule(): void
    {
        $this->app->bind('billing.refund.ai_credit', Services\RetailRefund::class);
        $registry = $this->app->make(AuthorizationCapabilityRegistryContract::class);
        $requirements = $this->app->make(CapabilityRequirementResolverContract::class);
        foreach (['balance', 'redeem', 'ask', 'buy'] as $action) {
            $key = 'common.ai_credit.'.$action;
            $registry->register(new CapabilityDefinition(key: $key, subjectTypes: [ExecutionIdentity::TYPE_USER],
                targetScope: CapabilityDefinition::TARGET_TENANT, admissionPolicy: [ExecutionIdentity::TYPE_USER => ['member']]));
            $requirements->register($key, ExecutionIdentity::TYPE_USER, ['min_level' => ExecutionIdentity::LEVEL_AUTHENTICATED]);
        }
        Event::listen(UserRegistered::class, [WelcomeGrant::class, 'registered']);
        foreach (['view', 'campaign', 'issue', 'refund'] as $action) {
            $key = 'common.ai_credit.'.$action;
            $registry->register(new CapabilityDefinition(key: $key, subjectTypes: [ExecutionIdentity::TYPE_OPERATOR],
                targetScope: CapabilityDefinition::TARGET_TENANT, admissionPolicy: [ExecutionIdentity::TYPE_OPERATOR => ['member']]));
        }
        // 显式注册，供菜单权限守卫静态解析。
        $requirements->register('common.ai_credit.view', ExecutionIdentity::TYPE_OPERATOR, ['permission' => 'ai_credit.view']);
        $requirements->register('common.ai_credit.campaign', ExecutionIdentity::TYPE_OPERATOR, ['permission' => 'ai_credit.campaign']);
        $requirements->register('common.ai_credit.issue', ExecutionIdentity::TYPE_OPERATOR, ['permission' => 'ai_credit.issue']);
        $requirements->register('common.ai_credit.refund', ExecutionIdentity::TYPE_OPERATOR, ['permission' => 'ai_credit.refund']);
        $this->app->make(FulfillmentRegistry::class)->register($this->app->make(RetailHandler::class));
        $this->app->make(CommerceHandlerRegistry::class)->register('ai_supply_pack', SupplyPackHandler::class);
    }
}
