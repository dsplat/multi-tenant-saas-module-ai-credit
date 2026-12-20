<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditEntry;
use MultiTenantSaas\Modules\Billing\Models\CreditAccount;
use MultiTenantSaas\Modules\Billing\Models\CreditTransaction;
use MultiTenantSaas\Modules\Billing\Services\CreditAccountService;

/** 仅供已授权的业务入口调用。涉及双账户时固定先锁库存，再锁个人。 */
final class CreditLedger
{
    public function __construct(private CreditAccountService $accounts) {}

    public function tenant(): int
    {
        if (! TenantContext::hasExplicitTenant() || (int) TenantContext::getId() < 1) {
            throw new DomainException('需要明确租户');
        }

        return (int) TenantContext::getId();
    }

    public function lock(?int $user): CreditAccount
    {
        if (! DB::transactionLevel()) {
            throw new \LogicException('需要事务');
        }
        $account = $this->accounts->for($this->tenant(), $user, $user === null ? CreditAccountService::TYPE_AI_STOCK : CreditAccountService::TYPE_AI_USER);
        $account = CreditAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
        if ($account->status !== 'active') {
            throw new DomainException('额度账户不可用');
        }

        return $account;
    }

    public function post(CreditAccount $account, AiCreditEntry $entry, int $paid, int $gift, string $type): void
    {
        if (! DB::transactionLevel() || (int) $account->tenant_id !== $this->tenant() || (int) $entry->tenant_id !== $this->tenant() ||
        ! in_array($account->account_type, ['ai_stock', 'ai_user'], true) || ($account->user_id !== null && (int) $account->user_id !== $entry->user_id)) {
            throw new DomainException('账户与流水不匹配');
        }
        $account->gift_balance += $gift;
        $account->recharge_balance += $paid;
        if (min($account->gift_balance, $account->recharge_balance) < 0) {
            throw new DomainException('额度不足');
        }
        $account->balance = $account->recharge_balance + $account->gift_balance;
        if ($type === 'recharge') {
            $account->total_recharged += $paid;
        }
        if ($type === 'consume') {
            $account->total_consumed -= $paid + $gift;
        }
        $account->save();
        CreditTransaction::create(['account_id' => $account->getKey(), 'tenant_id' => $this->tenant(), 'user_id' => $account->user_id, 'type' => $type, 'amount' => $paid + $gift, 'balance_after' => $account->balance, 'related_type' => AiCreditEntry::class, 'related_id' => (string) $entry->getKey(), 'metadata' => ['paid_fen' => $paid, 'gift_fen' => $gift]]);
    }

    public function purchase(string $reference, int $face, int $cost): AiCreditEntry
    {
        if ($cost <= 0 || $face % 10 !== 0 || intdiv($face, 10) * 9 !== $cost) {
            throw new DomainException('采购金额不匹配');
        }

        return $this->open('purchase', $reference, null, $face, ['cost_fen' => $cost]);
    }

    public function reserve(string $reference, int $user, int $face, bool $gift = false, ?int $expires = null): AiCreditEntry
    {
        if ($user < 1 || (! $gift && ! in_array($face, [100, 300, 500], true))) {
            throw new DomainException('无效用户或面值');
        }

        return $this->open($gift ? 'voucher' : 'sale', $reference, $user, $face, ['expires' => $expires]);
    }

    private function open(string $kind, string $reference, ?int $user, int $face, array $details): AiCreditEntry
    {
        if ($face < 1 || $face > 100000000 || ! preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $reference)) {
            throw new DomainException('无效额度或业务单号');
        }

        return DB::transaction(function () use ($kind, $reference, $user, $face, $details) {
            $stock = $this->lock(null);
            $entry = AiCreditEntry::where('tenant_id', $this->tenant())->where(compact('kind', 'reference'))->lockForUpdate()->first();
            if ($entry) {
                if ($entry->user_id !== $user || $entry->amount_fen !== $face || $entry->reference !== $reference || array_intersect_key($entry->details, $details) != $details) {
                    throw new DomainException('幂等参数冲突');
                }

                return $entry;
            }
            $buy = $kind === 'purchase';
            $entry = AiCreditEntry::create(['tenant_id' => $this->tenant(), 'user_id' => $user, 'kind' => $kind, 'reference' => $reference, 'amount_fen' => $face, 'state' => $buy ? 'posted' : 'held', 'details' => $details, 'expires_at' => $details['expires'] ?? null]);
            $this->post($stock, $entry, $buy ? $face : -$face, 0, $buy ? 'recharge' : 'transfer');

            return $entry;
        });
    }

    public function finish(int $id, int $user, bool $release = false): AiCreditEntry
    {
        return DB::transaction(function () use ($id, $user, $release) {
            $stock = $this->lock(null);
            $entry = AiCreditEntry::where('tenant_id', $this->tenant())->where('user_id', $user)->whereIn('kind', ['voucher', 'sale'])->whereKey($id)->lockForUpdate()->firstOrFail();
            $state = $release ? 'released' : 'posted';
            if ($entry->state === $state) {
                return $entry;
            }
            if ($entry->state !== 'held') {
                throw new DomainException('库存锁已结束');
            }
            $face = $entry->amount_fen;
            if ($release) {
                $this->post($stock, $entry, $face, 0, 'release');
            } else {
                if ($entry->expires_at?->isPast()) {
                    throw new DomainException('库存锁已过期');
                }
                $personal = $this->lock($user);
                $gift = $entry->kind === 'voucher';
                $this->post($personal, $entry, $gift ? 0 : $face, $gift ? $face : 0, $gift ? 'gift' : 'recharge');
                $entry->remaining_fen = $face;
            }
            $entry->state = $state;
            $entry->save();

            return $entry;
        });
    }
}
