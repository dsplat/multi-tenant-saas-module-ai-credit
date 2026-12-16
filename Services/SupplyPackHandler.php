<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\Commerce\Contracts\CommerceFulfillmentHandler;
use MultiTenantSaas\Modules\Commerce\Contracts\ValidatesCommercePurchase;
use MultiTenantSaas\Modules\Commerce\Models\CommerceOrder;
use MultiTenantSaas\Modules\Commerce\Models\CommerceOrderItem;
use MultiTenantSaas\Modules\Commerce\Models\CommerceSku;
use MultiTenantSaas\Modules\Infrastructure\Services\ModuleManager;

final class SupplyPackHandler implements CommerceFulfillmentHandler, ValidatesCommercePurchase
{
    public function __construct(private CreditLedger $ledger, private ModuleManager $modules) {}

    public function assertPurchasable(CommerceSku $sku, int $quantity): void
    {
        if (! $this->modules->isEnabledForTenant('ai-credit', $this->ledger->tenant())) {
            throw new DomainException('当前租户未开通 AI 额度');
        }
        $this->validatePrice($sku->payload ?? [], (int) $sku->price, $quantity);
    }

    private function validatePrice(array $payload, int $unit, int $qty): int
    {
        $face = $payload['face_fen'] ?? null;
        if (! is_int($face) || $face < 10 || $face % 10 !== 0 || $qty < 1 || $face > intdiv(100000000, $qty) || intdiv($face, 10) * 9 !== $unit) {
            throw new DomainException('AI 额度面值或九折采购价错误');
        }

        return $face * $qty;
    }

    public function fulfill(CommerceOrderItem $item): void
    {
        $order = $item->order;
        if (! $order || (int) $order->tenant_id !== $this->ledger->tenant() || ! in_array($order->status, [CommerceOrder::STATUS_PAID, CommerceOrder::STATUS_PARTIAL_FAILED, CommerceOrder::STATUS_FULFILLED], true)) {
            throw new DomainException('采购订单未支付或归属不符');
        }
        $face = $this->validatePrice($item->payload_snapshot ?? [], $item->unit_price, $item->qty);
        $this->ledger->purchase('commerce:' . $item->getKey(), $face, $item->unit_price * $item->qty);
    }

    public function revoke(CommerceOrderItem $item): void
    {
        throw new DomainException('已入库 AI 额度不支持自助退货');
    }
}
