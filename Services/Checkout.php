<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Modules\Billing\Models\PaymentOrder;
use MultiTenantSaas\Modules\Billing\Services\PayService;
use MultiTenantSaas\Modules\Order\Models\Order;
use MultiTenantSaas\Modules\Order\Services\OrderService;
use MultiTenantSaas\Modules\Order\Support\EntityTypes;

final class Checkout
{
    public function __construct(private CreditLedger $ledger, private WelcomeGrant $policy, private PayService $pay, private ManagedInference $inference) {}

    public function available(): bool
    {
        return config('ai-credit.checkout_enabled') && $this->policy->settings()['sales'] &&
            $this->inference->offer() !== null && $this->pay->isConfigured($this->ledger->tenant(), 'wechat');
    }

    public function owned(int $user, ?string $number = null): Builder
    {
        $orders = Order::where('tenant_id', $this->ledger->tenant())->where('user_id', $user)->where('entity_type', EntityTypes::AI_CREDIT_PACK);

        return $number === null ? $orders->where('status', Order::STATUS_PENDING) : $orders->where('order_no', $number);
    }

    public function present(Order $order): array
    {
        return ['order_no' => $order->order_no, 'amount_fen' => (int) $order->total_amount, 'status' => $order->status,
            'can_cancel' => $order->status === Order::STATUS_PENDING && ! PaymentOrder::where('tenant_id', $this->ledger->tenant())->where('order_no', $order->order_no)->exists()];
    }

    public function place(int $user, int $amount, string $request): Order
    {
        abort_unless($this->available(), 409, '暂未开通购买');

        return DB::transaction(function () use ($user, $amount, $request) {
            $this->ledger->lock(null);
            $pending = $this->owned($user)->lockForUpdate()->first();
            if ($pending) {
                abort_if((int) $pending->total_amount !== $amount, 409, '请先处理待支付订单');

                return $pending;
            }

            return app(RetailHandler::class)->place($user, $amount, $request);
        });
    }

    public function process(int $user, string $number, string $action): array
    {
        $tenant = $this->ledger->tenant();

        return Cache::lock('ai-credit-order:' . $tenant . ':' . $number, 90)->block(3, function () use ($user, $number, $tenant, $action) {
            if ($action === 'cancel') {
                return DB::transaction(function () use ($user, $number) {
                    $order = $this->owned($user, $number)->lockForUpdate()->firstOrFail();
                    abort_unless($this->present($order)['can_cancel'], 409, '已发起渠道支付，须等待渠道确认关闭');
                    $this->ledger->finish((int) $order->entity_id, $user, true);
                    $order->update(['status' => Order::STATUS_CANCELLED]);

                    return $this->present($order);
                });
            }
            $order = $this->owned($user, $number)->firstOrFail();
            if ($action === 'status' || $order->status !== Order::STATUS_PENDING) {
                return $this->present($order);
            }
            abort_unless($this->available(), 409, '暂未开通购买');
            abort_if($action === 'wechat_jsapi' && ! $this->pay->isWechatJsapiEnabled($tenant), 409, '未开通微信内支付');
            $result = app(OrderService::class)->initiatePayment($tenant, $number, null, $user, $action);
            abort_if(($result['pay_data']['mode'] ?? null) === 'mock', 503, '渠道不可用');

            return $this->present($order->refresh()) + ['pay_data' => $result['pay_data']];
        });
    }
}
