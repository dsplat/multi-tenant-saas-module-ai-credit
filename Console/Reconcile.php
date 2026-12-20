<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Modules\AiCredit\Services\Checkout;
use MultiTenantSaas\Modules\AiCredit\Services\OperatingReport;
use MultiTenantSaas\Modules\AiCredit\Services\RetailRefund;
use MultiTenantSaas\Modules\AiCredit\Services\VoucherService;
use MultiTenantSaas\Modules\Billing\Models\PaymentOrder;
use MultiTenantSaas\Modules\Infrastructure\Models\Tenant;
use MultiTenantSaas\Modules\Order\Models\Order;
use MultiTenantSaas\Modules\Order\Services\OrderService;
use MultiTenantSaas\Modules\Order\Support\EntityTypes;

final class Reconcile extends Command
{
    protected $signature = 'ai-credit:reconcile {tenant : 已授权的租户 ID} {--apply : 释放过期锁、补履约并查询在途退款}';

    protected $description = '逐租户核对 AI 额度库存及未决交易';

    public function handle(): int
    {
        $tenant = filter_var($this->argument('tenant'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $tenant || ! Tenant::whereKey($tenant)->exists()) {
            return self::INVALID;
        }

        return TenantContext::runInTenant((string) $tenant, function () use ($tenant) {
            $counts = ['tenant_id' => $tenant, 'recovered' => 0, 'expired' => 0, 'cancelled' => 0, 'unresolved_payments' => 0, 'errors' => 0];
            if ($this->option('apply')) {
                $counts['expired'] = app(VoucherService::class)->expire();
            }
            $orders = Order::where('tenant_id', $tenant)->where('entity_type', EntityTypes::AI_CREDIT_PACK)
                ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PAID])->where('created_at', '<=', now()->subMinutes(30))
                ->lazyById(100, (new Order)->getKeyName());
            foreach ($orders as $order) {
                try {
                    $payment = PaymentOrder::where('tenant_id', $tenant)->where('order_no', $order->order_no)->first();
                    if ($order->status === Order::STATUS_PENDING) {
                        if ($this->option('apply') && $payment?->status === 'paid' && $payment->transaction_id
                            && app(OrderService::class)->confirmPayment(
                                $order->order_no, $payment->transaction_id, $tenant, $payment->amount
                            ) && $order->refresh()->isPaid()) {
                            $counts['recovered']++;
                        } elseif ($payment) {
                            $counts['unresolved_payments']++;
                        } elseif ($this->option('apply')) {
                            app(Checkout::class)->process((int) $order->user_id, $order->order_no, 'cancel');
                            $counts['cancelled']++;
                        }
                    } elseif (! $payment || (int) $payment->getKey() !== (int) $order->payment_order_id || (int) $order->total_amount !== $payment->amount || ! in_array($payment->status, ['paid', 'refunding'], true)) {
                        $counts['unresolved_payments']++;
                    } elseif ($this->option('apply') && $payment?->status === 'refunding' && ($payment->extra['refund_handler'] ?? null) === 'ai_credit') {
                        app(RetailRefund::class)->query($payment);
                    }
                } catch (\Throwable $e) {
                    $counts['errors']++;
                    Log::warning('AI 额度订单核对失败', ['tenant_id' => $tenant, 'order_no' => $order->order_no, 'error_type' => $e::class]);
                }
            }
            $report = $counts + app(OperatingReport::class)->summary();
            $this->line(json_encode($report, JSON_THROW_ON_ERROR));
            if ($report['errors'] || $report['balance_gap_fen'] || $report['unbalanced_fen'] || $report['unknown_requests'] || $report['pending_refunds'] || $report['unresolved_payments']) {
                Log::warning('AI 额度对账存在未决项', $report);

                return self::FAILURE;
            }

            return self::SUCCESS;
        });
    }
}
