<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Events\UserRegistered;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditEntry;
use MultiTenantSaas\Modules\Auth\Models\User;
use MultiTenantSaas\Modules\Infrastructure\Models\TenantSetting;
use MultiTenantSaas\Modules\Infrastructure\Services\ModuleManager;

final class WelcomeGrant
{
    public function __construct(private CreditLedger $ledger, private VoucherService $vouchers, private ModuleManager $modules) {}

    public function settings(): array
    {
        return array_replace(['enabled' => false, 'gift_fen' => 500, 'budget_fen' => 0, 'daily_fen' => 0, 'sales' => false],
            (array) TenantSetting::get($this->ledger->tenant(), 'ai_credit', 'policy', []));
    }

    public function registered(UserRegistered $event): void
    {
        $tenant = (int) $event->tenantId;
        if ($tenant <= 0) {
            return;
        }
        try {
            TenantContext::runInTenant($tenant, function () use ($tenant, $event) {
                if (! $this->modules->isEnabledForTenant('ai-credit', $tenant)) {
                    return;
                }
                $policy = $this->settings();
                if (! $policy['enabled']) {
                    return;
                }
                $user = (int) $event->user->getKey();
                AiCreditEntry::firstOrCreate(['tenant_id' => $tenant, 'kind' => 'welcome', 'reference' => 'welcome:' . $user],
                    ['user_id' => $user, 'state' => 'pending', 'amount_fen' => $policy['gift_fen'], 'details' => []]);
                $this->activate($event->user);
            });
        } catch (\Throwable $error) {
            // 发券故障不回滚主注册流程，已登记的待发记录可在用户验证后重试。
            Log::warning('AI welcome grant deferred', ['tenant_id' => $tenant, 'user_id' => $event->user->getKey(), 'exception' => $error::class]);
        }
    }

    public function activate(User $user): bool
    {
        if (! $user->email_verified_at && ! $user->phone_verified_at) {
            return false;
        }
        $tenant = $this->ledger->tenant();
        $id = (int) $user->getKey();
        $pending = AiCreditEntry::where('tenant_id', $tenant)->where('kind', 'welcome')->where('user_id', $id)->where('state', 'pending');
        if (! $pending->exists()) {
            return false;
        }

        return DB::transaction(function () use ($tenant, $id, $pending) {
            $stock = $this->ledger->lock(null);
            $entry = $pending->lockForUpdate()->first();
            if (! $entry) {
                return false;
            }
            $policy = $this->settings();
            $fen = $entry->amount_fen;
            if (! $policy['enabled'] || $stock->balance < $fen) {
                return false;
            }
            $granted = AiCreditEntry::where('tenant_id', $tenant)->where('kind', 'welcome')->where('state', 'posted');
            if ((clone $granted)->sum('amount_fen') + $fen > $policy['budget_fen'] ||
                $granted->where('updated_at', '>=', now()->startOfDay())->sum('amount_fen') + $fen > $policy['daily_fen']) {
                return false;
            }
            $coupon = $this->vouchers->issue($id, $fen, $entry->reference, now()->addDay()->getTimestamp());
            $this->vouchers->redeem($id, $coupon->code);
            $entry->update(['state' => 'posted', 'details' => ['coupon_id' => $coupon->getKey()]]);

            return true;
        });
    }
}
