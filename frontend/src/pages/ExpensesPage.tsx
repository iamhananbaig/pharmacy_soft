import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { PAYMENT_METHODS } from '@/types/purchasing';
import { ENTITY_LABEL } from '@/types/payables';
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
import { cn } from '@/lib/utils';
import { PayeePicker } from '@/components/payables/Pickers';
import { Money, PencilSimple, Plus } from '@phosphor-icons/react';

const today = () => new Date().toLocaleDateString('en-CA');

interface Payee { id: number; name: string; phone: string | null; ntn: string | null; strn: string | null; cnic: string | null; entity_type: keyof typeof ENTITY_LABEL | null; notes: string | null; is_active: boolean; for_goods: boolean;
  /** Its own payable ledger: expenses owed to it are recorded there (null = Expenses payable). */
  payable_account_id: number | null; payable_account?: { id: number; code: string; name: string } | null }
interface Bill {
  id: number; number: string; bill_no: string | null; bill_date: string; payee: { id: number; name: string }; account: { id: number; code: string; name: string };
  amount: number; advance_tax: number; total: number; paid: number; due: number; notes: string | null; voided_at: string | null; void_reason: string | null;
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
  const navigate = useNavigate();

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
                <TableCell>{b.account.name}<div className="text-xs text-muted-foreground">{b.number}{b.bill_no && ` · bill ${b.bill_no}`}{b.notes && ` · ${b.notes}`}{b.voided_at && ` · voided: ${b.void_reason}`}</div></TableCell>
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
          <Button className="ml-auto" disabled={!onePayee} onClick={() => navigate(`/expenses/pay/${picked[0].payee.id}?pick=${picked.map((b) => `${b.id}:${toPaisa(pick[b.id])}`).join(',')}`)}><Money className="mr-1 size-4" />Pay</Button>
        </div>
      )}
      {canPost && <NewExpenseDialog open={adding} payees={payees.filter((p) => p.is_active)} onClose={() => setAdding(false)} onSaved={() => { setAdding(false); void load(); }} />}
    </div>
  );
}

function NewExpenseDialog({ open, payees, onClose, onSaved }: { open: boolean; payees: Payee[]; onClose: () => void; onSaved: () => void }) {
  const { accounts } = useAccounts();
  const [f, setF] = useState({ payee: '', account: null as number | null, date: today(), amount: '', advanceTax: '', billNo: '', notes: '' });
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (!open) return;
    setF({ payee: '', account: null, date: today(), amount: '', advanceTax: '', billNo: '', notes: '' });
  }, [open]);
  const save = async () => {
    setBusy(true);
    try {
      await api.post('/expense-bills', { payee_id: Number(f.payee), account_id: f.account, bill_date: f.date, amount: toPaisa(f.amount), advance_tax: Number(f.advanceTax) > 0 ? toPaisa(f.advanceTax) : 0, bill_no: f.billNo.trim() || null, notes: f.notes.trim() || null });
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
          <FormField label="Expense (or asset, for capital work like civil work)" required>{accounts && <AccountPicker accounts={accounts} value={f.account} onChange={(id) => setF((x) => ({ ...x, account: id }))} filter={(a) => !a.is_group && a.is_active && ((a.type === 'expense' && !['cogs', 'stock_loss', 'expired_stock', 'purchase_return_diff', 'invoice_differences'].includes(a.system_key ?? ''))
            || (a.type === 'asset' && !a.system_key && !['cash', 'bank', 'wallet'].includes(a.kind)))} required />}</FormField>
          <FormField label="Payee" required hint={!payees.length ? 'Add payees in the Payees tab first'
            : f.payee ? `Owed in ${(() => { const p = payees.find((x) => String(x.id) === f.payee); return p?.payable_account ? `${p.payable_account.code} ${p.payable_account.name}` : 'Expenses payable'; })()}` : undefined}>
            <PayeePicker payees={payees} value={f.payee ? Number(f.payee) : null} onChange={(id) => setF((x) => ({ ...x, payee: id ? String(id) : '' }))} />
          </FormField>
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Amount (Rs)" required><Input inputMode="decimal" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} /></FormField>
            <FormField label="Date" required><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} required /></FormField>
            <FormField label="Advance tax 236H (Rs)" hint="Added to what is owed"><Input inputMode="decimal" value={f.advanceTax} onChange={(e) => setF({ ...f, advanceTax: e.target.value })} placeholder="0" /></FormField>
            <FormField label="Their bill no."><Input value={f.billNo} onChange={(e) => setF({ ...f, billNo: e.target.value })} maxLength={60} /></FormField>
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

const EMPTY_PAYEE = { name: '', phone: '', ntn: '', cnic: '', entity_type: '', notes: '', is_active: true, ledger: null as number | null };

function Payees({ payees, canPost, reload }: { payees: Payee[]; canPost: boolean; reload: () => void }) {
  const [editing, setEditing] = useState<Payee | 'new' | null>(null);
  const [f, setF] = useState(EMPTY_PAYEE);
  const { accounts, reload: reloadAccounts } = useAccounts();
  const expensesPayable = accounts?.find((a) => a.system_key === 'expenses_payable');
  // A ledger for this party under the same heading as Expenses payable, with the next free code.
  const newLedger = async () => {
    if (!accounts || !expensesPayable) return;
    const siblings = accounts.filter((a) => a.parent_id === expensesPayable.parent_id).map((a) => Number(a.code)).filter(Number.isFinite);
    let code = Math.max(Number(expensesPayable.code), ...siblings) + 1;
    while (accounts.some((a) => a.code === String(code))) code++;
    try {
      const r = await api.post<{ id: number }>('/accounts', { code: String(code), name: `${f.name.trim()} payable`, parent_id: expensesPayable.parent_id });
      await reloadAccounts();
      setF((x) => ({ ...x, ledger: r.data.id }));
      showToast(`Ledger ${code} ${f.name.trim()} payable added`, 'success');
    } catch (err) {
      showErrorToast(err, 'Could not add the ledger');
    }
  };
  const open = (p: Payee | 'new') => {
    setF(p === 'new' ? EMPTY_PAYEE : { name: p.name, phone: p.phone ?? '', ntn: p.ntn ?? '', cnic: p.cnic ?? '', entity_type: p.entity_type ?? '', notes: p.notes ?? '', is_active: p.is_active, ledger: p.payable_account_id });
    setEditing(p);
  };
  const save = async () => {
    const body = { ...f, name: f.name.trim(), phone: f.phone.trim() || null, ntn: f.ntn.trim() || null, cnic: f.cnic.trim() || null, entity_type: f.entity_type || null, notes: f.notes.trim() || null, payable_account_id: f.ledger };
    delete (body as { ledger?: unknown }).ledger;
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
      {payees.length === 0 ? <EmptyState title="No payees yet" description="Suppliers show here too; add the landlord, utilities, staff — whoever expenses are paid to" /> : (
        <Table>
          <TableHeader><TableRow><TableHead>Name</TableHead><TableHead>Kind</TableHead><TableHead>NTN / CNIC</TableHead><TableHead>Entity</TableHead><TableHead>Payable ledger</TableHead><TableHead>Phone</TableHead>{canPost && <TableHead className="w-10" />}</TableRow></TableHeader>
          <TableBody>
            {payees.map((p) => (
              <TableRow key={p.id} className={cn(!p.is_active && 'opacity-60')}>
                <TableCell>{p.name}{!p.is_active && ' (inactive)'}</TableCell>
                <TableCell>{p.for_goods ? <StatusBadge status="Supplier" variant="outline" /> : <span className="text-sm text-muted-foreground">Expenses only</span>}</TableCell>
                <TableCell>{[p.ntn, p.cnic].filter(Boolean).join(' · ') || '—'}</TableCell>
                <TableCell>{p.entity_type ? ENTITY_LABEL[p.entity_type] : '—'}</TableCell>
                <TableCell className="text-sm">{p.payable_account ? `${p.payable_account.code} ${p.payable_account.name}` : <span className="text-muted-foreground">Expenses payable</span>}</TableCell>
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
            <FormField label="Payable ledger" hint="Everything owed to this party is recorded in this ledger. Leave empty for Expenses payable.">
              <div className="flex gap-2">
                {accounts && <AccountPicker accounts={accounts} value={f.ledger} onChange={(id) => setF((x) => ({ ...x, ledger: id }))} placeholder="Expenses payable" ariaLabel="Payable ledger"
                  filter={(a) => a.type === 'liability' && (!a.system_key || a.system_key === 'expenses_payable')} />}
                <Button type="button" variant="outline" className="shrink-0" disabled={f.name.trim().length < 2 || !expensesPayable} onClick={() => void newLedger()}><Plus className="mr-1 size-4" />New ledger</Button>
              </div>
            </FormField>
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
