<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CashClosing;
use App\Models\Sale;
use App\Models\User;
use App\Services\Bookkeeper;
use App\Support\Activity;
use App\Support\CashDrawers;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Day-end cash per cashier drawer at the active branch 🏬 (`cash:close`), as in mess_soft.
 * Expected cash = cash taken on sales − cash refunded on returns + cash received on
 * customer accounts. Credit and card / wallet takings are listed but aren't in the drawer.
 */
class CashClosingController extends Controller
{
    /** `?date=Y-m-d` (default today) → `{ date, cashiers: [figures + closing], totals }` */
    public function show(Request $request): array
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? today()->toDateString();
        $branch = $this->branch($request);
        $live = $this->figures($branch, $date);
        $closings = CashClosing::with('closer:id,name')->where('branch_id', $branch->id)->whereDate('date', $date)->get()->keyBy('user_id');
        $ids = $live->keys()->merge($closings->keys())->unique();
        $names = User::whereIn('id', $ids)->pluck('name', 'id');

        $cashiers = $ids->map(function ($id) use ($live, $closings, $names) {
            $f = $live[$id] ?? $this->empty();
            $c = $closings[$id] ?? null;

            return [
                'user_id' => $id,
                'name' => $names[$id] ?? 'Unknown',
                ...$f,
                'closing' => $c ? [
                    'id' => $c->id, 'expected_cash' => $c->expected_cash, 'opening_float' => $c->opening_float, 'counted_cash' => $c->counted_cash,
                    'variance' => $c->variance, 'note' => $c->note, 'closed_by' => $c->closer?->name, 'closed_at' => $c->created_at,
                ] : null,
                // A void or return after closing changes the live figure: show it.
                'changed_since_close' => $c !== null && $c->expected_cash !== $f['expected_cash'],
            ];
        })->sortBy('name')->values();
        $closed = $cashiers->whereNotNull('closing');

        return [
            'date' => $date,
            'cashiers' => $cashiers,
            'totals' => [
                ...collect(['sales_count', 'gross_amount', 'voided_count', 'voided_amount', 'refunds', 'receipts', 'payouts', 'credit_amount', 'non_cash_amount', 'expected_cash', 'pending_voids'])
                    ->mapWithKeys(fn ($k) => [$k => $cashiers->sum($k)])->all(),
                'counted_cash' => $closed->sum(fn ($c) => $c['closing']['counted_cash']),
                'variance' => $closed->sum(fn ($c) => $c['closing']['variance']),
                'closed_count' => $closed->count(),
                'cashier_count' => $cashiers->count(),
            ],
        ];
    }

    /** `{ date, user_id, counted_cash, opening_float?, note? }` → 201. Final; pending voids must be settled first. */
    public function store(Request $request): array
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'counted_cash' => ['required', 'integer', 'min:0'],
            'opening_float' => ['nullable', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $branch = $this->branch($request);

        return DB::transaction(function () use ($data, $branch, $request) {
            // Lock the cashier's sales of the day so nothing slips in mid-close.
            Sale::where('branch_id', $branch->id)->where('user_id', $data['user_id'])->whereDate('created_at', $data['date'])->lockForUpdate()->get(['id']);
            if (CashClosing::where('branch_id', $branch->id)->whereDate('date', $data['date'])->where('user_id', $data['user_id'])->exists()) {
                throw new BusinessRuleException('This drawer is already closed for that day.');
            }
            $f = $this->figures($branch, $data['date'], (int) $data['user_id'])[$data['user_id']] ?? $this->empty();
            if ($f['pending_voids'] > 0) {
                throw new BusinessRuleException("Settle {$f['pending_voids']} waiting void request(s) for this cashier first.");
            }
            $float = $data['opening_float'] ?? 0;
            $closing = CashClosing::create([
                'branch_id' => $branch->id,
                'date' => $data['date'],
                'user_id' => $data['user_id'],
                ...collect($f)->only(['sales_count', 'gross_amount', 'voided_count', 'voided_amount', 'refunds', 'receipts', 'payouts', 'credit_amount', 'non_cash_amount', 'expected_cash'])->all(),
                'opening_float' => $float,
                'counted_cash' => $data['counted_cash'],
                // The float is in the drawer too, but it isn't takings.
                'variance' => $data['counted_cash'] - $float - $f['expected_cash'],
                'note' => $data['note'] ?? null,
                'closed_by' => $request->user()->id,
            ]);
            $closing->load('cashier:id,name');
            app(Bookkeeper::class)->cashClosing($closing);
            Activity::log('cash.closed', "Closed {$closing->cashier->name}'s drawer for {$data['date']}: counted Rs ".number_format($closing->counted_cash / 100, 2).', difference Rs '.number_format($closing->variance / 100, 2), $closing);

            return ['id' => $closing->id, 'variance' => $closing->variance, 'expected_cash' => $closing->expected_cash];
        });
    }

    private function figures(Branch $branch, string $date, ?int $userId = null): Collection
    {
        return CashDrawers::figures($branch, $date, $userId);
    }

    private function empty(): array
    {
        return CashDrawers::empty();
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
