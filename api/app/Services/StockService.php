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
 *
 * Back store: `reserve_qty` of a batch is in the back store, the rest on the shelf (branches
 * without one keep it at 0). Adding goes to the shelf unless `$toReserve`; taking out takes the
 * shelf first (`FROM_SHELF_FIRST`, a sale) or the back store first (`FROM_RESERVE_FIRST`, stock
 * going back to a supplier), or one place only (`FROM_SHELF` / `FROM_RESERVE`, a count).
 */
class StockService
{
    public const FROM_SHELF_FIRST = 'shelf-first';

    public const FROM_RESERVE_FIRST = 'reserve-first';

    public const FROM_SHELF = 'shelf';

    public const FROM_RESERVE = 'reserve';

    /**
     * Adds stock to the batch with this batch no. + expiry, creating it if needed. The batch
     * cost becomes the weighted average of what was there and what arrives.
     *
     * @param  array{batch_no?: ?string, expiry_date?: ?string, mfg_date?: ?string, unit_cost: float|int|string, mrp?: float|int|string|null, supplier_id?: ?int}  $batch
     */
    public function receive(Branch $branch, int $productId, array $batch, int $qty, string $source, ?Model $reference = null, ?string $note = null, bool $toReserve = false): StockMovement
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

        return $this->apply($existing, $qty, $toReserve && $branch->has_back_store ? $qty : 0, $source, $reference, $note, (float) $batch['unit_cost']);
    }

    /** Adds stock back to an existing (locked) batch at its current cost — returns, voids, found stock. */
    public function add(Batch $batch, int $qty, string $source, ?Model $reference = null, ?string $note = null, bool $toReserve = false): StockMovement
    {
        $this->assertTransaction();
        if ($qty <= 0) {
            throw new LogicException('add() needs a positive quantity.');
        }

        return $this->apply($batch, $qty, $toReserve ? $qty : 0, $source, $reference, $note);
    }

    /** Takes stock out of a (locked) batch. Refuses to go below zero. */
    public function remove(Batch $batch, int $qty, string $source, ?Model $reference = null, ?string $note = null, string $from = self::FROM_SHELF_FIRST): StockMovement
    {
        $this->assertTransaction();
        if ($qty <= 0) {
            throw new LogicException('remove() needs a positive quantity.');
        }
        $shelf = $batch->qty_on_hand - $batch->reserve_qty;
        $available = match ($from) {
            self::FROM_SHELF => $shelf,
            self::FROM_RESERVE => $batch->reserve_qty,
            default => $batch->qty_on_hand,
        };
        if ($available < $qty) {
            $batch->loadMissing('product');
            $where = match ($from) {
                self::FROM_SHELF => ' on the shelf', self::FROM_RESERVE => ' in the back store', default => ''
            };
            throw new BusinessRuleException(
                "Only {$available} left{$where} in batch ".($batch->batch_no ?: '(no batch no.)')." of {$batch->product->displayName()}.",
            );
        }
        $fromReserve = match ($from) {
            self::FROM_SHELF => 0,
            self::FROM_RESERVE => $qty,
            self::FROM_RESERVE_FIRST => min($qty, $batch->reserve_qty),
            default => max(0, $qty - $shelf),
        };

        return $this->apply($batch, -$qty, -$fromReserve, $source, $reference, $note);
    }

    /** Moves stock of a (locked) batch between the back store and the shelf; the total stays. */
    public function move(Batch $batch, int $qty, bool $toShelf, ?Model $reference = null, ?string $note = null): StockMovement
    {
        $this->assertTransaction();
        if ($qty <= 0) {
            throw new LogicException('move() needs a positive quantity.');
        }
        $available = $toShelf ? $batch->reserve_qty : $batch->qty_on_hand - $batch->reserve_qty;
        if ($available < $qty) {
            $batch->loadMissing('product');
            throw new BusinessRuleException("Only {$available} of batch ".($batch->batch_no ?: '(no batch no.)')." of {$batch->product->displayName()} ".($toShelf ? 'in the back store' : 'on the shelf').'.');
        }

        return $this->apply($batch, 0, $toShelf ? -$qty : $qty, 'move', $reference, $note);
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

    private function apply(Batch $batch, int $delta, int $reserveDelta, string $source, ?Model $reference, ?string $note, ?float $cost = null): StockMovement
    {
        $batch->qty_on_hand += $delta;
        $batch->reserve_qty += $reserveDelta;
        $batch->save();

        return StockMovement::create([
            'branch_id' => $batch->branch_id,
            'batch_id' => $batch->id,
            'product_id' => $batch->product_id,
            'source' => $source,
            'qty' => $delta,
            'reserve_change' => $reserveDelta,
            'balance_after' => $batch->qty_on_hand,
            'reserve_after' => $batch->reserve_qty,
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
