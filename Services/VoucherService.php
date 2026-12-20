<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditEntry;
use MultiTenantSaas\Modules\Coupon\Models\Coupon;
use MultiTenantSaas\Modules\Coupon\Models\CouponUsage;
use MultiTenantSaas\Modules\Coupon\Services\CouponService;

final class VoucherService
{
    public function __construct(private CreditLedger $ledger, private CouponService $coupons) {}

    public function issue(int $user, int $fen, string $reference, int $expires): Coupon
    {
        return DB::transaction(function () use ($user, $fen, $reference, $expires) {
            $tenant = $this->ledger->tenant();
            $this->ledger->lock(null);
            $this->ledger->lock($user);
            $lot = $this->ledger->reserve($reference, $user, $fen, true, $expires);
            $binding = AiCreditEntry::where('tenant_id', $tenant)->where('kind', 'binding')->where('reference', $reference)->lockForUpdate()->first();
            if ($binding) {
                return Coupon::findOrFail($binding->details['coupon_id']);
            }
            if ($expires <= time() || $lot->state !== 'held') {
                throw new DomainException('无法签发过期额度券');
            }
            // 专用兑换券，通用结算路径不允许抵扣。
            $coupon = $this->coupons->createCoupon(['code' => $this->coupons->generateCode('AIC', 16), 'type' => Coupon::TYPE_EXCHANGE, 'value' => $fen, 'description' => 'AI 额度券', 'currency' => 'CNY', 'max_uses' => 1, 'expires_at' => now()->setTimestamp($expires), 'metadata' => ['tenant_id' => $tenant, 'user_id' => $user, 'purpose' => 'ai_credit', 'entry_id' => $lot->getKey()]]);
            AiCreditEntry::create(['tenant_id' => $tenant, 'user_id' => $user, 'kind' => 'binding', 'reference' => $reference, 'amount_fen' => 0, 'state' => 'active', 'details' => ['coupon_id' => $coupon->getKey(), 'entry_id' => $lot->getKey()]]);

            return $coupon;
        });
    }

    public function redeem(int $user, string $code): AiCreditEntry
    {
        return DB::transaction(function () use ($user, $code) {
            $tenant = $this->ledger->tenant();
            $this->ledger->lock(null);
            $coupon = Coupon::byCode($code)->lockForUpdate()->firstOrFail();
            $meta = $coupon->metadata;
            if (($meta['purpose'] ?? null) !== 'ai_credit' || ($meta['tenant_id'] ?? null) !== $tenant || ($meta['user_id'] ?? null) !== $user) {
                throw new DomainException('无效额度券');
            }
            $lot = AiCreditEntry::where('tenant_id', $tenant)->where('user_id', $user)->where('kind', 'voucher')->whereKey($meta['entry_id'])->lockForUpdate()->firstOrFail();
            $binding = AiCreditEntry::where('tenant_id', $tenant)->where('user_id', $user)->where('kind', 'binding')->where('reference', $lot->reference)->lockForUpdate()->firstOrFail();
            if ($binding->details['coupon_id'] !== $coupon->getKey() || $lot->amount_fen !== $coupon->value) {
                throw new DomainException('券与库存不符');
            }
            if ($lot->state === 'posted') {
                return $lot;
            }
            if (! $coupon->isActive() || ! $coupon->hasStarted() || $coupon->hasExpired() || $coupon->hasReachedMaxUses()) {
                throw new DomainException('额度券已失效');
            }
            $coupon->increment('used_count');
            CouponUsage::create(['tenant_id' => $tenant, 'user_id' => $user, 'coupon_id' => $coupon->getKey(), 'discount_amount' => 0, 'currency' => 'CNY', 'metadata' => ['entry_id' => $lot->getKey()]]);

            return $this->ledger->finish($lot->getKey(), $user);
        });
    }

    public function expire(): int
    {
        $count = 0;
        $expired = AiCreditEntry::where('tenant_id', $this->ledger->tenant())->where('kind', 'voucher')->where('state', 'held')->where('expires_at', '<=', now())->lazyById(100, (new AiCreditEntry)->getKeyName());
        foreach ($expired as $lot) {
            $this->ledger->finish($lot->getKey(), $lot->user_id, true);
            $count++;
        }

        return $count;
    }
}
