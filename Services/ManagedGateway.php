<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditCredential;
use MultiTenantSaas\Modules\ApiToken\Contracts\GatewayContext;
use MultiTenantSaas\Modules\ApiToken\Drivers\LlmProxyDriver;

final class ManagedGateway
{
    public function __construct(private LlmProxyDriver $driver, private CreditLedger $ledger) {}

    public function configured(): bool
    {
        $url = (string) config('ai-credit.gateway_url');

        return preg_match('~^https://[a-z0-9.-]+(:[0-9]+)?(/[a-z0-9_./-]*)?$~iD', $url) === 1
            && trim((string) config('ai-credit.admin_token')) !== '';
    }

    public function inspectPlatform(string $model): array
    {
        // 平台管理接口只校验访问权限，不建立租户或读取本地用户。
        $context = $this->context(null);

        return [
            'users_readable' => $this->driver->test($context)['ok'] === true,
            'model_mapped' => in_array($model, $this->driver->listModels($context), true),
        ];
    }

    private function context(?int $tenant): GatewayContext
    {
        if (! $this->configured()) {
            throw new DomainException('未配置托管网关');
        }

        return new GatewayContext($tenant, null, 'llmproxy', rtrim(config('ai-credit.gateway_url'), '/'),
            ['admin_token' => config('ai-credit.admin_token')], ['follow_redirects' => false]);
    }

    private function credential(GatewayContext $context, int $user, #[\SensitiveParameter] ?string $invalid = null): AiCreditCredential
    {
        $scope = ['tenant_id' => $context->tenantId, 'user_id' => $user, 'gateway' => hash('sha256', $context->baseUrl)];

        return Cache::lock('ai-credit-key:' . implode(':', $scope), 60)->block(5, function () use ($context, $scope, $invalid) {
            $local = AiCreditCredential::where($scope)->first();
            if ($local) {
                if ($invalid !== null && hash_equals($local->secret, $invalid)) {
                    $next = $this->driver->rotateKey($context, $local->username, 'default');
                    $local->update(['secret' => $next['secret']]);
                }

                return $local;
            }
            if ($invalid !== null) {
                throw new DomainException('托管凭据已变更');
            }
            $name = 'ac_' . bin2hex(random_bytes(20));
            $result = $this->driver->createUser($context, $name);
            if (empty($result['secret'])) {
                throw new DomainException('未取得独立凭据');
            }

            return AiCreditCredential::create($scope + ['username' => $name, 'secret' => $result['secret']]);
        });
    }

    public function complete(int $user, string $id, string $model, string $question, int $maxOutput, callable $dispatched): array
    {
        $context = $this->context($this->ledger->tenant());
        $key = $this->credential($context, $user);
        $request = Http::withoutRedirecting()->acceptJson()->timeout(60)->withToken($key->secret)->withHeaders(['X-Request-ID' => $id]);
        $dispatched(true);
        $response = $request->post($context->baseUrl . '/v1/chat/completions', [
            'model' => $model, 'max_tokens' => $maxOutput, 'stream' => false, 'n' => 1,
            'messages' => [['role' => 'user', 'content' => $question]],
        ]);
        if ($response->status() === 401) {
            $dispatched(false);
            if ($response->json('error.code') === 'invalid_api_key') {
                $this->credential($context, $user, $key->secret);
            }
            throw new DomainException('网关认证失败');
        }
        if (! $response->successful() || $response->json('model') !== $model) {
            throw new DomainException('推理结果待核对');
        }

        return ['text' => $response->json('choices.0.message.content'), 'input' => $response->json('usage.prompt_tokens'), 'output' => $response->json('usage.completion_tokens'), 'cached' => $response->json('usage.prompt_tokens_details.cached_tokens')];
    }
}
