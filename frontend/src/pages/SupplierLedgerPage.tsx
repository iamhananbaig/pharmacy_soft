import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { LEDGER_TYPE, PAYMENT_METHODS, type LedgerEntry } from '@/types/purchasing';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { PageSpinner } from '@/components/PageSpinner';
import { Pager } from '@/components/Pager';
import { PaymentAccountFields } from '@/components/accounts/PaymentAccountFields';
import { cn } from '@/lib/utils';
import { ArrowLeft, Money, Scales } from '@phosphor-icons/react';
import { promptDialog } from '@/components/ConfirmHost';
import { DateInput } from '@/components/DateInput';

interface LedgerResponse {
  supplier: { id: number; name: string; phone: string | null; payment_terms_days: number };
  balance: number;
  entries: Paginated<LedgerEntry>;
}

/** One supplier's account at this branch: every bill, return and payment with the running balance. */
export function SupplierLedgerPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { hasPermission, branch } = useAuth();
  const canPay = hasPermission('suppliers:payments');
  const [data, setData] = useState<LedgerResponse | null>(null);
  const [page, setPage] = useState(1);
  const [dialog, setDialog] = useState<'payment' | 'entry' | null>(null);

  const load = useCallback(async () => {
    try { setData((await api.get<LedgerResponse>(`/suppliers/${id}/ledger`, { params: { page } })).data); } catch (err) { showErrorToast(err, 'Failed to load the ledger'); }
  }, [id, page]);
  useEffect(() => { load(); }, [load, branch?.id]);
  const firstBranch = useRef(branch?.id);
  useEffect(() => { if (branch?.id !== firstBranch.current) navigate('/supplier-balances'); }, [branch?.id, navigate]);

  if (!data) return <PageSpinner />;

  const voidPayment = async (e: LedgerEntry) => {
    const reason = (await promptDialog(`Void this payment of ${formatPKR(-e.amount)}? It stays on record and the amount is owed again.\n\nReason:`))?.trim();
    if (!reason || reason.length < 3) return;
    try {
      await api.post(`/supplier-payments/${e.reference_id}/void`, { reason });
      showToast('Payment voided', 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Failed to void');
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title={data.supplier.name} description={`Account at ${branch?.name ?? 'this branch'} · ${data.supplier.payment_terms_days ? `${data.supplier.payment_terms_days} days credit` : 'cash terms'}`}
        action={<Button variant="outline" onClick={() => navigate('/supplier-balances')}><ArrowLeft className="size-4 sm:mr-1" /><span className="hidden sm:inline">All suppliers</span></Button>} />
      <div className="flex flex-wrap items-center gap-3">
        <div className="rounded-xl border bg-card p-3">
          <div className="text-sm text-muted-foreground">{data.balance >= 0 ? 'You owe' : 'In credit'}</div>
          <div className={cn('text-2xl font-semibold', data.balance < 0 && 'text-emerald-600')}>{formatPKR(Math.abs(data.balance))}</div>
        </div>
        <div className="flex-1" />
        {canPay && <Button variant="outline" onClick={() => setDialog('entry')}><Scales className="size-4 mr-1" />Opening / adjustment</Button>}
        {canPay && <Button onClick={() => setDialog('payment')} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Money className="size-4 mr-1" />Record payment</Button>}
      </div>

      {data.entries.data.length === 0 ? <EmptyState title="No entries yet" description="Posted GRNs, returns and payments appear here" /> : (
        <>
          <div className="overflow-x-auto">
            <Table>
              <TableHeader><TableRow><TableHead>Date</TableHead><TableHead>Entry</TableHead><TableHead className="text-right">Bill</TableHead><TableHead className="text-right">Paid / credit</TableHead><TableHead className="text-right">Balance</TableHead>{canPay && <TableHead className="w-16" />}</TableRow></TableHeader>
              <TableBody>
                {data.entries.data.map((e) => (
                  <TableRow key={e.id} className={cn(e.voided && 'opacity-60')}>
                    <TableCell className="text-sm whitespace-nowrap">{formatDate(e.entry_date)}</TableCell>
                    <TableCell className="text-sm">
                      <div className="font-medium">{LEDGER_TYPE[e.type]}{e.voided && ' (voided)'}</div>
                      <div className="text-xs text-muted-foreground">
                        {e.reference_type === 'Grn' ? <Link className="underline" to={`/grns/${e.reference_id}`}>{e.description}</Link> : e.description}
                        {e.created_by && ` · ${e.created_by}`}
                      </div>
                    </TableCell>
                    <TableCell className="text-right tabular-nums text-sm money">{e.amount > 0 ? formatPKR(e.amount) : ''}</TableCell>
                    <TableCell className="text-right tabular-nums text-sm money">{e.amount < 0 ? formatPKR(-e.amount) : ''}</TableCell>
                    <TableCell className="text-right tabular-nums text-sm font-medium money">{formatPKR(e.balance_after)}</TableCell>
                    {canPay && <TableCell>{e.type === 'payment' && !e.voided && <Button variant="ghost" size="sm" onClick={() => voidPayment(e)}>Void</Button>}</TableCell>}
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          <Pager page={data.entries.current_page} lastPage={data.entries.last_page} total={data.entries.total} onChange={setPage} />
        </>
      )}

      <PaymentDialog open={dialog === 'payment'} supplierId={data.supplier.id} balance={data.balance} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); load(); }} />
      <EntryDialog open={dialog === 'entry'} supplierId={data.supplier.id} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); load(); }} />
    </div>
  );
}

const today = () => new Date().toLocaleDateString('en-CA');

function PaymentDialog({ open, supplierId, balance, onClose, onSaved }: { open: boolean; supplierId: number; balance: number; onClose: () => void; onSaved: () => void }) {
  const { branch } = useAuth();
  const [f, setF] = useState({ amount: '', method: 'cash', date: today(), reference: '', notes: '', account_id: null as number | null, drawer_user_id: null as number | null });
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (open) setF({ amount: balance > 0 ? String(balance / 100) : '', method: 'cash', date: today(), reference: '', notes: '', account_id: null, drawer_user_id: null }); }, [open, balance]);
  const setDrawer = useCallback((id: number | null) => setF((x) => ({ ...x, drawer_user_id: id })), []);

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const r = await api.post<{ number: string }>('/supplier-payments', {
        supplier_id: supplierId, amount: toPaisa(f.amount), method: f.method, payment_date: f.date, reference: f.reference.trim() || null, notes: f.notes.trim() || null,
        account_id: f.method === 'cash' ? null : f.account_id, drawer_user_id: f.method === 'cash' ? f.drawer_user_id : null,
      });
      showToast(`Payment ${r.data.number} recorded`, 'success');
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
        <DialogHeader><DialogTitle>Record payment</DialogTitle><DialogDescription>Money paid to the supplier by this branch.</DialogDescription></DialogHeader>
        <form onSubmit={save} className="space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Amount (Rs)" required><Input type="number" min={0.01} step="0.01" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} required autoFocus /></FormField>
            <FormField label="Date" required><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} required /></FormField>
            <FormField label="Method">
              <NativeSelect className="w-full" value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })}>
                {Object.entries(PAYMENT_METHODS).map(([k, v]) => <NativeSelectOption key={k} value={k}>{v}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            <FormField label={f.method === 'cheque' ? 'Cheque no.' : 'Reference'}><Input value={f.reference} onChange={(e) => setF({ ...f, reference: e.target.value })} maxLength={100} /></FormField>
          </div>
          <PaymentAccountFields method={f.method} branchId={branch?.id ?? null} direction="out" accountId={f.account_id} drawerId={f.drawer_user_id}
            onAccount={(id) => setF({ ...f, account_id: id })} onDrawer={setDrawer} />
          <FormField label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={busy || !(Number(f.amount) > 0)} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

function EntryDialog({ open, supplierId, onClose, onSaved }: { open: boolean; supplierId: number; onClose: () => void; onSaved: () => void }) {
  const [f, setF] = useState({ type: 'opening', direction: 'owe', amount: '', date: today(), description: '' });
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (open) setF({ type: 'opening', direction: 'owe', amount: '', date: today(), description: 'Balance before go-live' }); }, [open]);

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const amount = toPaisa(f.amount) * (f.direction === 'owe' ? 1 : -1);
      await api.post('/supplier-ledger', { supplier_id: supplierId, type: f.type, amount, entry_date: f.date, description: f.description.trim() });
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
        <DialogHeader><DialogTitle>Opening balance or adjustment</DialogTitle><DialogDescription>Opening balance = what was owed before using this system (once per supplier). Adjustments correct mistakes, or record discounts and claims settled outside a GRN.</DialogDescription></DialogHeader>
        <form onSubmit={save} className="space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Type">
              <NativeSelect className="w-full" value={f.type} onChange={(e) => setF({ ...f, type: e.target.value, description: e.target.value === 'opening' ? 'Balance before go-live' : '' })}>
                <NativeSelectOption value="opening">Opening balance</NativeSelectOption>
                <NativeSelectOption value="adjustment">Adjustment</NativeSelectOption>
              </NativeSelect>
            </FormField>
            <FormField label="Direction">
              <NativeSelect className="w-full" value={f.direction} onChange={(e) => setF({ ...f, direction: e.target.value })}>
                <NativeSelectOption value="owe">We owe more</NativeSelectOption>
                <NativeSelectOption value="credit">We owe less (credit)</NativeSelectOption>
              </NativeSelect>
            </FormField>
            <FormField label="Amount (Rs)" required><Input type="number" min={0.01} step="0.01" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} required /></FormField>
            <FormField label="Date"><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} /></FormField>
          </div>
          <FormField label="Description" required><Input value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} minLength={3} maxLength={200} required /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={busy || !(Number(f.amount) > 0)} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
