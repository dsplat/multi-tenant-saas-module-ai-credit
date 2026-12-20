<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Contracts\AuditLoggerContract;
use MultiTenantSaas\Http\Controllers\BaseController;
use MultiTenantSaas\Http\Controllers\Concerns\AuthorizesTenantAccess;
use MultiTenantSaas\Modules\AiCredit\Services\ManagedInference;
use MultiTenantSaas\Modules\Infrastructure\Models\SystemSetting;

final class PlatformController extends BaseController
{
    use AuthorizesTenantAccess;

    public function show(Request $request, ManagedInference $inference): JsonResponse
    {
        $this->ensureSuperAdmin($request);
        // 独立授权的平台全域汇总，只读采购总额和托管模型成本，不返回用户明细。
        $face = (int) DB::table('ai_credit_entries')->where('kind', 'purchase')->where('state', 'posted')->sum('amount_fen');
        $cost = (int) DB::table('ai_usage_reservations')->where('usage_kind', 'ai-credit')->where('state', 'settled')->sum('actual_cost_micro');
        $model = (string) config('ai-credit.model');
        $policy = SystemSetting::get('ai_credit', 'pricing', []);
        $minimum = $inference->minimumRates();

        return response()->json(['success' => true, 'data' => [
            'model' => $model, 'minimum' => $minimum, 'active' => $inference->offer() !== null,
            'pricing' => ($policy['model'] ?? null) === $model ? $policy : ['model' => $model, 'enabled' => ! $policy] + ($minimum ?? []),
            'face_fen' => $face, 'wholesale_fen' => intdiv($face, 10) * 9, 'target_margin_fen' => intdiv($face, 20),
            'cost_fen' => intdiv($cost, 10000),
        ]]);
    }

    public function pricing(Request $request, ManagedInference $inference, AuditLoggerContract $audit): JsonResponse
    {
        $this->ensureSuperAdmin($request);
        $minimum = $inference->minimumRates();
        abort_unless($minimum, 409, '模型缺少成本价');
        $data = $request->validate(['model' => 'required|string', 'enabled' => 'required|boolean',
            'input' => 'required|integer|min:' . $minimum['input'] . '|max:100000000',
            'output' => 'required|integer|min:' . $minimum['output'] . '|max:100000000']);
        abort_unless($data['model'] === config('ai-credit.model'), 409, '模型已变更，请刷新');
        $policy = ['model' => $data['model'], 'enabled' => (bool) $data['enabled'], 'input' => (int) $data['input'], 'output' => (int) $data['output']];
        DB::transaction(function () use ($policy, $audit) {
            $before = SystemSetting::get('ai_credit', 'pricing', []);
            SystemSetting::set('ai_credit', 'pricing', $policy);
            $audit->log('update', 'ai_credit_pricing', null, $before, $policy);
        });

        return response()->json(['success' => true, 'data' => $policy]);
    }
}
