<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Support\Activity;
use App\Support\Sequence;
use App\Support\SupplierLedger;
use Illuminate\Support\Facades\DB;

/**
 * Stock sent back to a supplier (expired, near expiry, damaged…). Posted at once: stock
 * leaves the batches (`purchase-return` movements) and the credit comes off what the
 * branch owes the supplier.
 */
class PurchaseReturnService
{
    public function __construct(private readonly StockService $stock) {}

    /**
     * `$data`: supplier_id, reason, notes?, items: [{ batch_id, product_unit_id? (default base unit),
     * quantity, unit_price? (credit per unit, paisa; default the batch cost) }].
     */
    public function create(Branch $branch, array $data): PurchaseReturn
    {
        $supplier = Supplier::find($data['supplier_id']) ?? throw new BusinessRuleException('Supplier not found.');

        return DB::transaction(function () use ($branch, $data, $supplier) {
            $batches = $this->stock->lockBatches($branch, array_column($data['items'], 'batch_id'));
            $return = PurchaseReturn::create([
                'branch_id' => $branch->id,
                'supplier_id' => $supplier->id,
                'number' => Sequence::document('PR', $branch),
                'reason' => $data['reason'],
                'notes' => $data['notes'] ?? null,
                'total' => 0,
                'created_by' => auth()->id(),
            ]);

            $total = 0;
            foreach ($data['items'] as $line) {
                $batch = $batches[$line['batch_id']];
                $units = $batch->product->units()->where('is_active', true)->get();
                $unit = isset($line['product_unit_id']) ? $units->firstWhere('id', (int) $line['product_unit_id']) : $units->firstWhere('multiplier', 1);
                if (! $unit) {
                    throw new BusinessRuleException("{$batch->product->displayName()}: that unit doesn't belong to the product.");
                }
                $price = $line['unit_price'] ?? (int) round((float) $batch->unit_cost * $unit->multiplier);
                $amount = $line['quantity'] * $price;
                $this->stock->remove($batch, $line['quantity'] * $unit->multiplier, 'purchase-return', $return, "Returned to {$supplier->name}", StockService::FROM_RESERVE_FIRST);
                $return->items()->create([
                    'batch_id' => $batch->id,
                    'product_id' => $batch->product_id,
                    'product_unit_id' => $unit->id,
                    'quantity' => $line['quantity'],
                    'unit_price' => $price,
                    'amount' => $amount,
                ]);
                $total += $amount;
            }

            $return->update(['total' => $total]);
            app(Bookkeeper::class)->purchaseReturn($return);
            if ($total > 0) {
                SupplierLedger::post($branch, $supplier->id, 'return', -$total, "{$return->number} ({$return->reason})", $return);
            }
            Activity::log('purchase-return.created', "Returned {$return->number} to {$supplier->name}: Rs ".number_format($total / 100, 2), $return);

            return $return;
        });
    }
}
