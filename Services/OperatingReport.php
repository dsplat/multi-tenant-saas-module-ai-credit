<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditEntry;
use MultiTenantSaas\Modules\Billing\Models\CreditAccount;
use MultiTenantSaas\Modules\Billing\Services\CreditAccountService;

final class OperatingReport
{
    public function __construct(private CreditLedger $ledger) {}

    public function summary(): array
    {
        return DB::transaction(function () {
            $stock = $this->ledger->lock(null);
            $groups = AiCreditEntry::where('tenant_id', $this->ledger->tenant())->selectRaw('kind,state,SUM(amount_fen) AS amount, SUM(remaining_fen) AS remaining, COUNT(*) AS entries')
                ->groupBy('kind', 'state')->get()->keyBy(fn ($row) => $row->kind . '.' . $row->state);
            $sum = static fn (string $key, string $field = 'amount'): int => (int) ($groups->get($key)?->{$field} ?? 0);
            $purchased = $sum('purchase.posted');
            $held = $sum('voucher.held') + $sum('sale.held');
            $sold = $sum('sale.posted') + $sum('sale.refunding') + $sum('sale.refunded') - $sum('refund.posted');
            $gift = $sum('voucher.posted');
            $paid = $sum('sale.posted', 'remaining');
            $granted = $sum('voucher.posted', 'remaining');
            $balances = CreditAccount::where('tenant_id', $this->ledger->tenant())
                ->where('account_type', CreditAccountService::TYPE_AI_USER)
                ->selectRaw('SUM(recharge_balance) AS paid, SUM(gift_balance) AS gifted')->first();
            $gap = $purchased - $stock->balance - $held - $sold - $gift;

            return ['purchased_fen' => $purchased, 'wholesale_fen' => intdiv($purchased, 10) * 9,
                'available_fen' => $stock->balance, 'held_fen' => $held, 'net_sales_fen' => $sold,
                'balance_gap_fen' => abs($paid - (int) $balances->paid) + abs($granted - (int) $balances->gifted),
                'gift_fen' => $gift, 'gift_cost_fen' => intdiv($gift * 9 + 9, 10), 'refund_fen' => $sum('refund.posted'), 'unbalanced_fen' => $gap,
                'unknown_requests' => $sum('usage.unknown', 'entries'), 'pending_refunds' => $sum('refund.held', 'entries'),
                'pending_welcome' => $sum('welcome.pending', 'entries'),
                'outstanding_fen' => $sum('sale.posted', 'remaining') + $sum('voucher.posted', 'remaining') + $sum('sale.refunding', 'remaining')];
        });
    }
}
