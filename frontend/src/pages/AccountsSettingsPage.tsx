import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { PageSpinner } from '@/components/PageSpinner';
import { AccountPicker, useAccounts } from '@/components/accounts/AccountsBits';
import type { AccountsSettings } from '@/types/accounts';
import { DateInput } from '@/components/DateInput';

/** When the books start, and which account each non-cash till payment goes to. */
export function AccountsSettingsPage() {
  const { hasPermission } = useAuth();
  const canManage = hasPermission('accounts:manage');
  const [s, setS] = useState<AccountsSettings | null>(null);
  const [start, setStart] = useState('');
  const [lock, setLock] = useState('');
  const [methods, setMethods] = useState<Record<string, number | null>>({});
  const [fees, setFees] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const { accounts } = useAccounts();

  useEffect(() => {
    api.get<AccountsSettings>('/accounts/settings').then((r) => {
      setS(r.data);
      setStart(r.data.start_date);
      setLock(r.data.locked_through);
      setMethods(r.data.method_accounts);
      setFees(Object.fromEntries(Object.entries(r.data.method_fees ?? {}).map(([k, v]) => [k, String(v)])));
    }).catch((err) => showErrorToast(err, 'Failed to load accounts settings'));
  }, []);

  const save = async (body: object, what: string) => {
    setBusy(true);
    try {
      const r = await api.put<AccountsSettings>('/accounts/settings', body);
      setS(r.data);
      setStart(r.data.start_date);
      setLock(r.data.locked_through);
      setMethods(r.data.method_accounts);
      setFees(Object.fromEntries(Object.entries(r.data.method_fees ?? {}).map(([k, v]) => [k, String(v)])));
      showToast(`${what} saved`, 'success');
    } catch (err) {
      showErrorToast(err, 'Could not save');
    } finally {
      setBusy(false);
    }
  };

  if (!s || !accounts) return <PageSpinner />;
  const monthEnds = Array.from({ length: 18 }, (_, i) => new Date(new Date().getFullYear(), new Date().getMonth() - i, 0).toLocaleDateString('en-CA'))
    .filter((d) => !s.start_date || d >= s.start_date.slice(0, 7));
  // Till takings that aren't cash go to an asset account (a bank, a wallet, card payments to receive) — not a branch's cash or one the app keeps.
  const eligible = (a: { type: string; kind: string; system_key: string | null }) => a.type === 'asset' && a.kind !== 'cash' && !a.system_key;

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6 max-w-3xl">
      <PageHeader title="Accounts settings" description="When the books start, which months are closed, and where till payments other than cash are booked." />

      <section className="space-y-3 rounded-xl border bg-card p-4">
        <h3 className="font-semibold">Books start date</h3>
        <p className="text-sm text-muted-foreground">
          Nothing is posted before this day. On it, post the <b>opening entry</b> (Vouchers → Opening entry): what each account held that morning.
          From then on, payments post by themselves; sales, goods received and stock changes as set below. The financial year runs July to June.
        </p>
        <div className="flex flex-wrap items-end gap-2">
          <FormField label="Start date"><DateInput value={start} onChange={(e) => setStart(e.target.value)} disabled={!canManage} className="w-44" /></FormField>
          {canManage && <Button onClick={() => save({ start_date: start }, 'Start date')} disabled={busy || !start || start === s.start_date}>Save</Button>}
          {s.start_date && <span className="pb-2 text-sm text-muted-foreground">Books start {formatDate(s.start_date)}{s.has_entries && ' · entries already posted: the date can only move earlier'}</span>}
        </div>
      </section>

      <section className="space-y-3 rounded-xl border bg-card p-4">
        <h3 className="font-semibold">Who posts the automatic vouchers</h3>
        <p className="text-sm text-muted-foreground">
          Each branch’s day of sales, voids and refunds (one voucher each), GRNs, purchase returns, stock adjustments and opening stock. Stock changes
          at once either way; the vouchers can wait for the accountant in <Link to="/vouchers-to-post" className="underline">Vouchers to post</Link> (dated
          the document’s own date), or go into the books by themselves.
        </p>
        <div className="flex flex-col gap-2 text-sm">
          {([['review', 'The accountant posts them', 'Each voucher waits until it is checked and posted. A month can’t close while any of its vouchers wait.'],
            ['auto', 'Post them by themselves', 'Documents go into the books as they’re posted; each day’s sales after midnight.']] as const).map(([v, title, hint]) => (
            <label key={v} className="flex cursor-pointer items-start gap-2 rounded-lg border p-3 has-checked:border-primary has-checked:bg-primary/5">
              <input type="radio" name="stock_vouchers" className="mt-1 accent-[var(--primary)]" checked={s.stock_vouchers === v} disabled={!canManage || busy}
                onChange={() => void save({ stock_vouchers: v }, 'Who posts the automatic vouchers')} />
              <span><span className="font-medium">{title}</span><span className="block text-muted-foreground">{hint}</span></span>
            </label>
          ))}
        </div>
      </section>

      <section className="space-y-3 rounded-xl border bg-card p-4">
        <h3 className="font-semibold">Closed months</h3>
        <p className="text-sm text-muted-foreground">
          Once a month’s books are checked, close it: nothing dated in it or before can be posted or reversed — not by hand and not by
          the app (a back-dated supplier payment, for example, is refused). Reopening is possible and is recorded in the activity log.
        </p>
        <div className="flex flex-wrap items-end gap-2">
          <FormField label="Closed up to and including">
            <select className="h-9 w-56 rounded-md border bg-background px-2 text-sm" value={lock} disabled={!canManage} onChange={(e) => setLock(e.target.value)}>
              <option value="">Nothing closed</option>
              {monthEnds.map((d) => <option key={d} value={d}>{formatDate(d)} ({new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })})</option>)}
            </select>
          </FormField>
          {canManage && <Button onClick={() => save({ locked_through: lock || null }, 'Closed months')} disabled={busy || lock === s.locked_through}>Save</Button>}
        </div>
      </section>

      <section className="space-y-3 rounded-xl border bg-card p-4">
        <h3 className="font-semibold">Till payments</h3>
        <p className="text-sm text-muted-foreground">
          Cash goes to each branch’s own cash account and credit sales to Accounts receivable. Pick where the other methods go — e.g. card to
          “Card payments to receive” until the bank pays it, JazzCash to the JazzCash wallet. Add bank accounts in the <Link to="/accounts" className="underline">Chart of accounts</Link>.
          The <b>bank fee %</b> is what the bank or provider keeps of each payment: it is booked to Bank charges with every sale, so the account holds
          exactly what the bank will pay out. Payouts are matched in <Link to="/settlements" className="underline">Card & wallet payouts</Link>.
        </p>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
          {s.methods.map((m) => (
            <FormField key={m.method} label={m.label}>
              <div className="flex gap-2">
                <div className="min-w-0 flex-1">
                  <AccountPicker accounts={accounts} value={methods[m.method] ?? null} filter={eligible} placeholder="Not set"
                    onChange={(id) => setMethods({ ...methods, [m.method]: id })} />
                </div>
                <div className="relative w-24 shrink-0">
                  <Input type="number" min={0} max={20} step="0.01" value={fees[m.method] ?? ''} placeholder="0" disabled={!canManage}
                    onChange={(e) => setFees({ ...fees, [m.method]: e.target.value })} className="pr-7" aria-label={`${m.label} bank fee %`} />
                  <span className="pointer-events-none absolute right-2 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">%</span>
                </div>
              </div>
            </FormField>
          ))}
        </div>
        {canManage && <Button onClick={() => save({ method_accounts: methods, method_fees: Object.fromEntries(Object.entries(fees).map(([k, v]) => [k, v === '' ? null : Number(v)])) }, 'Till payment accounts')} disabled={busy}>Save</Button>}
      </section>
    </div>
  );
}
