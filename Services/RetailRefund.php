<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditEntry;
use MultiTenantSaas\Modules\Billing\Models\FinancialRecord;
use MultiTenantSaas\Modules\Billing\Models\PaymentOrder;
use MultiTenantSaas\Modules\Billing\Services\PayService;
use MultiTenantSaas\Modules\Billing\Services\RefundService;
use MultiTenantSaas\Modules\Infrastructure\Models\TenantSetting;
use MultiTenantSaas\Modules\Order\Models\Order;

final class RetailRefund
{
    public function __construct(private CreditLedger $ledger, private PersonalBilling $billing, private Checkout $checkout) {}

    public function request(int $user, string $number, int $expected, bool $queryOnly = false): array
    {
        $tenant = $this->ledger->tenant();
        $url = (string) TenantSetting::get($tenant, 'payment', 'wechat_notify_url', '');
        if (! preg_match('~^(https://[a-z0-9.-]+(?::[0-9]+)?)/~i', $url, $origin)) {
            throw new DomainException('退款通知地址未配置');
        }
        [$payment,$submit] = DB::transaction(function () use ($tenant, $user, $number, $expected, $queryOnly) {
            $order = $this->checkout->owned($user, $number)->firstOrFail();
            $payment = PaymentOrder::where('tenant_id', $tenant)->whereKey($order->payment_order_id)->where('order_no', $number)->where('driver', 'wechat')->lockForUpdate()->firstOrFail();
            $extra = $payment->extra ?? [];
            if (! $payment->transaction_id || $payment->amount !== (int) $order->total_amount || ! $order->isPaid()) {
                throw new DomainException('支付凭证不符');
            }
            if ($payment->status === 'refunding' && ($extra['refund_handler'] ?? null) === 'ai_credit') {
                return [$payment, false];
            }
            if ($queryOnly || $payment->status !== 'paid') {
                throw new DomainException('此单不可退');
            }
            $no = 'ACR' . bin2hex(random_bytes(14));
            $refund = $this->billing->freezeRefund($user, (int) $order->entity_id, $no);
            if ($refund->amount_fen !== $expected) {
                throw new DomainException('可退余额已变动，请刷新');
            }
            $payment->update(['status' => 'refunding', 'extra' => array_merge($extra, [
                'refund_no' => $no, 'refund_amount' => $expected, 'refund_handler' => 'ai_credit', 'refund_entry' => (string) $refund->getKey(),
            ])]);
            FinancialRecord::create(['tenant_id' => $tenant, 'type' => 'refund', 'amount' => $expected, 'status' => 'pending',
                'payment_order_no' => $number, 'metadata' => ['refund_no' => $no, 'driver' => 'wechat']]);

            return [$payment, true];
        });
        if (! $submit) {
            return $this->query($payment);
        }
        $extra = $payment->extra;
        try {
            $pay = app(PayService::class)->createPayInstancePublic($tenant, 'wechat');
            $args = ['out_refund_no' => $extra['refund_no']];
            $result = $pay->refund($args + [
                'out_trade_no' => $extra['gateway_out_trade_no'] ?? $number,
                'notify_url' => $origin[1] . '/api/v1/pay/wechat/refund-notify/' . $tenant,
                'amount' => ['refund' => $extra['refund_amount'], 'total' => $payment->amount, 'currency' => 'CNY'],
            ]);
            $payload = $result->toArray();
        } catch (\Exception) {
            return ['status' => 'refunding'];
        }

        return app(RefundService::class)->settleVerifiedRefund($number, 'wechat', $payload);
    }

    public function query(PaymentOrder $payment): array
    {
        $tenant = $this->ledger->tenant();
        if ($payment->tenant_id !== $tenant || $payment->driver !== 'wechat' || $payment->status !== 'refunding'
            || ($payment->extra['refund_handler'] ?? null) !== 'ai_credit') {
            throw new DomainException('无可查询的退款');
        }
        $pay = app(PayService::class)->createPayInstancePublic($tenant, 'wechat');
        $payload = $pay->query(['out_refund_no' => $payment->extra['refund_no'], '_action' => 'refund'])->toArray();

        return app(RefundService::class)->settleVerifiedRefund($payment->order_no, 'wechat', $payload);
    }

    public function settle(PaymentOrder $payment, int $fen, bool $success): void
    {
        $extra = $payment->extra;
        $refund = AiCreditEntry::where('tenant_id', $this->ledger->tenant())->whereKey($extra['refund_entry'])
            ->where('kind', 'refund')->where('reference', $extra['refund_no'])->firstOrFail();
        $order = $this->checkout->owned($refund->user_id, $payment->order_no)->where('payment_order_id', $payment->getKey())
            ->where('entity_id', $refund->details['sale_id'])->where('status', Order::STATUS_PAID)->lockForUpdate()->firstOrFail();
        $this->billing->confirmRefund($refund->user_id, $refund->getKey(), $fen, $success);
        if ($success) {
            $order->update(['status' => Order::STATUS_REFUNDED]);
        }
    }
}
