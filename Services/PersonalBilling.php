<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditEntry;
use MultiTenantSaas\Modules\Billing\Models\CreditAccount;

final class PersonalBilling
{
    public function __construct(private CreditLedger $ledger) {}

    private function entries(int $user): Builder
    {
        return AiCreditEntry::where('tenant_id', $this->ledger->tenant())->where('user_id', $user);
    }

    private function held(int $user): int
    {
        // 锁定读，避免外层事务中已有的 REPEATABLE READ 快照。
        return $this->entries($user)->where('kind', 'usage')->whereIn('state', ['held', 'unknown'])->lockForUpdate()->get()->sum('amount_fen');
    }

    public function balance(int $user): array
    {
        return DB::transaction(function () use ($user) {
            $account = $this->ledger->lock($user);
            $held = $this->held($user);

            return ['paid_fen' => $account->recharge_balance, 'gift_fen' => $account->gift_balance, 'held_fen' => $held, 'available_fen' => $account->balance - $held];
        });
    }

    public function reserve(int $user, string $reference, string $model, UsagePrice $price, int $inputBound, int $outputBound): AiCreditEntry
    {
        if (! preg_match('/^[a-zA-Z0-9_.:-]{1,100}$/D', $reference) || $model === '' || $outputBound <= 0) {
            throw new DomainException('无效请求');
        }

        return DB::transaction(function () use ($user, $reference, $model, $price, $inputBound, $outputBound) {
            $account = $this->ledger->lock($user);
            $amount = $price->hold($inputBound, $outputBound);
            if ($amount > $account->balance - $this->held($user)) {
                throw new DomainException('个人 AI 额度不足');
            }

            // 请求标识只能取得一次推理资格。重复请求由唯一键拒绝，不再次调用上游。
            return AiCreditEntry::create(['tenant_id' => $this->ledger->tenant(), 'user_id' => $user, 'kind' => 'usage', 'reference' => $reference, 'amount_fen' => $amount, 'state' => 'held', 'details' => compact('model', 'inputBound', 'outputBound') + ['input_rate' => $price->input, 'output_rate' => $price->output, 'cached_input_rate' => $price->cachedInput]]);
        });
    }

    public function resolve(int $user, int $id, string $outcome, ?int $input = null, ?int $output = null, int $cachedTokens = 0): AiCreditEntry
    {
        if (! in_array($outcome, ['posted', 'released', 'unknown'], true)) {
            throw new DomainException('未知结算结果');
        }

        return DB::transaction(function () use ($user, $id, $outcome, $input, $output, $cachedTokens) {
            $account = $this->ledger->lock($user);
            $request = $this->entries($user)->whereKey($id)->where('kind', 'usage')->lockForUpdate()->firstOrFail();
            $info = $request->details;
            if (! in_array($request->state, ['held', 'unknown'], true)) {
                if ($request->state !== $outcome || ($outcome === 'posted' && ($info['input'] !== $input || $info['output'] !== $output || ($info['cached_tokens'] ?? 0) !== $cachedTokens))) {
                    throw new DomainException('结算冲突');
                }

                return $request;
            }
            if ($outcome === 'posted') {
                if ($cachedTokens < 0 || $cachedTokens > $input || $input === null || $output === null || $input < 0 || $output < 0 || $input > $info['inputBound'] || $output > $info['outputBound']) {
                    $request->update(['state' => 'unknown']);

                    return $request;
                }
                $meter = $this->entries($user)->where('kind', 'meter')->lockForUpdate()->first();
                $price = new UsagePrice($info['input_rate'], $info['output_rate'], $info['cached_input_rate'] ?? null);
                $charge = $price->charge($input, $output, $meter?->details['carry'] ?? 0, $cachedTokens);
                $meter ??= new AiCreditEntry(['tenant_id' => $this->ledger->tenant(), 'user_id' => $user, 'kind' => 'meter', 'reference' => 'user:' . $user, 'state' => 'active', 'amount_fen' => 0]);
                $meter->details = ['carry' => $charge['remainder']];
                $meter->save();
                $request->details = $info + compact('input', 'output') + ['cached_tokens' => $cachedTokens, 'charged_fen' => $charge['fen']];
                if ($charge['fen'] > 0) {
                    $this->consume($account, $request, $charge['fen']);
                }
            }
            $request->state = $outcome;
            $request->save();

            return $request;
        });
    }

    private function consume(CreditAccount $account, AiCreditEntry $request, int $fen): void
    {
        $left = $fen;
        $gift = 0;
        foreach (['voucher', 'sale'] as $kind) {
            $lots = $this->entries($request->user_id)->where('kind', $kind)->where('state', 'posted')->where('remaining_fen', '>', 0)->orderBy('created_at')->orderBy((new AiCreditEntry)->getKeyName())->lockForUpdate()->get();
            foreach ($lots as $lot) {
                $used = min($left, $lot->remaining_fen);
                $lot->decrement('remaining_fen', $used);
                if ($kind === 'voucher') {
                    $gift += $used;
                }
                $left -= $used;
                if (! $left) {
                    break 2;
                }
            }
        }
        if ($left) {
            throw new DomainException('额度批次与账户不一致');
        }
        $this->ledger->post($account, $request, $gift - $fen, -$gift, 'consume');
    }

    public function freezeRefund(int $user, int $saleId, string $reference): AiCreditEntry
    {
        return DB::transaction(function () use ($user, $saleId, $reference) {
            $account = $this->ledger->lock($user);
            $sale = $this->entries($user)->whereKey($saleId)->where('kind', 'sale')->lockForUpdate()->firstOrFail();
            $existing = $this->entries($user)->where('kind', 'refund')->where('reference', $reference)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->details['sale_id'] !== $saleId) {
                    throw new DomainException('退款单号冲突');
                }

                return $existing;
            }
            if ($sale->state !== 'posted' || $sale->remaining_fen < 1 || $this->held($user) > 0) {
                throw new DomainException('此批次暂不可退');
            }
            $refund = AiCreditEntry::create(['tenant_id' => $this->ledger->tenant(), 'user_id' => $user, 'kind' => 'refund', 'reference' => $reference, 'state' => 'held', 'amount_fen' => $sale->remaining_fen, 'details' => ['sale_id' => $saleId]]);
            $sale->update(['state' => 'refunding']);
            $this->ledger->post($account, $refund, -$refund->amount_fen, 0, 'transfer');

            return $refund;
        });
    }

    public function confirmRefund(int $user, int $id, int $fen, bool $success): AiCreditEntry
    {
        return DB::transaction(function () use ($user, $id, $fen, $success) {
            $stock = $this->ledger->lock(null);
            $account = $this->ledger->lock($user);
            $refund = $this->entries($user)->whereKey($id)->where('kind', 'refund')->lockForUpdate()->firstOrFail();
            if ($fen !== $refund->amount_fen) {
                throw new DomainException('退款金额不符');
            }
            $state = $success ? 'posted' : 'released';
            if ($refund->state === $state) {
                return $refund;
            }
            if ($refund->state !== 'held') {
                throw new DomainException('退款已终结');
            }
            $sale = $this->entries($user)->whereKey($refund->details['sale_id'])->where('kind', 'sale')->where('state', 'refunding')->lockForUpdate()->firstOrFail();
            $sale->update(['state' => $success ? 'refunded' : 'posted', 'remaining_fen' => $success ? 0 : $fen]);
            $this->ledger->post($success ? $stock : $account, $refund, $fen, 0, $success ? 'refund' : 'release');
            $refund->update(['state' => $state]);

            return $refund;
        });
    }
}
