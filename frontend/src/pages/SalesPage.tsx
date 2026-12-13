import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { getErrorMessage, showErrorToast, showToast } from '@/lib/toast';
import { formatDateTime, formatPKR, billFigures } from '@/lib/format';
import { packBreakdown } from '@/lib/qty';
import { CameraScanButton } from '@/components/CameraScanButton';
import { useScanListener } from '@/hooks/useScanListener';
import type { Paginated } from '@/types/auth';
import { METHOD_LABELS, type Sale, type SaleSummary } from '@/types/sales';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { TableSkeleton } from '@/components/TableSkeleton';
import { Pager } from '@/components/Pager';
import { FilterSelect } from '@/components/ReportFilters';
import { ExpiryText } from '@/components/ExpiryText';
import { ReceiptDialog } from '@/components/sales/ReceiptDialog';
import { cn } from '@/lib/utils';
import { ArrowUUpLeft, Printer, Prohibit } from '@phosphor-icons/react';
import { promptDialog } from '@/components/ConfirmHost';
import { DateInput } from '@/components/DateInput';

const today = () => new Date().toLocaleDateString('en-CA');

/** Bills of this branch (a cashier sees their own). Scan a receipt's barcode to open it. */
/** Counter staff (no `sales:view`) see their own bills of today and the two days before. */
const COUNTER_DAYS = 2;
const daysAgo = (n: number) => { const d = new Date(); d.setDate(d.getDate() - n); return d.toLocaleDateString('en-CA'); };

export function SalesPage() {
  const { branch, hasPermission } = useAuth();
  const counter = !hasPermission('sales:view');
  const [data, setData] = useState<Paginated<SaleSummary> | null>(null);
  const [date, setDate] = useState(today());
  // ?search= (from the sales register's bill numbers) opens with that bill found.
  const [search, setSearch] = useState(() => new URLSearchParams(window.location.search).get('search') ?? '');
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const [openId, setOpenId] = useState<number | null>(null);
  // A bill opened by its receipt number (any day): shown as found, not loaded again by id.
  const [found, setFound] = useState<Sale | null>(null);
  const [receiptNo, setReceiptNo] = useState('');
  const searchRef = useRef<HTMLInputElement>(null);

  const load = useCallback(async () => {
    try {
      setData((await api.get<Paginated<SaleSummary>>('/sales', { params: { page, date: search ? undefined : date || undefined, search: search.trim() || undefined, status: status || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load sales');
    }
  }, [page, date, search, status]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load, branch?.id]);
  useEffect(() => { setPage(1); }, [date, search, status]);

  // Scanning a receipt opens its bill (for returns).
  const openReceipt = async (code: string) => {
    try {
      const sale = (await api.get<Sale>('/sales/find', { params: { number: code.trim() } })).data;
      setFound(sale); setOpenId(sale.id); setReceiptNo('');
    } catch (err) { showErrorToast(err, `No bill ${code}`); }
  };
  useScanListener(openReceipt, searchRef);
  // ?receipt=<number> (from the quick search): open that bill.
  const [params, setParams] = useSearchParams();
  const wantedReceipt = params.get('receipt');
  useEffect(() => {
    if (!wantedReceipt) return;
    void openReceipt(wantedReceipt);
    setParams({}, { replace: true });
  }, [wantedReceipt]); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title={counter ? 'My sales' : 'Sales'} description={counter
        ? 'Your bills of today and the two days before. For an older bill (a return), type or scan its receipt number.'
        : 'Bills of this branch. Scan the barcode on a receipt to open it for a return.'} />
      <form className="flex flex-wrap items-center gap-2 rounded-xl border bg-card p-2" onSubmit={(e) => { e.preventDefault(); if (receiptNo.trim()) void openReceipt(receiptNo); }}>
        <span className="pl-1 text-sm font-medium">Open a receipt</span>
        <Input value={receiptNo} onChange={(e) => setReceiptNo(e.target.value)} placeholder="Receipt no., e.g. IW-BR1-2612-14" className="w-64" />
        <Button type="submit" size="sm" variant="outline" disabled={!receiptNo.trim()}>Open</Button>
        <CameraScanButton onScan={openReceipt} title="Scan a receipt with the camera" />
        <span className="text-xs text-muted-foreground">Any day — to take items back.</span>
      </form>
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder={counter ? 'Invoice no. or patient (last 3 days)…' : 'Invoice no. or patient (any date)…'} /></div>
        <DateInput required value={date} min={counter ? daysAgo(COUNTER_DAYS) : undefined} max={today()} onChange={(e) => setDate(e.target.value)} className="w-40" disabled={!!search} />
        <FilterSelect label="Bills" value={status} onChange={setStatus} options={[{ value: 'credit', label: 'On account' }, { value: 'returned', label: 'With returns' }, { value: 'voided', label: 'Voided' }]} />
      </div>
      {!data ? <TableSkeleton columns={6} /> : data.data.length === 0 ? <EmptyState title="No bills" description={search ? 'Try another search' : 'No sales on this day'}
        action={!search && date === today() && hasPermission('sales:create') && <Link to="/pos" className="inline-flex h-9 items-center rounded-md bg-accent px-4 text-sm font-medium text-accent-foreground hover:bg-accent/90">Open the till</Link>} /> : (
        <>
          <div className="overflow-x-auto">
            <Table>
              <TableHeader><TableRow><TableHead>Bill</TableHead><TableHead>Customer / patient</TableHead><TableHead>Items</TableHead><TableHead>Paid by</TableHead><TableHead className="text-right">Total</TableHead><TableHead className="pl-6">Cashier</TableHead></TableRow></TableHeader>
              <TableBody>
                {data.data.map((s) => (
                  <TableRow key={s.id} className={cn('cursor-pointer', s.voided_at && 'opacity-60')} onClick={() => setOpenId(s.id)}>
                    <TableCell className="font-mono text-xs">{s.number}<div className="text-muted-foreground">{formatDateTime(s.created_at)}</div></TableCell>
                    <TableCell className="text-sm">{s.customer?.name ?? s.patient_name ?? <span className="text-muted-foreground">Walk-in</span>}</TableCell>
                    <TableCell>{s.items}</TableCell>
                    <TableCell className="text-sm">{s.payment}</TableCell>
                    <TableCell className="text-right tabular-nums money">{formatPKR(s.total)}
                      {s.voided_at && <div><StatusBadge status="Voided" variant="destructive" /></div>}
                      {s.has_returns && !s.voided_at && <div><StatusBadge status="Returns" variant="outline" /></div>}</TableCell>
                    <TableCell className="pl-6 text-sm">{s.cashier}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </>
      )}
      <SaleSheet id={openId} preset={found?.id === openId ? found : null} onClose={() => { setOpenId(null); setFound(null); }} onChanged={load} />
    </div>
  );
}

function SaleSheet({ id, preset, onClose, onChanged }: { id: number | null; preset: Sale | null; onClose: () => void; onChanged: () => void }) {
  const { hasPermission } = useAuth();
  const [sale, setSale] = useState<Sale | null>(null);
  const [printing, setPrinting] = useState<number | null>(null);
  const [returning, setReturning] = useState(false);
  const closePrint = useCallback(() => setPrinting(null), []);

  useEffect(() => {
    if (!id) { setSale(null); return; }
    if (preset) { setSale(preset); return; }
    api.get<Sale>(`/sales/${id}`).then((r) => setSale(r.data)).catch((err) => { showErrorToast(err, 'Could not open the bill'); onClose(); });
  }, [id, preset, onClose]);

  const requestVoid = async () => {
    if (!sale) return;
    const reason = (await promptDialog(`Void ${sale.number} (${formatPKR(sale.total)})? Everything goes back into stock.\n\nReason:`))?.trim();
    if (!reason || reason.length < 3) return;
    try {
      const r = await api.post<{ status: string; sale: Sale }>(`/sales/${sale.id}/void-requests`, { reason });
      setSale(r.data.sale);
      showToast(r.data.status === 'approved' ? 'Bill voided' : 'Void requested — a manager will approve it', 'success');
      onChanged();
    } catch (err) {
      showErrorToast(err, 'Failed');
    }
  };

  // Approvers return at once; other staff ask for a return (a manager approves).
  const canReturn = (hasPermission('sales:return') || hasPermission('sales:return-approve') || hasPermission('sales:create')) && sale && !sale.voided_at && sale.lines.some((l) => l.returned_qty < l.base_qty);

  return (
    <Sheet open={id !== null} onOpenChange={(o) => !o && onClose()}>
      <SheetContent className="w-full sm:max-w-xl overflow-y-auto">
        <SheetHeader>
          <SheetTitle>{sale?.number ?? 'Loading…'}</SheetTitle>
          <SheetDescription>{sale && `${formatDateTime(sale.created_at)} · ${sale.cashier}${sale.customer ? ` · ${sale.customer.name}${sale.contact ? ` (${sale.contact.name})` : ''}` : ''}${sale.patient_name ? ` · patient ${sale.patient_name}` : ''}`}</SheetDescription>
        </SheetHeader>
        {sale && (
          <div className="space-y-4 px-4 pb-6 text-sm">
            {sale.voided_at && <div className="rounded-md border border-destructive/40 bg-destructive/5 p-2 text-destructive">Voided {formatDateTime(sale.voided_at)}{sale.voided_by && ` by ${sale.voided_by}`}</div>}
            {sale.void_request && <div className="rounded-md border p-2">Void requested by {sale.void_request.requested_by}: “{sale.void_request.reason}” — waiting for a manager.</div>}
            <div className="flex flex-wrap gap-2">
              <Button size="sm" variant="outline" onClick={() => setPrinting(sale.id)}><Printer className="size-4 mr-1" />Receipt</Button>
              {canReturn && <Button size="sm" variant="outline" onClick={() => setReturning(true)}><ArrowUUpLeft className="size-4 mr-1" />Return items</Button>}
              {!sale.voided_at && !sale.void_request && !sale.has_returns && new Date(sale.created_at).toDateString() === new Date().toDateString() && <Button size="sm" variant="outline" onClick={requestVoid}><Prohibit className="size-4 mr-1" />{hasPermission('sales:void-approve') ? 'Void' : 'Request void'}</Button>}
            </div>
            <ul className="divide-y rounded-lg border">
              {sale.lines.map((l) => (
                <li key={l.id} className="flex justify-between gap-2 px-3 py-2">
                  <span className="min-w-0">
                    <span className="font-medium">{l.product.name}</span>{l.above_mrp && <StatusBadge status="Above MRP" variant="outline" className="ml-1" />}
                    <span className="block text-xs text-muted-foreground">{l.quantity} {l.unit.name} × {formatPKR(l.unit_price)}{l.discount_percent ? ` −${l.discount_percent}%` : ''}
                      {' · '}{l.batches.map((b) => b.batch_no || '—').join(', ')} {l.batches[0] && <span className="whitespace-nowrap"><ExpiryText date={l.batches[0].expiry_date} /></span>}</span>
                    {l.returned_qty > 0 && <span className="block text-xs text-amber-600 dark:text-amber-400">Returned {packBreakdown(l.returned_qty, [l.unit, { name: l.base_unit ?? 'loose', multiplier: 1 }])}</span>}
                  </span>
                  <span className="shrink-0 text-right tabular-nums">{formatPKR(billFigures(sale).round(l.total))}{l.cost !== null && <span className="block whitespace-nowrap text-xs text-muted-foreground">cost {formatPKR(l.cost)}</span>}</span>
                </li>
              ))}
            </ul>
            <div className="space-y-1">
              {billFigures(sale).discount > 0 && <Line l="Discount" r={formatPKR(-billFigures(sale).discount)} />}
              {sale.tax_total > 0 && <Line l="Incl. sales tax" r={formatPKR(sale.tax_total)} />}
              <Line l={<b>Total</b>} r={<b>{formatPKR(sale.total)}</b>} />
              {sale.payments.map((p) => <Line key={p.method} l={`${p.label}${p.reference ? ` (${p.reference})` : ''}`} r={formatPKR(p.amount)} />)}
              {sale.amount_received !== null && <Line l="Cash received / change" r={`${formatPKR(sale.amount_received)} / ${formatPKR(sale.change)}`} />}
            </div>
            {sale.returns.length > 0 && (
              <div className="space-y-1">
                <div className="font-medium">Returns</div>
                {sale.returns.map((r) => <Line key={r.id} l={`${r.number} · ${formatDateTime(r.created_at)} · ${r.user}${r.reason ? ` · ${r.reason}` : ''}`} r={`${formatPKR(r.total)} ${METHOD_LABELS[r.refund_method] ?? r.refund_method}`} />)}
              </div>
            )}
          </div>
        )}
        <ReceiptDialog saleId={printing} onClose={closePrint} />
        {sale && <ReturnDialog sale={sale} open={returning} onClose={() => setReturning(false)} onDone={(s) => { setSale(s); setReturning(false); onChanged(); }} />}
      </SheetContent>
    </Sheet>
  );
}

function Line({ l, r }: { l: React.ReactNode; r: React.ReactNode }) {
  return <div className="flex justify-between gap-2"><span>{l}</span><span className="tabular-nums">{r}</span></div>;
}

/** Pick what comes back (in the line's pack or loose units) and how to refund. */
function ReturnDialog({ sale, open, onClose, onDone }: { sale: Sale; open: boolean; onClose: () => void; onDone: (s: Sale) => void }) {
  const { hasPermission } = useAuth();
  const direct = hasPermission('sales:return-approve');
  const [qty, setQty] = useState<Record<number, { n: string; loose: boolean }>>({});
  const [reason, setReason] = useState('');
  const [method, setMethod] = useState('');
  const [busy, setBusy] = useState(false);
  const [ref, setRef] = useState(() => crypto.randomUUID());
  useEffect(() => { if (open) { setQty({}); setReason(''); setMethod(sale.credit_amount > 0 && sale.customer ? 'credit' : 'cash'); setRef(crypto.randomUUID()); } }, [open, sale]);

  const items = sale.lines.map((l) => {
    const q = qty[l.id];
    const base = q ? (Number(q.n) || 0) * (q.loose ? 1 : l.unit.multiplier) : 0;
    return { line: l, base, open: l.base_qty - l.returned_qty };
  });
  const chosen = items.filter((i) => i.base > 0);
  const estimate = chosen.reduce((s, i) => s + Math.round((i.line.total * i.base) / i.line.base_qty), 0);
  const invalid = chosen.some((i) => i.base > i.open);

  const submit = async () => {
    setBusy(true);
    try {
      const body = { client_ref: ref, reason: reason.trim() || null, refund_method: method, items: chosen.map((i) => ({ sale_item_id: i.line.id, base_qty: i.base })) };
      if (!direct) {
        await api.post(`/sales/${sale.id}/return-requests`, body);
        showToast('Sent to a manager for approval — give the refund once it is approved (Void & return requests)', 'success');
        onClose();
        return;
      }
      const r = await api.post<{ number: string; total: number; sale: Sale }>(`/sales/${sale.id}/returns`, body);
      showToast(`${r.data.number}: refund ${formatPKR(r.data.total)} ${method === 'credit' ? 'to the account' : `(${METHOD_LABELS[method] ?? method})`}`, 'success');
      onDone(r.data.sale);
    } catch (err) {
      showToast(getErrorMessage(err, 'Return failed'), 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader><DialogTitle>Return from {sale.number}</DialogTitle><DialogDescription>{direct ? 'Stock goes back to the batches it was sold from.' : 'A manager approves the return; nothing is refunded until then.'}</DialogDescription></DialogHeader>
        <ul className="space-y-2 text-sm">
          {items.map(({ line: l, open: left, base }) => (
            <li key={l.id} className={cn('flex items-center justify-between gap-2', left === 0 && 'opacity-50')}>
              <span className="min-w-0">{l.product.name}<span className="block text-xs text-muted-foreground">can return {packBreakdown(left, l.unit.multiplier > 1 ? [l.unit, { name: l.base_unit ?? 'loose', multiplier: 1 }] : [l.unit])}</span></span>
              <span className="flex shrink-0 gap-1">
                <Input className={cn('h-8 w-16 text-right', base > left && 'border-destructive')} inputMode="numeric" disabled={left === 0} value={qty[l.id]?.n ?? ''} placeholder="0"
                  onChange={(e) => setQty({ ...qty, [l.id]: { n: e.target.value, loose: qty[l.id]?.loose ?? false } })} />
                {l.unit.multiplier > 1 && (
                  <NativeSelect className="h-8 w-24" value={qty[l.id]?.loose ? 'loose' : 'unit'} disabled={left === 0} onChange={(e) => setQty({ ...qty, [l.id]: { n: qty[l.id]?.n ?? '', loose: e.target.value === 'loose' } })}>
                    <NativeSelectOption value="unit">{l.unit.name}</NativeSelectOption>
                    <NativeSelectOption value="loose">{l.base_unit ?? 'Loose'}</NativeSelectOption>
                  </NativeSelect>
                )}
                {/* Keep the quantity boxes in one column when a line has no pack choice. */}
                {l.unit.multiplier === 1 && <span className="h-8 w-24 rounded-md border border-transparent px-2 text-xs leading-8 text-muted-foreground">{l.unit.name}</span>}
              </span>
            </li>
          ))}
        </ul>
        <div className="grid grid-cols-2 gap-2">
          <NativeSelect className="w-full" value={method} onChange={(e) => setMethod(e.target.value)}>
            <NativeSelectOption value="cash">Refund cash</NativeSelectOption>
            {sale.payments.filter((p) => !['cash', 'credit'].includes(p.method)).map((p) => <NativeSelectOption key={p.method} value={p.method}>Refund to {p.label}</NativeSelectOption>)}
            {sale.customer && <NativeSelectOption value="credit">Credit {sale.customer.name}’s account</NativeSelectOption>}
          </NativeSelect>
          <Input placeholder={direct ? 'Reason (optional)' : 'Reason (needed)'} value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} />
        </div>
        <DialogFooter>
          <span className="mr-auto self-center text-sm">Refund about <b>{formatPKR(estimate)}</b></span>
          <Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button onClick={submit} disabled={busy || chosen.length === 0 || invalid || (!direct && reason.trim().length < 3)} className="bg-accent hover:bg-accent/90 text-accent-foreground">{direct ? 'Return' : 'Ask for approval'}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
