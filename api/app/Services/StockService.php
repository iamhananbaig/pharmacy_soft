<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only place batch quantities change. Every change writes a StockMovement with the
 * balance after it. Callers run inside DB::transaction() (enforced) so the movement, the
 * batch and the document that caused it commit together.
 *
 * Quantities are base units; costs are paisa per base unit (may have fractions).
 */
class StockService
{
    /**
     * Adds stock to the batch with this batch no. + expiry, creating it if needed. The batch
     * cost becomes the weighted average of what was there and what arrives.
     *
     * @param  array{batch_no?: ?string, expiry_date?: ?string, mfg_date?: ?string, unit_cost: float|int|string, mrp?: float|int|string|null, supplier_id?: ?int}  $batch
     */
    public function receive(Branch $branch, int $productId, array $batch, int $qty, string $source, ?Model $reference = null, ?string $note = null): StockMovement
    {
        $this->assertTransaction();
        if ($qty <= 0) {
            throw new LogicException('receive() needs a positive quantity.');
        }
        $batchNo = trim((string) ($batch['batch_no'] ?? ''));
        $expiry = $batch['expiry_date'] ?? null;

        $existing = Batch::where('branch_id', $branch->id)->where('product_id', $productId)->where('batch_no', $batchNo)
            ->when($expiry, fn ($q) => $q->whereDate('expiry_date', $expiry), fn ($q) => $q->whereNull('expiry_date'))
            ->lockForUpdate()->first();

        if (! $existing) {
            $existing = Batch::create([
                'branch_id' => $branch->id, 'product_id' => $productId, 'batch_no' => $batchNo,
                'expiry_date' => $expiry, 'mfg_date' => $batch['mfg_date'] ?? null, 'qty_on_hand' => 0,
                'unit_cost' => $batch['unit_cost'], 'mrp' => $batch['mrp'] ?? null, 'supplier_id' => $batch['supplier_id'] ?? null,
            ]);
        } else {
            $total = $existing->qty_on_hand + $qty;
            $existing->unit_cost = round(((float) $existing->unit_cost * $existing->qty_on_hand + (float) $batch['unit_cost'] * $qty) / $total, 4);
            if (isset($batch['mrp'])) {
                $existing->mrp = $batch['mrp'];
            }
        }

        return $this->apply($existing, $qty, $source, $reference, $note, (float) $batch['unit_cost']);
    }

    /** Adds stock back to an existing (locked) batch at its current cost — returns, voids, found stock. */
    public function add(Batch $batch, int $qty, string $source, ?Model $reference = null, ?string $note = null): StockMovement
    {
        $this->assertTransaction();
        if ($qty <= 0) {
            throw new LogicException('add() needs a positive quantity.');
        }

        return $this->apply($batch, $qty, $source, $reference, $note);
    }

    /** Takes stock out of a (locked) batch. Refuses to go below zero. */
    public function remove(Batch $batch, int $qty, string $source, ?Model $reference = null, ?string $note = null): StockMovement
    {
        $this->assertTransaction();
        if ($qty <= 0) {
            throw new LogicException('remove() needs a positive quantity.');
        }
        if ($batch->qty_on_hand < $qty) {
            $batch->loadMissing('product');
            throw new BusinessRuleException(
                "Only {$batch->qty_on_hand} left in batch ".($batch->batch_no ?: '(no batch no.)')." of {$batch->product->displayName()}.",
            );
        }

        return $this->apply($batch, -$qty, $source, $reference, $note);
    }

    /**
     * Locks batches of this branch in id order (consistent order = no deadlocks).
     *
     * @param  int[]  $ids
     * @return Collection<int, Batch> keyed by id
     */
    public function lockBatches(Branch $branch, array $ids): Collection
    {
        $this->assertTransaction();
        $ids = array_values(array_unique($ids));
        sort($ids);
        $batches = Batch::with('product')->where('branch_id', $branch->id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($batches->count() !== count($ids)) {
            throw new BusinessRuleException('Some batches were not found in this branch.');
        }

        return $batches;
    }

    private function apply(Batch $batch, int $delta, string $source, ?Model $reference, ?string $note, ?float $cost = null): StockMovement
    {
        $batch->qty_on_hand += $delta;
        $batch->save();

        return StockMovement::create([
            'branch_id' => $batch->branch_id,
            'batch_id' => $batch->id,
            'product_id' => $batch->product_id,
            'source' => $source,
            'qty' => $delta,
            'balance_after' => $batch->qty_on_hand,
            'unit_cost' => $cost ?? $batch->unit_cost,
            'reference_type' => $reference ? class_basename($reference) : null,
            'reference_id' => $reference?->getKey(),
            'note' => $note,
            'user_id' => auth()->id(),
        ]);
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Stock changes must run inside DB::transaction().');
        }
    }
}
