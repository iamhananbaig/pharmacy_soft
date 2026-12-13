import { useCallback, useEffect, useMemo, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import { ENTITY_LABEL, TAX_KIND, type AdvanceTaxReport, type Deduction, type Deposit, type EntityType, type WithholdingTax } from '@/types/payables';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Checkbox } from '@/components/ui/checkbox';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { FormField } from '@/components/FormField';
import { DateInput } from '@/components/DateInput';
import { ExportMenu } from '@/components/ExportMenu';
import { BranchSelect } from '@/components/accounts/AccountsBits';
import { PaymentAccountFields } from '@/components/accounts/PaymentAccountFields';
import { StatusBadge } from '@/components/StatusBadge';
import { promptDialog } from '@/components/ConfirmHost';
import { cn } from '@/lib/utils';
import { Plus, Stamp, Trash } from '@phosphor-icons/react';

const today = () => new Date().toLocaleDateString('en-CA');
const monthStart = () => { const d = new Date(); return new Date(d.getFullYear(), d.getMonth(), 1).toLocaleDateString('en-CA'); };

/** Income tax and sales tax withheld from supplier payments: what was withheld, deposits to FBR (CPR), the taxes and their dated rates. */
export function WithholdingPage() {
  const { hasPermission } = useAuth();
  const [taxes, setTaxes] = useState<WithholdingTax[]>([]);
  const loadTaxes = useCallback(() => { api.get<WithholdingTax[]>('/withholding-taxes').then((r) => setTaxes(r.data)).catch((e) => showErrorToast(e, 'Failed to load the taxes')); }, []);
  useEffect(loadTaxes, [loadTaxes]);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Withholding tax" description="Income tax and sales tax withheld from supplier payments and advances, their deposits with FBR, advance tax paid on supplier invoices, and the rates." />
      <Tabs defaultValue="withheld">
        <TabsList>
          <TabsTrigger value="withheld">Tax withheld</TabsTrigger>
          <TabsTrigger value="deposits">Deposits</TabsTrigger>
          <TabsTrigger value="advance">Advance tax (236H)</TabsTrigger>
          <TabsTrigger value="rates">Taxes & rates</TabsTrigger>
        </TabsList>
        <TabsContent value="withheld" className="mt-4"><Withheld taxes={taxes} canPost={hasPermission('accounts:post')} /></TabsContent>
        <TabsContent value="deposits" className="mt-4"><Deposits canPost={hasPermission('accounts:post')} /></TabsContent>
        <TabsContent value="advance" className="mt-4"><AdvanceTax /></TabsContent>
        <TabsContent value="rates" className="mt-4"><Rates taxes={taxes} canManage={hasPermission('accounts:manage')} reload={loadTaxes} /></TabsContent>
      </Tabs>
    </div>
  );
}

function Withheld({ taxes, canPost }: { taxes: WithholdingTax[]; canPost: boolean }) {
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [taxId, setTaxId] = useState('');
  const [branchId, setBranchId] = useState<number | null>(null);
  const [deposited, setDeposited] = useState('');
  const [data, setData] = useState<{ rows: Deduction[]; total: number } | null>(null);
  const [picked, setPicked] = useState<Set<number>>(new Set());
  const [depositing, setDepositing] = useState(false);

  const load = useCallback(async () => {
    try {
      setData((await api.get('/withholding/deductions', { params: { from, to, withholding_tax_id: taxId || undefined, branch_id: branchId ?? undefined, deposited: deposited === '' ? undefined : deposited } })).data);
      setPicked(new Set());
    } catch (err) {
      showErrorToast(err, 'Failed to load the tax withheld');
    }
  }, [from, to, taxId, branchId, deposited]);
  useEffect(() => { void load(); }, [load]);

  const rows = data?.rows ?? [];
  const open = rows.filter((r) => !r.deposit);
  const pickedRows = rows.filter((r) => picked.has(r.id));
  const oneTax = new Set(pickedRows.map((r) => r.tax.id)).size === 1;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-2">
        <DateInput required value={from} onChange={(e) => setFrom(e.target.value)} className="w-40" aria-label="From" />
        <DateInput required value={to} onChange={(e) => setTo(e.target.value)} className="w-40" aria-label="To" />
        <NativeSelect className="w-48" value={taxId} onChange={(e) => setTaxId(e.target.value)} aria-label="Tax">
          <NativeSelectOption value="">All taxes</NativeSelectOption>
          {taxes.map((t) => <NativeSelectOption key={t.id} value={String(t.id)}>{t.name}</NativeSelectOption>)}
        </NativeSelect>
        <NativeSelect className="w-44" value={deposited} onChange={(e) => setDeposited(e.target.value)} aria-label="Deposited">
          <NativeSelectOption value="">Deposited or not</NativeSelectOption>
          <NativeSelectOption value="0">Not deposited yet</NativeSelectOption>
          <NativeSelectOption value="1">Deposited</NativeSelectOption>
        </NativeSelect>
        <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
        <div className="flex-1" />
        <ExportMenu disabled={!rows.length} build={() => ({
          filename: `tax-withheld-${from}-to-${to}`, heading: `Tax withheld ${formatDate(from)} – ${formatDate(to)}`,
          tables: [{ title: 'Tax withheld', columns: [
            { header: 'Date', value: (r: Deduction) => formatDate(r.date), width: 11 },
            { header: 'Supplier', value: (r: Deduction) => r.supplier.name, width: 28 },
            { header: 'NTN', value: (r: Deduction) => r.supplier.ntn ?? '' },
            { header: 'STRN', value: (r: Deduction) => r.supplier.strn ?? '' },
            { header: 'Entity', value: (r: Deduction) => (r.supplier.entity_type ? ENTITY_LABEL[r.supplier.entity_type] : '') },
            { header: 'Tax', value: (r: Deduction) => r.tax.name, width: 20 },
            { header: 'Section', value: (r: Deduction) => r.section ?? '' },
            { header: 'Tax code', value: (r: Deduction) => r.tax_code ?? '' },
            { header: 'Filer', value: (r: Deduction) => (r.filer === null ? '' : r.filer ? 'Filer' : 'Non-filer') },
            { header: 'Rate %', value: (r: Deduction) => r.rate },
            { header: 'On', value: (r: Deduction) => r.base / 100, type: 'money' },
            { header: 'Withheld', value: (r: Deduction) => r.amount / 100, type: 'money' },
            { header: 'Payment', value: (r: Deduction) => r.source.number ?? '' },
            { header: 'CPR', value: (r: Deduction) => r.deposit?.cpr_no ?? '' },
          ], rows }],
        })} />
      </div>

      {data === null ? <TableSkeleton columns={8} /> : rows.length === 0 ? <EmptyState title="Nothing withheld" description="No tax withheld in this period" /> : (
        <Table>
          <TableHeader><TableRow>
            {canPost && <TableHead className="w-10" />}
            <TableHead>Date</TableHead><TableHead>Supplier</TableHead><TableHead>Tax</TableHead><TableHead className="text-right">Rate</TableHead>
            <TableHead className="text-right">On</TableHead><TableHead className="text-right">Withheld</TableHead><TableHead>From</TableHead><TableHead>Deposited</TableHead>
          </TableRow></TableHeader>
          <TableBody>
            {rows.map((r) => (
              <TableRow key={r.id} data-state={picked.has(r.id) ? 'selected' : undefined}>
                {canPost && <TableCell>{!r.deposit && <Checkbox checked={picked.has(r.id)} onCheckedChange={() => setPicked((p) => { const n = new Set(p); if (n.has(r.id)) n.delete(r.id); else n.add(r.id); return n; })} aria-label="Pick" />}</TableCell>}
                <TableCell className="whitespace-nowrap">{formatDate(r.date)}{r.branch && <StatusBadge status={r.branch} variant="outline" className="ml-1.5" />}</TableCell>
                <TableCell>{r.supplier.name}<div className="text-xs text-muted-foreground">{[r.supplier.ntn && `NTN ${r.supplier.ntn}`, r.supplier.strn && `STRN ${r.supplier.strn}`].filter(Boolean).join(' · ')}</div></TableCell>
                <TableCell>{r.tax.name}<div className="text-xs text-muted-foreground">{[r.section, r.tax_code && `code ${r.tax_code}`, r.filer === null ? null : r.filer ? 'filer' : 'non-filer', r.supplier.entity_type && ENTITY_LABEL[r.supplier.entity_type], r.reason].filter(Boolean).join(' · ')}</div></TableCell>
                <TableCell className="text-right tabular-nums">{r.rate}%</TableCell>
                <TableCell className="money text-right tabular-nums">{formatPKR(r.base)}</TableCell>
                <TableCell className="money text-right font-medium tabular-nums">{formatPKR(r.amount)}</TableCell>
                <TableCell className="text-sm">{r.source.number}</TableCell>
                <TableCell className="text-sm">{r.deposit ? <>{r.deposit.cpr_no}<div className="text-xs text-muted-foreground">{formatDate(r.deposit.date)}</div></> : <span className="text-amber-700 dark:text-amber-300">Not yet</span>}</TableCell>
              </TableRow>
            ))}
            <TableRow className="font-medium hover:bg-transparent"><TableCell colSpan={canPost ? 6 : 5}>Total</TableCell><TableCell className="money text-right tabular-nums">{formatPKR(data.total)}</TableCell><TableCell colSpan={2} /></TableRow>
          </TableBody>
        </Table>
      )}

      {canPost && open.length > 0 && (
        <div className="sticky bottom-0 flex flex-wrap items-center gap-2 rounded-xl border bg-card p-3 shadow-sm">
          <span className="text-sm">{picked.size ? <>{picked.size} picked · <span className="money font-medium">{formatPKR(pickedRows.reduce((s, r) => s + r.amount, 0))}</span>{!oneTax && ' — pick one tax at a time'}</> : 'Tick what one challan pays, then record the deposit.'}</span>
          <Button variant="outline" size="sm" className="ml-auto" onClick={() => setPicked(new Set(open.filter((r) => !taxId || String(r.tax.id) === taxId).map((r) => r.id)))}>Pick all not deposited</Button>
          <Button disabled={!picked.size || !oneTax} onClick={() => setDepositing(true)}><Stamp className="mr-1 size-4" />Record deposit</Button>
        </div>
      )}
      <DepositDialog open={depositing} rows={pickedRows} onClose={() => setDepositing(false)} onSaved={() => { setDepositing(false); void load(); }} />
    </div>
  );
}

/** Advance income tax (236H) charged by suppliers on their invoices — party-wise, for the period. */
function AdvanceTax() {
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [branchId, setBranchId] = useState<number | null>(null);
  const [detail, setDetail] = useState(false);
  const [data, setData] = useState<AdvanceTaxReport | null>(null);
  useEffect(() => {
    api.get<AdvanceTaxReport>('/withholding/advance-tax', { params: { from, to, branch_id: branchId ?? undefined } })
      .then((r) => setData(r.data)).catch((e) => showErrorToast(e, 'Failed to load the advance tax'));
  }, [from, to, branchId]);
  type Row = AdvanceTaxReport['rows'][number];
  type Party = AdvanceTaxReport['suppliers'][number];

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-2">
        <DateInput required value={from} onChange={(e) => setFrom(e.target.value)} className="w-40" aria-label="From" />
        <DateInput required value={to} onChange={(e) => setTo(e.target.value)} className="w-40" aria-label="To" />
        <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={detail} onChange={(e) => setDetail(e.target.checked)} />Each invoice</label>
        <div className="flex-1" />
        <ExportMenu disabled={!data?.rows.length} build={() => data && ({
          filename: `advance-tax-${from}-to-${to}`, heading: `Advance income tax (236H) ${formatDate(from)} – ${formatDate(to)}`,
          tables: [
            { title: 'By supplier', columns: [
              { header: 'Supplier', value: (r: Party) => r.name, width: 30 },
              { header: 'NTN', value: (r: Party) => r.ntn ?? '' },
              { header: 'STRN', value: (r: Party) => r.strn ?? '' },
              { header: 'Invoices', value: (r: Party) => r.count },
              { header: 'Advance tax', value: (r: Party) => r.advance_tax / 100, type: 'money' },
            ], rows: data.suppliers },
            { title: 'Invoices', columns: [
              { header: 'Date', value: (r: Row) => formatDate(r.date), width: 11 },
              { header: 'Supplier', value: (r: Row) => r.supplier.name, width: 28 },
              { header: 'NTN', value: (r: Row) => r.supplier.ntn ?? '' },
              { header: 'Invoice', value: (r: Row) => r.invoice_no ?? '' },
              { header: 'GRN', value: (r: Row) => r.grn.number },
              { header: 'Invoice amount', value: (r: Row) => r.amount / 100, type: 'money' },
              { header: 'Advance tax', value: (r: Row) => r.advance_tax / 100, type: 'money' },
            ], rows: data.rows },
          ],
        })} />
      </div>
      {data === null ? <TableSkeleton columns={5} /> : data.rows.length === 0 ? <EmptyState title="No advance tax" description="No supplier invoice carried advance tax in this period" /> : detail ? (
        <Table>
          <TableHeader><TableRow><TableHead>Date</TableHead><TableHead>Supplier</TableHead><TableHead>Invoice</TableHead><TableHead>GRN</TableHead><TableHead className="text-right">Invoice amount</TableHead><TableHead className="text-right">Advance tax</TableHead></TableRow></TableHeader>
          <TableBody>
            {data.rows.map((r) => (
              <TableRow key={r.grn.id}>
                <TableCell className="whitespace-nowrap">{formatDate(r.date)}{r.branch && <StatusBadge status={r.branch} variant="outline" className="ml-1.5" />}</TableCell>
                <TableCell>{r.supplier.name}{r.supplier.ntn && <div className="text-xs text-muted-foreground">NTN {r.supplier.ntn}</div>}</TableCell>
                <TableCell>{r.invoice_no ?? '—'}</TableCell>
                <TableCell>{r.grn.number}</TableCell>
                <TableCell className="money text-right tabular-nums">{formatPKR(r.amount)}</TableCell>
                <TableCell className="money text-right font-medium tabular-nums">{formatPKR(r.advance_tax)}</TableCell>
              </TableRow>
            ))}
            <TableRow className="font-medium hover:bg-transparent"><TableCell colSpan={5}>Total</TableCell><TableCell className="money text-right tabular-nums">{formatPKR(data.total)}</TableCell></TableRow>
          </TableBody>
        </Table>
      ) : (
        <Table>
          <TableHeader><TableRow><TableHead>Supplier</TableHead><TableHead>NTN</TableHead><TableHead>STRN</TableHead><TableHead className="text-right">Invoices</TableHead><TableHead className="text-right">Advance tax</TableHead></TableRow></TableHeader>
          <TableBody>
            {data.suppliers.map((p) => (
              <TableRow key={p.id}>
                <TableCell>{p.name}</TableCell><TableCell>{p.ntn ?? '—'}</TableCell><TableCell>{p.strn ?? '—'}</TableCell>
                <TableCell className="text-right tabular-nums">{p.count}</TableCell>
                <TableCell className="money text-right font-medium tabular-nums">{formatPKR(p.advance_tax)}</TableCell>
              </TableRow>
            ))}
            <TableRow className="font-medium hover:bg-transparent"><TableCell colSpan={4}>Total</TableCell><TableCell className="money text-right tabular-nums">{formatPKR(data.total)}</TableCell></TableRow>
          </TableBody>
        </Table>
      )}
    </div>
  );
}

function DepositDialog({ open, rows, onClose, onSaved }: { open: boolean; rows: Deduction[]; onClose: () => void; onSaved: () => void }) {
  const [f, setF] = useState({ date: today(), cpr: '', account_id: null as number | null, notes: '' });
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (open) setF({ date: today(), cpr: '', account_id: null, notes: '' }); }, [open]);
  const total = useMemo(() => rows.reduce((s, r) => s + r.amount, 0), [rows]);

  const save = async () => {
    setBusy(true);
    try {
      await api.post('/withholding/deposits', { withholding_tax_id: rows[0].tax.id, deposit_date: f.date, cpr_no: f.cpr.trim(), account_id: f.account_id, deduction_ids: rows.map((r) => r.id), notes: f.notes.trim() || null });
      showToast('Deposit recorded', 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Could not record the deposit');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader><DialogTitle>Deposit with FBR</DialogTitle><DialogDescription>{rows[0]?.tax.name} · {rows.length} deduction{rows.length === 1 ? '' : 's'} · {formatPKR(total)}</DialogDescription></DialogHeader>
        <div className="space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="CPR / challan no." required><Input value={f.cpr} onChange={(e) => setF({ ...f, cpr: e.target.value })} maxLength={60} autoFocus /></FormField>
            <FormField label="Date paid" required><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} required /></FormField>
          </div>
          <PaymentAccountFields method="bank" branchId={null} direction="out" accountId={f.account_id} onAccount={(id) => setF({ ...f, account_id: id })} />
          <FormField label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} /></FormField>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button disabled={busy || f.cpr.trim().length < 3 || !f.account_id} onClick={() => void save()}>Record deposit</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function Deposits({ canPost }: { canPost: boolean }) {
  const [rows, setRows] = useState<Deposit[] | null>(null);
  const load = useCallback(() => { api.get<Deposit[]>('/withholding/deposits').then((r) => setRows(r.data)).catch((e) => showErrorToast(e, 'Failed to load the deposits')); }, []);
  useEffect(load, [load]);
  const voidIt = async (d: Deposit) => {
    const reason = (await promptDialog(`Void deposit ${d.cpr_no}? Its deductions go back to “not deposited”.\n\nReason:`))?.trim();
    if (!reason || reason.length < 3) return;
    try { await api.post(`/withholding/deposits/${d.id}/void`, { reason }); showToast('Deposit voided', 'success'); load(); } catch (err) { showErrorToast(err, 'Could not void it'); }
  };
  if (!rows) return <TableSkeleton columns={6} />;
  if (!rows.length) return <EmptyState title="No deposits yet" description="Record one from Tax withheld" />;
  return (
    <Table>
      <TableHeader><TableRow><TableHead>Date</TableHead><TableHead>CPR</TableHead><TableHead>Tax</TableHead><TableHead>Paid from</TableHead><TableHead className="text-right">Deductions</TableHead><TableHead className="text-right">Amount</TableHead>{canPost && <TableHead className="w-16" />}</TableRow></TableHeader>
      <TableBody>
        {rows.map((d) => (
          <TableRow key={d.id} className={cn(d.voided_at && 'opacity-60')}>
            <TableCell className="whitespace-nowrap">{formatDate(d.deposit_date)}</TableCell>
            <TableCell>{d.cpr_no}{d.voided_at && <div className="text-xs text-muted-foreground">voided: {d.void_reason}</div>}</TableCell>
            <TableCell>{d.tax}</TableCell>
            <TableCell>{d.account}</TableCell>
            <TableCell className="text-right tabular-nums">{d.count}</TableCell>
            <TableCell className="money text-right tabular-nums">{formatPKR(d.amount)}</TableCell>
            {canPost && <TableCell>{!d.voided_at && <Button variant="ghost" size="sm" onClick={() => void voidIt(d)}>Void</Button>}</TableCell>}
          </TableRow>
        ))}
      </TableBody>
    </Table>
  );
}

const ENTITIES = Object.keys(ENTITY_LABEL) as EntityType[];
const EMPTY_RATE = { section: '', code: '', description: '', entities: [] as EntityType[], filer: '', nonFiler: '' };

function Rates({ taxes, canManage, reload }: { taxes: WithholdingTax[]; canManage: boolean; reload: () => void }) {
  const [adding, setAdding] = useState<number | null>(null);
  const [f, setF] = useState(EMPTY_RATE);
  const addRate = async (tax: WithholdingTax) => {
    try {
      await api.post(`/withholding-taxes/${tax.id}/rates`, {
        section: f.section.trim() || null, tax_code: f.code.trim() || null, description: f.description.trim() || null,
        // Sales tax has one rate (no filer / non-filer).
        entities: f.entities, filer_rate: Number(f.filer), non_filer_rate: tax.kind === 'income' ? Number(f.nonFiler) : Number(f.filer),
      });
      showToast('Rate added', 'success');
      setAdding(null);
      reload();
    } catch (err) {
      showErrorToast(err, 'Could not add the rate');
    }
  };
  const removeRate = async (tax: WithholdingTax, id: number) => {
    try { await api.delete(`/withholding-taxes/${tax.id}/rates/${id}`); reload(); } catch (err) { showErrorToast(err, 'Could not remove the rate'); }
  };
  const ready = (tax: WithholdingTax) => (tax.kind !== 'income' || (f.section.trim() && f.code.trim() && f.nonFiler !== '')) && f.filer !== '';
  const toggle = async (tax: WithholdingTax, id: number, on: boolean) => {
    try { await api.put(`/withholding-taxes/${tax.id}/rates/${id}`, { is_active: on }); reload(); } catch (err) { showErrorToast(err, 'Could not change it'); }
  };
  return (
    <div className="space-y-4">
      {taxes.map((t) => {
        return (
          <section key={t.id} className="space-y-3 rounded-xl border bg-card p-4">
            <div>
              <h3 className="font-semibold">{t.name} {!t.is_active && <StatusBadge status="Inactive" variant="outline" />}</h3>
              <p className="text-sm text-muted-foreground">{TAX_KIND[t.kind]}: {t.kind === 'income' ? 'a % of what is paid to the supplier' : 'a % of the sales tax on the invoices paid'} · owed to FBR in {t.account.label}</p>
            </div>
            {t.rates.length === 0 ? <p className="text-sm text-amber-700 dark:text-amber-300">No rates yet — add one to pick it when paying.</p> : (
              <Table>
                <TableHeader><TableRow>
                  <TableHead>Section</TableHead><TableHead>Tax code</TableHead><TableHead>Description</TableHead><TableHead>Applies to</TableHead>
                  {t.kind === 'income' ? <><TableHead className="text-right">Filer</TableHead><TableHead className="text-right">Non-filer</TableHead></> : <TableHead className="text-right">Rate</TableHead>}<TableHead>In use</TableHead>{canManage && <TableHead className="w-10" />}
                </TableRow></TableHeader>
                <TableBody>
                  {t.rates.map((r) => (
                    <TableRow key={r.id} className={cn(!r.is_active && 'text-muted-foreground opacity-60')}>
                      <TableCell className="whitespace-nowrap">{r.section ?? '—'}</TableCell>
                      <TableCell>{r.tax_code ?? '—'}</TableCell>
                      <TableCell className="max-w-56 truncate" title={r.description ?? ''}>{r.description ?? ''}</TableCell>
                      <TableCell>{r.entities.length ? r.entities.map((e) => ENTITY_LABEL[e]).join(', ') : 'All'}</TableCell>
                      <TableCell className="text-right tabular-nums">{r.filer_rate}%</TableCell>
                      {t.kind === 'income' && <TableCell className="text-right tabular-nums">{r.non_filer_rate}%</TableCell>}
                      <TableCell>{canManage
                        ? <label className="flex items-center gap-1.5 text-xs"><input type="checkbox" className="size-4" checked={r.is_active} onChange={(e) => void toggle(t, r.id, e.target.checked)} />{r.is_active ? 'On' : 'Off'}</label>
                        : (r.is_active ? 'On' : 'Off')}</TableCell>
                      {canManage && <TableCell><Button variant="ghost" size="icon-sm" aria-label="Remove" onClick={() => void removeRate(t, r.id)}><Trash className="size-4" /></Button></TableCell>}
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            )}
            {canManage && (adding === t.id ? (
              <div className="space-y-3 rounded-lg border p-3">
                <div className="grid grid-cols-2 gap-3 md:grid-cols-3">
                  <FormField label="Section" required={t.kind === 'income'}><Input value={f.section} onChange={(e) => setF({ ...f, section: e.target.value })} placeholder="153(1)(a)" maxLength={40} /></FormField>
                  <FormField label="Tax code" required={t.kind === 'income'}><Input value={f.code} onChange={(e) => setF({ ...f, code: e.target.value })} maxLength={30} /></FormField>
                  {t.kind === 'income' ? (
                    <div className="grid grid-cols-2 gap-2">
                      <FormField label="Filer %" required><Input inputMode="decimal" value={f.filer} onChange={(e) => setF({ ...f, filer: e.target.value })} /></FormField>
                      <FormField label="Non-filer %" required><Input inputMode="decimal" value={f.nonFiler} onChange={(e) => setF({ ...f, nonFiler: e.target.value })} /></FormField>
                    </div>
                  ) : <FormField label="Rate %" required><Input inputMode="decimal" value={f.filer} onChange={(e) => setF({ ...f, filer: e.target.value })} /></FormField>}
                </div>
                <FormField label="Description"><Input value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} placeholder="e.g. Sale of goods" maxLength={255} /></FormField>
                <div className="flex flex-wrap items-center gap-4 text-sm">
                  <span className="text-muted-foreground">Applies to</span>
                  {ENTITIES.map((e) => (
                    <label key={e} className="flex items-center gap-2">
                      <input type="checkbox" className="size-4" checked={f.entities.includes(e)} onChange={(ev) => setF({ ...f, entities: ev.target.checked ? [...f.entities, e] : f.entities.filter((x) => x !== e) })} />
                      {ENTITY_LABEL[e]}
                    </label>
                  ))}
                  <span className="text-xs text-muted-foreground">{f.entities.length === 0 || f.entities.length === ENTITIES.length ? 'All entity types (and suppliers without one)' : 'Only these entity types'}</span>
                </div>
                <div className="flex gap-2">
                  <Button disabled={!ready(t)} onClick={() => void addRate(t)}>Add rate</Button>
                  <Button variant="ghost" onClick={() => setAdding(null)}>Cancel</Button>
                </div>
              </div>
            ) : <Button variant="outline" size="sm" onClick={() => { setF(EMPTY_RATE); setAdding(t.id); }}><Plus className="mr-1 size-4" />New rate</Button>)}
          </section>
        );
      })}
    </div>
  );
}
