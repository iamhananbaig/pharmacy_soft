import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import type { SupplierInvoice, UninvoicedGrn } from '@/types/payables';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { Pager } from '@/components/Pager';
import { FormField } from '@/components/FormField';
import { DateInput } from '@/components/DateInput';
import { StatusBadge } from '@/components/StatusBadge';
import { promptDialog } from '@/components/ConfirmHost';
import { cn } from '@/lib/utils';
import { CheckCircle, Plus, Warning } from '@phosphor-icons/react';

const today = () => new Date().toLocaleDateString('en-CA');

/**
 * The supplier's invoices, each posted by the accountant against one GRN and matched against its
 * total. Payments are then made against them (supplier page → Pay invoices).
 */
export function SupplierInvoicesPage() {
  const { hasPermission, branch } = useAuth();
  const canPost = hasPermission('accounts:post');
  const [params, setParams] = useSearchParams();
  const [status, setStatus] = useState('open');
  const [search, setSearch] = useState(params.get('search') ?? '');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Paginated<SupplierInvoice> | null>(null);
  const [uninvoiced, setUninvoiced] = useState<UninvoicedGrn[]>([]);
  const [posting, setPosting] = useState<number | 'pick' | null>(params.get('grn') ? Number(params.get('grn')) : null);

  const load = useCallback(async () => {
    try {
      setData((await api.get<Paginated<SupplierInvoice>>('/supplier-invoices', { params: { status: search ? undefined : status, search: search.trim() || undefined, page } })).data);
      setUninvoiced((await api.get<UninvoicedGrn[]>('/supplier-invoices/uninvoiced')).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the invoices');
    }
  }, [status, search, page]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load, branch?.id]);
  useEffect(() => { setPage(1); }, [status, search]);

  const closePosting = () => {
    setPosting(null);
    if (params.get('grn')) { const next = new URLSearchParams(params); next.delete('grn'); setParams(next, { replace: true }); }
  };

  const voidInvoice = async (i: SupplierInvoice) => {
    const reason = (await promptDialog(`Void invoice ${i.invoice_no}? Its GRN goes back to “not invoiced”.\n\nReason:`))?.trim();
    if (!reason || reason.length < 3) return;
    try {
      await api.post(`/supplier-invoices/${i.id}/void`, { reason });
      showToast('Invoice voided', 'success');
      void load();
    } catch (err) {
      showErrorToast(err, 'Could not void the invoice');
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Supplier invoices" description="Each supplier invoice is posted against its GRN and must match it; then it can be paid from the supplier’s page."
        action={canPost && <Button onClick={() => setPosting('pick')} disabled={!uninvoiced.length}><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">Post an invoice</span></Button>} />

      {uninvoiced.length > 0 && (
        <div className="flex flex-wrap items-center gap-2 rounded-xl border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
          <Warning className="size-4 shrink-0 text-amber-600" />
          <span className="flex-1">{uninvoiced.length} posted GRN{uninvoiced.length === 1 ? '' : 's'} without an invoice — {uninvoiced.slice(0, 3).map((g) => `${g.number} (${g.supplier.name})`).join(', ')}{uninvoiced.length > 3 ? '…' : ''}</span>
          {canPost && <Button size="sm" variant="outline" onClick={() => setPosting('pick')}>Post one</Button>}
        </div>
      )}

      <div className="flex flex-wrap items-center gap-2">
        <div className="min-w-56 flex-1"><SearchInput value={search} onChange={setSearch} placeholder="Invoice or GRN number…" /></div>
        <NativeSelect className="w-40" value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Show" disabled={!!search}>
          <NativeSelectOption value="open">To be paid</NativeSelectOption>
          <NativeSelectOption value="paid">Paid</NativeSelectOption>
          <NativeSelectOption value="">All</NativeSelectOption>
          <NativeSelectOption value="voided">Voided</NativeSelectOption>
        </NativeSelect>
      </div>

      {data === null ? <TableSkeleton columns={7} /> : data.data.length === 0 ? (
        <EmptyState title="No invoices" description={status === 'open' ? 'Nothing waiting to be paid' : 'None in this list'} />
      ) : (
        <>
          <Table>
            <TableHeader><TableRow>
              <TableHead>Invoice</TableHead><TableHead>Supplier</TableHead><TableHead>GRN</TableHead><TableHead className="text-right">Amount</TableHead>
              <TableHead className="text-right">Sales tax</TableHead><TableHead className="text-right">Advance tax</TableHead><TableHead className="text-right">Paid</TableHead><TableHead className="text-right">Due</TableHead>{canPost && <TableHead className="w-16" />}
            </TableRow></TableHeader>
            <TableBody>
              {data.data.map((i) => (
                <TableRow key={i.id} className={cn(i.voided_at && 'opacity-60')}>
                  <TableCell><div className="font-medium">{i.invoice_no}</div><div className="text-xs text-muted-foreground">{formatDate(i.invoice_date)}{i.voided_at && ` · voided: ${i.void_reason}`}</div></TableCell>
                  <TableCell><Link to={`/supplier-balances/${i.supplier.id}`} className="hover:underline">{i.supplier.name}</Link></TableCell>
                  <TableCell><Link to={`/grns/${i.grn.id}`} className="hover:underline">{i.grn.number}</Link>
                    {i.difference !== 0 && <div className="text-xs text-amber-700 dark:text-amber-300" title={i.difference_reason ?? ''}>GRN {formatPKR(i.grn_total)} · difference {formatPKR(i.difference)}</div>}</TableCell>
                  <TableCell className="money text-right tabular-nums">{formatPKR(i.amount)}</TableCell>
                  <TableCell className="text-right tabular-nums">{i.sales_tax ? formatPKR(i.sales_tax) : '—'}</TableCell>
                  <TableCell className="text-right tabular-nums">{i.advance_tax ? formatPKR(i.advance_tax) : '—'}</TableCell>
                  <TableCell className="text-right tabular-nums">{i.paid ? formatPKR(i.paid) : '—'}</TableCell>
                  <TableCell className="text-right tabular-nums">{i.voided_at ? '—' : i.due === 0 ? <StatusBadge status="Paid" /> : <span className="money font-medium">{formatPKR(i.due)}</span>}</TableCell>
                  {canPost && <TableCell>{!i.voided_at && i.paid === 0 && <Button variant="ghost" size="sm" onClick={() => void voidInvoice(i)}>Void</Button>}</TableCell>}
                </TableRow>
              ))}
            </TableBody>
          </Table>
          <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </>
      )}

      {canPost && <PostInvoiceDialog open={posting !== null} grns={uninvoiced} presetGrn={typeof posting === 'number' ? posting : null}
        onClose={closePosting} onSaved={() => { closePosting(); void load(); }} />}
    </div>
  );
}

/** Pick a GRN, type the invoice from the paper; it must match the GRN or carry the reason for the difference. */
function PostInvoiceDialog({ open, grns, presetGrn, onClose, onSaved }: { open: boolean; grns: UninvoicedGrn[]; presetGrn: number | null; onClose: () => void; onSaved: () => void }) {
  const [f, setF] = useState({ grn: '', no: '', date: today(), amount: '', salesTax: '', advanceTax: '', reason: '', notes: '' });
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (open) setF({ grn: presetGrn ? String(presetGrn) : '', no: '', date: today(), amount: '', salesTax: '', advanceTax: '', reason: '', notes: '' }); }, [open, presetGrn]);

  const grn = useMemo(() => grns.find((g) => String(g.id) === f.grn), [grns, f.grn]);
  const amount = Number(f.amount) > 0 ? toPaisa(f.amount) : 0;
  const advanceTax = Number(f.advanceTax) > 0 ? toPaisa(f.advanceTax) : 0;
  const expected = grn ? grn.total + advanceTax : 0;
  const diff = grn && amount ? amount - expected : 0;
  const problem = !grn ? 'Pick the GRN' : !f.no.trim() ? 'Enter the invoice number' : !amount ? 'Enter the invoice amount'
    : diff !== 0 && f.reason.trim().length < 3 ? 'Give the reason for the difference' : null;

  const save = async () => {
    setBusy(true);
    try {
      await api.post('/supplier-invoices', {
        grn_id: Number(f.grn), invoice_no: f.no.trim(), invoice_date: f.date, amount, sales_tax: Number(f.salesTax) > 0 ? toPaisa(f.salesTax) : 0, advance_tax: advanceTax,
        difference_reason: diff ? f.reason.trim() : null, notes: f.notes.trim() || null,
      });
      showToast(`Invoice ${f.no.trim()} posted`, 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Could not post the invoice');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader><DialogTitle>Post a supplier invoice</DialogTitle><DialogDescription>Against the GRN of that delivery — the amounts must match.</DialogDescription></DialogHeader>
        <div className="space-y-3">
          <FormField label="GRN" required>
            <NativeSelect className="w-full" value={f.grn} onChange={(e) => setF({ ...f, grn: e.target.value })}>
              <NativeSelectOption value="">Pick the GRN…</NativeSelectOption>
              {grns.map((g) => <NativeSelectOption key={g.id} value={String(g.id)}>{g.number} · {g.supplier.name} · {formatPKR(g.total)}{g.date ? ` · ${formatDate(g.date)}` : ''}</NativeSelectOption>)}
            </NativeSelect>
          </FormField>
          {grn?.old_invoice_no && <p className="text-xs text-muted-foreground">Invoice no. typed on the GRN: {grn.old_invoice_no}</p>}
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Invoice no." required><Input value={f.no} onChange={(e) => setF({ ...f, no: e.target.value })} maxLength={50} /></FormField>
            <FormField label="Invoice date" required><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} required /></FormField>
            <FormField label="Invoice amount (Rs)" required><Input inputMode="decimal" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} /></FormField>
            <FormField label="Sales tax on it (Rs)" hint="For sales tax withheld when it is paid"><Input inputMode="decimal" value={f.salesTax} onChange={(e) => setF({ ...f, salesTax: e.target.value })} placeholder="0" /></FormField>
            <FormField label="Advance tax 236H (Rs)" hint="Added to what you owe; booked to Advance income tax"><Input inputMode="decimal" value={f.advanceTax} onChange={(e) => setF({ ...f, advanceTax: e.target.value })} placeholder="0" disabled={!!grn?.advance_tax_on_grn} /></FormField>
          </div>
          {grn && (
            <div className="grid grid-cols-3 gap-2 rounded-lg bg-muted/40 p-2 text-sm">
              <span><span className="block text-xs text-muted-foreground">{grn.advance_tax_on_grn ? 'GRN total (with its advance tax)' : 'GRN goods'}</span>{formatPKR(grn.total)}</span>
              <span><span className="block text-xs text-muted-foreground">+ Advance tax</span>{formatPKR(advanceTax)}</span>
              <span><span className="block text-xs text-muted-foreground">= Invoice should be</span><b className="money">{formatPKR(expected)}</b></span>
            </div>
          )}
          {grn && amount > 0 && (diff === 0 ? (
            <p className="flex items-center gap-1.5 text-sm text-emerald-700 dark:text-emerald-400"><CheckCircle className="size-4" weight="fill" />Matches {grn.number}{advanceTax ? ' with its advance tax' : ''}</p>
          ) : (
            <div className="space-y-2 rounded-md border border-amber-500/40 bg-amber-500/10 p-2 text-sm">
              <p>The invoice is <b>{formatPKR(Math.abs(diff))} {diff > 0 ? 'more' : 'less'}</b> than it should be ({formatPKR(expected)}). Check the GRN’s prices and quantities — or post it with the difference, which goes to the supplier’s balance.</p>
              <Input placeholder="Reason for the difference (e.g. freight on the invoice, rounding)" value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })} maxLength={255} />
            </div>
          ))}
          <FormField label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} /></FormField>
        </div>
        <DialogFooter className="items-center">
          {problem && f.grn && <span className="mr-auto text-sm text-muted-foreground">{problem}</span>}
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          <Button type="button" disabled={busy || !!problem} onClick={() => void save()}>{busy ? 'Posting…' : 'Post invoice'}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
