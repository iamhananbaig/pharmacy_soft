<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\SupplierLedgerEntry;
use Illuminate\Database\Eloquent\Model;

/** Writes to and reads the per-branch supplier ledger (+ = the branch owes the supplier more). */
final class SupplierLedger
{
    public static function post(Branch $branch, int $supplierId, string $type, int $amount, string $description, ?Model $reference = null, ?string $date = null): SupplierLedgerEntry
    {
        return SupplierLedgerEntry::create([
            'branch_id' => $branch->id,
            'supplier_id' => $supplierId,
            'entry_date' => $date ?? today()->toDateString(),
            'type' => $type,
            'amount' => $amount,
            'description' => mb_substr($description, 0, 255),
            'reference_type' => $reference ? class_basename($reference) : null,
            'reference_id' => $reference?->getKey(),
            'created_by' => auth()->id(),
        ]);
    }

    public static function balance(Branch $branch, int $supplierId): int
    {
        return (int) SupplierLedgerEntry::where('branch_id', $branch->id)->where('supplier_id', $supplierId)->sum('amount');
    }
}
