<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\AiCredit\Services;

use Illuminate\Support\Facades\DB;
use MultiTenantSaas\Modules\AiCredit\Models\AiCreditEntry;

final class OperatingReport
{
    public function __construct(private CreditLedger $ledger){}

    public function summary():array
    {
        return DB::transaction(function(){
            $stock=$this->ledger->lock(null);
            $groups=AiCreditEntry::where('tenant_id',$this->ledger->tenant())->selectRaw('kind,state,SUM(amount_fen) AS amount, SUM(remaining_fen) AS remaining, COUNT(*) AS entries')
                ->groupBy('kind','state')->get()->keyBy(fn($row)=>$row->kind.'.'.$row->state);
            $sum=static fn(string $key,string $field='amount'):int=>(int)($groups->get($key)?->{$field}??0);
            $purchased=$sum('purchase.posted');
            $held=$sum('voucher.held')+$sum('sale.held');
            $sold=$sum('sale.posted')+$sum('sale.refunding')+$sum('sale.refunded')-$sum('refund.posted');
            $gift=$sum('voucher.posted');
            $gap=$purchased-$stock->balance-$held-$sold-$gift;
            return ['purchased_fen'=>$purchased,'wholesale_fen'=>intdiv($purchased,10)*9,
                'available_fen'=>$stock->balance,'held_fen'=>$held,'net_sales_fen'=>$sold,
                'gift_fen'=>$gift,'refund_fen'=>$sum('refund.posted'),'unbalanced_fen'=>$gap,
                'unknown_requests'=>$sum('usage.unknown','entries'),'pending_refunds'=>$sum('refund.held','entries'),
                'pending_welcome'=>$sum('welcome.pending','entries'),
                'outstanding_fen'=>$sum('sale.posted','remaining')+$sum('voucher.posted','remaining')+$sum('sale.refunding','remaining')];
        });
    }
}
