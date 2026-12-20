<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Contracts\AuditLoggerContract;
use MultiTenantSaas\Modules\AiCredit\Services\CreditLedger;
use MultiTenantSaas\Modules\AiCredit\Services\OperatingReport;
use MultiTenantSaas\Modules\AiCredit\Services\VoucherService;
use MultiTenantSaas\Modules\AiCredit\Services\WelcomeGrant;
use MultiTenantSaas\Modules\Infrastructure\Models\TenantSetting;
use MultiTenantSaas\Modules\Infrastructure\Services\ModuleManager;

final class OperationsController
{
    public function __construct(private CreditLedger $ledger, private ModuleManager $modules, private AuditLoggerContract $audit) {}

    private function tenant(): int
    {
        $tenant = $this->ledger->tenant();
        abort_unless($this->modules->isEnabledForTenant('ai-credit', $tenant), 403);

        return $tenant;
    }

    public function summary(OperatingReport $report, WelcomeGrant $welcome): JsonResponse
    {
        $this->tenant();

        return response()->json(['success' => true, 'data' => ['policy' => $welcome->settings(), 'report' => $report->summary()]]);
    }

    public function policy(Request $request, WelcomeGrant $welcome): JsonResponse
    {
        $tenant = $this->tenant();
        $data = $request->validate(['enabled' => 'required|boolean', 'gift_fen' => 'required|integer|min:1|max:1000000', 'daily_fen' => 'required|integer|min:0|max:100000000', 'budget_fen' => 'required|integer|min:0|max:100000000', 'sales' => 'required|boolean']);
        $policy = ['enabled' => (bool) $data['enabled'], 'sales' => (bool) $data['sales'], 'gift_fen' => (int) $data['gift_fen'], 'daily_fen' => (int) $data['daily_fen'], 'budget_fen' => (int) $data['budget_fen']];
        abort_if($policy['enabled'] && ($policy['gift_fen'] > $policy['daily_fen'] || $policy['daily_fen'] > $policy['budget_fen']), 422, '须满足单次赠额 ≤ 日限额 ≤ 总预算');
        DB::transaction(function () use ($tenant, $policy, $welcome) {
            $this->ledger->lock(null);
            $before = $welcome->settings();
            TenantSetting::set($tenant, 'ai_credit', 'policy', $policy);
            $this->audit->log('update', 'ai_credit_policy', $tenant, $before, $policy);
        });

        return response()->json(['success' => true, 'data' => $policy]);
    }

    public function issue(Request $request, VoucherService $vouchers): JsonResponse
    {
        $this->tenant();
        $data = $request->validate(['user_id' => 'required|integer|min:1', 'amount_fen' => 'required|integer|min:1|max:1000000', 'request_id' => 'required|uuid', 'expires' => 'required|integer|min:' . (time() + 60) . '|max:' . (time() + 31536000)]);
        $coupon = DB::transaction(function () use ($data, $vouchers) {
            $coupon = $vouchers->issue((int) $data['user_id'], (int) $data['amount_fen'], 'manual:' . $data['request_id'], (int) $data['expires']);
            $this->audit->log('create', 'ai_credit_voucher', $coupon->getKey(), null, ['user_id' => $data['user_id'], 'amount_fen' => $data['amount_fen']]);

            return $coupon;
        });

        return response()->json(['success' => true, 'data' => ['code' => $coupon->code]])->header('Cache-Control', 'private, no-store');
    }
}
