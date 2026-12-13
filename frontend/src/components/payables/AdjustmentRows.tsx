import { useEffect, useState } from 'react';
import api from '@/services/api';
import { formatPKR, toPaisa } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { AccountPicker, useAccounts } from '@/components/accounts/AccountsBits';
import { cn } from '@/lib/utils';
import { RatePicker, type PickerRate } from './Pickers';
import { Plus, Trash } from '@phosphor-icons/react';

export type AdjustmentType = 'withholding' | 'discount' | 'advance_tax' | 'other';

/** An adjustment row as typed (rupees as text). */
export interface AdjustmentRow {
  type: AdjustmentType;
  rate_id?: number | null;
  /** Income tax rows: on what is paid, after the discount, or after all adjustments (of the same items). */
  /** Sales tax rows: on the sales tax charged, or on the amount (worked out as chosen for the payment). Income tax: always the amount. */
  base_on: 'sales_tax' | 'amount';
  /** The picked rate's tax kind: only income tax asks filer / non-filer. */
  kind?: 'income' | 'sales';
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

type Rate = PickerRate;

export const TYPE_LABEL: Record<AdjustmentType, string> = { withholding: 'Tax withheld', discount: 'Discount received', advance_tax: 'Advance tax', other: 'Other' };

/** Filer or non-filer, chosen once per payment (no default) when it has tax rows. */
export type FilerChoice = '' | 'filer' | 'non_filer';
/** A row is complete with what it applies to, and a tax row with its rate. */
export const taxRowReady = (r: AdjustmentRow) => !r.applies_to.includes('none') && (r.type !== 'withholding' || !!r.rate_id);
/** Something still to choose before the payment can be posted: a row's rate / items, or filer for tax rows. */
export const needsFiler = (rows: AdjustmentRow[]) => rows.some((r) => r.type === 'withholding' && r.kind === 'income');
export const missingFiler = (rows: AdjustmentRow[], filer: FilerChoice) => rows.some((r) => !taxRowReady(r)) || (needsFiler(rows) && !filer);
/** Rows that can go to the server now (an income tax row waits for the filer choice). */
export const sendable = (rows: AdjustmentRow[], filer: FilerChoice) => rows.filter((r) => taxRowReady(r) && (r.type !== 'withholding' || r.kind !== 'income' || !!filer));
/** What tax on the amount is worked out on — chosen once for the payment. */
export type BaseChoice = 'paid' | 'after_discount' | 'after_adjustments';
export const BASE_LABEL: Record<BaseChoice, string> = { paid: 'the amount paid', after_discount: 'the amount after discount', after_adjustments: 'the amount after all adjustments' };

/** The payment's filer choice as the API takes it. */
export const filerBody = (filer: FilerChoice) => (filer ? filer === 'filer' : null);

/** Rows → the API's shape (rupees to paisa; an empty % = the rate's own). `itemKeys`: what is being paid now (stale picks drop off). */
export function adjustmentsBody(rows: AdjustmentRow[], itemKeys?: string[]) {
  // A row picked for items no longer being paid applies to nothing (it is left out until it is picked again).
  const live = itemKeys ? rows.filter((r) => !r.applies_to.length || r.applies_to.some((k) => itemKeys.includes(k))) : rows;
  return live.map((r) => ({
    type: r.type, rate_id: r.type === 'withholding' ? r.rate_id ?? null : null, base_on: r.type === 'withholding' && r.kind === 'sales' ? r.base_on : null,
    applies_to: itemKeys ? r.applies_to.filter((k) => itemKeys.includes(k)) : r.applies_to, mode: r.mode,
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
export function AdjustmentRows({ date, items, rows, onChange, results, ratesQuery, filer, onFiler, base, onBase, types = ['withholding', 'discount', 'advance_tax', 'other'] }: {
  date: string; items: { key: string; label: string }[]; rows: AdjustmentRow[]; onChange: (rows: AdjustmentRow[]) => void;
  filer: FilerChoice; onFiler: (f: FilerChoice) => void; base: BaseChoice; onBase: (b: BaseChoice) => void;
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
  const add = (type: AdjustmentType) => onChange([...rows, { type, rate_id: null, base_on: 'amount', applies_to: [], mode: type === 'withholding' ? 'percent' : 'amount',
    percent: '', amount: '', reason: '', direction: 'reduce' }]);
  const toggleItem = (i: number, key: string) => {
    const cur = rows[i].applies_to.length ? rows[i].applies_to.filter((k) => k !== 'none') : items.map((x) => x.key);
    const next = cur.includes(key) ? cur.filter((k) => k !== key) : [...cur, key];
    set(i, { applies_to: next.length === items.length ? [] : next.length ? next : ['none'] });
  };

  return (
    <div className="space-y-2 rounded-lg border p-3">
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-sm font-medium">Adjustments</span>
        <span className="flex-1" />
        {types.map((t) => <Button key={t} type="button" size="sm" variant="outline" onClick={() => add(t)} disabled={t === 'withholding' && !rates.length}><Plus className="mr-1 size-3.5" />{TYPE_LABEL[t]}</Button>)}
      </div>
      {rows.some((r) => r.type === 'withholding') && (
        <div className="flex flex-wrap items-center gap-2 rounded-md bg-muted/30 p-2 text-sm">
          {needsFiler(rows) && <>
            <span className="font-medium">The {ratesQuery.payee_id ? 'payee' : 'supplier'} is</span>
            <NativeSelect className={cn('w-40', !filer && 'border-destructive')} value={filer} onChange={(e) => onFiler(e.target.value as FilerChoice)} aria-label="Filer or non-filer" required>
              <NativeSelectOption value="">Filer or non-filer?</NativeSelectOption>
              <NativeSelectOption value="filer">a filer</NativeSelectOption>
              <NativeSelectOption value="non_filer">a non-filer</NativeSelectOption>
            </NativeSelect>
          </>}
          <span className="font-medium">Tax worked out on</span>
          <NativeSelect className="w-64" value={base} onChange={(e) => onBase(e.target.value as BaseChoice)} aria-label="Tax worked out on">
            {(Object.keys(BASE_LABEL) as BaseChoice[]).map((b) => <NativeSelectOption key={b} value={b}>{BASE_LABEL[b]}</NativeSelectOption>)}
          </NativeSelect>
          <span className="text-xs text-muted-foreground">— for every tax row of this payment</span>
        </div>
      )}
      {rows.length === 0 && <p className="text-sm text-muted-foreground">None — add tax withheld, a discount or other adjustments if the payment has any.</p>}
      {rows.map((r, i) => {
        const res = results?.[i];
        // [] = all items (also ones ticked later); ['none'] = none yet.
        const applied = r.applies_to.length ? r.applies_to.filter((k) => k !== 'none') : items.map((x) => x.key);
        return (
          <div key={i} className="space-y-2 rounded-md bg-muted/30 p-2">
            <div className="flex flex-wrap items-center gap-2">
              <span className="w-32 text-sm font-medium">{TYPE_LABEL[r.type]}</span>
              {r.type === 'withholding' && (
                <>
                  <div className="min-w-64 flex-1"><RatePicker rates={rates} value={r.rate_id ?? null} onChange={(id) => {
                    const kind = rates.find((x) => x.id === id)?.kind;
                    set(i, { rate_id: id, kind, base_on: kind === 'sales' ? 'sales_tax' : 'amount' });
                  }} /></div>
                  {r.kind === 'sales' && (
                    <NativeSelect className="w-52" value={r.base_on} onChange={(e) => set(i, { base_on: e.target.value as AdjustmentRow['base_on'] })} aria-label="On">
                      <NativeSelectOption value="sales_tax">On the sales tax charged</NativeSelectOption>
                      <NativeSelectOption value="amount">On the amount</NativeSelectOption>
                    </NativeSelect>
                  )}
                </>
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
            {items.length > 0 && (
              <div className="flex flex-wrap items-center gap-1.5 text-xs">
                <span className="text-muted-foreground">Applies to</span>
                {items.map((it) => (
                  <label key={it.key} className={cn('flex cursor-pointer items-center gap-1 rounded-full border px-2 py-0.5', applied.includes(it.key) ? 'border-primary bg-primary/10 text-foreground' : 'text-muted-foreground')}>
                    <input type="checkbox" className="size-3.5 accent-[var(--primary)]" checked={applied.includes(it.key)} onChange={() => toggleItem(i, it.key)} />{it.label}
                  </label>
                ))}
                {items.length > 1 && <>
                  <button type="button" className="underline" onClick={() => set(i, { applies_to: [] })}>All</button>
                  <button type="button" className="underline" onClick={() => set(i, { applies_to: ['none'] })}>None</button>
                </>}
              </div>
            )}
            <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
              {res && r.type === 'withholding' && <span>{res.percent}%{r.kind === 'income' ? ` (${res.filer ? 'filer' : 'non-filer'})` : ''} of {formatPKR(res.base)}{r.kind === 'sales' && r.base_on === 'sales_tax' ? ' sales tax charged' : base !== 'paid' ? (base === 'after_discount' ? ' (after discount)' : ' (after adjustments)') : ''}</span>}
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
