<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\DiscountRequest;
use App\Models\Grn;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\VoidRequest;
use App\Services\Bookkeeper;
use App\Services\SettlementService;
use App\Support\CashDrawers;
use App\Support\CustomerLedger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The morning checklist on Home 🏬: what needs someone at the active branch, limited to what
 * this user can act on. Each item links to the page that settles it.
 */
class TodoController extends Controller
{
    /** Card / wallet takings older than this many days with no payout recorded are flagged. */
    private const PAYOUT_LATE_DAYS = 3;

    /**
     * `GET /todo` → `{ items: [{ key, title, detail, count, to, tone: bad|warn|info }] }`, most
     * urgent first; empty when all is done.
     */
    public function index(Request $request): array
    {
        $user = $request->user();
        /** @var Branch $branch */
        $branch = $request->attributes->get('branch');
        $items = [];
        $add = function (string $key, string $tone, int $count, string $title, string $detail, string $to) use (&$items) {
            if ($count > 0) {
                $items[] = compact('key', 'title', 'detail', 'count', 'to', 'tone');
            }
        };
        $plural = fn (int $n, string $one, ?string $many = null) => $n.' '.($n === 1 ? $one : ($many ?? $one.'s'));
        $rs = fn (int $p) => 'Rs '.number_format($p / 100);

        if ($user->can('cash:close')) {
            $days = CashDrawers::uncounted($branch);
            $drawers = collect($days)->flatMap(fn ($d) => $d['drawers']);
            $add('drawers', 'bad', $drawers->count(), $plural($drawers->count(), 'drawer').' not counted',
                $drawers->pluck('name')->unique()->take(3)->implode(', ').' · '.$rs((int) $drawers->sum('expected_cash')).' cash'
                .(count($days) === 1 ? ' on '.Carbon::parse($days[0]['date'])->format('d-M') : ' over '.count($days).' days'),
                $days ? '/cash-closing?date='.$days[0]['date'] : '/cash-closing');
        }
        if ($user->can('sales:void-approve')) {
            $n = VoidRequest::where('status', VoidRequest::PENDING)->whereHas('sale', fn ($q) => $q->where('branch_id', $branch->id))->count();
            $add('voids', 'warn', $n, $plural($n, 'void request').' waiting', 'Approve or reject so the drawers can close', '/voids');
        }
        if ($user->can('sales:return-approve')) {
            $q = ReturnRequest::where('status', ReturnRequest::PENDING)->where('branch_id', $branch->id);
            $n = (clone $q)->count();
            $add('returns', 'warn', $n, $plural($n, 'return request').' waiting', 'About '.$rs((int) $q->sum('amount')).' to refund — approve or reject', '/voids?tab=returns');
        }
        if ($user->can('sales:discount-override')) {
            $n = DiscountRequest::where('status', DiscountRequest::PENDING)->where('branch_id', $branch->id)->count();
            $add('discounts', 'warn', $n, $plural($n, 'discount').' waiting for approval', 'A cashier is waiting at the till', '/approvals');
        }
        if ($user->can('purchases:view')) {
            $drafts = Grn::where('branch_id', $branch->id)->where('status', 'draft');
            $n = (clone $drafts)->count();
            $oldest = $n ? (clone $drafts)->min('created_at') : null;
            $add('grns', 'warn', $n, $plural($n, 'goods-received note').' not posted',
                'Stock and the supplier balance change only when posted'.($oldest ? ' · oldest '.Carbon::parse($oldest)->format('d-M') : ''), '/grns');
            $n = PurchaseOrder::where('branch_id', $branch->id)->whereIn('status', ['sent', 'partial'])->whereNotNull('expected_date')->whereDate('expected_date', '<', today())->count();
            $add('late_pos', 'info', $n, $plural($n, 'purchase order').' late', 'Expected date has passed — chase the supplier', '/purchase-orders');
        }
        if ($user->can('stock:view')) {
            $alerts = app(StockController::class)->alerts($request);
            $exp = $alerts['expired'];
            $add('expired', 'bad', $exp['batches'], $plural($exp['batches'], 'expired batch', 'expired batches').' in stock',
                'Write off or return to the supplier'.(isset($exp['value']) && $exp['value'] ? ' · '.$rs($exp['value']).' at cost' : ''), '/expiry');
            $soon = collect($alerts['near_expiry'])->sortBy('days')->first();
            if ($soon) {
                $add('expiring', 'info', $soon['batches'], $plural($soon['batches'], 'batch', 'batches')." expiring within {$soon['days']} days",
                    'Sell first, or return while the supplier still takes them', '/expiry');
            }
            if ($user->can('purchases:view')) {
                $add('low', 'info', $alerts['low_stock'] + $alerts['out_of_stock'], $plural($alerts['low_stock'] + $alerts['out_of_stock'], 'product').' to reorder',
                    "{$alerts['out_of_stock']} out of stock, {$alerts['low_stock']} low", '/reorder');
            }
        }
        if ($user->can('stock:adjust') && $branch->has_back_store) {
            $rows = collect(app(StockMoveController::class)->refill($request));
            $empty = $rows->where('reason', 'empty')->count();
            $add('refill', $empty ? 'warn' : 'info', $rows->count(), $plural($rows->count(), 'shelf', 'shelves').' to refill from the back store',
                $empty ? "{$empty} empty on the shelf" : 'Low, or older stock waiting in the store', '/back-store');
        }
        if ($user->can('customers:view')) {
            $owing = DB::table('customer_ledger_entries')->groupBy('customer_id')->havingRaw('SUM(amount) > 0')->pluck('customer_id')->all();
            $overdue = collect(CustomerLedger::ageing($owing))->filter(fn ($a) => ($a['overdue'] ?? 0) > 0);
            $add('receivables', 'info', $overdue->count(), $plural($overdue->count(), 'customer').' overdue',
                $rs((int) $overdue->sum('overdue')).' past their credit days', '/receivables');
        }
        if ($user->can('accounts:post')) {
            $held = collect(app(Bookkeeper::class)->held([$branch->id]));
            $add('vouchers', 'warn', $held->count(), $plural($held->count(), 'voucher').' to post',
                'Day’s sales, goods received, returns and stock changes waiting for the books'.($held->isNotEmpty() ? ' · oldest '.Carbon::parse($held->first()['date'])->format('d-M') : ''), '/vouchers-to-post');
        }
        if ($user->can('accounts:view')) {
            $svc = app(SettlementService::class);
            $late = collect($svc->methods())->flatMap(fn ($m) => $svc->days($m['method'], [$branch->id]))
                ->filter(fn ($d) => $d['age_days'] > self::PAYOUT_LATE_DAYS && $d['open'] > 0);
            $add('payouts', 'info', $late->count(), $plural($late->count(), 'day').' of card / wallet takings not paid out',
                $rs((int) $late->sum('open')).' older than '.self::PAYOUT_LATE_DAYS.' days — check the bank statement', '/settlements');
        }

        $order = ['bad' => 0, 'warn' => 1, 'info' => 2];
        usort($items, fn ($a, $b) => $order[$a['tone']] <=> $order[$b['tone']]);

        return ['items' => $items];
    }
}
