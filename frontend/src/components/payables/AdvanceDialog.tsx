import { useEffect, useMemo, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { PAYMENT_METHODS, type PurchaseOrderSummary } from '@/types/purchasing';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FormField } from '@/components/FormField';
import { DateInput } from '@/components/DateInput';
import { PaymentAccountFields } from '@/components/accounts/PaymentAccountFields';
import { AdjustmentRows, adjustmentsBody, type AdjustmentResult, type AdjustmentRow } from './AdjustmentRows';

const today = () => new Date().toLocaleDateString('en-CA');

/** An advance to a supplier — generally or against one of their open purchase orders; tax is withheld from it now. */
export function AdvanceDialog({ open, supplierId, onClose, onSaved }: { open: boolean; supplierId: number; onClose: () => void; onSaved: () => void }) {
  const { branch } = useAuth();
  const [orders, setOrders] = useState<PurchaseOrderSummary[]>([]);
  const [f, setF] = useState({ amount: '', date: today(), order: '', method: 'bank', account_id: null as number | null, reference: '', notes: '' });
  const [rows, setRows] = useState<AdjustmentRow[]>([]);
  const [result, setResult] = useState<{ adjustments: AdjustmentResult[]; withheld: number; paid: number } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!open) return;
    setF({ amount: '', date: today(), order: '', method: 'bank', account_id: null, reference: '', notes: '' });
    setRows([]); setResult(null);
    api.get<Paginated<PurchaseOrderSummary>>('/purchase-orders', { params: { status: 'open', supplier_id: supplierId, per_page: 100 } })
      .then((r) => setOrders(r.data.data.filter((o) => o.supplier.id === supplierId))).catch(() => setOrders([]));
  }, [open, supplierId]);

  const gross = Number(f.amount) > 0 ? toPaisa(f.amount) : 0;
  const adjustments = useMemo(() => adjustmentsBody(rows), [rows]);
  useEffect(() => {
    if (!open || !gross) { setResult(null); return; }
    const t = setTimeout(() => {
      api.post('/supplier-advances/preview', { supplier_id: supplierId, advance_date: f.date, amount: gross, adjustments })
        .then((r) => { setResult(r.data); setError(null); }).catch((e) => { setResult(null); setError(e?.response?.data?.message ?? 'Could not work out the tax'); });
    }, 300);
    return () => clearTimeout(t);
  }, [open, supplierId, f.date, gross, adjustments]);
  const tax = { total: result?.withheld ?? 0 };
  const problem = !gross ? 'Enter the amount' : error ?? (tax.total > gross ? 'More tax than the advance'
    : f.method !== 'cash' && !f.account_id ? 'Pick the account it is paid from' : null);

  const save = async () => {
    setBusy(true);
    try {
      const r = await api.post<{ number: string; paid: number }>('/supplier-advances', {
        supplier_id: supplierId, purchase_order_id: f.order ? Number(f.order) : null, advance_date: f.date, amount: gross,
        method: f.method, account_id: f.method === 'cash' ? null : f.account_id, reference: f.reference.trim() || null, notes: f.notes.trim() || null, adjustments,
      });
      showToast(`Advance ${r.data.number} saved — ${formatPKR(r.data.paid)} paid out`, 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Could not save the advance');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>Advance to the supplier</DialogTitle>
          <DialogDescription>Paid before the bills. It is adjusted when their invoices are paid; tax is withheld now, not again then.</DialogDescription>
        </DialogHeader>
        <div className="space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Advance (Rs, before tax)" required><Input inputMode="decimal" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} autoFocus /></FormField>
            <FormField label="Date" required><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} required /></FormField>
            <div className="col-span-2"><FormField label="Against">
              <NativeSelect className="w-full" value={f.order} onChange={(e) => setF({ ...f, order: e.target.value })}>
                <NativeSelectOption value="">No order — a general advance</NativeSelectOption>
                {orders.map((o) => <NativeSelectOption key={o.id} value={String(o.id)}>{o.number}{o.expected_date ? ` · expected ${o.expected_date}` : ''}</NativeSelectOption>)}
              </NativeSelect>
            </FormField></div>
            <FormField label="Method">
              <NativeSelect className="w-full" value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })}>
                {Object.entries(PAYMENT_METHODS).map(([k, v]) => <NativeSelectOption key={k} value={k}>{v}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            <FormField label={f.method === 'cheque' ? 'Cheque no.' : 'Reference'}><Input value={f.reference} onChange={(e) => setF({ ...f, reference: e.target.value })} maxLength={100} /></FormField>
          </div>
          <PaymentAccountFields method={f.method} branchId={branch?.id ?? null} direction="out" accountId={f.account_id} onAccount={(id) => setF({ ...f, account_id: id })} />
          {gross > 0 && <AdjustmentRows date={f.date} items={[{ key: 'advance', label: 'Advance' }]} rows={rows} onChange={setRows} results={result?.adjustments ?? null}
            ratesQuery={{ supplier_id: supplierId }} types={['withholding']} />}
          <FormField label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} /></FormField>
          {gross > 0 && <div className="flex justify-between rounded-lg bg-muted/40 p-3 text-sm"><span>To pay out</span><span className="money font-semibold tabular-nums">{formatPKR(Math.max(gross - tax.total, 0))}</span></div>}
        </div>
        <DialogFooter className="items-center">
          {problem && gross > 0 && <span className="mr-auto text-sm text-destructive">{problem}</span>}
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          <Button type="button" disabled={busy || !!problem} onClick={() => void save()}>{busy ? 'Saving…' : 'Save advance'}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
