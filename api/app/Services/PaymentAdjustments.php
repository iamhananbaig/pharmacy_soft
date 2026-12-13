<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\WithholdingTaxRate;
use App\Support\ChartOfAccounts;

/**
 * The adjustments the accountant adds when paying invoices or expenses — each a row:
 *
 * - `withholding`: a picked rate (`rate_id`), the invoices / expenses it applies to (`applies_to`, all if empty),
 *   `mode` percent (the rate's filer / non-filer % unless `percent` is given) or amount. Income tax is worked
 *   out on what is paid of those items, sales tax on their share of sales tax. Cr the tax's account.
 * - `discount`: discount received (percent of what is paid of `applies_to`, or an amount). Cr Discount received.
 * - `advance_tax`: advance income tax charged on the payment. Dr Advance income tax — adds to what is paid out.
 * - `other`: any account (`account_id`), `direction` reduce (credit) or add (debit), with a reason.
 *
 * `reduce` lowers and `add` raises what goes out of the bank / cash.
 */
final class PaymentAdjustments
{
    public const TYPES = ['withholding', 'discount', 'advance_tax', 'other'];

    public const LABELS = ['withholding' => 'Tax withheld', 'discount' => 'Discount received', 'advance_tax' => 'Advance tax', 'other' => 'Other'];

    /**
     * @param  array<string, array{label: string, paid: int, sales_tax: int}>  $items  what is being paid, by key (invoice / bill id, or 'account')
     * @param  array{entity_type: ?string, income_tax_filer: bool, sales_tax_filer: bool}  $party
     * @return array{rows: list<array>, lines: list<array>, deductions: list<array>, reduce: int, add: int, withheld: int}
     */
    public static function build(array $items, array $rows, array $party, string $date): array
    {
        $out = [];
        $lines = [];
        $deductions = [];
        $reduce = 0;
        $add = 0;
        $withheld = 0;
        foreach (array_values($rows) as $n => $r) {
            $type = $r['type'] ?? null;
            if (! in_array($type, self::TYPES, true)) {
                throw new BusinessRuleException('Unknown adjustment.');
            }
            $keys = array_map('strval', $r['applies_to'] ?? []) ?: array_keys($items);
            foreach ($keys as $k) {
                if (! isset($items[$k])) {
                    throw new BusinessRuleException('An adjustment applies to something that isn’t being paid.');
                }
            }
            $picked = array_intersect_key($items, array_flip($keys));
            $paidBase = array_sum(array_column($picked, 'paid'));
            $mode = ($r['mode'] ?? 'amount') === 'percent' ? 'percent' : 'amount';
            $row = ['type' => $type, 'label' => self::LABELS[$type], 'applies_to' => $keys, 'mode' => $mode, 'reason' => trim((string) ($r['reason'] ?? '')) ?: null];

            if ($type === 'withholding') {
                $rate = WithholdingTaxRate::find($r['rate_id'] ?? 0);
                $tax = $rate?->withholdingTax;
                if (! $rate || ! $rate->is_active || ! $tax?->is_active) {
                    throw new BusinessRuleException('Pick an active withholding rate.');
                }
                $filer = $tax->kind === 'income' ? $party['income_tax_filer'] : $party['sales_tax_filer'];
                $base = $tax->kind === 'income' ? $paidBase : array_sum(array_column($picked, 'sales_tax'));
                $pct = $mode === 'percent' ? (float) ($r['percent'] ?? ($filer ? $rate->filer_rate : $rate->non_filer_rate)) : null;
                $amount = $mode === 'percent' ? (int) round($base * $pct / 100) : (int) ($r['amount'] ?? 0);
                if ($amount < 0 || ($base > 0 && $amount > $base)) {
                    throw new BusinessRuleException("{$tax->name}: between 0 and what it is worked out on (".number_format($base / 100, 2).').');
                }
                $row += ['rate_id' => $rate->id, 'name' => $tax->name, 'kind' => $tax->kind, 'section' => $rate->section, 'tax_code' => $rate->tax_code,
                    'filer' => $filer, 'percent' => $pct ?? ($base ? round($amount * 100 / $base, 3) : 0), 'base' => $base, 'amount' => $amount];
                if ($amount > 0) {
                    $tax->loadMissing('account');
                    $lines[] = ['account' => $tax->account, 'debit' => 0, 'credit' => $amount, 'memo' => trim("{$tax->name} {$rate->section} {$row['percent']}%")];
                    $deductions[] = ['withholding_tax_id' => $tax->id, 'withholding_tax_rate_id' => $rate->id, 'filer' => $filer, 'rate' => $row['percent'], 'section' => $rate->section, 'tax_code' => $rate->tax_code,
                        'base' => $base, 'amount' => $amount, 'reason' => $row['reason']];
                    $reduce += $amount;
                    $withheld += $amount;
                }
            } else {
                $pct = $mode === 'percent' ? (float) ($r['percent'] ?? 0) : null;
                $amount = $mode === 'percent' ? (int) round($paidBase * $pct / 100) : (int) ($r['amount'] ?? 0);
                if ($amount < 0) {
                    throw new BusinessRuleException('Adjustments can’t be negative.');
                }
                $row += ['percent' => $pct, 'base' => $paidBase, 'amount' => $amount];
                if ($type === 'other') {
                    $account = Account::find($r['account_id'] ?? 0);
                    if (! $account || $account->is_group || ! $account->is_active || in_array($account->system_key, ChartOfAccounts::CONTROL, true)) {
                        throw new BusinessRuleException('Other adjustment: pick an active account (not a group or one the app keeps).');
                    }
                    if (! $row['reason']) {
                        throw new BusinessRuleException('Other adjustment: give the reason.');
                    }
                    $direction = ($r['direction'] ?? 'reduce') === 'add' ? 'add' : 'reduce';
                    $row += ['account_id' => $account->id, 'account' => $account->label(), 'direction' => $direction];
                } else {
                    $account = ChartOfAccounts::system($type === 'discount' ? 'discount_received' : 'advance_tax');
                    $direction = $type === 'discount' ? 'reduce' : 'add';
                    $row += ['direction' => $direction];
                }
                if ($amount > 0) {
                    $lines[] = ['account' => $account, 'debit' => $direction === 'add' ? $amount : 0, 'credit' => $direction === 'reduce' ? $amount : 0,
                        'memo' => $row['label'].($row['reason'] ? " — {$row['reason']}" : '')];
                    $direction === 'add' ? $add += $amount : $reduce += $amount;
                }
            }
            $out[] = $row;
        }

        return ['rows' => $out, 'lines' => $lines, 'deductions' => $deductions, 'reduce' => $reduce, 'add' => $add, 'withheld' => $withheld];
    }

    /** What is kept on the payment (no models). */
    public static function record(array $rows): array
    {
        return array_map(fn ($r) => array_intersect_key($r, array_flip(['type', 'label', 'rate_id', 'name', 'section', 'tax_code', 'filer', 'applies_to', 'mode', 'percent', 'base',
            'amount', 'account_id', 'account', 'direction', 'reason'])), $rows);
    }
}
