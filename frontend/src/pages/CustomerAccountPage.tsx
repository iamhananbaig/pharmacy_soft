import { useCallback, useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import { browserPrint, esc } from '@/lib/receiptPrint';
import { METHOD_LABELS, type CustomerDetail } from '@/types/sales';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { PageSpinner } from '@/components/PageSpinner';
import { StatusBadge } from '@/components/StatusBadge';
import { CustomerDialog } from '@/pages/CustomersPage';
import { PaymentAccountFields } from '@/components/accounts/PaymentAccountFields';
import { cn } from '@/lib/utils';
import { ArrowLeft, Money, PencilSimple, Plus, Printer, Scales } from '@phosphor-icons/react';
import { promptDialog } from '@/components/ConfirmHost';
import { DateInput } from '@/components/DateInput';

interface Entry {
  id: number; entry_date: string; type: string; amount: number; balance_after: number; description: string; branch: string;
  contact: string | null; reference_type: string | null; reference_id: number | null; voided: boolean; created_by: string | null;
}
interface Statement { customer: CustomerDetail; opening_balance: number; entries: Entry[]; closing_balance: number }

const TYPE: Record<string, string> = { opening: 'Opening balance', sale: 'Sale', 'sale-void': 'Sale voided', return: 'Return', payment: 'Payment', 'payment-void': 'Payment voided', adjustment: 'Adjustment' };
const today = () => new Date().toLocaleDateString('en-CA');
const monthStart = () => { const d = new Date(); return new Date(d.getFullYear(), d.getMonth(), 1).toLocaleDateString('en-CA'); };

/** One customer: ageing, authorised persons, statement for a period, payments and adjustments. */
export function CustomerAccountPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { hasPermission, branch } = useAuth();
  const canManage = hasPermission('customers:manage');
  const canPay = hasPermission('customers:payments');
  const [c, setC] = useState<CustomerDetail | null>(null);
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [st, setSt] = useState<Statement | null>(null);
  const [dialog, setDialog] = useState<'edit' | 'payment' | 'entry' | 'contact' | null>(null);

  const load = useCallback(async () => {
    try {
      const [d, s] = await Promise.all([api.get<CustomerDetail>(`/customers/${id}`), api.get<Statement>(`/customers/${id}/ledger`, { params: { from, to } })]);
      setC(d.data);
      setSt(s.data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the account');
    }
  }, [id, from, to]);
  useEffect(() => { load(); }, [load]);

  if (!c || !st) return <PageSpinner />;

  const voidPayment = async (e: Entry) => {
    const reason = (await promptDialog(`Void this payment of ${formatPKR(-e.amount)}? The amount will be owed again.\n\nReason:`))?.trim();
    if (!reason || reason.length < 3) return;
    try { await api.post(`/customer-payments/${e.reference_id}/void`, { reason }); showToast('Payment voided', 'success'); load(); } catch (err) { showErrorToast(err, 'Failed'); }
  };

  const printStatement = () => {
    const rows = st.entries.map((e) => `<tr><td>${formatDate(e.entry_date)}</td><td>${TYPE[e.type] ?? e.type}${e.voided ? ' (voided)' : ''}<br><small>${esc(e.description)}${e.contact ? ` · ${esc(e.contact)}` : ''} · ${e.branch}</small></td><td class="n">${e.amount > 0 ? formatPKR(e.amount) : ''}</td><td class="n">${e.amount < 0 ? formatPKR(-e.amount) : ''}</td><td class="n">${formatPKR(e.balance_after)}</td></tr>`).join('');
    browserPrint(`<style>body{font:12px system-ui,sans-serif}table{width:100%;border-collapse:collapse}td,th{border-bottom:1px solid #ccc;padding:4px;text-align:left;vertical-align:top}.n{text-align:right}</style>
      <h2>Statement of account</h2><p><b>${esc(c.name)}</b> (${c.code})${c.address ? `<br>${esc(c.address)}` : ''}<br>Period ${formatDate(from)} – ${formatDate(to)}</p>
      <table><tr><th>Date</th><th>Details</th><th class="n">Debit</th><th class="n">Credit</th><th class="n">Balance</th></tr>
      <tr><td></td><td>Opening balance</td><td></td><td></td><td class="n">${formatPKR(st.opening_balance)}</td></tr>${rows}
      <tr><td></td><td><b>Closing balance</b></td><td></td><td></td><td class="n"><b>${formatPKR(st.closing_balance)}</b></td></tr></table>`, 'A4');
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title={`${c.name} · ${c.code}`}
        description={[c.type === 'corporate' ? 'Corporate' : 'Credit', `${c.payment_terms_days} days`, c.credit_limit !== null ? `limit ${formatPKR(c.credit_limit)}` : 'no limit', c.price_list?.name, c.phone].filter(Boolean).join(' · ')}
        action={<Button variant="outline" onClick={() => navigate('/customers')}><ArrowLeft className="size-4 sm:mr-1" /><span className="hidden sm:inline">Customers</span></Button>} />

      <div className="flex flex-wrap items-stretch gap-3">
        {[['Balance', c.ageing.balance], ['0–30 days', c.ageing.current], ['31–60', c.ageing.d31_60], ['61–90', c.ageing.d61_90], ['90+', c.ageing.d90_plus], ['Overdue', c.ageing.overdue]].map(([l, v]) => (
          <div key={l as string} className="rounded-xl border bg-card px-3 py-2"><div className="text-xs text-muted-foreground">{l}</div><div className={cn('font-semibold tabular-nums', l === 'Overdue' && (v as number) > 0 && 'text-destructive')}>{formatPKR(v as number)}</div></div>
        ))}
        {c.is_on_hold && <StatusBadge status="On hold" variant="destructive" className="self-center" />}
        <div className="flex-1" />
        <div className="flex flex-wrap items-center gap-2">
          {canManage && <Button variant="outline" size="sm" onClick={() => setDialog('edit')}><PencilSimple className="size-4 mr-1" />Edit</Button>}
          {canPay && <Button variant="outline" size="sm" onClick={() => setDialog('entry')}><Scales className="size-4 mr-1" />Opening / adjustment</Button>}
          {canPay && <Button size="sm" onClick={() => setDialog('payment')} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Money className="size-4 mr-1" />Receive payment</Button>}
        </div>
      </div>

      {(c.type === 'corporate' || c.contacts.length > 0) && (
        <div className="space-y-2">
          <div className="flex items-center justify-between"><span className="font-medium">Authorised persons</span>{canManage && <Button variant="ghost" size="sm" onClick={() => setDialog('contact')}><Plus className="size-4 mr-1" />Add</Button>}</div>
          {c.contacts.length === 0 ? <p className="text-sm text-muted-foreground">Anyone may buy on this account. Add people to pick them at the till.</p> : (
            <div className="flex flex-wrap gap-2">
              {c.contacts.map((p) => (
                <span key={p.id} className={cn('rounded-lg border px-2 py-1 text-sm', !p.is_active && 'opacity-50 line-through')}>
                  {p.name}{p.employee_no && ` (${p.employee_no})`}
                  {canManage && <button type="button" className="ml-2 text-xs underline" onClick={async () => { await api.put(`/customers/${c.id}/contacts/${p.id}`, { is_active: !p.is_active }); load(); }}>{p.is_active ? 'remove' : 'restore'}</button>}
                </span>
              ))}
            </div>
          )}
        </div>
      )}

      <div className="flex flex-wrap items-end gap-2">
        <FormField label="From"><DateInput required value={from} max={to} onChange={(e) => setFrom(e.target.value)} className="w-40" /></FormField>
        <FormField label="To"><DateInput required value={to} max={today()} onChange={(e) => setTo(e.target.value)} className="w-40" /></FormField>
        <Button variant="outline" onClick={printStatement}><Printer className="size-4 mr-1" />Print statement</Button>
      </div>
      <div className="overflow-x-auto">
        <Table>
          <TableHeader><TableRow><TableHead>Date</TableHead><TableHead>Details</TableHead><TableHead className="text-right">Debit</TableHead><TableHead className="text-right">Credit</TableHead><TableHead className="text-right">Balance</TableHead>{canPay && <TableHead className="w-16" />}</TableRow></TableHeader>
          <TableBody>
            <TableRow><TableCell /><TableCell className="text-muted-foreground">Opening balance</TableCell><TableCell /><TableCell /><TableCell className="text-right tabular-nums money">{formatPKR(st.opening_balance)}</TableCell>{canPay && <TableCell />}</TableRow>
            {st.entries.map((e) => (
              <TableRow key={e.id} className={cn(e.voided && 'opacity-60')}>
                <TableCell className="whitespace-nowrap text-sm">{formatDate(e.entry_date)}</TableCell>
                <TableCell className="text-sm"><div className="font-medium">{TYPE[e.type] ?? e.type}{e.voided && ' (voided)'}</div><div className="text-xs text-muted-foreground">{e.description}{e.contact && ` · ${e.contact}`} · {e.branch}{e.created_by && ` · ${e.created_by}`}</div></TableCell>
                <TableCell className="text-right tabular-nums text-sm money">{e.amount > 0 ? formatPKR(e.amount) : ''}</TableCell>
                <TableCell className="text-right tabular-nums text-sm money">{e.amount < 0 ? formatPKR(-e.amount) : ''}</TableCell>
                <TableCell className="text-right font-medium tabular-nums text-sm money">{formatPKR(e.balance_after)}</TableCell>
                {canPay && <TableCell>{e.type === 'payment' && !e.voided && <Button variant="ghost" size="sm" onClick={() => voidPayment(e)}>Void</Button>}</TableCell>}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>

      <CustomerDialog editing={dialog === 'edit' ? c : null} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); load(); }} />
      <PaymentDialog open={dialog === 'payment'} customer={c} branchName={branch?.name ?? ''} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); load(); }} />
      <EntryDialog open={dialog === 'entry'} customerId={c.id} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); load(); }} />
      <ContactDialog open={dialog === 'contact'} customerId={c.id} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); load(); }} />
    </div>
  );
}

function PaymentDialog({ open, customer, branchName, onClose, onSaved }: { open: boolean; customer: CustomerDetail; branchName: string; onClose: () => void; onSaved: () => void }) {
  const { branch } = useAuth();
  const [f, setF] = useState({ amount: '', method: 'cash', date: today(), reference: '', notes: '', account_id: null as number | null });
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (open) setF({ amount: customer.ageing.balance > 0 ? String(customer.ageing.balance / 100) : '', method: 'cash', date: today(), reference: '', notes: '', account_id: null }); }, [open, customer]);
  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const r = await api.post<{ number: string; balance: number }>('/customer-payments', { customer_id: customer.id, amount: toPaisa(f.amount), method: f.method, account_id: f.method === 'cash' ? null : f.account_id, payment_date: f.date, reference: f.reference.trim() || null, notes: f.notes.trim() || null });
      showToast(`${r.data.number} recorded — balance now ${formatPKR(r.data.balance)}`, 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Failed to record the payment');
    } finally {
      setBusy(false);
    }
  };
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader><DialogTitle>Receive payment</DialogTitle><DialogDescription>From {customer.name}, at {branchName}. Cash counts in your drawer at cash closing.</DialogDescription></DialogHeader>
        <form onSubmit={save} className="space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Amount (Rs)" required><Input type="number" min={0.01} step="0.01" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} required autoFocus /></FormField>
            <FormField label="Date"><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} /></FormField>
            <FormField label="Method"><NativeSelect className="w-full" value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })}>
              {['cash', 'cheque', 'bank_transfer', 'card', 'jazzcash', 'easypaisa'].map((m) => <NativeSelectOption key={m} value={m}>{METHOD_LABELS[m]}</NativeSelectOption>)}
            </NativeSelect></FormField>
            <FormField label={f.method === 'cheque' ? 'Cheque no.' : 'Reference'}><Input value={f.reference} onChange={(e) => setF({ ...f, reference: e.target.value })} maxLength={100} /></FormField>
          </div>
          <PaymentAccountFields method={f.method} branchId={branch?.id ?? null} direction="in" accountId={f.account_id} onAccount={(id) => setF({ ...f, account_id: id })} />
          <FormField label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} /></FormField>
          <DialogFooter><Button type="button" variant="outline" onClick={onClose}>Cancel</Button><Button type="submit" disabled={busy || !(Number(f.amount) > 0)} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save</Button></DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

function EntryDialog({ open, customerId, onClose, onSaved }: { open: boolean; customerId: number; onClose: () => void; onSaved: () => void }) {
  const [f, setF] = useState({ type: 'opening', direction: 'owe', amount: '', date: today(), description: '' });
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (open) setF({ type: 'opening', direction: 'owe', amount: '', date: today(), description: 'Balance before go-live' }); }, [open]);
  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      await api.post('/customer-ledger', { customer_id: customerId, type: f.type, amount: toPaisa(f.amount) * (f.direction === 'owe' ? 1 : -1), entry_date: f.date, description: f.description.trim() });
      showToast('Saved', 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Failed to save');
    } finally {
      setBusy(false);
    }
  };
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader><DialogTitle>Opening balance or adjustment</DialogTitle><DialogDescription>Opening balance = what they owed before this system (once). Adjustments correct mistakes or write off.</DialogDescription></DialogHeader>
        <form onSubmit={save} className="space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Type"><NativeSelect className="w-full" value={f.type} onChange={(e) => setF({ ...f, type: e.target.value, description: e.target.value === 'opening' ? 'Balance before go-live' : '' })}><NativeSelectOption value="opening">Opening balance</NativeSelectOption><NativeSelectOption value="adjustment">Adjustment</NativeSelectOption></NativeSelect></FormField>
            <FormField label="Direction"><NativeSelect className="w-full" value={f.direction} onChange={(e) => setF({ ...f, direction: e.target.value })}><NativeSelectOption value="owe">They owe more</NativeSelectOption><NativeSelectOption value="credit">They owe less</NativeSelectOption></NativeSelect></FormField>
            <FormField label="Amount (Rs)" required><Input type="number" min={0.01} step="0.01" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} required /></FormField>
            <FormField label="Date"><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} /></FormField>
          </div>
          <FormField label="Description" required><Input value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} minLength={3} maxLength={200} required /></FormField>
          <DialogFooter><Button type="button" variant="outline" onClick={onClose}>Cancel</Button><Button type="submit" disabled={busy || !(Number(f.amount) > 0)} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save</Button></DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

function ContactDialog({ open, customerId, onClose, onSaved }: { open: boolean; customerId: number; onClose: () => void; onSaved: () => void }) {
  const [f, setF] = useState({ name: '', employee_no: '', phone: '' });
  useEffect(() => { if (open) setF({ name: '', employee_no: '', phone: '' }); }, [open]);
  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      await api.post(`/customers/${customerId}/contacts`, { name: f.name.trim(), employee_no: f.employee_no.trim() || null, phone: f.phone.trim() || null });
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Failed to add');
    }
  };
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader><DialogTitle>Add authorised person</DialogTitle></DialogHeader>
        <form onSubmit={save} className="space-y-3">
          <FormField label="Name" required><Input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} required minLength={2} maxLength={100} autoFocus /></FormField>
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Employee no."><Input value={f.employee_no} onChange={(e) => setF({ ...f, employee_no: e.target.value })} maxLength={50} /></FormField>
            <FormField label="Phone"><Input value={f.phone} onChange={(e) => setF({ ...f, phone: e.target.value })} maxLength={30} /></FormField>
          </div>
          <DialogFooter><Button type="button" variant="outline" onClick={onClose}>Cancel</Button><Button type="submit" className="bg-accent hover:bg-accent/90 text-accent-foreground">Add</Button></DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
