import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { FormField } from '@/components/FormField';
import { Tip, Wizard } from '@/components/setup/Wizard';

interface Customer { id: number; code: string; name: string; phone: string | null; balance: number }
interface SupplierBalance { id: number; name: string; balance: number }
const STEPS = ['Customers who owe you', 'What you owe suppliers'];

/**
 * Guide 9: the money already outstanding on day one — udhaar customers owe the shop, and
 * what each branch owes its distributors — so the ledgers start from the right figure.
 */
export function SetupBalancesPage() {
  const navigate = useNavigate();
  const { branch, hasPermission } = useAuth();
  const [step, setStep] = useState(0);
  const [customers, setCustomers] = useState<Customer[]>([]);
  const [suppliers, setSuppliers] = useState<SupplierBalance[]>([]);
  const [c, setC] = useState({ name: '', phone: '', limit: '', owes: '' });
  const [s, setS] = useState({ supplier_id: '', amount: '' });
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    api.get<Paginated<Customer>>('/customers', { params: { per_page: 200, only_due: 1 } }).then((r) => setCustomers(r.data.data)).catch(() => setCustomers([]));
    if (hasPermission('suppliers:ledger')) api.get<{ items: SupplierBalance[] }>('/supplier-balances').then((r) => setSuppliers(r.data.items)).catch(() => setSuppliers([]));
  }, [hasPermission]);
  useEffect(load, [load, branch?.id]);

  const addCustomer = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const made = (await api.post<{ id: number }>('/customers', { name: c.name.trim(), phone: c.phone.trim() || null, credit_limit: c.limit ? toPaisa(c.limit) : null })).data;
      if (Number(c.owes) > 0) {
        await api.post('/customer-ledger', { customer_id: made.id, type: 'opening', amount: toPaisa(c.owes), description: 'Opening balance' });
      }
      showToast(`${c.name} added`, 'success');
      setC({ name: '', phone: '', limit: '', owes: '' });
      load();
    } catch (err) {
      showErrorToast(err, 'Could not add');
    } finally {
      setBusy(false);
    }
  };

  const addSupplier = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      await api.post('/supplier-ledger', { supplier_id: Number(s.supplier_id), type: 'opening', amount: toPaisa(s.amount), description: 'Opening balance' });
      showToast('Opening balance saved', 'success');
      setS({ supplier_id: '', amount: '' });
      load();
    } catch (err) {
      showErrorToast(err, 'Could not save');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Wizard title="Opening balances" intro="Money already owed on day one, so the customer and supplier ledgers start from the right figure."
      steps={STEPS} step={step} onStep={setStep} busy={busy} finishLabel="Done"
      onNext={() => { if (step === STEPS.length - 1) navigate('/setup'); return true; }}>
      {step === 0 && (
        <div className="space-y-4 text-sm">
          <p>Customers who buy on account (udhaar) and already owe you. Add each with what they owe today; later sales on account and their payments build on it.</p>
          {!hasPermission('customers:manage') || !hasPermission('customers:payments')
            ? <Tip>This needs the customers and customer-payments permissions.</Tip>
            : (
              <form onSubmit={addCustomer} className="grid gap-3 sm:grid-cols-[2fr_1fr_1fr_1fr_auto] sm:items-end">
                <FormField label="Name" required><Input value={c.name} onChange={(e) => setC({ ...c, name: e.target.value })} required minLength={2} /></FormField>
                <FormField label="Phone"><Input value={c.phone} onChange={(e) => setC({ ...c, phone: e.target.value })} /></FormField>
                <FormField label="Credit limit (Rs)"><Input type="number" min={0} value={c.limit} onChange={(e) => setC({ ...c, limit: e.target.value })} /></FormField>
                <FormField label="Owes now (Rs)"><Input type="number" min={0} step="0.01" value={c.owes} onChange={(e) => setC({ ...c, owes: e.target.value })} /></FormField>
                <Button type="submit" disabled={busy}>Add</Button>
              </form>
            )}
          {customers.length > 0 && (
            <ul className="divide-y rounded-lg border">
              {customers.map((x) => <li key={x.id} className="flex justify-between px-3 py-2"><span>{x.name} <span className="text-xs text-muted-foreground">{x.code}</span></span><b>{formatPKR(x.balance)}</b></li>)}
            </ul>
          )}
          <Tip>A customer already in the system who owes from before: open them in Customers → add an opening balance there.</Tip>
        </div>
      )}

      {step === 1 && (
        <div className="space-y-4 text-sm">
          <p>What <b>{branch?.name}</b> owes each distributor today (unpaid bills from before). Each branch has its own balance with a supplier — switch branch at the top right for the others.</p>
          {!hasPermission('suppliers:payments')
            ? <Tip>This needs the supplier-payments permission.</Tip>
            : (
              <form onSubmit={addSupplier} className="grid gap-3 sm:grid-cols-[2fr_1fr_auto] sm:items-end">
                <FormField label="Supplier" required>
                  <NativeSelect className="w-full" value={s.supplier_id} onChange={(e) => setS({ ...s, supplier_id: e.target.value })} required>
                    <NativeSelectOption value="">Pick…</NativeSelectOption>
                    {suppliers.map((x) => <NativeSelectOption key={x.id} value={String(x.id)}>{x.name}{x.balance ? ` (owed ${formatPKR(x.balance)})` : ''}</NativeSelectOption>)}
                  </NativeSelect>
                </FormField>
                <FormField label="We owe (Rs)" required><Input type="number" min={0} step="0.01" value={s.amount} onChange={(e) => setS({ ...s, amount: e.target.value })} required /></FormField>
                <Button type="submit" disabled={busy}>Save</Button>
              </form>
            )}
          <Tip>Only one opening balance per supplier and branch; correct it later with an adjustment on the supplier's ledger. A supplier not in the list yet: add it in Suppliers first.</Tip>
        </div>
      )}
    </Wizard>
  );
}
