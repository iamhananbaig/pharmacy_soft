<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\SupplierProduct;
use App\Services\Bookkeeper;
use App\Services\SupplierPayables;
use App\Support\Activity;
use App\Support\PaymentAccounts;
use App\Support\Sequence;
use App\Support\SupplierLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * What the active branch 🏬 owes its suppliers: balances, ledger, payments, opening balances
 * and adjustments. Amounts in paisa; + = owed to the supplier.
 */
class SupplierAccountController extends Controller
{
    /**
     * Party balances: every supplier with a ledger here or active, `{ balance, overdue, last_grn_at,
     * last_payment_at }`. Overdue = what's left after payments are set against the oldest bills,
     * from bills older than the supplier's payment terms. `?search&only_due=1`.
     */
    public function balances(Request $request): array
    {
        $request->validate(['search' => ['nullable', 'string', 'max:100'], 'only_due' => ['nullable', 'boolean']]);
        $branch = $this->branch($request);

        $ledger = DB::table('supplier_ledger_entries')->where('branch_id', $branch->id)->groupBy('supplier_id')
            ->select('supplier_id')
            ->selectRaw('SUM(amount) as balance')
            ->selectRaw("MAX(CASE WHEN type = 'grn' THEN entry_date END) as last_grn_at")
            ->selectRaw("MAX(CASE WHEN type = 'payment' THEN entry_date END) as last_payment_at");
        $rows = Supplier::query()
            ->leftJoinSub($ledger, 'l', 'l.supplier_id', '=', 'suppliers.id')
            ->where(fn ($q) => $q->where('suppliers.is_active', true)->orWhereNotNull('l.supplier_id'))
            ->when($request->filled('search'), fn ($q) => $q->where('suppliers.name', 'like', '%'.$request->search.'%'))
            ->when($request->boolean('only_due'), fn ($q) => $q->where('l.balance', '!=', 0))
            ->orderBy('suppliers.name')
            ->select('suppliers.id', 'suppliers.name', 'suppliers.phone', 'suppliers.payment_terms_days', 'suppliers.is_active')
            ->selectRaw('COALESCE(l.balance, 0) as balance, l.last_grn_at, l.last_payment_at')
            ->get();

        $recentBills = $this->recentBills($branch, $rows);
        $items = $rows->map(fn ($s) => [
            'id' => $s->id,
            'name' => $s->name,
            'phone' => $s->phone,
            'is_active' => (bool) $s->is_active,
            'payment_terms_days' => (int) $s->payment_terms_days,
            'balance' => (int) $s->balance,
            'overdue' => max(0, (int) $s->balance - ($recentBills[$s->id] ?? 0)),
            'last_grn_at' => $s->last_grn_at,
            'last_payment_at' => $s->last_payment_at,
        ]);

        return [
            'items' => $items->values(),
            'total' => $items->sum('balance'),
            'overdue' => $items->sum('overdue'),
        ];
    }

    /** Ledger of one supplier here, newest first, each row with the balance after it. `?from&to` (Y-m-d). */
    public function ledger(Request $request, Supplier $supplier)
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $branch = $this->branch($request);
        $running = SupplierLedgerEntry::query()
            ->where('branch_id', $branch->id)->where('supplier_id', $supplier->id)
            ->select('*')->selectRaw('SUM(amount) OVER (ORDER BY entry_date, id) as balance_after');
        $voided = SupplierPayment::where('supplier_id', $supplier->id)->where('branch_id', $branch->id)->whereNotNull('voided_at')->pluck('id')->all();

        $page = SupplierLedgerEntry::fromSub($running, 'supplier_ledger_entries')
            ->with('creator:id,name')
            ->when($request->filled('from'), fn ($q) => $q->where('entry_date', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('entry_date', '<=', $request->to))
            ->orderByDesc('entry_date')->orderByDesc('id')
            ->paginate($request->integer('per_page', 50))
            ->through(fn (SupplierLedgerEntry $e) => [
                'id' => $e->id,
                'entry_date' => $e->entry_date->toDateString(),
                'type' => $e->type,
                'amount' => $e->amount,
                'balance_after' => (int) $e->balance_after,
                'description' => $e->description,
                'reference_type' => $e->reference_type,
                'reference_id' => $e->reference_id,
                'voided' => $e->reference_type === 'SupplierPayment' && $e->type === 'payment' && in_array($e->reference_id, $voided, true),
                'created_by' => $e->creator?->name,
                'created_at' => $e->created_at,
            ]);

        return [
            'supplier' => ['id' => $supplier->id, 'name' => $supplier->name, 'phone' => $supplier->phone, 'payment_terms_days' => $supplier->payment_terms_days],
            'balance' => SupplierLedger::balance($branch, $supplier->id),
            'entries' => $page,
        ];
    }

    /**
     * `{ supplier_id, amount, method, account_id? (the bank / wallet it was paid from — needed for
     * anything but cash once the books run), drawer_user_id? (cash out of that cashier's drawer),
     * payment_date?, reference?, notes? }` → 201
     */
    public function storePayment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'amount' => ['required', 'integer', 'min:1'],
            'method' => ['required', Rule::in(SupplierPayment::METHODS)],
            'account_id' => ['nullable', 'integer'],
            'drawer_user_id' => ['nullable', 'integer'],
            'payment_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $branch = $this->branch($request);
        $data['account_id'] = PaymentAccounts::account($data['account_id'] ?? null, $data['method'], $data['payment_date'] ?? today()->toDateString(), true);
        $data['drawer_user_id'] = PaymentAccounts::drawer($data['drawer_user_id'] ?? null, $data['method'], $branch);

        $payment = DB::transaction(function () use ($data, $branch) {
            $payment = SupplierPayment::create([
                ...$data,
                'branch_id' => $branch->id,
                'number' => Sequence::document('PAY', $branch),
                'payment_date' => $data['payment_date'] ?? today()->toDateString(),
                'settled' => $data['amount'],
                'created_by' => auth()->id(),
            ]);
            $label = $payment->number.' '.$payment->method.($payment->reference ? " {$payment->reference}" : '');
            SupplierLedger::post($branch, $payment->supplier_id, 'payment', -$payment->amount, $label, $payment, $payment->payment_date->toDateString());
            app(Bookkeeper::class)->supplierPayment($payment);
            Activity::log('supplier.payment', "Paid {$payment->supplier->name} Rs ".number_format($payment->amount / 100, 2)." ({$payment->number})", $payment);

            return $payment;
        });

        return response()->json($this->payment($payment), 201);
    }

    /** `{ reason }`: the payment stays on record and is added back to the balance. */
    public function voidPayment(Request $request, SupplierPayment $payment): array
    {
        $branch = $this->branch($request);
        abort_if($payment->branch_id !== $branch->id, 404);
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason']);

        DB::transaction(function () use ($payment, $branch, $reason) {
            $payment = SupplierPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->voided_at) {
                throw new BusinessRuleException('This payment is already voided.');
            }
            app(SupplierPayables::class)->beforeVoidPayment($payment);
            $payment->update(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason]);
            SupplierLedger::post($branch, $payment->supplier_id, 'payment-void', $payment->settled ?: $payment->amount, "{$payment->number} voided: {$reason}", $payment);
            app(Bookkeeper::class)->supplierPaymentVoid($payment);
            Activity::log('supplier.payment-voided', "Voided {$payment->number}: {$reason}", $payment);
        });

        return $this->payment($payment->refresh());
    }

    /**
     * Opening balance (once per supplier and branch) or an adjustment:
     * `{ supplier_id, type: opening|adjustment, amount (signed; + = we owe more), entry_date?, description }` → 201
     */
    public function storeEntry(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'type' => ['required', Rule::in(['opening', 'adjustment'])],
            'amount' => ['required', 'integer', 'not_in:0'],
            'entry_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'description' => ['required', 'string', 'min:3', 'max:200'],
        ]);
        $branch = $this->branch($request);
        if ($data['type'] === 'opening' && SupplierLedgerEntry::where('branch_id', $branch->id)->where('supplier_id', $data['supplier_id'])->where('type', 'opening')->exists()) {
            throw new BusinessRuleException('This supplier already has an opening balance here. Use an adjustment to correct it.');
        }
        $entry = DB::transaction(function () use ($branch, $data) {
            $entry = SupplierLedger::post($branch, $data['supplier_id'], $data['type'], $data['amount'], trim($data['description']), null, $data['entry_date'] ?? null);
            app(Bookkeeper::class)->supplierEntry($entry);

            return $entry;
        });
        Activity::log('supplier.ledger-'.$data['type'], ucfirst($data['type'])." for {$entry->supplier->name}: Rs ".number_format($data['amount'] / 100, 2), $entry);

        return response()->json(['id' => $entry->id, 'balance' => SupplierLedger::balance($branch, $data['supplier_id'])], 201);
    }

    /**
     * Supplier code and preferred supplier of a product:
     * `{ supplier_id, product_id, supplier_sku?, is_preferred? }` (preferred moves from any other supplier).
     */
    public function updateSupplierProduct(Request $request): array
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'supplier_sku' => ['sometimes', 'nullable', 'string', 'max:50'],
            'is_preferred' => ['sometimes', 'boolean'],
        ]);

        return DB::transaction(function () use ($data) {
            if (! empty($data['is_preferred'])) {
                SupplierProduct::where('product_id', $data['product_id'])->where('supplier_id', '!=', $data['supplier_id'])->update(['is_preferred' => false]);
            }
            $sp = SupplierProduct::updateOrCreate(
                ['supplier_id' => $data['supplier_id'], 'product_id' => $data['product_id']],
                array_intersect_key($data, array_flip(['supplier_sku', 'is_preferred'])),
            );
            if (! empty($data['is_preferred'])) {
                Activity::log('supplier.preferred', 'Preferred supplier of '.Product::find($data['product_id'])->displayName().": {$sp->supplier->name}", $sp);
            }

            return ['supplier_id' => $sp->supplier_id, 'product_id' => $sp->product_id, 'supplier_sku' => $sp->supplier_sku, 'is_preferred' => $sp->is_preferred];
        });
    }

    /** Bills (GRNs, opening, owed-more adjustments) within each supplier's payment terms — not yet due. */
    private function recentBills(Branch $branch, $suppliers): array
    {
        $out = [];
        foreach ($suppliers->groupBy('payment_terms_days') as $days => $group) {
            $since = today()->subDays((int) $days)->toDateString();
            DB::table('supplier_ledger_entries')->where('branch_id', $branch->id)->whereIn('supplier_id', $group->pluck('id'))
                ->where('amount', '>', 0)->whereIn('type', ['grn', 'opening', 'adjustment'])->where('entry_date', '>', $since)
                ->groupBy('supplier_id')->selectRaw('supplier_id, SUM(amount) as s')->get()
                ->each(function ($r) use (&$out) {
                    $out[$r->supplier_id] = (int) $r->s;
                });
        }

        return $out;
    }

    private function payment(SupplierPayment $p): array
    {
        return [
            'id' => $p->id,
            'number' => $p->number,
            'supplier_id' => $p->supplier_id,
            'payment_date' => $p->payment_date->toDateString(),
            'amount' => $p->amount,
            'settled' => $p->settled ?: $p->amount,
            'advance_adjusted' => $p->advance_adjusted,
            'tax_withheld' => $p->tax_withheld,
            'method' => $p->method,
            'reference' => $p->reference,
            'notes' => $p->notes,
            'voided_at' => $p->voided_at,
            'void_reason' => $p->void_reason,
        ];
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
