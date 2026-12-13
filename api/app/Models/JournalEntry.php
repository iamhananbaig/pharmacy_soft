<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A voucher: debits = credits. Never edited or deleted — `JournalService::reverse()` posts the
 * opposite entry. `source_*` = the document an automatic entry came from (a sale, a GRN…).
 */
class JournalEntry extends Model
{
    /** Entries the accountant makes by hand (and may reverse by hand). */
    public const MANUAL_TYPES = ['opening', 'journal', 'expense', 'transfer', 'capital', 'drawings'];

    public const TYPE_LABELS = [
        'opening' => 'Opening entry',
        'journal' => 'Journal voucher',
        'expense' => 'Expense',
        'transfer' => 'Transfer',
        'capital' => 'Owner capital',
        'drawings' => 'Owner drawings',
        'reversal' => 'Reversal',
        'sale' => 'Sale',
        'sale-void' => 'Sale voided',
        'sale-return' => 'Sale return',
        'customer-payment' => 'Customer payment',
        'customer-payment-void' => 'Customer payment voided',
        'customer-opening' => 'Customer opening balance',
        'customer-adjustment' => 'Customer adjustment',
        'grn' => 'Goods received',
        'grn-reversal' => 'GRN reversed',
        'purchase-return' => 'Purchase return',
        'supplier-payment' => 'Supplier payment',
        'supplier-payment-void' => 'Supplier payment voided',
        'supplier-opening' => 'Supplier opening balance',
        'supplier-adjustment' => 'Supplier adjustment',
        'stock-adjustment' => 'Stock adjustment',
        'stock-opening' => 'Opening stock',
        'stock-opening-reversal' => 'Opening stock reversed',
        'cash-closing' => 'Cash closing difference',
        'settlement' => 'Card / wallet payout',
        'sales-day' => 'Day’s sales',
        'voids-day' => 'Day’s voids',
        'returns-day' => 'Day’s refunds',
        'supplier-advance' => 'Supplier advance',
        'supplier-advance-void' => 'Supplier advance voided',
        'supplier-invoice' => 'Supplier invoice (advance tax / difference)',
        'supplier-invoice-void' => 'Supplier invoice voided',
        'depreciation' => 'Depreciation',
        'asset-disposal' => 'Fixed asset disposed of',
        'expense-bill' => 'Expense recorded',
        'expense-bill-void' => 'Expense voided',
        'expense-payment' => 'Expenses paid',
        'withholding-deposit' => 'Withheld tax deposited',
        'withholding-deposit-void' => 'Withheld tax deposit voided',
    ];

    protected $fillable = ['number', 'entry_date', 'branch_id', 'type', 'memo', 'payee', 'reference', 'source_type', 'source_id', 'reversal_of_id', 'drawer_user_id', 'total', 'created_by'];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'total' => 'integer'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function drawerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'drawer_user_id');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversedBy(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    public static function typeLabel(string $type): string
    {
        return self::TYPE_LABELS[$type] ?? ucfirst(str_replace('-', ' ', $type));
    }
}
