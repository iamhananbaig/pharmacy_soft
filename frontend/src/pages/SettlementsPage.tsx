import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { promptDialog } from '@/components/ConfirmHost';
import { AccountPicker, BranchSelect, useAccounts } from '@/components/accounts/AccountsBits';
import { cn } from '@/lib/utils';
import { todayISO } from '@/types/accounts';
import { DateInput } from '@/components/DateInput';

interface Method { method: string; label: string; account: { id: number; code: string; name: string }; fee_percent: number }
interface Day { branch_id: number; branch: { id: number; code: string; name: string }; date: string; takings: number; refunds: number; settled: number; open: number; age_days: number }
interface OpenData { methods: Method[]; method: string | null; days: Day[]; total_open: number }
interface Payout {
  id: number; number: string; label: string; settlement_date: string; received: number; written_off: number;
  bank_account: { code: string; name: string }; reference: string | null; days: { branch: { code: string }; date: string; amount: number }[];
  reversed_at: string | null; created_by: string | null; journal_entry_id: number | null;
}

const key = (d: { branch_id: number; date: string }) => `${d.branch_id}|${d.date}`;

/**
 * Card and wallet takings the bank still owes (net of its fee), per branch and day, and the payouts
 * that settle them: a payout may cover several days (clubbed after holidays) and may come short —
 * the rest stays open on the latest day ticked, or is written off to Bank charges.
 */
export function SettlementsPage() {
  const { hasPermission } = useAuth();
  const canPost = hasPermission('accounts:post');
  const [method, setMethod] = useState<string | null>(null);
  const [branchId, setBranchId] = useState<number | null>(null);
  const [data, setData] = useState<OpenData | null>(null);
  const [payouts, setPayouts] = useState<Paginated<Payout> | null>(null);
  const [ticked, setTicked] = useState<Set<string>>(new Set());
  const [f, setF] = useState({ date: todayISO(), bank: null as number | null, received: '', writeOff: '', reference: '' });
  const [busy, setBusy] = useState(false);
  const { accounts } = useAccounts();

  const load = useCallback(async () => {
    try {
      const r = await api.get<OpenData>('/settlements/open', { params: { method: method ?? undefined, branch_id: branchId ?? undefined } });
      setData(r.data);
      if (!method && r.data.method) setMethod(r.data.method);
      const p = await api.get<Paginated<Payout>>('/settlements', { params: { method: r.data.method ?? undefined, branch_id: branchId ?? undefined } });
      setPayouts(p.data);
    } catch (err) {
      showErrorToast(err, 'Failed to load settlements');
    }
  }, [method, branchId]);
  useEffect(() => { load(); }, [load]);
  useEffect(() => { setTicked(new Set()); }, [method, branchId]);

  const current = data?.methods.find((m) => m.method === data.method);
  const chosen = useMemo(() => (data?.days ?? []).filter((d) => ticked.has(key(d))), [data, ticked]);
  const tickedTotal = chosen.reduce((s, d) => s + d.open, 0);
  const received = toPaisa(f.received || 0);
  const writeOff = toPaisa(f.writeOff || 0);
  const short = tickedTotal - received;              // + = less came in than the ticked days
  const stillToCome = short - writeOff;               // stays open
  const latest = chosen.length ? chosen[chosen.length - 1] : null;

  /** Each ticked day in full, except what is still to come — left open on the latest days ticked. */
  const allocation = () => {
    let left = stillToCome;
    const out = chosen.map((d) => ({ branch_id: d.branch_id, date: d.date, amount: d.open }));
    for (let i = out.length - 1; i >= 0 && left > 0; i--) {
      const keep = Math.min(left, out[i].amount);
      out[i].amount -= keep;
      left -= keep;
    }
    return out.filter((d) => d.amount > 0);
  };

  const problem = !chosen.length ? 'Tick the days this payout covers.'
    : !f.bank ? 'Pick the bank account the money arrived in.'
    : !(received > 0 || writeOff > 0) ? 'Type the amount received.'
    : short < 0 ? `Received ${formatPKR(-short)} more than the ticked days — tick more days.`
    : writeOff > short ? 'The write-off is more than the shortfall.'
    : null;

  const save = async () => {
    if (problem || !data?.method) return;
    setBusy(true);
    try {
      const r = await api.post<Payout>('/settlements', {
        method: data.method, bank_account_id: f.bank, settlement_date: f.date, received, written_off: writeOff,
        reference: f.reference.trim() || null, days: allocation(),
      });
      showToast(`Payout ${r.data.number} recorded${stillToCome > 0 ? ` — ${formatPKR(stillToCome)} still to come` : ''}`, 'success');
      setTicked(new Set());
      setF({ ...f, received: '', writeOff: '', reference: '' });
      load();
    } catch (err) {
      showErrorToast(err, 'Could not record the payout');
    } finally {
      setBusy(false);
    }
  };

  const reverse = async (p: Payout) => {
    const reason = (await promptDialog(`Reverse payout ${p.number}? The days it covered become open again.\n\nReason:`, { minLength: 3 }))?.trim();
    if (!reason) return;
    try {
      await api.post(`/settlements/${p.id}/reverse`, { reason });
      showToast(`${p.number} reversed`, 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Could not reverse');
    }
  };

  const toggle = (d: Day) => setTicked((s) => { const n = new Set(s); if (n.has(key(d))) n.delete(key(d)); else n.add(key(d)); return n; });
  const allTicked = !!data?.days.length && data.days.every((d) => ticked.has(key(d)));

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Card & wallet payouts" description="What the bank still owes for card and wallet takings, after its fee — and the payouts that settle it, one day or several at a time." />

      {data && data.methods.length === 0 ? (
        <EmptyState title="No card or wallet methods to settle" description="In Accounts settings, send card / wallet takings to an account such as “Card payments to receive” and set the bank’s fee %." />
      ) : (
        <>
          <div className="flex flex-wrap items-center gap-2">
            <div className="inline-flex rounded-lg border p-0.5">
              {data?.methods.map((m) => (
                <button key={m.method} type="button" onClick={() => setMethod(m.method)}
                  className={cn('rounded-md px-3 py-1.5 text-sm', data.method === m.method ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted')}>{m.label}</button>
              ))}
            </div>
            <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
            {current && <span className="text-sm text-muted-foreground">Goes to {current.account.code} {current.account.name} · bank fee {current.fee_percent}% (set in <Link to="/accounts-settings" className="underline">Accounts settings</Link>)</span>}
          </div>

          <div className="grid gap-4 lg:grid-cols-[1fr_22rem]">
            <section className="space-y-2">
              <div className="flex items-baseline justify-between">
                <h3 className="font-medium">Still owed by the bank</h3>
                {data && <span className="text-sm">Total open <b className="tabular-nums">{formatPKR(data.total_open)}</b></span>}
              </div>
              {!data ? <TableSkeleton columns={6} /> : data.days.length === 0 ? <EmptyState title="Nothing open" description="Every day’s takings have been paid out" /> : (
                <div className="overflow-x-auto rounded-xl border">
                  <Table>
                    <TableHeader><TableRow>
                      {canPost && <TableHead className="w-10"><input type="checkbox" className="size-4" checked={allTicked} aria-label="Tick all"
                        onChange={(e) => setTicked(e.target.checked ? new Set(data.days.map(key)) : new Set())} /></TableHead>}
                      <TableHead>Day</TableHead><TableHead>Branch</TableHead><TableHead className="text-right">Takings less fee</TableHead>
                      <TableHead className="text-right">Refunds</TableHead><TableHead className="text-right">Paid already</TableHead><TableHead className="text-right">Open</TableHead>
                    </TableRow></TableHeader>
                    <TableBody>
                      {data.days.map((d) => (
                        <TableRow key={key(d)} className={cn(canPost && 'cursor-pointer', ticked.has(key(d)) && 'bg-primary/5')} onClick={() => canPost && toggle(d)}>
                          {canPost && <TableCell><input type="checkbox" className="size-4" checked={ticked.has(key(d))} onChange={() => toggle(d)} onClick={(e) => e.stopPropagation()} aria-label={`Tick ${d.date}`} /></TableCell>}
                          <TableCell className="whitespace-nowrap">{formatDate(d.date)} {d.age_days > 7 && <Badge variant="destructive" className="ml-1">{d.age_days} days</Badge>}</TableCell>
                          <TableCell>{d.branch.code}</TableCell>
                          <TableCell className="text-right tabular-nums money">{formatPKR(d.takings)}</TableCell>
                          <TableCell className="text-right tabular-nums text-muted-foreground">{d.refunds ? formatPKR(-d.refunds) : ''}</TableCell>
                          <TableCell className="text-right tabular-nums text-muted-foreground">{d.settled ? formatPKR(d.settled) : ''}</TableCell>
                          <TableCell className="text-right tabular-nums font-medium money">{formatPKR(d.open)}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              )}
            </section>

            {canPost && current && (
              <section className="h-fit space-y-3 rounded-xl border bg-card p-3">
                <h3 className="font-medium">Record a payout</h3>
                <div className="grid grid-cols-2 gap-2">
                  <FormField label="Date"><DateInput value={f.date} max={todayISO()} onChange={(e) => setF({ ...f, date: e.target.value })} /></FormField>
                  <FormField label="Received (Rs)"><Input type="number" min={0} step="0.01" value={f.received} onChange={(e) => setF({ ...f, received: e.target.value })} /></FormField>
                </div>
                <FormField label="Arrived in">
                  {accounts && <AccountPicker accounts={accounts} value={f.bank} onChange={(id) => setF({ ...f, bank: id })} placeholder="Bank account…"
                    filter={(a) => (a.kind === 'bank' || a.kind === 'wallet') && a.id !== current.account.id} />}
                </FormField>
                <FormField label="Bank reference"><Input value={f.reference} onChange={(e) => setF({ ...f, reference: e.target.value })} maxLength={60} /></FormField>

                <div className="space-y-1 rounded-lg bg-muted/40 p-2 text-sm">
                  <div className="flex justify-between"><span>Ticked ({chosen.length} day{chosen.length === 1 ? '' : 's'})</span><span className="tabular-nums">{formatPKR(tickedTotal)}</span></div>
                  <div className="flex justify-between"><span>Received</span><span className="tabular-nums">{formatPKR(received)}</span></div>
                  {short > 0 && (
                    <>
                      <div className="flex justify-between font-medium text-amber-600"><span>Short</span><span className="tabular-nums">{formatPKR(short)}</span></div>
                      <FormField label="Write off as bank charges (Rs)" hint="The rest stays open — still to come.">
                        <Input type="number" min={0} step="0.01" value={f.writeOff} onChange={(e) => setF({ ...f, writeOff: e.target.value })} />
                      </FormField>
                      {stillToCome > 0 && latest && <div className="flex justify-between"><span>Still to come (open on {formatDate(latest.date)})</span><span className="tabular-nums">{formatPKR(stillToCome)}</span></div>}
                    </>
                  )}
                </div>
                {problem && chosen.length > 0 && <p className="text-xs text-destructive">{problem}</p>}
                <Button className="w-full bg-accent hover:bg-accent/90 text-accent-foreground" disabled={busy || !!problem} onClick={save}>Record payout</Button>
              </section>
            )}
          </div>

          <section className="space-y-2">
            <h3 className="font-medium">Payouts</h3>
            {!payouts ? <TableSkeleton columns={5} /> : payouts.data.length === 0 ? <p className="text-sm text-muted-foreground">None yet.</p> : (
              <div className="overflow-x-auto rounded-xl border">
                <Table>
                  <TableHeader><TableRow>
                    <TableHead>Date</TableHead><TableHead>Payout</TableHead><TableHead>Covers</TableHead><TableHead>Into</TableHead>
                    <TableHead className="text-right">Received</TableHead><TableHead className="text-right">Written off</TableHead>{canPost && <TableHead className="w-24" />}
                  </TableRow></TableHeader>
                  <TableBody>
                    {payouts.data.map((p) => (
                      <TableRow key={p.id} className={cn(p.reversed_at && 'opacity-50')}>
                        <TableCell className="whitespace-nowrap">{formatDate(p.settlement_date)}</TableCell>
                        <TableCell className="whitespace-nowrap">
                          <Link to={`/vouchers?entry=${p.journal_entry_id}`} className="font-mono text-xs hover:underline">{p.number}</Link>
                          {p.reversed_at && <Badge variant="outline" className="ml-1">Reversed</Badge>}
                          {p.reference && <div className="text-xs text-muted-foreground">{p.reference}</div>}
                        </TableCell>
                        <TableCell className="text-xs">{p.days.map((d) => `${formatDate(d.date)} ${d.branch.code}`).join(', ')}</TableCell>
                        <TableCell className="text-sm">{p.bank_account.name}</TableCell>
                        <TableCell className="text-right tabular-nums money">{formatPKR(p.received)}</TableCell>
                        <TableCell className="text-right tabular-nums money">{p.written_off ? formatPKR(p.written_off) : ''}</TableCell>
                        {canPost && <TableCell>{!p.reversed_at && <Button variant="ghost" size="sm" onClick={() => reverse(p)}>Reverse</Button>}</TableCell>}
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </div>
            )}
          </section>
        </>
      )}
    </div>
  );
}
