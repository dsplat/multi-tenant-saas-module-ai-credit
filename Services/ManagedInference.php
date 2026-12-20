<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Context\ActorContext;
use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\Ai\Services\Agent\AiPricing;
use MultiTenantSaas\Modules\Ai\Services\Ai\ContentGuardService;
use MultiTenantSaas\Modules\Ai\Services\AiUsageReservationService;
use MultiTenantSaas\Modules\Ai\Services\StreamUsageSettlementService;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditEntry;
use MultiTenantSaas\Modules\Infrastructure\Models\SystemSetting;
use MultiTenantSaas\Modules\UserAi\Services\OutboundContentGuard;

final class ManagedInference
{
    public function __construct(private CreditLedger $ledger, private PersonalBilling $billing, private ManagedGateway $gateway,
        private AiUsageReservationService $reservations, private StreamUsageSettlementService $settlement) {}

    public function minimumRates(): ?array
    {
        $model = (string) config('ai-credit.model');
        if (! $model || ! AiPricing::hasModelPricing($model)) {
            return null;
        }
        $costIn = AiPricing::costMicro($model, 1000000, 0);
        $costOut = AiPricing::costMicro($model, 0, 1000000);
        if (min($costIn, $costOut) <= 0) {
            return null;
        }

        // 供应成本来自 L1，按 85% 成本占比向上取整至每百万 token 整数分。
        $rates = ['input' => intdiv($costIn + 8499, 8500), 'output' => intdiv($costOut + 8499, 8500)];
        $cached = AiPricing::cachedInputRate($model);
        if ($cached !== null) {
            $rates['cached_input'] = intdiv(AiPricing::costMicroFromRates($cached, 0, 1000000, 0) + 8499, 8500);
        }

        return max($rates) > 100000000 ? null : $rates;
    }

    public function offer(): ?array
    {
        $model = (string) config('ai-credit.model');
        $rates = $this->minimumRates();
        if (! $rates || ! $this->gateway->configured()) {
            return null;
        }
        $policy = SystemSetting::get('ai_credit', 'pricing', []);
        if ($policy && ($policy['model'] ?? null) !== $model) {
            return null;
        }
        if (($policy['model'] ?? null) === $model) {
            if (! ($policy['enabled'] ?? false)) {
                return null;
            }
            foreach (['input', 'output'] as $key) {
                if (! is_int($policy[$key] ?? null) || $policy[$key] < $rates[$key] || $policy[$key] > 100000000) {
                    return null;
                }
                $rates[$key] = $policy[$key];
            }
        }
        $offer = ['model' => $model, 'max_output' => max(1, min(4096, (int) config('ai-credit.max_output')))] + $rates;

        return $offer + ['version' => hash('sha256', json_encode($offer, JSON_THROW_ON_ERROR))];
    }

    public function ask(int $user, string $question, string $clientId, string $version): array
    {
        $tenant = $this->ledger->tenant();
        if ((int) ActorContext::getId() !== $user || $user <= 0) {
            abort(403);
        }
        $offer = $this->offer();
        abort_unless($offer && hash_equals($offer['version'], $version), 409, '服务或价格已变更，请刷新确认');
        abort_unless(app(ContentGuardService::class)->check($question)['allowed'], 422, '请调整提问内容');
        $model = $offer['model'];
        $id = hash('sha256', "ai-credit:$tenant:$user:$clientId");
        $bound = strlen($question) + max(1024, (int) config('ai.usage_reservation.input_overhead_tokens', 1024));
        $limit = $offer['max_output'];
        $price = new UsagePrice($offer['input'], $offer['output'], $offer['cached_input'] ?? null);
        try {
            $entry = DB::transaction(function () use ($user, $id, $model, $price, $bound, $limit) {
                $this->reservations->reserve($id, 'ai-credit', $model, $bound, $limit, true, true);

                return $this->billing->reserve($user, $id, $model, $price, $bound, $limit);
            });
        } catch (DomainException|UniqueConstraintViolationException) {
            abort(409, '请求重复或当前可用额度不足，请刷新核对');
        }

        $dispatched = false;
        try {
            $answer = $this->gateway->complete($user, $id, $model, $question, $limit,
                static function (bool $sent) use (&$dispatched) {
                    $dispatched = $sent;
                });
            $entry = $this->settle($entry, $answer['input'], $answer['output'], $answer['cached']);
        } catch (\Throwable) {
            DB::transaction(function () use ($id, $model, $user, $entry, $dispatched) {
                $this->reservations->terminal($id, 'ai-credit', $model, $dispatched);
                $this->billing->resolve($user, $entry->getKey(), $dispatched ? 'unknown' : 'released');
            });
            abort(502, $dispatched ? '用量待核对，请勿重复发送' : '未产生用量，请稍后重试');
        }
        $text = $answer['text'];
        $allowed = is_string($text) && $text !== '' && app(OutboundContentGuard::class)->check($text)['allowed'];

        return ['answer' => $allowed ? $text : '本次回答暂不可显示。', 'charged_fen' => $entry->details['charged_fen'], 'request_id' => $id];
    }

    public function settle(AiCreditEntry $entry, mixed $input, mixed $output, mixed $cached = null): AiCreditEntry
    {
        $tenant = $this->ledger->tenant();
        $meta = $entry->details;
        // 有缓存折扣时，缺失命中量不能按全价扣费。
        if ($cached === null && ! isset($meta['cached_input_rate'])) {
            $cached = 0;
        }
        if (! is_int($cached) || $cached < 0 || ! is_int($input) || $cached > $input || (int) $entry->tenant_id !== $tenant || $entry->kind !== 'usage' || ! is_int($output) || $input < 1 || $output < 0 || $input > $meta['inputBound'] || $output > $meta['outputBound']) {
            throw new DomainException('用量待核对');
        }

        return DB::transaction(function () use ($tenant, $entry, $meta, $input, $output, $cached) {
            $result = $this->settlement->settleStreamUsage($entry->reference, 'ai-credit', $tenant, $entry->user_id, $meta['model'], $input, $output, ['source' => 'ai-credit', 'cached_input_tokens' => $cached], true, $cached);
            if (! in_array($result['status'], ['settled', 'already_settled'], true)) {
                throw new DomainException('用量不一致');
            }

            return $this->billing->resolve($entry->user_id, $entry->getKey(), 'posted', $input, $output, $cached);
        });
    }
}
