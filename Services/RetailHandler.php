<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditEntry;
use MultiTenantSaas\Modules\Order\Contracts\OrderFulfillmentHandlerContract;
use MultiTenantSaas\Modules\Order\Models\Order;
use MultiTenantSaas\Modules\Order\Services\OrderService;
use MultiTenantSaas\Modules\Order\Support\EntityTypes;

final class RetailHandler implements OrderFulfillmentHandlerContract
{
    public function __construct(private CreditLedger $ledger) {}

    public function entityType(): string
    {
        return EntityTypes::AI_CREDIT_PACK;
    }

    public function place(int $user, int $fen, string $clientId): Order
    {
        return DB::transaction(function () use ($user, $fen, $clientId) {
            $tenant = $this->ledger->tenant();
            $hold = $this->ledger->reserve("web:$user:$clientId", $user, $fen);
            $existing = Order::where('tenant_id', $tenant)->where('user_id', $user)->where('entity_type', $this->entityType())->where('entity_id', (string) $hold->getKey())->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            if ($hold->state !== 'held') {
                throw new DomainException('库存锁已关闭');
            }
            $order = app(OrderService::class)->createOrder($tenant, $user, [
                'order_type' => $this->entityType(), 'entity_type' => $this->entityType(), 'entity_id' => (string) $hold->getKey(),
                'pay_method' => Order::PAY_CASH, 'items' => [['item_name' => 'AI 额度充值', 'unit_price' => $fen, 'quantity' => 1]],
            ]);
            if ((int) $order->total_amount !== $fen) {
                throw new DomainException('实付价格与面值不一致');
            }
            $hold->update(['details' => $hold->details + ['order_no' => $order->order_no]]);

            return $order;
        });
    }

    public function fulfill(Order $order, mixed $item): void
    {
        $tenant = $this->ledger->tenant();
        $hold = AiCreditEntry::where('tenant_id', $tenant)->where('kind', 'sale')->where('user_id', $order->user_id)->whereKey($order->entity_id)->firstOrFail();
        if ((int) $order->tenant_id !== $tenant || $order->pay_method !== Order::PAY_CASH || ($hold->details['order_no'] ?? null) !== $order->order_no || $hold->amount_fen !== (int) $order->total_amount) {
            throw new DomainException('充值订单与额度预占不符');
        }
        $this->ledger->finish($hold->getKey(), (int) $order->user_id);
    }

    public function revoke(Order $order, mixed $item): void
    {
        throw new DomainException('请按 AI 额度批次退还未消费余额');
    }
}
