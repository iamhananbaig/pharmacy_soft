import { useCallback, useEffect, useMemo, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { PAYMENT_METHODS } from '@/types/purchasing';
import { ENTITY_LABEL, type WithholdingTax } from '@/types/payables';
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
import { StatusBadge } from '@/components/StatusBadge';
import { promptDialog } from '@/components/ConfirmHost';
import { AccountPicker, useAccounts } from '@/components/accounts/AccountsBits';
import { PaymentAccountFields } from '@/components/accounts/PaymentAccountFields';
import { cn } from '@/lib/utils';
import { AdjustmentRows, VoucherPreview, adjustmentsBody, type AdjustmentResult, type AdjustmentRow } from '@/components/payables/AdjustmentRows';
import { Money, PencilSimple, Plus } from '@phosphor-icons/react';

const today = () => new Date().toLocaleDateString('en-CA');

interface Payee { id: number; name: string; phone: string | null; ntn: string | null; cnic: string | null; entity_type: keyof typeof ENTITY_LABEL | null; income_tax_filer: boolean; notes: string | null; is_active: boolean }
interface Bill {
  id: number; number: string; bill_no: string | null; bill_date: string; payee: { id: number; name: string }; account: { id: number; code: string; name: string };
  amount: number; advance_tax: number; total: number; paid: number; due: number; tax: { id: number; name: string } | null; notes: string | null; voided_at: string | null; void_reason: string | null;
}
interface Preview {
  settled: number; tax_withheld: number; reduce: number; add: number; amount: number;
  adjustments: AdjustmentResult[];
  lines: { account_id: number | null; account: string; memo: string | null; debit: number; credit: number }[];
}
interface ExpensePayment { id: number; number: string; payment_date: string; payee: { name: string }; settled: number; tax_withheld: number; amount: number; method: string; reference: string | null; bills: { number: string; bill_no: string | null; amount: number }[]; voided_at: string | null; void_reason: string | null }

/** Expenses are recorded first (owed), then picked and paid together — the voucher shows live before it posts. */
export function ExpensesPage() {
  const { hasPermission, branch } = useAuth();
  const canPost = hasPermission('accounts:post');
  const [payees, setPayees] = useState<Payee[]>([]);
  const loadPayees = useCallback(() => { api.get<Payee[]>('/payees', { params: { all: 1 } }).then((r) => setPayees(r.data)).catch(() => {}); }, []);
  useEffect(loadPayees, [loadPayees]);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Expenses" description="Record an expense when it is owed (rent, bills, salaries…); later tick the ones to pay — the voucher builds itself as you pick." />
      <Tabs defaultValue="open">
        <TabsList>
          <TabsTrigger value="open">To pay</TabsTrigger>
          <TabsTrigger value="all">All expenses</TabsTrigger>
          <TabsTrigger value="payments">Payments</TabsTrigger>
          <TabsTrigger value="payees">Payees</TabsTrigger>
        </TabsList>
        <TabsContent value="open" className="mt-4"><Bills key={`open-${branch?.id}`} status="open" payees={payees} canPost={canPost} /></TabsContent>
        <TabsContent value="all" className="mt-4"><Bills key={`all-${branch?.id}`} status="" payees={payees} canPost={canPost} /></TabsContent>
        <TabsContent value="payments" className="mt-4"><Payments key={branch?.id} canPost={canPost} /></TabsContent>
        <TabsContent value="payees" className="mt-4"><Payees payees={payees} canPost={canPost} reload={loadPayees} /></TabsContent>
      </Tabs>
    </div>
  );
}

function Bills({ status, payees, canPost }: { status: string; payees: Payee[]; canPost: boolean }) {
  const [payeeId, setPayeeId] = useState('');
  const [data, setData] = useState<Bill[] | null>(null);
  const [pick, setPick] = useState<Record<number, string>>({});
  const [adding, setAdding] = useState(false);
  const [paying, setPaying] = useState(false);

  const load = useCallback(async () => {
    try {
      setData((await api.get<Paginated<Bill>>('/expense-bills', { params: { status: status || undefined, payee_id: payeeId || undefined } })).data.data);
      setPick({});
    } catch (err) {
      showErrorToast(err, 'Failed to load the expenses');
    }
  }, [status, payeeId]);
  useEffect(() => { void load(); }, [load]);

  const picked = (data ?? []).filter((b) => Number(pick[b.id]) > 0);
  const onePayee = new Set(picked.map((b) => b.payee.id)).size === 1;
  const toggle = (b: Bill) => setPick((p) => ({ ...p, [b.id]: Number(p[b.id]) > 0 ? '' : String(b.due / 100) }));
  const voidBill = async (b: Bill) => {
    const reason = (await promptDialog(`Void ${b.number}? Its entry is reversed.\n\nReason:`))?.trim();
    if (!reason || reason.length < 3) return;
    try { await api.post(`/expense-bills/${b.id}/void`, { reason }); showToast('Expense voided', 'success'); void load(); } catch (err) { showErrorToast(err, 'Could not void it'); }
  };

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <NativeSelect className="w-56" value={payeeId} onChange={(e) => setPayeeId(e.target.value)} aria-label="Payee">
          <NativeSelectOption value="">All payees</NativeSelectOption>
          {payees.map((p) => <NativeSelectOption key={p.id} value={String(p.id)}>{p.name}</NativeSelectOption>)}
        </NativeSelect>
        <div className="flex-1" />
        {canPost && <Button onClick={() => setAdding(true)}><Plus className="mr-1 size-4" />New expense</Button>}
      </div>

      {data === null ? <TableSkeleton columns={7} /> : data.length === 0 ? <EmptyState title={status === 'open' ? 'Nothing to pay' : 'No expenses'} description="Recorded expenses appear here" /> : (
        <Table>
          <TableHeader><TableRow>
            {canPost && status === 'open' && <TableHead className="w-10" />}
            <TableHead>Date</TableHead><TableHead>Expense</TableHead><TableHead>Payee</TableHead><TableHead className="text-right">Amount</TableHead>
            <TableHead className="text-right">Due</TableHead>{status === 'open' && canPost ? <TableHead className="w-36 text-right">Pay now</TableHead> : <TableHead className="w-16" />}
          </TableRow></TableHeader>
          <TableBody>
            {data.map((b) => (
              <TableRow key={b.id} data-state={Number(pick[b.id]) > 0 ? 'selected' : undefined} className={cn(b.voided_at && 'opacity-60')}>
                {canPost && status === 'open' && <TableCell><Checkbox checked={Number(pick[b.id]) > 0} onCheckedChange={() => toggle(b)} aria-label={`Pay ${b.number}`} /></TableCell>}
                <TableCell className="whitespace-nowrap">{formatDate(b.bill_date)}</TableCell>
                <TableCell>{b.account.name}<div className="text-xs text-muted-foreground">{b.number}{b.bill_no && ` · bill ${b.bill_no}`}{b.notes && ` · ${b.notes}`}{b.tax && ` · ${b.tax.name}`}{b.voided_at && ` · voided: ${b.void_reason}`}</div></TableCell>
                <TableCell>{b.payee.name}</TableCell>
                <TableCell className="money text-right tabular-nums">{formatPKR(b.total)}{b.advance_tax > 0 && <div className="text-xs text-muted-foreground">incl. advance tax {formatPKR(b.advance_tax)}</div>}</TableCell>
                <TableCell className="text-right tabular-nums">{b.voided_at ? '—' : b.due === 0 ? <StatusBadge status="Paid" /> : <span className="money font-medium">{formatPKR(b.due)}</span>}</TableCell>
                {status === 'open' && canPost ? (
                  <TableCell><Input className="h-8 text-right" inputMode="decimal" placeholder="—" value={pick[b.id] ?? ''} onChange={(e) => setPick({ ...pick, [b.id]: e.target.value })} aria-label={`Amount for ${b.number}`} /></TableCell>
                ) : (
                  <TableCell>{canPost && !b.voided_at && b.paid === 0 && <Button variant="ghost" size="sm" onClick={() => void voidBill(b)}>Void</Button>}</TableCell>
                )}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}

      {canPost && status === 'open' && picked.length > 0 && (
        <div className="sticky bottom-0 flex flex-wrap items-center gap-2 rounded-xl border bg-card p-3 shadow-sm">
          <span className="text-sm">{picked.length} picked · <span className="money font-medium">{formatPKR(picked.reduce((s, b) => s + toPaisa(pick[b.id]), 0))}</span>{!onePayee && ' — pick one payee’s expenses at a time'}</span>
          <Button className="ml-auto" disabled={!onePayee} onClick={() => setPaying(true)}><Money className="mr-1 size-4" />Pay</Button>
        </div>
      )}
      {canPost && <NewExpenseDialog open={adding} payees={payees.filter((p) => p.is_active)} onClose={() => setAdding(false)} onSaved={() => { setAdding(false); void load(); }} />}
      {canPost && paying && onePayee && (
        <PayExpensesDialog bills={picked.map((b) => ({ bill: b, amount: toPaisa(pick[b.id]) }))} payee={payees.find((p) => p.id === picked[0].payee.id)}
          onClose={() => setPaying(false)} onSaved={() => { setPaying(false); void load(); }} />
      )}
    </div>
  );
}

function NewExpenseDialog({ open, payees, onClose, onSaved }: { open: boolean; payees: Payee[]; onClose: () => void; onSaved: () => void }) {
  const { accounts } = useAccounts();
  const [taxes, setTaxes] = useState<WithholdingTax[]>([]);
  const [f, setF] = useState({ payee: '', account: null as number | null, date: today(), amount: '', advanceTax: '', billNo: '', tax: '', notes: '' });
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (!open) return;
    setF({ payee: '', account: null, date: today(), amount: '', advanceTax: '', billNo: '', tax: '', notes: '' });
    api.get<WithholdingTax[]>('/withholding-taxes').then((r) => setTaxes(r.data.filter((t) => t.is_active))).catch(() => setTaxes([]));
  }, [open]);
  // An account remembers the tax its last bill used.
  const pickAccount = (id: number | null) => {
    const a = accounts?.find((x) => x.id === id);
    setF((x) => ({ ...x, account: id, tax: a?.withholding_tax_id ? String(a.withholding_tax_id) : '' }));
  };
  const save = async () => {
    setBusy(true);
    try {
      await api.post('/expense-bills', { payee_id: Number(f.payee), account_id: f.account, bill_date: f.date, amount: toPaisa(f.amount), advance_tax: Number(f.advanceTax) > 0 ? toPaisa(f.advanceTax) : 0, bill_no: f.billNo.trim() || null,
        withholding_tax_id: f.tax ? Number(f.tax) : null, notes: f.notes.trim() || null });
      showToast('Expense recorded', 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Could not record the expense');
    } finally {
      setBusy(false);
    }
  };
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader><DialogTitle>New expense</DialogTitle><DialogDescription>Owed now, paid later: it goes into the books today against Expenses payable.</DialogDescription></DialogHeader>
        <div className="space-y-3">
          <FormField label="Expense (or asset, for capital work like civil work)" required>{accounts && <AccountPicker accounts={accounts} value={f.account} onChange={pickAccount} filter={(a) => !a.is_group && a.is_active && ((a.type === 'expense' && !['cogs', 'stock_loss', 'expired_stock', 'purchase_return_diff', 'invoice_differences'].includes(a.system_key ?? ''))
            || (a.type === 'asset' && !a.system_key && !['cash', 'bank', 'wallet'].includes(a.kind)))} required />}</FormField>
          <FormField label="Payee" required hint={payees.length ? undefined : 'Add payees in the Payees tab first'}>
            <NativeSelect className="w-full" value={f.payee} onChange={(e) => setF({ ...f, payee: e.target.value })}>
              <NativeSelectOption value="">Who it is owed to…</NativeSelectOption>
              {payees.map((p) => <NativeSelectOption key={p.id} value={String(p.id)}>{p.name}</NativeSelectOption>)}
            </NativeSelect>
          </FormField>
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Amount (Rs)" required><Input inputMode="decimal" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} /></FormField>
            <FormField label="Date" required><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} required /></FormField>
            <FormField label="Advance tax 236H (Rs)" hint="Added to what is owed"><Input inputMode="decimal" value={f.advanceTax} onChange={(e) => setF({ ...f, advanceTax: e.target.value })} placeholder="0" /></FormField>
            <FormField label="Their bill no."><Input value={f.billNo} onChange={(e) => setF({ ...f, billNo: e.target.value })} maxLength={60} /></FormField>
            <FormField label="Tax usually withheld when paid">
              <NativeSelect className="w-full" value={f.tax} onChange={(e) => setF({ ...f, tax: e.target.value })}>
                <NativeSelectOption value="">None</NativeSelectOption>
                {taxes.map((t) => <NativeSelectOption key={t.id} value={String(t.id)}>{t.name}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
          </div>
          <FormField label="Narration"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} placeholder="e.g. December rent" /></FormField>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button disabled={busy || !f.payee || !f.account || !(Number(f.amount) > 0)} onClick={() => void save()}>Record expense</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Paying the picked expenses: the voucher is built by the server as you go and shown before it posts. */
function PayExpensesDialog({ bills, payee, onClose, onSaved }: { bills: { bill: Bill; amount: number }[]; payee: Payee | undefined; onClose: () => void; onSaved: () => void }) {
  const { branch } = useAuth();
  const [f, setF] = useState({ date: today(), method: 'bank', account_id: null as number | null, drawer_user_id: null as number | null, reference: '', notes: '' });
  const [rows, setRows] = useState<AdjustmentRow[]>([]);
  const [preview, setPreview] = useState<Preview | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const setDrawer = useCallback((id: number | null) => setF((x) => ({ ...x, drawer_user_id: id })), []);

  const body = useMemo(() => ({
    payee_id: payee?.id, payment_date: f.date, method: f.method, account_id: f.method === 'cash' ? null : f.account_id, drawer_user_id: f.method === 'cash' ? f.drawer_user_id : null,
    reference: f.reference.trim() || null, notes: f.notes.trim() || null, bills: bills.map((b) => ({ id: b.bill.id, amount: b.amount })), adjustments: adjustmentsBody(rows),
  }), [payee, f, bills, rows]);

  useEffect(() => {
    const t = setTimeout(() => {
      api.post<Preview>('/expense-payments/preview', body).then((r) => { setPreview(r.data); setError(null); })
        .catch((e) => { setPreview(null); setError(e?.response?.data?.message ?? 'Could not build the voucher'); });
    }, 250);
    return () => clearTimeout(t);
  }, [body]);

  const problem = error ?? (preview && preview.amount < 0 ? 'The adjustments come to more than is being paid'
    : preview && preview.amount > 0 && f.method !== 'cash' && !f.account_id ? 'Pick the account it is paid from'
    : rows.some((r) => r.type === 'other' && r.reason.trim().length < 3) ? 'Give the reason for the other adjustment' : null);

  const save = async () => {
    setBusy(true);
    try {
      const r = await api.post<{ number: string; amount: number }>('/expense-payments', body);
      showToast(`Paid ${r.data.number} — ${formatPKR(r.data.amount)} out`, 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Could not pay');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>Pay {payee?.name}</DialogTitle>
          <DialogDescription>{bills.length} expense{bills.length === 1 ? '' : 's'}{payee && ` · ${payee.entity_type ? ENTITY_LABEL[payee.entity_type] : 'entity type not set'} · ${payee.income_tax_filer ? 'filer' : 'non-filer'}`}</DialogDescription>
        </DialogHeader>
        <div className="max-h-[65vh] space-y-4 overflow-y-auto pr-1">
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <FormField label="Date" required><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} required /></FormField>
            <FormField label="Method">
              <NativeSelect className="w-full" value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })}>
                {Object.entries(PAYMENT_METHODS).map(([k, v]) => <NativeSelectOption key={k} value={k}>{v}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            <FormField label={f.method === 'cheque' ? 'Cheque no.' : 'Reference'}><Input value={f.reference} onChange={(e) => setF({ ...f, reference: e.target.value })} maxLength={100} /></FormField>
            <FormField label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} /></FormField>
          </div>
          <PaymentAccountFields method={f.method} branchId={branch?.id ?? null} direction="out" accountId={f.account_id} drawerId={f.drawer_user_id}
            onAccount={(id) => setF((x) => ({ ...x, account_id: id }))} onDrawer={setDrawer} />

          <AdjustmentRows date={f.date} items={bills.map((b) => ({ key: String(b.bill.id), label: b.bill.bill_no ? `Bill ${b.bill.bill_no}` : b.bill.number }))} rows={rows} onChange={setRows}
            results={preview?.adjustments ?? null} ratesQuery={{ payee_id: payee?.id, bill_ids: bills.map((b) => b.bill.id).join(',') }} />

          <section className="space-y-1">
            <div className="text-sm font-medium">The voucher</div>
            {error ? <p className="rounded-md border border-destructive/40 bg-destructive/5 p-2 text-sm text-destructive">{error}</p> : !preview ? <TableSkeleton columns={3} /> : <VoucherPreview lines={preview.lines} />}
          </section>
          {preview && (
            <div className="flex justify-between rounded-lg bg-muted/40 p-3 text-sm"><span>Settled {formatPKR(preview.settled)} · adjustments {formatPKR(preview.add - preview.reduce)}</span><span>To pay out <b className="money">{formatPKR(preview.amount)}</b></span></div>
          )}
        </div>
        <DialogFooter className="items-center">
          {problem && !error && <span className="mr-auto text-sm text-destructive">{problem}</span>}
          <Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button disabled={busy || !!problem || !preview} onClick={() => void save()}>{busy ? 'Posting…' : 'Post payment'}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function Payments({ canPost }: { canPost: boolean }) {
  const [rows, setRows] = useState<ExpensePayment[] | null>(null);
  const load = useCallback(() => { api.get<ExpensePayment[]>('/expense-payments').then((r) => setRows(r.data)).catch((e) => showErrorToast(e, 'Failed to load the payments')); }, []);
  useEffect(load, [load]);
  const voidIt = async (p: ExpensePayment) => {
    const reason = (await promptDialog(`Void ${p.number}? Its expenses are owed again and the voucher is reversed.\n\nReason:`))?.trim();
    if (!reason || reason.length < 3) return;
    try { await api.post(`/expense-payments/${p.id}/void`, { reason }); showToast('Payment voided', 'success'); load(); } catch (err) { showErrorToast(err, 'Could not void it'); }
  };
  if (!rows) return <TableSkeleton columns={6} />;
  if (!rows.length) return <EmptyState title="No payments yet" description="Pay expenses from the To pay tab" />;
  return (
    <Table>
      <TableHeader><TableRow><TableHead>Date</TableHead><TableHead>Payment</TableHead><TableHead>Payee</TableHead><TableHead>Expenses</TableHead><TableHead className="text-right">Tax</TableHead><TableHead className="text-right">Paid out</TableHead>{canPost && <TableHead className="w-16" />}</TableRow></TableHeader>
      <TableBody>
        {rows.map((p) => (
          <TableRow key={p.id} className={cn(p.voided_at && 'opacity-60')}>
            <TableCell className="whitespace-nowrap">{formatDate(p.payment_date)}</TableCell>
            <TableCell>{p.number}<div className="text-xs text-muted-foreground">{(PAYMENT_METHODS as Record<string, string>)[p.method] ?? p.method}{p.reference && ` · ${p.reference}`}{p.voided_at && ` · voided: ${p.void_reason}`}</div></TableCell>
            <TableCell>{p.payee.name}</TableCell>
            <TableCell className="text-sm">{p.bills.map((b) => b.bill_no ? `bill ${b.bill_no}` : b.number).join(', ')}</TableCell>
            <TableCell className="text-right tabular-nums">{p.tax_withheld ? formatPKR(p.tax_withheld) : '—'}</TableCell>
            <TableCell className="money text-right tabular-nums">{formatPKR(p.amount)}</TableCell>
            {canPost && <TableCell>{!p.voided_at && <Button variant="ghost" size="sm" onClick={() => void voidIt(p)}>Void</Button>}</TableCell>}
          </TableRow>
        ))}
      </TableBody>
    </Table>
  );
}

const EMPTY_PAYEE = { name: '', phone: '', ntn: '', cnic: '', entity_type: '', income_tax_filer: true, notes: '', is_active: true };

function Payees({ payees, canPost, reload }: { payees: Payee[]; canPost: boolean; reload: () => void }) {
  const [editing, setEditing] = useState<Payee | 'new' | null>(null);
  const [f, setF] = useState(EMPTY_PAYEE);
  const open = (p: Payee | 'new') => {
    setF(p === 'new' ? EMPTY_PAYEE : { name: p.name, phone: p.phone ?? '', ntn: p.ntn ?? '', cnic: p.cnic ?? '', entity_type: p.entity_type ?? '', income_tax_filer: p.income_tax_filer, notes: p.notes ?? '', is_active: p.is_active });
    setEditing(p);
  };
  const save = async () => {
    const body = { ...f, name: f.name.trim(), phone: f.phone.trim() || null, ntn: f.ntn.trim() || null, cnic: f.cnic.trim() || null, entity_type: f.entity_type || null, notes: f.notes.trim() || null };
    try {
      if (editing === 'new') await api.post('/payees', body); else if (editing) await api.put(`/payees/${editing.id}`, body);
      showToast('Saved', 'success');
      setEditing(null);
      reload();
    } catch (err) {
      showErrorToast(err, 'Could not save the payee');
    }
  };
  return (
    <div className="space-y-4">
      {canPost && <div className="flex justify-end"><Button onClick={() => open('new')}><Plus className="mr-1 size-4" />Add payee</Button></div>}
      {payees.length === 0 ? <EmptyState title="No payees yet" description="The landlord, utilities, staff — whoever expenses are paid to" /> : (
        <Table>
          <TableHeader><TableRow><TableHead>Name</TableHead><TableHead>NTN / CNIC</TableHead><TableHead>Entity</TableHead><TableHead>Filer</TableHead><TableHead>Phone</TableHead>{canPost && <TableHead className="w-10" />}</TableRow></TableHeader>
          <TableBody>
            {payees.map((p) => (
              <TableRow key={p.id} className={cn(!p.is_active && 'opacity-60')}>
                <TableCell>{p.name}{!p.is_active && ' (inactive)'}</TableCell>
                <TableCell>{[p.ntn, p.cnic].filter(Boolean).join(' · ') || '—'}</TableCell>
                <TableCell>{p.entity_type ? ENTITY_LABEL[p.entity_type] : '—'}</TableCell>
                <TableCell>{p.income_tax_filer ? 'Filer' : 'Non-filer'}</TableCell>
                <TableCell>{p.phone ?? '—'}</TableCell>
                {canPost && <TableCell><Button variant="ghost" size="icon-sm" aria-label="Edit" onClick={() => open(p)}><PencilSimple className="size-4" /></Button></TableCell>}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}
      <Dialog open={editing !== null} onOpenChange={(o) => !o && setEditing(null)}>
        <DialogContent>
          <DialogHeader><DialogTitle>{editing === 'new' ? 'Add payee' : 'Edit payee'}</DialogTitle></DialogHeader>
          <div className="space-y-3">
            <FormField label="Name" required><Input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} maxLength={150} autoFocus /></FormField>
            <div className="grid grid-cols-2 gap-3">
              <FormField label="NTN"><Input value={f.ntn} onChange={(e) => setF({ ...f, ntn: e.target.value })} maxLength={30} /></FormField>
              <FormField label="CNIC"><Input value={f.cnic} onChange={(e) => setF({ ...f, cnic: e.target.value })} maxLength={20} /></FormField>
              <FormField label="Entity type">
                <NativeSelect className="w-full" value={f.entity_type} onChange={(e) => setF({ ...f, entity_type: e.target.value })}>
                  <NativeSelectOption value="">Not set</NativeSelectOption>
                  {Object.entries(ENTITY_LABEL).map(([k, v]) => <NativeSelectOption key={k} value={k}>{v}</NativeSelectOption>)}
                </NativeSelect>
              </FormField>
              <FormField label="Phone"><Input value={f.phone} onChange={(e) => setF({ ...f, phone: e.target.value })} maxLength={30} /></FormField>
            </div>
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={f.income_tax_filer} onChange={(e) => setF({ ...f, income_tax_filer: e.target.checked })} />Income tax filer (on the ATL)</label>
            {editing !== 'new' && <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={f.is_active} onChange={(e) => setF({ ...f, is_active: e.target.checked })} />Active</label>}
            <FormField label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} /></FormField>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
            <Button disabled={f.name.trim().length < 2} onClick={() => void save()}>Save</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
