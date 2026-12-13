import { useEffect, useState } from 'react';
import api from '@/services/api';
import { formatPKR, toPaisa } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { AccountPicker, useAccounts } from '@/components/accounts/AccountsBits';
import { cn } from '@/lib/utils';
import { Plus, Trash } from '@phosphor-icons/react';

export type AdjustmentType = 'withholding' | 'discount' | 'advance_tax' | 'other';

/** An adjustment row as typed (rupees as text). */
export interface AdjustmentRow {
  type: AdjustmentType;
  rate_id?: number | null;
  /** Keys of the items it applies to (invoice / bill ids, 'account', 'advance'); empty = all. */
  applies_to: string[];
  mode: 'percent' | 'amount';
  percent: string;
  amount: string;
  account_id?: number | null;
  direction?: 'reduce' | 'add';
  reason: string;
}

/** What the server worked out for a row (same order). */
export interface AdjustmentResult { amount: number; percent: number | null; base: number; filer?: boolean; section?: string | null; tax_code?: string | null }

interface Rate { id: number; tax: string; kind: 'income' | 'sales'; section: string | null; tax_code: string | null; description: string | null; filer_rate: number; non_filer_rate: number }

export const TYPE_LABEL: Record<AdjustmentType, string> = { withholding: 'Tax withheld', discount: 'Discount received', advance_tax: 'Advance tax', other: 'Other' };
const rateLabel = (r: Rate) => [r.tax, r.section, r.tax_code && `code ${r.tax_code}`, `${r.filer_rate}% / ${r.non_filer_rate}%`].filter(Boolean).join(' · ');

/** Rows → the API's shape (rupees to paisa; an empty % = the rate's own). */
export function adjustmentsBody(rows: AdjustmentRow[]) {
  return rows.map((r) => ({
    type: r.type, rate_id: r.type === 'withholding' ? r.rate_id ?? null : null, applies_to: r.applies_to, mode: r.mode,
    percent: r.mode === 'percent' && r.percent !== '' ? Number(r.percent) : null,
    amount: r.mode === 'amount' ? toPaisa(r.amount || 0) : null,
    account_id: r.type === 'other' ? r.account_id ?? null : null, direction: r.type === 'other' ? r.direction ?? 'reduce' : null, reason: r.reason.trim() || null,
  }));
}

/**
 * The adjustments of a payment: tax withheld at a picked rate on picked items (% or amount), discount received,
 * advance tax, other account. The accountant adds each row and picks its rate (several rates, on the same or different
 * items); `results` show what each comes to.
 */
export function AdjustmentRows({ date, items, rows, onChange, results, ratesQuery, types = ['withholding', 'discount', 'advance_tax', 'other'] }: {
  date: string; items: { key: string; label: string }[]; rows: AdjustmentRow[]; onChange: (rows: AdjustmentRow[]) => void;
  results: AdjustmentResult[] | null; ratesQuery: Record<string, string | number | undefined>; types?: AdjustmentType[];
}) {
  const [rates, setRates] = useState<Rate[]>([]);
  const { accounts } = useAccounts();
  const query = JSON.stringify(ratesQuery);

  useEffect(() => {
    if (!date) return;
    // The accountant picks the rate; the party's usual one is listed first.
    api.get<{ rates: Rate[]; suggested: number[] }>('/withholding-rates', { params: { date, ...JSON.parse(query) } })
      .then((r) => setRates([...r.data.rates.filter((x) => r.data.suggested.includes(x.id)), ...r.data.rates.filter((x) => !r.data.suggested.includes(x.id))]))
      .catch(() => setRates([]));
  }, [date, query]);

  const set = (i: number, patch: Partial<AdjustmentRow>) => onChange(rows.map((r, j) => (j === i ? { ...r, ...patch } : r)));
  const add = (type: AdjustmentType) => onChange([...rows, { type, rate_id: type === 'withholding' ? rates[0]?.id ?? null : null, applies_to: [], mode: type === 'withholding' ? 'percent' : 'amount',
    percent: '', amount: '', reason: '', direction: 'reduce' }]);
  const toggleItem = (i: number, key: string) => {
    const cur = rows[i].applies_to.length ? rows[i].applies_to : items.map((x) => x.key);
    const next = cur.includes(key) ? cur.filter((k) => k !== key) : [...cur, key];
    set(i, { applies_to: next.length === items.length ? [] : next });
  };

  return (
    <div className="space-y-2 rounded-lg border p-3">
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-sm font-medium">Adjustments</span>
        <span className="flex-1" />
        {types.map((t) => <Button key={t} type="button" size="sm" variant="outline" onClick={() => add(t)} disabled={t === 'withholding' && !rates.length}><Plus className="mr-1 size-3.5" />{TYPE_LABEL[t]}</Button>)}
      </div>
      {rows.length === 0 && <p className="text-sm text-muted-foreground">None — add tax withheld, a discount or other adjustments if the payment has any.</p>}
      {rows.map((r, i) => {
        const res = results?.[i];
        const applied = r.applies_to.length ? r.applies_to : items.map((x) => x.key);
        return (
          <div key={i} className="space-y-2 rounded-md bg-muted/30 p-2">
            <div className="flex flex-wrap items-center gap-2">
              <span className="w-32 text-sm font-medium">{TYPE_LABEL[r.type]}</span>
              {r.type === 'withholding' && (
                <NativeSelect className="min-w-64 flex-1" value={r.rate_id ?? ''} onChange={(e) => set(i, { rate_id: Number(e.target.value) })} aria-label="Rate">
                  {rates.map((x) => <NativeSelectOption key={x.id} value={x.id}>{rateLabel(x)}</NativeSelectOption>)}
                </NativeSelect>
              )}
              {r.type === 'other' && accounts && (
                <>
                  <div className="min-w-56 flex-1"><AccountPicker accounts={accounts} value={r.account_id ?? null} onChange={(id) => set(i, { account_id: id })} filter={(a) => !a.is_group && a.is_active} /></div>
                  <NativeSelect className="w-40" value={r.direction ?? 'reduce'} onChange={(e) => set(i, { direction: e.target.value as 'reduce' | 'add' })} aria-label="Direction">
                    <NativeSelectOption value="reduce">Less to pay</NativeSelectOption>
                    <NativeSelectOption value="add">More to pay</NativeSelectOption>
                  </NativeSelect>
                </>
              )}
              <div className="flex overflow-hidden rounded-md border">
                {(['percent', 'amount'] as const).map((m) => (
                  <button key={m} type="button" onClick={() => set(i, { mode: m })} className={cn('px-2.5 py-1 text-sm', r.mode === m ? 'bg-primary text-primary-foreground' : 'hover:bg-muted')}>{m === 'percent' ? '%' : 'Rs'}</button>
                ))}
              </div>
              {r.mode === 'percent'
                ? <Input className="h-9 w-24 text-right" inputMode="decimal" value={r.percent} onChange={(e) => set(i, { percent: e.target.value })} placeholder={r.type === 'withholding' ? 'rate' : '%'} aria-label="Percent" />
                : <Input className="h-9 w-32 text-right" inputMode="decimal" value={r.amount} onChange={(e) => set(i, { amount: e.target.value })} placeholder="Rs" aria-label="Amount" />}
              <span className="money w-28 text-right text-sm font-medium tabular-nums">{res ? formatPKR(res.amount) : '—'}</span>
              <Button type="button" variant="ghost" size="icon-sm" aria-label="Remove" onClick={() => onChange(rows.filter((_, j) => j !== i))}><Trash className="size-4" /></Button>
            </div>
            {items.length > 1 && (
              <div className="flex flex-wrap items-center gap-1.5 text-xs">
                <span className="text-muted-foreground">On</span>
                {items.map((it) => (
                  <button key={it.key} type="button" onClick={() => toggleItem(i, it.key)}
                    className={cn('rounded-full border px-2 py-0.5', applied.includes(it.key) ? 'border-primary bg-primary/10 text-foreground' : 'text-muted-foreground')}>{it.label}</button>
                ))}
              </div>
            )}
            <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
              {res && r.type === 'withholding' && <span>{res.percent}% ({res.filer ? 'filer' : 'non-filer'}) of {formatPKR(res.base)}</span>}
              {res && r.type !== 'withholding' && r.mode === 'percent' && <span>{res.percent ?? 0}% of {formatPKR(res.base)}</span>}
              <Input className="h-8 min-w-48 flex-1 text-xs" placeholder={r.type === 'other' ? 'Reason (needed)' : 'Note (optional)'} value={r.reason} onChange={(e) => set(i, { reason: e.target.value })} maxLength={255} />
            </div>
          </div>
        );
      })}
    </div>
  );
}

/** The voucher a payment will post, as the server built it. */
export function VoucherPreview({ lines }: { lines: { account_id: number | null; account: string; memo: string | null; debit: number; credit: number }[] }) {
  const debit = lines.reduce((s, l) => s + l.debit, 0);
  const credit = lines.reduce((s, l) => s + l.credit, 0);
  return (
    <div className="rounded-lg border">
      <div className="grid grid-cols-[1fr_7rem_7rem] gap-2 border-b bg-primary/[0.045] px-3 py-1.5 text-xs text-muted-foreground"><span>Account</span><span className="text-right">Debit</span><span className="text-right">Credit</span></div>
      {lines.map((l, i) => (
        <div key={i} className="grid grid-cols-[1fr_7rem_7rem] gap-2 border-b px-3 py-1.5 text-sm last:border-0">
          <span className={cn(l.credit > 0 && 'pl-4', !l.account_id && 'text-amber-700 dark:text-amber-300')}>{l.account}{l.memo && <span className="block text-xs text-muted-foreground">{l.memo}</span>}</span>
          <span className="text-right tabular-nums">{l.debit ? formatPKR(l.debit) : ''}</span>
          <span className="text-right tabular-nums">{l.credit ? formatPKR(l.credit) : ''}</span>
        </div>
      ))}
      <div className="grid grid-cols-[1fr_7rem_7rem] gap-2 border-t px-3 py-1.5 text-sm font-medium"><span>Total</span><span className="text-right tabular-nums">{formatPKR(debit)}</span><span className="text-right tabular-nums">{formatPKR(credit)}</span></div>
    </div>
  );
}
