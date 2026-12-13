import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import type { Product } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { FormField } from '@/components/FormField';
import { ProductSearch } from '@/components/ProductSearch';
import { FilterSelect } from '@/components/ReportFilters';
import { confirmDialog } from '@/components/ConfirmHost';
import { cn } from '@/lib/utils';
import { Gift, Plus, Trash } from '@phosphor-icons/react';
import { DateInput } from '@/components/DateInput';

type DealType = 'buy_get' | 'product_off' | 'bundle' | 'bill_off';
interface DealItem { product_unit_id: number; product_id: number; name: string; unit: string; multiplier: number; quantity: number; role: 'buy' | 'get'; units?: { id: number; name: string; multiplier: number }[] }
interface Deal {
  id: number; name: string; type: DealType; summary: string; status: 'running' | 'upcoming' | 'ended' | 'off'; is_active: boolean; auto_apply: boolean;
  starts_on: string | null; ends_on: string | null; branch_ids: number[] | null;
  buy_qty: number | null; get_qty: number | null; percent: number | null; amount: number | null; min_total: number | null; notes: string | null;
  items: DealItem[]; sales: number; given: number;
}

const TYPES: { value: DealType; label: string; hint: string }[] = [
  { value: 'buy_get', label: 'Buy X get Y free', hint: 'e.g. buy 2 Vitamin C, get 1 free — or a different product free' },
  { value: 'product_off', label: '% or Rs off', hint: 'e.g. 15% off Omega 3, or Rs 100 off each bottle' },
  { value: 'bundle', label: 'Bundle price', hint: 'e.g. Vitamin D + Calcium together for Rs 2,000' },
  { value: 'bill_off', label: 'Bill offer', hint: 'e.g. 5% off bills of Rs 5,000 or more' },
];
const STATUS = { running: { label: 'Running', variant: 'default' }, upcoming: { label: 'Starts later', variant: 'outline' }, ended: { label: 'Ended', variant: 'secondary' }, off: { label: 'Off', variant: 'secondary' } } as const;

interface Form {
  id: number | null; name: string; type: DealType; is_active: boolean; auto_apply: boolean; starts_on: string; ends_on: string; branch_ids: number[];
  buy_qty: string; get_qty: string; off: 'percent' | 'amount'; percent: string; amount: string; min_total: string; notes: string;
  items: DealItem[]; freeOther: boolean;
}
const blank = (): Form => ({ id: null, name: '', type: 'buy_get', is_active: true, auto_apply: true, starts_on: '', ends_on: '', branch_ids: [], buy_qty: '2', get_qty: '1', off: 'percent', percent: '', amount: '', min_total: '', notes: '', items: [], freeOther: false });

/**
 * Deals the till applies by itself: buy X get Y, % / Rs off, bundles and bill offers. Each can
 * run for some dates and some branches; the till shows what each deal took off and tells the
 * cashier when the customer is one item away from a deal.
 */
export function DealsPage() {
  const { hasPermission, user } = useAuth();
  const canEdit = hasPermission('deals:manage');
  const [deals, setDeals] = useState<Deal[] | null>(null);
  const [status, setStatus] = useState('');
  const [form, setForm] = useState<Form | null>(null);
  const [busy, setBusy] = useState(false);
  const branches = user?.branches ?? [];

  const load = useCallback(async () => {
    try { setDeals((await api.get<Deal[]>('/deals', { params: { status: status || undefined } })).data); } catch (err) { showErrorToast(err, 'Failed to load deals'); }
  }, [status]);
  useEffect(() => { load(); }, [load]);

  const edit = (d: Deal) => setForm({
    id: d.id, name: d.name, type: d.type, is_active: d.is_active, auto_apply: d.auto_apply, starts_on: d.starts_on ?? '', ends_on: d.ends_on ?? '', branch_ids: d.branch_ids ?? [],
    buy_qty: String(d.buy_qty ?? 2), get_qty: String(d.get_qty ?? 1), off: d.percent ? 'percent' : 'amount',
    percent: d.percent ? String(d.percent) : '', amount: d.amount ? String(d.amount / 100) : '', min_total: d.min_total ? String(d.min_total / 100) : '', notes: d.notes ?? '',
    items: d.items, freeOther: d.items.some((i) => i.role === 'get'),
  });

  const addProduct = (p: Product, role: 'buy' | 'get') => {
    if (!form) return;
    const units = p.units.filter((u) => u.is_active && u.is_sale_unit);
    const unit = [...units].sort((a, b) => a.multiplier - b.multiplier).find((u) => u.multiplier > 1 && units.length > 1 && u.price !== null) ?? units[0];
    if (!unit) return;
    setForm({ ...form, items: [...form.items, { product_unit_id: unit.id, product_id: p.id, name: p.display_name, unit: unit.name, multiplier: unit.multiplier, quantity: 1, role, units: units.map((u) => ({ id: u.id, name: u.name, multiplier: u.multiplier })) }] });
  };
  const setItem = (i: number, patch: Partial<DealItem>) => form && setForm({ ...form, items: form.items.map((x, j) => (j === i ? { ...x, ...patch } : x)) });

  const save = async () => {
    if (!form) return;
    const t = form.type;
    const money = (v: string) => (v.trim() === '' ? null : toPaisa(v));
    const body: Record<string, unknown> = {
      name: form.name.trim(), is_active: form.is_active, auto_apply: form.auto_apply, starts_on: form.starts_on || null, ends_on: form.ends_on || null,
      branch_ids: form.branch_ids.length ? form.branch_ids : null, notes: form.notes.trim() || null,
      buy_qty: t === 'buy_get' ? Number(form.buy_qty) : null, get_qty: t === 'buy_get' ? Number(form.get_qty) : null,
      percent: (t === 'product_off' || t === 'bill_off') && form.off === 'percent' ? Number(form.percent) || null : null,
      amount: t === 'bundle' ? money(form.amount) : (t === 'product_off' || t === 'bill_off') && form.off === 'amount' ? money(form.amount) : null,
      min_total: t === 'bill_off' ? money(form.min_total) ?? 0 : null,
    };
    if (t !== 'bill_off') {
      body.items = form.items.filter((i) => t === 'buy_get' && !form.freeOther ? i.role === 'buy' : true)
        .map((i) => ({ product_unit_id: i.product_unit_id, quantity: t === 'bundle' ? i.quantity : 1, role: t === 'buy_get' ? i.role : 'buy' }));
    }
    if (!form.id) body.type = t;
    setBusy(true);
    try {
      if (form.id) await api.put(`/deals/${form.id}`, body); else await api.post('/deals', body);
      showToast(form.id ? 'Deal saved' : 'Deal added — the till applies it from now on', 'success');
      setForm(null);
      load();
    } catch (err) {
      showErrorToast(err, 'Could not save the deal');
    } finally {
      setBusy(false);
    }
  };

  const remove = async (d: Deal) => {
    if (!await confirmDialog(`Delete the deal “${d.name}”?`)) return;
    try { await api.delete(`/deals/${d.id}`); load(); } catch (err) { showErrorToast(err, 'Could not delete'); }
  };
  const toggle = async (d: Deal) => {
    try { await api.put(`/deals/${d.id}`, { is_active: !d.is_active }); load(); } catch (err) { showErrorToast(err, 'Failed'); }
  };

  const branchName = (ids: number[] | null) => (ids ? ids.map((id) => branches.find((b) => b.id === id)?.code ?? `#${id}`).join(', ') : 'All branches');

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Deals" description="Offers the till applies by itself"
        action={canEdit && <Button className="bg-accent text-accent-foreground hover:bg-accent/90" onClick={() => setForm(blank())}><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">New deal</span></Button>} />
      <FilterSelect label="All deals" value={status} onChange={setStatus} className="w-44"
        options={(Object.keys(STATUS) as (keyof typeof STATUS)[]).map((k) => ({ value: k, label: STATUS[k].label }))} />

      {deals && deals.length === 0 ? (
        <EmptyState title="No deals yet" description={canEdit ? 'Add a buy 2 get 1, a % off, a bundle or a bill offer.' : undefined} />
      ) : (
        <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
          {deals?.map((d) => (
            <div key={d.id} className={cn('flex flex-col gap-2 rounded-xl border bg-card p-4 text-sm', d.status !== 'running' && 'opacity-75')}>
              <div className="flex items-start justify-between gap-2">
                <div>
                  <div className="flex items-center gap-1.5 font-medium"><Gift className="size-4 text-accent" />{d.name}</div>
                  <div className="text-base font-semibold">{d.summary}</div>
                </div>
                <span className="flex shrink-0 flex-col items-end gap-1">
                  <StatusBadge status={STATUS[d.status].label} variant={STATUS[d.status].variant} />
                  {!d.auto_apply && <StatusBadge status="Picked at the till" variant="outline" />}
                </span>
              </div>
              {d.items.length > 0 && (
                <ul className="space-y-0.5 text-xs">
                  {d.items.map((i, k) => (
                    <li key={k}>{d.type === 'bundle' && `${i.quantity} × `}{i.name} <span className="text-muted-foreground">({i.unit})</span>{i.role === 'get' && <b> — free</b>}</li>
                  ))}
                </ul>
              )}
              <div className="text-xs text-muted-foreground">
                {branchName(d.branch_ids)} · {d.starts_on || d.ends_on ? `${d.starts_on ? formatDate(d.starts_on) : 'now'} – ${d.ends_on ? formatDate(d.ends_on) : 'no end'}` : 'no end date'}
                {d.sales > 0 && <> · used on {d.sales} bill{d.sales === 1 ? '' : 's'}, {formatPKR(d.given)} given</>}
              </div>
              {canEdit && (
                <div className="mt-auto flex gap-2 pt-1">
                  <Button size="sm" variant="outline" onClick={() => edit(d)}>Edit</Button>
                  <Button size="sm" variant="ghost" onClick={() => toggle(d)}>{d.is_active ? 'Switch off' : 'Switch on'}</Button>
                  {d.sales === 0 && <Button size="sm" variant="ghost" className="ml-auto" onClick={() => remove(d)} aria-label="Delete"><Trash className="size-4" /></Button>}
                </div>
              )}
            </div>
          ))}
        </div>
      )}

      <Dialog open={!!form} onOpenChange={(o) => !o && setForm(null)}>
        <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-xl">
          {form && (
            <form onSubmit={(e) => { e.preventDefault(); void save(); }} className="space-y-4">
              <DialogHeader>
                <DialogTitle>{form.id ? 'Edit deal' : 'New deal'}</DialogTitle>
                <DialogDescription>The till applies it by itself while it runs.</DialogDescription>
              </DialogHeader>

              {!form.id && (
                <div className="grid grid-cols-2 gap-2">
                  {TYPES.map((t) => (
                    <button key={t.value} type="button" onClick={() => setForm({ ...form, type: t.value, items: [] })}
                      className={cn('rounded-lg border p-2 text-left text-sm', form.type === t.value ? 'border-accent bg-accent/10 ring-1 ring-accent' : 'hover:bg-muted')}>
                      <div className="font-medium">{t.label}</div>
                      <div className="text-xs text-muted-foreground">{t.hint}</div>
                    </button>
                  ))}
                </div>
              )}

              <FormField label="Name (shown on the bill)" required>
                <Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} maxLength={100} required minLength={2} placeholder="e.g. Vitamin C 2+1" />
              </FormField>

              {form.type === 'buy_get' && (
                <div className="flex flex-wrap items-end gap-3">
                  <FormField label="Buy"><Input className="w-20" type="number" min={1} value={form.buy_qty} onChange={(e) => setForm({ ...form, buy_qty: e.target.value })} /></FormField>
                  <FormField label="Get free"><Input className="w-20" type="number" min={1} value={form.get_qty} onChange={(e) => setForm({ ...form, get_qty: e.target.value })} /></FormField>
                  <label className="flex h-9 items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={form.freeOther} onChange={(e) => setForm({ ...form, freeOther: e.target.checked })} />The free item is a different product</label>
                </div>
              )}
              {(form.type === 'product_off' || form.type === 'bill_off') && (
                <div className="flex flex-wrap items-end gap-3">
                  <FormField label="Off">
                    <NativeSelect className="w-40" value={form.off} onChange={(e) => setForm({ ...form, off: e.target.value as Form['off'] })}>
                      <NativeSelectOption value="percent">Percent (%)</NativeSelectOption>
                      <NativeSelectOption value="amount">{form.type === 'bill_off' ? 'Rupees off the bill' : 'Rupees off each'}</NativeSelectOption>
                    </NativeSelect>
                  </FormField>
                  {form.off === 'percent'
                    ? <FormField label="%"><Input className="w-24" inputMode="decimal" value={form.percent} onChange={(e) => setForm({ ...form, percent: e.target.value })} required /></FormField>
                    : <FormField label="Rs"><Input className="w-28" inputMode="decimal" value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} required /></FormField>}
                  {form.type === 'bill_off' && <FormField label="On bills of at least Rs"><Input className="w-32" inputMode="decimal" value={form.min_total} onChange={(e) => setForm({ ...form, min_total: e.target.value })} required /></FormField>}
                </div>
              )}
              {form.type === 'bundle' && (
                <FormField label="Bundle price Rs (for one set)"><Input className="w-32" inputMode="decimal" value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} required /></FormField>
              )}

              {form.type !== 'bill_off' && (['buy', ...(form.type === 'buy_get' && form.freeOther ? ['get'] : [])] as ('buy' | 'get')[]).map((role) => (
                <div key={role} className="space-y-2 rounded-lg border p-3">
                  <div className="text-sm font-medium">
                    {form.type === 'buy_get' ? (role === 'buy' ? 'Products to buy (any of them count)' : 'Free product(s)') : form.type === 'bundle' ? 'Items in the bundle' : 'Products'}
                  </div>
                  {form.items.map((it, i) => it.role !== role ? null : (
                    <div key={i} className="flex items-center gap-2 text-sm">
                      {form.type === 'bundle' && <Input className="h-8 w-16 text-right" type="number" min={1} value={it.quantity} onChange={(e) => setItem(i, { quantity: Math.max(1, Number(e.target.value) || 1) })} />}
                      <span className="min-w-0 flex-1 truncate">{it.name}</span>
                      {it.units && it.units.length > 1 && !(form.type === 'product_off' && form.off === 'percent') ? (
                        <NativeSelect className="h-8 w-32" value={String(it.product_unit_id)} onChange={(e) => {
                          const u = it.units!.find((x) => x.id === Number(e.target.value))!;
                          setItem(i, { product_unit_id: u.id, unit: u.name, multiplier: u.multiplier });
                        }}>
                          {it.units.map((u) => <NativeSelectOption key={u.id} value={String(u.id)}>{u.name}{u.multiplier > 1 ? ` ×${u.multiplier}` : ''}</NativeSelectOption>)}
                        </NativeSelect>
                      ) : <span className="text-xs text-muted-foreground">{form.type === 'product_off' && form.off === 'percent' ? 'every pack' : it.unit}</span>}
                      <Button type="button" size="sm" variant="ghost" onClick={() => setForm({ ...form, items: form.items.filter((_, j) => j !== i) })} aria-label="Remove"><Trash className="size-4" /></Button>
                    </div>
                  ))}
                  <ProductSearch onPick={(p) => addProduct(p, role)} placeholder="Add a product…" />
                </div>
              ))}

              <div className="flex flex-wrap gap-3">
                <FormField label="Starts"><DateInput value={form.starts_on} onChange={(e) => setForm({ ...form, starts_on: e.target.value })} /></FormField>
                <FormField label="Ends (last day)"><DateInput value={form.ends_on} min={form.starts_on || undefined} onChange={(e) => setForm({ ...form, ends_on: e.target.value })} /></FormField>
              </div>
              {branches.length > 1 && (
                <div className="space-y-1 text-sm">
                  <div className="font-medium">Branches <span className="font-normal text-muted-foreground">(none ticked = every branch)</span></div>
                  <div className="flex flex-wrap gap-3">
                    {branches.map((b) => (
                      <label key={b.id} className="flex items-center gap-1.5">
                        <input type="checkbox" className="size-4" checked={form.branch_ids.includes(b.id)}
                          onChange={(e) => setForm({ ...form, branch_ids: e.target.checked ? [...form.branch_ids, b.id] : form.branch_ids.filter((x) => x !== b.id) })} />
                        {b.name}
                      </label>
                    ))}
                  </div>
                </div>
              )}
              <label className="flex items-start gap-2 text-sm"><input type="checkbox" className="mt-0.5 size-4" checked={form.auto_apply} onChange={(e) => setForm({ ...form, auto_apply: e.target.checked })} />
                <span>Apply by itself<span className="block text-xs text-muted-foreground">Off: a “package” — the cashier adds it by searching its name at the till, or taps “Apply” when the bill qualifies. On: the till gives it whenever the bill qualifies (the cashier can still remove it from a bill).</span></span>
              </label>
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} />On</label>

              <DialogFooter>
                <Button type="button" variant="outline" onClick={() => setForm(null)}>Cancel</Button>
                <Button type="submit" disabled={busy} className="bg-accent text-accent-foreground hover:bg-accent/90">{busy ? 'Saving…' : 'Save deal'}</Button>
              </DialogFooter>
            </form>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}
