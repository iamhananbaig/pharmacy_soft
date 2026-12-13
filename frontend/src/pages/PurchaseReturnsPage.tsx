import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDateTime, formatPKR, toPaisa } from '@/lib/format';
import { packBreakdown } from '@/lib/qty';
import type { Paginated } from '@/types/auth';
import { RETURN_REASONS, type PurchaseReturn, type PurchaseReturnSummary, type ReturnReason, type UnitRef } from '@/types/purchasing';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { ExpiryText } from '@/components/ExpiryText';
import { SearchInput } from '@/components/SearchInput';
import { TableSkeleton } from '@/components/TableSkeleton';
import { Pager } from '@/components/Pager';
import { SupplierSelect } from '@/components/purchasing/SupplierSelect';
import { rupeeText } from '@/lib/purchasing';
import { ArrowLeft, Plus, Trash } from '@phosphor-icons/react';
import { confirmDialog } from '@/components/ConfirmHost';

interface BatchPick {
  id: number; batch_no: string; expiry_date: string | null; expired: boolean; qty_on_hand: number; unit_cost: number | null;
  supplier: { id: number; name: string } | null;
  rack: string | null;
  product: { id: number; code: string; name: string; units: UnitRef[] };
}
interface Line { batch: BatchPick; unitId: number; quantity: string; price: string }

/** Stock sent back to suppliers. A return is posted when saved: stock goes out, the credit comes off the supplier balance. */
export function PurchaseReturnsPage() {
  const { hasPermission, branch } = useAuth();
  const canReturn = hasPermission('purchases:return');
  const [data, setData] = useState<Paginated<PurchaseReturnSummary> | null>(null);
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState(false);
  const [viewing, setViewing] = useState<PurchaseReturn | null>(null);

  const load = useCallback(async () => {
    try { setData((await api.get<Paginated<PurchaseReturnSummary>>('/purchase-returns', { params: { page } })).data); } catch (err) { showErrorToast(err, 'Failed to load returns'); }
  }, [page]);
  useEffect(() => { setCreating(false); load(); }, [load, branch?.id]);

  const view = async (id: number) => {
    try { setViewing((await api.get<PurchaseReturn>(`/purchase-returns/${id}`)).data); } catch (err) { showErrorToast(err, 'Failed to open the return'); }
  };

  if (creating) return <NewReturn onDone={(r) => { setCreating(false); load(); if (r) setViewing(r); }} />;

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Purchase returns" description="Expired, short-dated or damaged stock sent back to suppliers"
        action={canReturn && <Button onClick={() => setCreating(true)} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">New return</span></Button>} />
      {!data ? <TableSkeleton columns={5} /> : data.data.length === 0 ? <EmptyState title="No returns yet" /> : (
        <>
          <div className="overflow-x-auto">
            <Table>
              <TableHeader><TableRow><TableHead>Return</TableHead><TableHead>Supplier</TableHead><TableHead>Reason</TableHead><TableHead>Lines</TableHead><TableHead className="text-right">Credit</TableHead></TableRow></TableHeader>
              <TableBody>
                {data.data.map((r) => (
                  <TableRow key={r.id} className="cursor-pointer" onClick={() => view(r.id)}>
                    <TableCell className="font-mono text-xs">{r.number}<div className="text-muted-foreground">{formatDateTime(r.created_at)}</div></TableCell>
                    <TableCell>{r.supplier.name}</TableCell>
                    <TableCell className="text-sm">{RETURN_REASONS[r.reason]}</TableCell>
                    <TableCell>{r.items}</TableCell>
                    <TableCell className="text-right tabular-nums money">{formatPKR(r.total)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </>
      )}

      <Dialog open={viewing !== null} onOpenChange={(o) => !o && setViewing(null)}>
        <DialogContent className="sm:max-w-2xl">
          <DialogHeader>
            <DialogTitle>{viewing?.number} · {viewing?.supplier.name}</DialogTitle>
            <DialogDescription>{viewing && `${RETURN_REASONS[viewing.reason]} · ${formatDateTime(viewing.created_at)}${viewing.created_by ? ` by ${viewing.created_by}` : ''}${viewing.notes ? ` · ${viewing.notes}` : ''}`}</DialogDescription>
          </DialogHeader>
          <ul className="divide-y text-sm">
            {viewing?.lines.map((l) => (
              <li key={l.id} className="flex justify-between gap-2 py-2">
                <span>{l.product.name}<span className="block text-xs text-muted-foreground">Batch {l.batch.batch_no || '—'} · <ExpiryText date={l.batch.expiry_date} /></span></span>
                <span className="text-right tabular-nums">{l.quantity} {l.unit.name} × {formatPKR(l.unit_price)}<span className="block font-medium">{formatPKR(l.amount)}</span></span>
              </li>
            ))}
          </ul>
          <div className="text-right font-semibold">Credit {viewing && formatPKR(viewing.total)}</div>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function NewReturn({ onDone }: { onDone: (r: PurchaseReturn | null) => void }) {
  const { hasPermission } = useAuth();
  const canCost = hasPermission('stock:view-cost');
  const [supplierId, setSupplierId] = useState('');
  const [reason, setReason] = useState<ReturnReason>('expired');
  const [notes, setNotes] = useState('');
  const [lines, setLines] = useState<Line[]>([]);
  const [search, setSearch] = useState('');
  const [expiring, setExpiring] = useState(true);
  const [onlySupplier, setOnlySupplier] = useState(true);
  const [batches, setBatches] = useState<BatchPick[]>([]);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    const t = setTimeout(() => {
      api.get<Paginated<BatchPick>>('/purchase-returns/batches', {
        params: { supplier_id: supplierId || undefined, only_supplier: supplierId && onlySupplier ? 1 : undefined, search: search.trim() || undefined, expiring_within: expiring ? 90 : undefined },
      }).then((r) => setBatches(r.data.data)).catch(() => setBatches([]));
    }, 200);
    return () => clearTimeout(t);
  }, [supplierId, onlySupplier, search, expiring]);

  const addBatch = (b: BatchPick) => {
    if (lines.some((l) => l.batch.id === b.id)) return;
    // The largest pack the stock divides into evenly (all 3 boxes), else single units.
    const units = b.product.units;
    const biggest = [...units].filter((u) => b.qty_on_hand % u.multiplier === 0).sort((a, x) => x.multiplier - a.multiplier)[0] ?? units.find((u) => u.multiplier === 1) ?? units[0];
    setLines((ls) => [...ls, { batch: b, unitId: biggest.id, quantity: String(b.qty_on_hand / biggest.multiplier), price: b.unit_cost !== null ? rupeeText(Math.round(b.unit_cost * biggest.multiplier)) : '' }]);
  };
  const edit = (id: number, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.batch.id === id ? { ...l, ...patch } : l)));
  const changeUnit = (l: Line, unitId: number) => {
    const u = l.batch.product.units.find((x) => x.id === unitId)!;
    edit(l.batch.id, { unitId, price: l.batch.unit_cost !== null ? rupeeText(Math.round(l.batch.unit_cost * u.multiplier)) : l.price });
  };
  const total = lines.reduce((s, l) => s + (Number(l.quantity) || 0) * (l.price === '' ? 0 : toPaisa(l.price)), 0);

  const submit = async () => {
    if (!await confirmDialog(`Return ${lines.length} line(s) to the supplier? Stock goes out now${total ? ` and ${formatPKR(total)} comes off what you owe` : ''}.`)) return;
    setBusy(true);
    try {
      const r = await api.post<PurchaseReturn>('/purchase-returns', {
        supplier_id: Number(supplierId), reason, notes: notes.trim() || null,
        items: lines.map((l) => ({ batch_id: l.batch.id, product_unit_id: l.unitId, quantity: Number(l.quantity), ...(l.price !== '' && { unit_price: toPaisa(l.price) }) })),
      });
      showToast(`Return ${r.data.number} saved`, 'success');
      onDone(r.data);
    } catch (err) {
      showErrorToast(err, 'Failed to save the return');
      setBusy(false);
    }
  };

  return (
    <div className="flex flex-col gap-4 p-3 sm:p-6">
      <PageHeader title="New purchase return" description="Pick the batches going back; the credit defaults to what they cost"
        action={<Button variant="outline" onClick={() => onDone(null)}><ArrowLeft className="size-4 sm:mr-1" /><span className="hidden sm:inline">Back</span></Button>} />
      <div className="grid gap-3 sm:grid-cols-3">
        <FormField label="Supplier" required><SupplierSelect value={supplierId} onChange={setSupplierId} required /></FormField>
        <FormField label="Reason" required>
          <NativeSelect className="w-full" value={reason} onChange={(e) => setReason(e.target.value as ReturnReason)}>
            {Object.entries(RETURN_REASONS).map(([k, v]) => <NativeSelectOption key={k} value={k}>{v}</NativeSelectOption>)}
          </NativeSelect>
        </FormField>
        <FormField label="Notes"><Input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={500} /></FormField>
      </div>

      {lines.length > 0 && (
        <div className="overflow-x-auto rounded-xl border">
          <Table>
            <TableHeader><TableRow><TableHead>Product / batch</TableHead><TableHead>On hand</TableHead><TableHead>Return</TableHead><TableHead className="text-right">Credit per unit Rs</TableHead><TableHead className="text-right">Amount</TableHead><TableHead className="w-10" /></TableRow></TableHeader>
            <TableBody>
              {lines.map((l) => (
                <TableRow key={l.batch.id}>
                  <TableCell className="text-sm"><div className="font-medium">{l.batch.product.name}</div><div className="text-xs text-muted-foreground">Batch {l.batch.batch_no || '—'} · <ExpiryText date={l.batch.expiry_date} /></div></TableCell>
                  <TableCell className="text-sm">{packBreakdown(l.batch.qty_on_hand, l.batch.product.units)}</TableCell>
                  <TableCell>
                    <div className="flex gap-1">
                      <Input className="h-8 w-16 text-right" inputMode="numeric" value={l.quantity} onChange={(e) => edit(l.batch.id, { quantity: e.target.value })} />
                      <NativeSelect className="h-8 w-24" value={String(l.unitId)} onChange={(e) => changeUnit(l, Number(e.target.value))}>
                        {l.batch.product.units.map((u) => <NativeSelectOption key={u.id} value={String(u.id)}>{u.name}</NativeSelectOption>)}
                      </NativeSelect>
                    </div>
                  </TableCell>
                  <TableCell className="text-right"><Input className="ml-auto h-8 w-24 text-right" inputMode="decimal" value={l.price} placeholder={canCost ? '' : 'At cost'} onChange={(e) => edit(l.batch.id, { price: e.target.value })} /></TableCell>
                  <TableCell className="text-right text-sm tabular-nums money">{l.price !== '' ? formatPKR((Number(l.quantity) || 0) * toPaisa(l.price)) : '—'}</TableCell>
                  <TableCell><Button variant="ghost" size="sm" onClick={() => setLines((ls) => ls.filter((x) => x.batch.id !== l.batch.id))} aria-label="Remove"><Trash className="size-4" /></Button></TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}
      {lines.length > 0 && (
        <div className="flex items-center justify-end gap-3">
          <span className="text-sm">Credit <b>{formatPKR(total)}</b></span>
          <Button onClick={submit} disabled={busy || !supplierId} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save return</Button>
        </div>
      )}

      <div className="space-y-2 rounded-xl border bg-card p-3">
        <div className="flex flex-wrap items-center gap-3 text-sm">
          <div className="min-w-56 flex-1"><SearchInput value={search} onChange={setSearch} placeholder="Find a batch: product name, code or batch no.…" /></div>
          <label className="flex items-center gap-2"><input type="checkbox" className="size-4" checked={expiring} onChange={(e) => setExpiring(e.target.checked)} />Expired or expiring in 90 days</label>
          {supplierId && <label className="flex items-center gap-2"><input type="checkbox" className="size-4" checked={onlySupplier} onChange={(e) => setOnlySupplier(e.target.checked)} />Only batches from this supplier</label>}
        </div>
        {batches.length === 0 ? <p className="text-sm text-muted-foreground">No batches match.</p> : (
          <ul className="divide-y text-sm">
            {batches.map((b) => (
              <li key={b.id} className="flex items-center justify-between gap-2 py-2">
                <span>{b.product.name} <span className="text-xs text-muted-foreground">· batch {b.batch_no || '—'} · <ExpiryText date={b.expiry_date} /> · {packBreakdown(b.qty_on_hand, b.product.units)}{b.supplier && ` · from ${b.supplier.name}`}{b.rack && ` · location ${b.rack}`}</span></span>
                <Button variant="outline" size="sm" onClick={() => addBatch(b)} disabled={lines.some((l) => l.batch.id === b.id)}><Plus className="size-3.5 mr-1" />Add</Button>
              </li>
            ))}
          </ul>
        )}
      </div>
    </div>
  );
}
