<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\CustomerPayment;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\VoidRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What should be in each cashier's drawer for a day at a branch: cash taken on sales − cash
 * refunded on returns + cash received on customer accounts. Used by cash closing and the
 * day-end summary.
 */
class CashDrawers
{
    /** Live figures per cashier for a day, keyed by user id. */
    public static function figures(Branch $branch, string $date, ?int $userId = null): Collection
    {
        $sales = Sale::where('branch_id', $branch->id)->whereDate('created_at', $date)->when($userId, fn ($q) => $q->where('user_id', $userId));
        $rows = (clone $sales)->groupBy('user_id')->select('user_id')
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as gross')
            ->selectRaw('SUM(CASE WHEN voided_at IS NOT NULL THEN 1 ELSE 0 END) as voided_n')
            ->selectRaw('COALESCE(SUM(CASE WHEN voided_at IS NOT NULL THEN total ELSE 0 END), 0) as voided')
            ->selectRaw('COALESCE(SUM(CASE WHEN voided_at IS NULL THEN credit_amount ELSE 0 END), 0) as credit')
            ->get()->keyBy('user_id');
        $byMethod = DB::table('sale_payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')
            ->where('s.branch_id', $branch->id)->whereDate('s.created_at', $date)->whereNull('s.voided_at')->where('p.method', '!=', 'credit')
            ->when($userId, fn ($q) => $q->where('s.user_id', $userId))
            ->groupBy('s.user_id', 'p.method')->select('s.user_id', 'p.method')->selectRaw('SUM(p.amount) as amount')->get()->groupBy('user_id');
        $refunds = SaleReturn::where('branch_id', $branch->id)->whereDate('created_at', $date)->where('refund_method', 'cash')
            ->when($userId, fn ($q) => $q->where('user_id', $userId))->groupBy('user_id')->selectRaw('user_id, SUM(total) as t')->pluck('t', 'user_id');
        $receipts = CustomerPayment::where('branch_id', $branch->id)->whereDate('created_at', $date)->whereNull('voided_at')->where('method', 'cash')
            ->when($userId, fn ($q) => $q->where('created_by', $userId))->groupBy('created_by')->selectRaw('created_by, SUM(amount) as t')->pluck('t', 'created_by');
        $pending = VoidRequest::where('status', VoidRequest::PENDING)->whereHas('sale', fn ($q) => $q->where('branch_id', $branch->id)->whereDate('created_at', $date)
            ->when($userId, fn ($q) => $q->where('user_id', $userId)))->with('sale:id,user_id')->get()->countBy(fn ($v) => $v->sale->user_id);

        $ids = $rows->keys()->merge($refunds->keys())->merge($receipts->keys())->unique();

        return $ids->mapWithKeys(function ($id) use ($rows, $byMethod, $refunds, $receipts, $pending) {
            $r = $rows[$id] ?? null;
            $methods = collect($byMethod[$id] ?? []);
            $cash = (int) ($methods->firstWhere('method', 'cash')->amount ?? 0);
            $nonCash = $methods->where('method', '!=', 'cash')->map(fn ($m) => ['method' => $m->method, 'label' => PaymentMethods::label($m->method), 'amount' => (int) $m->amount])->values();
            $refund = (int) ($refunds[$id] ?? 0);
            $receipt = (int) ($receipts[$id] ?? 0);

            return [$id => [
                'sales_count' => (int) ($r->n ?? 0) - (int) ($r->voided_n ?? 0),
                'gross_amount' => (int) ($r->gross ?? 0),
                'voided_count' => (int) ($r->voided_n ?? 0),
                'voided_amount' => (int) ($r->voided ?? 0),
                'cash_sales' => $cash,
                'refunds' => $refund,
                'receipts' => $receipt,
                'credit_amount' => (int) ($r->credit ?? 0),
                'non_cash_amount' => (int) $nonCash->sum('amount'),
                'non_cash' => $nonCash,
                'expected_cash' => $cash - $refund + $receipt,
                'pending_voids' => (int) ($pending[$id] ?? 0),
            ]];
        });
    }

    public static function empty(): array
    {
        return [
            'sales_count' => 0, 'gross_amount' => 0, 'voided_count' => 0, 'voided_amount' => 0, 'cash_sales' => 0, 'refunds' => 0, 'receipts' => 0,
            'credit_amount' => 0, 'non_cash_amount' => 0, 'non_cash' => [], 'expected_cash' => 0, 'pending_voids' => 0,
        ];
    }
}
