import { useCallback, useEffect, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { GRN_STATUS_VARIANT, PO_STATUS, type GrnSummary, type PurchaseOrderSummary } from '@/types/purchasing';
import { Button } from '@/components/ui/button';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { TableSkeleton } from '@/components/TableSkeleton';
import { Pager } from '@/components/Pager';
import { FilterSelect } from '@/components/ReportFilters';
import { SupplierSelect } from '@/components/purchasing/SupplierSelect';
import { cn } from '@/lib/utils';
import { Plus, PencilSimpleLine, Receipt, CheckCircle, ArrowCounterClockwise } from '@phosphor-icons/react';
import { StatTiles } from '@/components/StatTiles';

/** Goods received notes of this branch. Drafts stay here until posted, so a delivery can be entered over time. */
export function GrnsPage() {
  const { hasPermission, branch } = useAuth();
  const canReceive = hasPermission('purchases:receive');
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const [data, setData] = useState<Paginated<GrnSummary> | null>(null);
  const [status, setStatus] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState(params.get('new') === '1');
  // How many GRNs in each state (the totals of one-row pages), for the tiles.
  const [counts, setCounts] = useState<Record<string, number> | null>(null);
  useEffect(() => {
    const keys = ['draft', 'not_invoiced', 'posted', 'reversed'];
    Promise.all(keys.map((k) => api.get<Paginated<GrnSummary>>('/grns', { params: { status: k, per_page: 1 } }).then((r) => r.data.total)))
      .then((n) => setCounts(Object.fromEntries(keys.map((k, i) => [k, n[i]])))).catch(() => setCounts(null));
  }, [branch?.id, data]);

  const load = useCallback(async () => {
    try {
      setData((await api.get<Paginated<GrnSummary>>('/grns', { params: { page, status: status || undefined, search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load goods received');
    }
  }, [page, status, search]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load, branch?.id]);
  useEffect(() => { setPage(1); }, [status, search]);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Goods received" description="Supplier deliveries: scan or type each line with batch and expiry, then post into stock"
        action={canReceive && <Button onClick={() => setCreating(true)} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">Receive goods</span></Button>} />
      {counts && (
        <StatTiles tiles={[
          { key: 'draft', icon: PencilSimpleLine, tone: 'warn', quiet: !counts.draft, label: 'Drafts', value: String(counts.draft), sub: 'not posted into stock yet',
            onClick: () => setStatus(status === 'draft' ? '' : 'draft'), active: status === 'draft' },
          { key: 'inv', icon: Receipt, tone: 'warn', quiet: !counts.not_invoiced, label: 'Not invoiced', value: String(counts.not_invoiced), sub: 'the supplier’s invoice not posted yet',
            onClick: () => setStatus(status === 'not_invoiced' ? '' : 'not_invoiced'), active: status === 'not_invoiced' },
          { key: 'posted', icon: CheckCircle, tone: 'good', label: 'Posted', value: String(counts.posted), sub: 'in stock',
            onClick: () => setStatus(status === 'posted' ? '' : 'posted'), active: status === 'posted' },
          { key: 'rev', icon: ArrowCounterClockwise, quiet: true, label: 'Reversed', value: String(counts.reversed), sub: 'taken back out of stock',
            onClick: () => setStatus(status === 'reversed' ? '' : 'reversed'), active: status === 'reversed' },
        ]} />
      )}
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="GRN or invoice number…" /></div>
        <FilterSelect label="Statuses" value={status} onChange={setStatus} options={[{ value: 'draft', label: 'Draft' }, { value: 'posted', label: 'Posted' }, { value: 'not_invoiced', label: 'Not invoiced' }, { value: 'reversed', label: 'Reversed' }]} />
      </div>

      {!data ? <TableSkeleton columns={6} /> : data.data.length === 0 ? <EmptyState title="Nothing received yet" description={canReceive ? 'Start with “Receive goods” when a delivery arrives' : undefined} /> : (
        <>
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow><TableHead>GRN</TableHead><TableHead>Supplier</TableHead><TableHead>Invoice</TableHead><TableHead>Lines</TableHead><TableHead className="text-right">Total</TableHead><TableHead>Status</TableHead></TableRow>
              </TableHeader>
              <TableBody>
                {data.data.map((g) => (
                  <TableRow key={g.id} className={cn('cursor-pointer', g.status === 'reversed' && 'opacity-60')} onClick={() => navigate(`/grns/${g.id}`)}>
                    <TableCell className="font-mono text-xs">{g.number}{g.branch && <StatusBadge status={g.branch.code} variant="outline" className="ml-1.5 font-sans" />}{g.purchase_order && <div className="text-muted-foreground">{g.purchase_order.number}</div>}{g.kind === 'asset' && <div className="font-sans text-muted-foreground">Fixed assets</div>}</TableCell>
                    <TableCell>{g.supplier.name}</TableCell>
                    <TableCell className="text-sm">{g.invoice ? <>{g.invoice.invoice_no}<div className="text-xs text-muted-foreground">{formatDate(g.invoice.invoice_date)}</div></> : g.invoice_pending ? <StatusBadge status="Not invoiced" variant="outline" className="border-amber-500 text-amber-700 dark:text-amber-400" /> : '—'}</TableCell>
                    <TableCell>{g.items}</TableCell>
                    <TableCell className="text-right tabular-nums money">{formatPKR(g.total)}</TableCell>
                    <TableCell><StatusBadge status={g.status} variant={GRN_STATUS_VARIANT[g.status]} /></TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </>
      )}

      <NewGrnDialog open={creating} presetOrder={params.get('po')} onClose={() => { setCreating(false); setParams({}, { replace: true }); }}
        onCreated={(id) => navigate(`/grns/${id}`)} />
    </div>
  );
}

/** Pick an open purchase order (its lines are copied in) or just a supplier. */
function NewGrnDialog({ open, presetOrder, onClose, onCreated }: { open: boolean; presetOrder: string | null; onClose: () => void; onCreated: (id: number) => void }) {
  const [orders, setOrders] = useState<PurchaseOrderSummary[]>([]);
  const [orderId, setOrderId] = useState('');
  const [supplierId, setSupplierId] = useState('');
  const [kind, setKind] = useState<'stock' | 'asset'>('stock');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!open) return;
    setOrderId(presetOrder ?? ''); setSupplierId(''); setKind('stock');
    api.get<Paginated<PurchaseOrderSummary>>('/purchase-orders', { params: { status: 'open', per_page: 100 } }).then((r) => setOrders(r.data.data.filter((o) => o.status !== 'draft' || o.items > 0))).catch(() => setOrders([]));
  }, [open, presetOrder]);

  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const r = await api.post<{ id: number }>('/grns', {
        ...(orderId && kind === 'stock' ? { purchase_order_id: Number(orderId) } : { supplier_id: Number(supplierId) }), kind,
      });
      onCreated(r.data.id);
    } catch (err) {
      showErrorToast(err, 'Failed to start the GRN');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Receive goods</DialogTitle>
          <DialogDescription>Against a purchase order (its lines are filled in), or straight from a supplier.</DialogDescription>
        </DialogHeader>
        <form onSubmit={create} className="space-y-3">
          <div className="grid grid-cols-2 gap-2">
            {([['stock', 'Stock', 'Medicines and goods for sale'], ['asset', 'Fixed assets', 'AC, computers, furniture — into the asset register']] as const).map(([k, title, hint]) => (
              <label key={k} className="flex cursor-pointer items-start gap-2 rounded-lg border p-3 text-sm has-checked:border-primary has-checked:bg-primary/5">
                <input type="radio" name="grn-kind" className="mt-1 accent-[var(--primary)]" checked={kind === k} onChange={() => setKind(k)} />
                <span><span className="font-medium">{title}</span><span className="block text-xs text-muted-foreground">{hint}</span></span>
              </label>
            ))}
          </div>
          {kind === 'stock' && orders.length > 0 && (
            <FormField label="Purchase order">
              <NativeSelect className="w-full" value={orderId} onChange={(e) => setOrderId(e.target.value)}>
                <NativeSelectOption value="">No order — choose the supplier</NativeSelectOption>
                {orders.map((o) => <NativeSelectOption key={o.id} value={String(o.id)}>{o.number} · {o.supplier.name} · {PO_STATUS[o.status].label}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
          )}
          {(!orderId || kind === 'asset') && <FormField label="Supplier" required><SupplierSelect value={supplierId} onChange={setSupplierId} required /></FormField>}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={busy || ((!orderId || kind === 'asset') && !supplierId)} className="bg-accent hover:bg-accent/90 text-accent-foreground">Start</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
