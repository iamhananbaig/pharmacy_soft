import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatDateTime, formatPKR, toPaisa } from '@/lib/format';
import { packBreakdown } from '@/lib/qty';
import type { Paginated } from '@/types/auth';
import type { BatchRow, Product } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { FilterSelect } from '@/components/ReportFilters';
import { ProductSearch } from '@/components/ProductSearch';
import { ExpiryText } from '@/components/ExpiryText';
import { Pager } from '@/components/Pager';
import { cn } from '@/lib/utils';
import { Plus, Trash } from '@phosphor-icons/react';

interface Adjustment {
  id: number; reason: string; note: string | null; value: number | null; user: string | null; created_at: string;
  lines: { product: { id: number; code: string; name: string }; batch: { batch_no: string; expiry_date: string | null }; qty: number; value: number | null }[];
}
const REASONS = [
  { value: 'damaged', label: 'Damaged', out: true },
  { value: 'lost', label: 'Lost / missing', out: true },
  { value: 'found', label: 'Found', out: false },
  { value: 'correction', label: 'Count correction', out: null },
  { value: 'other', label: 'Other', out: null },
] as const;
const REASON_LABEL: Record<string, string> = { ...Object.fromEntries(REASONS.map((r) => [r.value, r.label])), expired: 'Expiry write-off' };

interface Line {
  product: Product;
  batches: BatchRow[];
  batchId: string; // '' = new batch (found stock)
  unitId: string;
  qty: string;
  direction: 'out' | 'in';
  batch_no: string; expiry_date: string; unit_cost: string;
}

export function AdjustmentsPage() {
  const { hasPermission, branch } = useAuth();
  const canAdjust = hasPermission('stock:adjust');
  const canCost = hasPermission('stock:view-cost');
  const [reason, setReason] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Paginated<Adjustment> | null>(null);
  const [loading, setLoading] = useState(true);
  const [creating, setCreating] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setData((await api.get<Paginated<Adjustment>>('/stock/adjustments', { params: { page, reason: reason || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load adjustments');
    } finally {
      setLoading(false);
    }
  }, [page, reason, branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { load(); }, [load]);

  const rows = data?.data ?? [];

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Stock adjustments" description="Damaged, lost or found stock and count corrections. Every change is kept in the stock ledger."
        action={canAdjust && <Button onClick={() => setCreating(true)} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">New adjustment</span></Button>} />
      <FilterSelect label="Reasons" value={reason} onChange={(v) => { setReason(v); setPage(1); }} options={Object.entries(REASON_LABEL).map(([value, label]) => ({ value, label }))} className="w-48" />

      {loading && !data ? <TableSkeleton columns={4} /> : rows.length === 0 ? <EmptyState title="No adjustments" /> : (
        <ul className="space-y-2">
          {rows.map((a) => (
            <li key={a.id} className="rounded-xl border bg-card p-3 space-y-2">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                  <StatusBadge status={REASON_LABEL[a.reason] ?? a.reason} variant={a.reason === 'found' ? 'default' : a.reason === 'expired' ? 'destructive' : 'outline'} />
                  <span className="text-sm text-muted-foreground">#{a.id} · {formatDateTime(a.created_at)}{a.user && ` · ${a.user}`}</span>
                </div>
                {a.value !== null && <span className={cn('text-sm font-medium', a.value < 0 ? 'text-destructive' : 'text-emerald-600 dark:text-emerald-400')}>{a.value < 0 ? '−' : '+'}{formatPKR(Math.abs(a.value))}</span>}
              </div>
              {a.note && <p className="text-sm">{a.note}</p>}
              <ul className="text-sm space-y-0.5">
                {a.lines.map((l, i) => (
                  <li key={i} className="flex justify-between gap-2">
                    <span>{l.product.name} <span className="text-xs text-muted-foreground">batch {l.batch.batch_no || '—'}</span></span>
                    <span className={cn('tabular-nums', l.qty < 0 ? 'text-destructive' : 'text-emerald-600 dark:text-emerald-400')}>{l.qty > 0 ? '+' : ''}{l.qty}</span>
                  </li>
                ))}
              </ul>
            </li>
          ))}
        </ul>
      )}
      {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}

      {creating && <NewAdjustment canCost={canCost} onClose={() => setCreating(false)} onSaved={() => { setCreating(false); load(); }} />}
    </div>
  );
}

function NewAdjustment({ canCost, onClose, onSaved }: { canCost: boolean; onClose: () => void; onSaved: () => void }) {
  const [reason, setReason] = useState<(typeof REASONS)[number]['value']>('damaged');
  const [note, setNote] = useState('');
  const [lines, setLines] = useState<Line[]>([]);
  const [saving, setSaving] = useState(false);
  const fixed = REASONS.find((r) => r.value === reason)!.out;

  const addProduct = async (p: Product) => {
    try {
      const r = await api.get<{ batches: BatchRow[] }>(`/stock/products/${p.id}`);
      const smallest = p.units.filter((u) => u.is_active).sort((a, b) => a.multiplier - b.multiplier)[0];
      setLines((ls) => [...ls, {
        product: p, batches: r.data.batches, batchId: r.data.batches[0] ? String(r.data.batches[0].id) : '',
        unitId: String(smallest?.id ?? ''), qty: '', direction: fixed === false ? 'in' : 'out', batch_no: '', expiry_date: '', unit_cost: '',
      }]);
    } catch (err) {
      showErrorToast(err, 'Could not load the product\'s batches');
    }
  };

  const set = (i: number, patch: Partial<Line>) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)));

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    try {
      const items = lines.map((l) => {
        const unit = l.product.units.find((u) => String(u.id) === l.unitId);
        const base = Number(l.qty) * (unit?.multiplier ?? 1);
        const direction = fixed === null ? l.direction : fixed ? 'out' : 'in';
        if (l.batchId) return { batch_id: Number(l.batchId), qty: direction === 'out' ? -base : base };
        return {
          product_id: l.product.id, qty: base, batch_no: l.batch_no.trim() || null, expiry_date: l.expiry_date || null,
          unit_cost: l.unit_cost ? toPaisa(l.unit_cost) / (unit?.multiplier ?? 1) : 0,
        };
      });
      await api.post('/stock/adjustments', { reason, note: note.trim() || null, items });
      showToast('Stock adjusted', 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Adjustment failed');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>New stock adjustment</DialogTitle>
          <DialogDescription>Use Expiry for expired stock. Quantities are in the unit you pick.</DialogDescription>
        </DialogHeader>
        <form onSubmit={save} className="space-y-4">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Reason" required>
              <NativeSelect className="w-full" value={reason} onChange={(e) => setReason(e.target.value as typeof reason)}>
                {REASONS.map((r) => <NativeSelectOption key={r.value} value={r.value}>{r.label}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            <FormField label="Note"><Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} placeholder="What happened" /></FormField>
          </div>

          {lines.map((l, i) => {
            const units = l.product.units.filter((u) => u.is_active);
            const batch = l.batches.find((b) => String(b.id) === l.batchId);
            return (
              <div key={i} className="rounded-lg border p-3 space-y-2">
                <div className="flex items-center justify-between">
                  <span className="font-medium text-sm">{l.product.display_name}</span>
                  <Button type="button" variant="ghost" size="sm" onClick={() => setLines(lines.filter((_, j) => j !== i))} aria-label="Remove"><Trash className="size-4" /></Button>
                </div>
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                  <div className="col-span-2">
                    <FormField label="Batch">
                      <NativeSelect className="w-full" value={l.batchId} onChange={(e) => set(i, { batchId: e.target.value, direction: e.target.value ? l.direction : 'in' })}>
                        {l.batches.map((b) => <NativeSelectOption key={b.id} value={String(b.id)}>{b.batch_no || 'No batch'} · exp {b.expiry_date ?? '—'} · {packBreakdown(b.qty_on_hand, units)}</NativeSelectOption>)}
                        {fixed !== true && <NativeSelectOption value="">New batch (stock found)</NativeSelectOption>}
                      </NativeSelect>
                    </FormField>
                  </div>
                  {fixed === null && l.batchId && (
                    <FormField label="Change">
                      <NativeSelect className="w-full" value={l.direction} onChange={(e) => set(i, { direction: e.target.value as 'in' | 'out' })}>
                        <NativeSelectOption value="out">Take out (−)</NativeSelectOption>
                        <NativeSelectOption value="in">Add (+)</NativeSelectOption>
                      </NativeSelect>
                    </FormField>
                  )}
                  <FormField label="Qty">
                    <div className="flex gap-1">
                      <Input type="number" min={1} value={l.qty} onChange={(e) => set(i, { qty: e.target.value })} required className="w-20" />
                      <NativeSelect value={l.unitId} onChange={(e) => set(i, { unitId: e.target.value })}>
                        {units.map((u) => <NativeSelectOption key={u.id} value={String(u.id)}>{u.name}</NativeSelectOption>)}
                      </NativeSelect>
                    </div>
                  </FormField>
                </div>
                {batch && <p className="text-xs text-muted-foreground">Batch has {packBreakdown(batch.qty_on_hand, units)} · <ExpiryText date={batch.expiry_date} days={batch.days_left} /></p>}
                {!l.batchId && (
                  <div className="grid grid-cols-3 gap-2">
                    <FormField label="Batch no."><Input value={l.batch_no} onChange={(e) => set(i, { batch_no: e.target.value })} /></FormField>
                    <FormField label="Expiry"><Input type="date" value={l.expiry_date} onChange={(e) => set(i, { expiry_date: e.target.value })} /></FormField>
                    {canCost && <FormField label="Cost / unit Rs"><Input type="number" min={0} step="0.01" value={l.unit_cost} onChange={(e) => set(i, { unit_cost: e.target.value })} /></FormField>}
                  </div>
                )}
              </div>
            );
          })}

          <FormField label="Add a product"><ProductSearch onPick={addProduct} autoFocus /></FormField>

          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={saving || lines.length === 0} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save adjustment</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
