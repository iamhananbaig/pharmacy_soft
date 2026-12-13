import { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate, useParams, useSearchParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { PAYMENT_METHODS } from '@/types/purchasing';
import { ENTITY_LABEL, type EntityType } from '@/types/payables';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Checkbox } from '@/components/ui/checkbox';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { VoucherView } from '@/components/accounts/VoucherView';
import { PageHeader } from '@/components/PageHeader';
import { PageSpinner } from '@/components/PageSpinner';
import { EmptyState } from '@/components/EmptyState';
import { FormField } from '@/components/FormField';
import { DateInput } from '@/components/DateInput';
import { TableSkeleton } from '@/components/TableSkeleton';
import { PaymentAccountFields } from '@/components/accounts/PaymentAccountFields';
import { AdjustmentRows, VoucherPreview, adjustmentsBody, missingFiler, sendable, filerBody, type AdjustmentResult, type AdjustmentRow, type FilerChoice, type BaseChoice } from '@/components/payables/AdjustmentRows';
import { ArrowLeft } from '@phosphor-icons/react';

const today = () => new Date().toLocaleDateString('en-CA');

interface Payee { id: number; name: string; ntn: string | null; cnic: string | null; entity_type: EntityType | null }
interface Bill { id: number; number: string; bill_no: string | null; bill_date: string; account: { name: string }; amount: number; advance_tax: number; total: number; paid: number; due: number; notes: string | null }
interface Preview {
  settled: number; tax_withheld: number; reduce: number; add: number; amount: number;
  adjustments: AdjustmentResult[]; lines: { account_id: number | null; account: string; memo: string | null; debit: number; credit: number }[];
}

/**
 * Paying a payee's recorded expenses, a page of its own (like paying a supplier): their unpaid expenses
 * (part-payment allowed), adjustments (tax withheld at a picked rate and filer / non-filer, discount, advance
 * tax, other); on the right the payment details and the voucher the server builds as you go.
 * `?pick=12:150000,13` preselects expenses (amount in paisa; none = what is due).
 */
export function PayExpensesPage() {
  const { id } = useParams();
  const payeeId = Number(id);
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const { branch } = useAuth();
  const [payee, setPayee] = useState<Payee | null>(null);
  const [bills, setBills] = useState<Bill[] | null>(null);
  const [pay, setPay] = useState<Record<number, string>>({});
  const [rows, setRows] = useState<AdjustmentRow[]>([]);
  const [filer, setFiler] = useState<FilerChoice>('');
  const [base, setBase] = useState<BaseChoice>('paid');
  const [f, setF] = useState({ date: today(), method: 'bank', account_id: null as number | null, drawer_user_id: null as number | null, reference: '', notes: '' });
  const [preview, setPreview] = useState<Preview | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const setDrawer = useCallback((x: number | null) => setF((v) => ({ ...v, drawer_user_id: x })), []);
  const back = () => navigate('/expenses');

  useEffect(() => {
    api.get<Payee[]>('/payees', { params: { all: 1 } }).then((r) => setPayee(r.data.find((p) => p.id === payeeId) ?? null)).catch(() => {});
    api.get<Paginated<Bill>>('/expense-bills', { params: { status: 'open', payee_id: payeeId } }).then((r) => {
      setBills(r.data.data);
      const pick: Record<number, string> = {};
      for (const part of (params.get('pick') ?? '').split(',').filter(Boolean)) {
        const [billId, amount] = part.split(':').map(Number);
        const b = r.data.data.find((x) => x.id === billId);
        if (b) pick[b.id] = String((amount || b.due) / 100);
      }
      setPay(pick);
    }).catch((e) => showErrorToast(e, 'Could not load the expenses'));
  }, [payeeId, params]);

  const rs = (v: string | undefined) => (v && Number(v) > 0 ? toPaisa(v) : 0);
  const picked = (bills ?? []).filter((b) => rs(pay[b.id]) > 0);
  const items = picked.map((b) => ({ key: String(b.id), label: b.bill_no ? `Bill ${b.bill_no}` : b.number }));
  const body = useMemo(() => ({
    payee_id: payeeId, payment_date: f.date, method: f.method, account_id: f.method === 'cash' ? null : f.account_id, drawer_user_id: f.method === 'cash' ? f.drawer_user_id : null,
    reference: f.reference.trim() || null, notes: f.notes.trim() || null,
    bills: (bills ?? []).filter((b) => rs(pay[b.id]) > 0).map((b) => ({ id: b.id, amount: rs(pay[b.id]) })),
    adjustments: adjustmentsBody(sendable(rows, filer), (bills ?? []).filter((b) => rs(pay[b.id]) > 0).map((b) => String(b.id))),
    filer: filerBody(filer), base_on: base,
  }), [payeeId, f, bills, pay, rows, filer, base]);
  const nothing = body.bills.length === 0;

  useEffect(() => {
    if (nothing) { setPreview(null); setError(null); return; }
    const t = setTimeout(() => {
      api.post<Preview>('/expense-payments/preview', body).then((r) => { setPreview(r.data); setError(null); })
        .catch((e) => { setPreview(null); setError(e?.response?.data?.message ?? 'Could not build the voucher'); });
    }, 300);
    return () => clearTimeout(t);
  }, [body, nothing]);

  const problem = nothing ? 'Pick the expenses to pay' : error ?? (preview && preview.amount < 0 ? 'The adjustments come to more than is being paid'
    : preview && preview.amount > 0 && f.method !== 'cash' && !f.account_id ? 'Pick the account it is paid from'
    : rows.some((r) => r.type === 'other' && r.reason.trim().length < 3) ? 'Give the reason for the other adjustment'
    : missingFiler(rows, filer) ? 'Choose filer or non-filer, and the rate and items of each adjustment' : null);

  const [posted, setPosted] = useState<number | null>(null);
  const save = async () => {
    setBusy(true);
    try {
      const r = await api.post<{ id: number; number: string; amount: number }>('/expense-payments', body);
      showToast(`Paid ${r.data.number} — ${formatPKR(r.data.amount)} out`, 'success');
      // Show its voucher so it can be printed for the file; closing goes back.
      const v = await api.get<{ id: number }>('/journal/for-source', { params: { type: 'ExpensePayment', id: r.data.id } }).catch(() => null);
      if (v) setPosted(v.data.id); else back();
    } catch (err) {
      showErrorToast(err, 'Could not pay');
    } finally {
      setBusy(false);
    }
  };

  if (!bills) return <PageSpinner />;
  const owed = bills.reduce((s, b) => s + b.due, 0);

  return (
    <div className="flex flex-col gap-4 p-3 sm:p-6">
      <VoucherView id={posted} onClose={() => { setPosted(null); back(); }} />
      <PageHeader title={`Pay ${payee?.name ?? 'expenses'}`}
        description={`Owed ${formatPKR(owed)}${payee?.entity_type ? ` · ${ENTITY_LABEL[payee.entity_type]}` : ''}${payee?.ntn ? ` · NTN ${payee.ntn}` : payee?.cnic ? ` · CNIC ${payee.cnic}` : ''}`}
        action={<Button variant="outline" onClick={back}><ArrowLeft className="size-4 sm:mr-1" /><span className="hidden sm:inline">Back to expenses</span></Button>} />

      <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_28rem]">
        <div className="space-y-4">
          <section className="space-y-1">
            <div className="flex items-center gap-2">
              <span className="flex-1 text-sm font-medium">Expenses to pay</span>
              {bills.length > 1 && <>
                <Button type="button" variant="ghost" size="sm" onClick={() => setPay(Object.fromEntries(bills.map((b) => [b.id, String(b.due / 100)])))}>Select all</Button>
                <Button type="button" variant="ghost" size="sm" onClick={() => setPay({})}>Deselect all</Button>
              </>}
            </div>
            {bills.length === 0 && <EmptyState title="Nothing owed" description="This payee has no unpaid expenses here" />}
            {bills.map((b) => (
              <div key={b.id} className="flex flex-wrap items-center gap-2 rounded-md border px-3 py-2 text-sm">
                <Checkbox checked={rs(pay[b.id]) > 0} onCheckedChange={(c) => setPay({ ...pay, [b.id]: c ? String(b.due / 100) : '' })} aria-label={`Pay ${b.number}`} />
                <span className="min-w-48 flex-1">{b.account.name}{b.notes && ` — ${b.notes}`}
                  <span className="block text-xs text-muted-foreground">{b.number}{b.bill_no && ` · bill ${b.bill_no}`} · {formatDate(b.bill_date)}{b.advance_tax ? ` · incl. advance tax ${formatPKR(b.advance_tax)}` : ''}{b.paid ? ` · paid ${formatPKR(b.paid)} of ${formatPKR(b.total)}` : ''}</span></span>
                <span className="money tabular-nums">{formatPKR(b.due)}</span>
                <Input className="w-32 text-right" inputMode="decimal" placeholder="Pay" value={pay[b.id] ?? ''} onChange={(e) => setPay({ ...pay, [b.id]: e.target.value })} aria-label={`Amount for ${b.number}`} />
              </div>
            ))}
          </section>
          {!nothing && <AdjustmentRows date={f.date} items={items} rows={rows} onChange={setRows} results={preview?.adjustments ?? null} ratesQuery={{ payee_id: payeeId }} filer={filer} onFiler={setFiler} base={base} onBase={setBase} />}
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
              onAccount={(x) => setF((v) => ({ ...v, account_id: x }))} onDrawer={setDrawer} />
          </section>
          {!nothing && (
            <section className="space-y-1">
              <div className="text-sm font-medium">The voucher</div>
              {error ? <p className="rounded-md border border-destructive/40 bg-destructive/5 p-2 text-sm text-destructive">{error}</p> : !preview ? <TableSkeleton columns={3} /> : <VoucherPreview lines={preview.lines} />}
            </section>
          )}
          {preview && (
            <div className="grid grid-cols-2 gap-x-6 gap-y-1 rounded-lg bg-muted/40 p-3 text-sm">
              <span className="text-muted-foreground">Settled</span><span className="text-right tabular-nums">{formatPKR(preview.settled)}</span>
              <span className="text-muted-foreground">Adjustments</span><span className="text-right tabular-nums">{formatPKR(preview.add - preview.reduce)}</span>
              <span className="font-medium">To pay out</span><span className="money text-right font-semibold tabular-nums">{formatPKR(Math.max(preview.amount, 0))}</span>
            </div>
          )}
          <div className="flex flex-wrap items-center justify-end gap-2">
            {problem && !error && !nothing && <span className="mr-auto text-sm text-destructive">{problem}</span>}
            <Button variant="outline" onClick={back}>Cancel</Button>
            <Button disabled={busy || !!problem || !preview} onClick={() => void save()}>{busy ? 'Posting…' : 'Post payment'}</Button>
          </div>
        </aside>
      </div>
    </div>
  );
}
