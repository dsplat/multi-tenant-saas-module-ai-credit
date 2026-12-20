<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Http\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MultiTenantSaas\Context\ActorContext;
use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditEntry;
use MultiTenantSaas\Modules\AiCredit\Services\Checkout;
use MultiTenantSaas\Modules\AiCredit\Services\CreditLedger;
use MultiTenantSaas\Modules\AiCredit\Services\ManagedInference;
use MultiTenantSaas\Modules\AiCredit\Services\PersonalBilling;
use MultiTenantSaas\Modules\AiCredit\Services\RetailRefund;
use MultiTenantSaas\Modules\AiCredit\Services\VoucherService;
use MultiTenantSaas\Modules\AiCredit\Services\WelcomeGrant;
use MultiTenantSaas\Modules\Infrastructure\Services\ModuleManager;

final class AccountController
{
    public function __construct(private CreditLedger $ledger, private ModuleManager $modules) {}

    private function owner(Request $request): int
    {
        $user = (int) ActorContext::getId();
        abort_unless($user > 0 && (int) $request->user()?->getKey() === $user && $this->modules->isEnabledForTenant('ai-credit', $this->ledger->tenant()), 403);

        return $user;
    }

    public function ask(Request $request, ManagedInference $inference): JsonResponse
    {
        $user = $this->owner($request);
        $data = $request->validate(['question' => 'required|string|max:12000', 'request_id' => 'required|uuid', 'version' => 'required|string|size:64']);

        return response()->json(['success' => true, 'data' => $inference->ask($user, $data['question'], $data['request_id'], $data['version'])])->header('Cache-Control', 'private, no-store');
    }

    public function place(Request $request, Checkout $checkout): JsonResponse
    {
        $user = $this->owner($request);
        $data = $request->validate(['amount_fen' => 'required|integer|in:100,300,500', 'request_id' => 'required|uuid']);

        return response()->json(['success' => true, 'data' => $checkout->present($checkout->place($user, (int) $data['amount_fen'], $data['request_id']))]);
    }

    public function order(Request $request, Checkout $checkout, string $number): JsonResponse
    {
        $user = $this->owner($request);
        $data = $request->validate(['action' => 'required|in:wechat_h5,wechat_jsapi,status,cancel,refund,refund_status', 'amount_fen' => 'required_if:action,refund,refund_status|integer|min:1|max:500']);
        if (in_array($data['action'], ['refund', 'refund_status'], true)) {
            $result = app(RetailRefund::class)->request($user, $number, (int) $data['amount_fen'], $data['action'] === 'refund_status');

            return response()->json(['success' => true, 'data' => ['status' => $result['status']]]);
        }

        return response()->json(['success' => true, 'data' => $checkout->process($user, $number, $data['action'])])->header('Cache-Control', 'private, no-store');
    }

    public function activate(Request $request, WelcomeGrant $welcome): JsonResponse
    {
        $this->owner($request);

        return response()->json(['success' => true, 'data' => ['granted' => $welcome->activate($request->user())]]);
    }

    public function show(Request $request, PersonalBilling $billing, Checkout $checkout): JsonResponse
    {
        $user = $this->owner($request);
        $request->validate(['cursor' => 'sometimes|string|max:512']);
        $entries = AiCreditEntry::where('tenant_id', $this->ledger->tenant())->where('user_id', $user)
            ->whereIn('kind', ['usage', 'refund', 'sale', 'voucher'])
            ->whereNotIn('state', ['released'])
            ->orderByDesc('created_at')->orderByDesc((new AiCreditEntry)->getKeyName())->cursorPaginate(20);
        $pending = $checkout->owned($user)->first();
        $next = $entries->nextCursor()?->encode();
        $rows = $entries->getCollection()->map(static function (AiCreditEntry $entry) {
            $details = $entry->details;

            return ['id' => (string) $entry->getKey(), 'kind' => $entry->kind, 'state' => $entry->state,
                'fen' => $entry->kind === 'usage' && $entry->state === 'posted' ? $details['charged_fen'] : $entry->amount_fen,
                'model' => $details['model'] ?? null, 'created_at' => $entry->created_at->toIso8601String(),
                'order_no' => $entry->kind === 'sale' ? ($details['order_no'] ?? null) : null, 'remaining_fen' => $entry->remaining_fen];
        });

        return response()->json(['success' => true, 'data' => $billing->balance($user) + ['items' => $rows, 'next' => $next, 'sales' => $checkout->available(), 'pending_order' => $pending ? $checkout->present($pending) : null, 'offer' => app(ManagedInference::class)->offer(), 'pending_welcome' => AiCreditEntry::where('tenant_id', $this->ledger->tenant())->where('user_id', $user)->where('kind', 'welcome')->where('state', 'pending')->exists()]])->header('Cache-Control', 'private, no-store');
    }

    public function redeem(Request $request, VoucherService $vouchers): JsonResponse
    {
        $user = $this->owner($request);
        $data = $request->validate(['code' => 'required|string|max:64']);
        try {
            $lot = $vouchers->redeem($user, strtoupper(trim($data['code'])));
        } catch (DomainException|ModelNotFoundException) {
            return response()->json(['success' => false, 'message' => '兑换码无效、已过期或不属于当前账户'], 422);
        }

        return response()->json(['success' => true, 'data' => ['id' => (string) $lot->getKey(), 'amount_fen' => $lot->amount_fen]]);
    }
}
