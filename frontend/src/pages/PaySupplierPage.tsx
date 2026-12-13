import { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate, useParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import { PAYMENT_METHODS } from '@/types/purchasing';
import type { Payables } from '@/types/payables';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Checkbox } from '@/components/ui/checkbox';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { VoucherView } from '@/components/accounts/VoucherView';
import { PageHeader } from '@/components/PageHeader';
import { PageSpinner } from '@/components/PageSpinner';
import { FormField } from '@/components/FormField';
import { DateInput } from '@/components/DateInput';
import { TableSkeleton } from '@/components/TableSkeleton';
import { PaymentAccountFields } from '@/components/accounts/PaymentAccountFields';
import { AdjustmentRows, VoucherPreview, adjustmentsBody, missingFiler, sendable, filerBody, type AdjustmentResult, type AdjustmentRow, type FilerChoice, type BaseChoice } from '@/components/payables/AdjustmentRows';
import { ArrowLeft } from '@phosphor-icons/react';

const today = () => new Date().toLocaleDateString('en-CA');

interface Preview {
  settled: number; advance_adjusted: number; tax_withheld: number; reduce: number; add: number; amount: number;
  adjustments: AdjustmentResult[]; lines: { account_id: number | null; account: string; memo: string | null; debit: number; credit: number }[];
}

/**
 * Paying a supplier (the accountant), a page of its own: invoices (part-payment allowed) and anything on account,
 * advances issued, adjustments (tax withheld at a picked rate and filer / non-filer, discount, advance tax, other);
 * on the right the payment details and the voucher the server builds as you go — it posts exactly as shown.
 */
export function PaySupplierPage() {
  const { id } = useParams();
  const supplierId = Number(id);
  const navigate = useNavigate();
  const { branch } = useAuth();
  const [data, setData] = useState<Payables | null>(null);
  const [pay, setPay] = useState<Record<number, string>>({});
  const [onAccount, setOnAccount] = useState('');
  const [use, setUse] = useState<Record<number, string>>({});
  const [rows, setRows] = useState<AdjustmentRow[]>([]);
  const [filer, setFiler] = useState<FilerChoice>('');
  const [base, setBase] = useState<BaseChoice>('paid');
  const [f, setF] = useState({ date: today(), method: 'bank', account_id: null as number | null, drawer_user_id: null as number | null, reference: '', notes: '' });
  const [preview, setPreview] = useState<Preview | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const setDrawer = useCallback((id: number | null) => setF((x) => ({ ...x, drawer_user_id: id })), []);

  useEffect(() => {
    api.get<Payables>(`/suppliers/${supplierId}/payables`).then((r) => setData(r.data)).catch((e) => showErrorToast(e, 'Could not load what is owed'));
  }, [supplierId]);

  const rs = (v: string | undefined) => (v && Number(v) > 0 ? toPaisa(v) : 0);
  const picked = (data?.invoices ?? []).filter((i) => rs(pay[i.id]) > 0);
  const items = [...picked.map((i) => ({ key: String(i.id), label: `Invoice ${i.invoice_no}` })), ...(rs(onAccount) > 0 ? [{ key: 'account', label: 'On account' }] : [])];
  const orders = new Set(picked.map((i) => i.grn.purchase_order_id).filter(Boolean));
  const advances = [...(data?.advances ?? [])].sort((a, b) => Number(!!b.purchase_order && orders.has(b.purchase_order.id)) - Number(!!a.purchase_order && orders.has(a.purchase_order.id)));

  const body = useMemo(() => ({
    supplier_id: supplierId, payment_date: f.date, method: f.method, account_id: f.method === 'cash' ? null : f.account_id,
    drawer_user_id: f.method === 'cash' ? f.drawer_user_id : null, reference: f.reference.trim() || null, notes: f.notes.trim() || null,
    invoices: (data?.invoices ?? []).filter((i) => rs(pay[i.id]) > 0).map((i) => ({ id: i.id, amount: rs(pay[i.id]) })),
    on_account: rs(onAccount), advances: (data?.advances ?? []).filter((a) => rs(use[a.id]) > 0).map((a) => ({ id: a.id, amount: rs(use[a.id]) })),
    adjustments: adjustmentsBody(sendable(rows, filer), [...(data?.invoices ?? []).filter((i) => rs(pay[i.id]) > 0).map((i) => String(i.id)), ...(rs(onAccount) > 0 ? ['account'] : [])]),
    filer: filerBody(filer), base_on: base,
  }), [supplierId, f, data, pay, onAccount, use, rows, filer, base]);
  const nothing = body.invoices.length === 0 && body.on_account === 0;

  useEffect(() => {
    if (nothing) { setPreview(null); setError(null); return; }
    const t = setTimeout(() => {
      api.post<Preview>('/supplier-payments/invoices/preview', body).then((r) => { setPreview(r.data); setError(null); })
        .catch((e) => { setPreview(null); setError(e?.response?.data?.message ?? 'Could not build the voucher'); });
    }, 300);
    return () => clearTimeout(t);
  }, [body, nothing]);

  const problem = nothing ? 'Pick the invoices to pay' : error ?? (preview && preview.amount < 0 ? 'The advances and adjustments come to more than is being paid'
    : preview && preview.amount > 0 && f.method !== 'cash' && !f.account_id ? 'Pick the account it is paid from'
    : rows.some((r) => r.type === 'other' && r.reason.trim().length < 3) ? 'Give the reason for the other adjustment'
    : missingFiler(rows, filer) ? 'Choose filer or non-filer, and the rate and items of each adjustment' : null);

  const [posted, setPosted] = useState<number | null>(null);
  const save = async () => {
    setBusy(true);
    try {
      const r = await api.post<{ id: number; number: string; amount: number }>('/supplier-payments/invoices', body);
      showToast(`Payment ${r.data.number} saved — ${formatPKR(r.data.amount)} paid out`, 'success');
      // Show its voucher so it can be printed for the file; closing goes back.
      const v = await api.get<{ id: number }>('/journal/for-source', { params: { type: 'SupplierPayment', id: r.data.id } }).catch(() => null);
      if (v) setPosted(v.data.id); else navigate(`/supplier-balances/${supplierId}`);
    } catch (err) {
      showErrorToast(err, 'Could not save the payment');
    } finally {
      setBusy(false);
    }
  };


  if (!data) return <PageSpinner />;

  return (
    <div className="flex flex-col gap-4 p-3 sm:p-6">
      <VoucherView id={posted} onClose={() => { setPosted(null); navigate(`/supplier-balances/${supplierId}`); }} />
      <PageHeader title={`Pay ${data.supplier.name}`}
        description={`Owed ${formatPKR(data.balance)}${data.supplier.ntn ? ` · NTN ${data.supplier.ntn}` : ''}${data.supplier.strn ? ` · STRN ${data.supplier.strn}` : ''}`}
        action={<Button variant="outline" onClick={() => navigate(`/supplier-balances/${supplierId}`)}><ArrowLeft className="size-4 sm:mr-1" /><span className="hidden sm:inline">Back to the supplier</span></Button>} />

      <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_28rem]">
        <div className="space-y-4">
      <section className="space-y-1">
        <div className="flex items-center gap-2">
          <span className="flex-1 text-sm font-medium">Invoices</span>
          {data.invoices.length > 1 && <>
            <Button type="button" variant="ghost" size="sm" onClick={() => setPay(Object.fromEntries(data.invoices.map((i) => [i.id, String(i.due / 100)])))}>Select all</Button>
            <Button type="button" variant="ghost" size="sm" onClick={() => setPay({})}>Deselect all</Button>
          </>}
        </div>
        {data.invoices.length === 0 && <p className="text-sm text-muted-foreground">No posted invoices waiting for payment.{data.not_invoiced.length > 0 && ` ${data.not_invoiced.length} GRN(s) aren’t invoiced yet — post their invoices first.`}</p>}
        {data.invoices.map((i) => (
          <div key={i.id} className="flex flex-wrap items-center gap-2 rounded-md border px-3 py-2 text-sm">
            <Checkbox checked={rs(pay[i.id]) > 0} onCheckedChange={(c) => setPay({ ...pay, [i.id]: c ? String(i.due / 100) : '' })} aria-label={`Pay ${i.invoice_no}`} />
            <span className="min-w-48 flex-1">Invoice <b>{i.invoice_no}</b> · {formatDate(i.invoice_date)}<span className="block text-xs text-muted-foreground">{i.grn.number}{i.paid ? ` · paid ${formatPKR(i.paid)} of ${formatPKR(i.amount)}` : ''}{i.sales_tax ? ` · sales tax ${formatPKR(i.sales_tax)}` : ''}</span></span>
            <span className="money tabular-nums">{formatPKR(i.due)}</span>
            <Input className="w-32 text-right" inputMode="decimal" placeholder="Pay" value={pay[i.id] ?? ''} onChange={(e) => setPay({ ...pay, [i.id]: e.target.value })} aria-label={`Amount for ${i.invoice_no}`} />
          </div>
        ))}
        {data.other > 0 && (
          <div className="flex flex-wrap items-center gap-2 rounded-md border border-dashed px-3 py-2 text-sm">
            <span className="min-w-48 flex-1">On account<span className="block text-xs text-muted-foreground">{formatPKR(data.other)} owed outside open invoices — earlier balances, GRNs not invoiced yet</span></span>
            <Input className="w-32 text-right" inputMode="decimal" placeholder="0" value={onAccount} onChange={(e) => setOnAccount(e.target.value)} aria-label="On account" />
          </div>
        )}
      </section>

      {advances.length > 0 && (
        <section className="space-y-1">
          <div className="text-sm font-medium">Advances issued to this supplier</div>
          {advances.map((a) => (
            <div key={a.id} className="flex flex-wrap items-center gap-2 rounded-md border px-3 py-2 text-sm">
              <span className="min-w-48 flex-1">Advance <b>{a.number}</b> issued {formatDate(a.advance_date)} · {formatPKR(a.amount)}<span className="block text-xs text-muted-foreground">{a.purchase_order ? `against ${a.purchase_order.number}${orders.has(a.purchase_order.id) ? ' (this delivery’s order)' : ''}` : 'general advance'}{a.amount !== a.left ? ` · ${formatPKR(a.amount - a.left)} already used` : ''} · <b>{formatPKR(a.left)} left</b> — adjust all or part</span></span>
              <Button type="button" variant="ghost" size="sm" onClick={() => setUse({ ...use, [a.id]: String(Math.min(a.left, Math.max(0, body.invoices.reduce((s, x) => s + x.amount, 0) + body.on_account)) / 100) })}>Use</Button>
              <Input className="w-32 text-right" inputMode="decimal" placeholder="0" value={use[a.id] ?? ''} onChange={(e) => setUse({ ...use, [a.id]: e.target.value })} aria-label={`Use of ${a.number}`} />
            </div>
          ))}
        </section>
      )}


      {!nothing && (
        <AdjustmentRows date={f.date} items={items} rows={rows} onChange={setRows} results={preview?.adjustments ?? null}
          ratesQuery={{ supplier_id: supplierId }} filer={filer} onFiler={setFiler} base={base} onBase={setBase} />
      )}


        </div>

        <aside className="space-y-4 xl:sticky xl:top-4">
          <section className="space-y-3 rounded-xl border bg-card p-4">
            <div className="text-sm font-medium">Payment</div>
          <div className="grid grid-cols-2 gap-3">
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


          </section>
          {!nothing && (
            <section className="space-y-1">
              <div className="text-sm font-medium">The voucher</div>
              {error ? <p className="rounded-md border border-destructive/40 bg-destructive/5 p-2 text-sm text-destructive">{error}</p> : !preview ? <TableSkeleton columns={3} /> : <VoucherPreview lines={preview.lines} />}
            </section>
          )}

          {preview && (
            <div className="grid grid-cols-2 gap-x-6 gap-y-1 rounded-lg bg-muted/40 p-3 text-sm ">
              <span className="text-muted-foreground">Settled</span><span className="tabular-nums text-right">{formatPKR(preview.settled)}</span>
              <span className="text-muted-foreground">From advances</span><span className="tabular-nums text-right">{formatPKR(preview.advance_adjusted)}</span>
              <span className="text-muted-foreground">Adjustments</span><span className="tabular-nums text-right">{formatPKR(preview.add - preview.reduce)}</span>
              <span className="font-medium">To pay out</span><span className="money font-semibold tabular-nums text-right">{formatPKR(Math.max(preview.amount, 0))}</span>
            </div>
          )}

          <div className="flex flex-wrap items-center justify-end gap-2">
            {problem && !error && !nothing && <span className="mr-auto text-sm text-destructive">{problem}</span>}
            <Button variant="outline" onClick={() => navigate(`/supplier-balances/${supplierId}`)}>Cancel</Button>
            <Button disabled={busy || !!problem || !preview} onClick={() => void save()}>{busy ? 'Posting…' : 'Post payment'}</Button>
          </div>
        </aside>
      </div>
    </div>
  );
}
