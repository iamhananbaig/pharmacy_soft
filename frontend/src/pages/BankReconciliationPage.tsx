import { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router';
import { ArrowCounterClockwise, CheckCircle, Printer } from '@phosphor-icons/react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { DateInput } from '@/components/DateInput';
import { FormField } from '@/components/FormField';
import { useAccounts } from '@/components/accounts/AccountsBits';
import { VoucherView } from '@/components/accounts/VoucherView';
import { cn } from '@/lib/utils';
import { todayISO } from '@/types/accounts';

interface Line {
  id: number; date: string; cleared_on: string | null; entry: { id: number; number: string; type: string };
  memo: string | null; payee: string | null; reference: string | null; debit: number; credit: number;
}
interface Recon {
  account: { id: number; code: string; name: string };
  as_of: string; book_balance: number; cleared_balance: number; deposits_in_transit: number; payments_not_presented: number;
  open: Line[]; cleared: Line[]; cleared_from: string;
}

const esc = (s: string) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]!));

/**
 * Simple bank reconciliation: pick the bank account and the statement date, tick the entries that show on the
 * statement and the date they cleared. Book balance ± what is not in the bank yet = the statement balance.
 */
export function BankReconciliationPage() {
  const { hasPermission, user } = useAuth();
  const canPost = hasPermission('accounts:post');
  const navigate = useNavigate();
  const { accounts } = useAccounts();
  const banks = useMemo(() => (accounts ?? []).filter((a) => !a.is_group && a.is_active && (a.kind === 'bank' || a.kind === 'wallet')), [accounts]);
  const [accountId, setAccountId] = useState<number | null>(null);
  const [asOf, setAsOf] = useState(todayISO());
  const [statement, setStatement] = useState('');
  const [data, setData] = useState<Recon | null>(null);
  const [ticked, setTicked] = useState<Set<number>>(new Set());
  const [clearedOn, setClearedOn] = useState(todayISO());
  const [busy, setBusy] = useState(false);
  const [voucher, setVoucher] = useState<number | null>(null);

  useEffect(() => { if (!accountId && banks.length) setAccountId(banks[0].id); }, [banks, accountId]);

  const load = useCallback(async () => {
    if (!accountId) return;
    try {
      setData((await api.get<Recon>(`/accounts/${accountId}/reconciliation`, { params: { as_of: asOf } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the bank entries');
    }
  }, [accountId, asOf]);
  useEffect(() => { setData(null); setTicked(new Set()); load(); }, [load]);
  useEffect(() => { setClearedOn(asOf); }, [asOf]);

  const tickedLines = (data?.open ?? []).filter((l) => ticked.has(l.id));
  const tickedNet = tickedLines.reduce((s, l) => s + l.debit - l.credit, 0);
  // Ticked entries count only if they clear by the statement date — cleared later, they aren't on this statement.
  const tickedCounts = clearedOn <= asOf;
  const clearedNow = (data?.cleared_balance ?? 0) + (tickedCounts ? tickedNet : 0);
  const statementPaisa = statement.trim() === '' ? null : toPaisa(statement);
  const diff = statementPaisa === null ? null : statementPaisa - clearedNow;
  const tooEarly = tickedLines.some((l) => l.date > clearedOn);

  const toggle = (id: number) => setTicked((t) => { const n = new Set(t); if (n.has(id)) n.delete(id); else n.add(id); return n; });
  const allTicked = !!data?.open.length && data.open.every((l) => ticked.has(l.id));

  const mark = async (ids: number[], on: string | null) => {
    if (!accountId || !ids.length) return;
    setBusy(true);
    try {
      await api.put(`/accounts/${accountId}/reconciliation`, { line_ids: ids, cleared_on: on });
      showToast(on ? `${ids.length} entr${ids.length === 1 ? 'y' : 'ies'} cleared on ${formatDate(on)}` : 'Marked as not cleared', 'success');
      setTicked(new Set());
      await load();
    } catch (err) {
      showErrorToast(err, 'Could not save');
    } finally {
      setBusy(false);
    }
  };

  /** The reconciliation statement on A4, for the file. */
  const print = () => {
    if (!data) return;
    const w = window.open('', '_blank', 'width=900,height=1000');
    if (!w) { showToast('Allow pop-ups to print', 'error'); return; }
    const rs = (p: number) => (p / 100).toLocaleString('en-PK', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const rows = (ls: Line[], side: 'debit' | 'credit') => ls.filter((l) => l[side] > 0).map((l) =>
      `<tr><td>${formatDate(l.date)}</td><td>${esc(l.entry.number)}</td><td>${esc([l.payee, l.memo].filter(Boolean).join(' — '))}</td><td>${esc(l.reference ?? '')}</td><td class="n">${rs(l[side])}</td></tr>`).join('');
    const expected = data.book_balance - data.deposits_in_transit + data.payments_not_presented;
    w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>Bank reconciliation ${esc(data.account.name)} ${data.as_of}</title><style>
      @page { size: A4; margin: 14mm; } body { font: 12px/1.45 system-ui, sans-serif; color: #111; margin: 0; }
      h1 { font-size: 16px; margin: 0 0 2px; } .sub { color: #555; } h2 { font-size: 13px; margin: 16px 0 4px; }
      table { width: 100%; border-collapse: collapse; } th, td { border: 1px solid #999; padding: 4px 6px; text-align: left; vertical-align: top; }
      th { background: #f0f0f0; } td.n { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; width: 120px; }
      .sum td { border: none; border-bottom: 1px solid #ddd; } .sum tr.t td { font-weight: 700; border-bottom: 2px solid #111; }
      .signs { display: grid; grid-template-columns: repeat(3, 1fr); gap: 24px; margin-top: 56px; } .signs div { border-top: 1px solid #111; padding-top: 4px; text-align: center; }
    </style></head><body>
      <h1>${esc(user?.shop_name?.trim() || 'Pharmacy')} — Bank reconciliation statement</h1>
      <div class="sub">${esc(data.account.code)} ${esc(data.account.name)} · as on ${formatDate(data.as_of)}</div>
      <h2>Summary</h2>
      <table class="sum">
        <tr><td>Balance as per books</td><td class="n">${rs(data.book_balance)}</td></tr>
        <tr><td>Less: deposits not yet credited by the bank</td><td class="n">(${rs(data.deposits_in_transit)})</td></tr>
        <tr><td>Add: payments / cheques not yet presented</td><td class="n">${rs(data.payments_not_presented)}</td></tr>
        <tr class="t"><td>Balance as per bank statement (worked out)</td><td class="n">${rs(expected)}</td></tr>
        ${statementPaisa !== null ? `<tr><td>Balance as per bank statement (actual)</td><td class="n">${rs(statementPaisa)}</td></tr><tr class="t"><td>Difference</td><td class="n">${rs(statementPaisa - expected)}</td></tr>` : ''}
      </table>
      <h2>Deposits not yet credited</h2>
      <table><tr><th>Date</th><th>Voucher</th><th>Particulars</th><th>Ref</th><th>Amount</th></tr>${rows(data.open, 'debit') || '<tr><td colspan="5">None</td></tr>'}</table>
      <h2>Payments / cheques not yet presented</h2>
      <table><tr><th>Date</th><th>Voucher</th><th>Particulars</th><th>Ref</th><th>Amount</th></tr>${rows(data.open, 'credit') || '<tr><td colspan="5">None</td></tr>'}</table>
      <div class="signs"><div>Prepared by<br><small>${esc(user?.name ?? '')}</small></div><div>Checked by</div><div>Approved by</div></div>
      <script>window.onload = () => { window.print(); };</script></body></html>`);
    w.document.close();
  };

  const amountCells = (l: Line) => <>
    <TableCell className="text-right tabular-nums money text-emerald-700 dark:text-emerald-400">{l.debit ? formatPKR(l.debit) : ''}</TableCell>
    <TableCell className="text-right tabular-nums money">{l.credit ? formatPKR(l.credit) : ''}</TableCell>
  </>;
  const particulars = (l: Line) => (
    <TableCell className="max-w-96">
      <div className="truncate">{l.payee ?? l.memo}</div>
      {l.payee && l.memo && <div className="truncate text-xs text-muted-foreground">{l.memo}</div>}
    </TableCell>
  );

  return (
    <div className="flex flex-col gap-4 p-3 sm:p-6">
      <PageHeader title="Bank reconciliation" description="Tick the entries that show on the bank statement and the date they cleared."
        action={data && <Button variant="outline" onClick={print}><Printer className="size-4 sm:mr-1" /><span className="hidden sm:inline">Print statement</span></Button>} />

      {accounts && !banks.length ? (
        <EmptyState title="No bank accounts" description="Add a bank or wallet account in the Chart of accounts first."
          action={<Button variant="outline" onClick={() => navigate('/accounts')}>Chart of accounts</Button>} />
      ) : (
        <>
          <div className="flex flex-wrap items-end gap-3">
            <FormField label="Bank account">
              <NativeSelect className="min-w-64" value={accountId ?? ''} onChange={(e) => setAccountId(Number(e.target.value))} aria-label="Bank account">
                {banks.map((a) => <NativeSelectOption key={a.id} value={a.id}>{a.code} {a.name}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            <FormField label="Statement date"><DateInput value={asOf} onChange={(e) => setAsOf(e.target.value || todayISO())} max={todayISO()} /></FormField>
            <FormField label="Statement balance (Rs)" hint="Optional — to see the difference">
              <Input className="w-44" inputMode="decimal" value={statement} onChange={(e) => setStatement(e.target.value.replace(/[^0-9.-]/g, ''))} placeholder="0.00" />
            </FormField>
          </div>

          {data && (
            <div className="grid grid-cols-2 gap-2 lg:grid-cols-5">
              {[
                ['Balance as per books', data.book_balance, ''],
                ['Deposits not in the bank yet', data.deposits_in_transit, ''],
                ['Payments not presented yet', data.payments_not_presented, ''],
                ['Cleared balance' + (ticked.size && tickedCounts ? ' (with ticked)' : ''), clearedNow, ''],
                ['Difference with statement', diff, diff === null ? '' : diff === 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-destructive'],
              ].map(([label, value, tone]) => (
                <div key={label as string} className="rounded-xl border bg-card p-3">
                  <div className="text-xs text-muted-foreground">{label}</div>
                  <div className={cn('text-lg font-semibold tabular-nums money', tone as string)}>{value === null ? '—' : formatPKR(value as number)}</div>
                </div>
              ))}
            </div>
          )}

          <section className="space-y-2">
            <h2 className="text-sm font-semibold">Not cleared by {formatDate(asOf)} {data && <span className="font-normal text-muted-foreground">({data.open.length})</span>}</h2>
            {!data ? <TableSkeleton rows={6} columns={6} /> : !data.open.length ? (
              <EmptyState title="Everything has cleared" description="Every entry up to this date is on the statement." />
            ) : (
              <Table>
                <TableHeader><TableRow>
                  {canPost && <TableHead className="w-10"><input type="checkbox" className="size-4" aria-label="Tick all" checked={allTicked}
                    onChange={() => setTicked(allTicked ? new Set() : new Set(data.open.map((l) => l.id)))} /></TableHead>}
                  <TableHead>Date</TableHead><TableHead>Voucher</TableHead><TableHead>Particulars</TableHead><TableHead>Ref / cheque</TableHead>
                  <TableHead className="text-right">Money in</TableHead><TableHead className="text-right">Money out</TableHead>
                </TableRow></TableHeader>
                <TableBody>
                  {data.open.map((l) => (
                    <TableRow key={l.id} className={cn(canPost && 'cursor-pointer', ticked.has(l.id) && 'bg-primary/5')} onClick={() => canPost && toggle(l.id)}>
                      {canPost && <TableCell><input type="checkbox" className="size-4" checked={ticked.has(l.id)} onChange={() => toggle(l.id)} onClick={(e) => e.stopPropagation()} aria-label={`Tick ${l.entry.number}`} /></TableCell>}
                      <TableCell className="whitespace-nowrap">{formatDate(l.date)}</TableCell>
                      <TableCell><button className="font-mono text-xs hover:underline" onClick={(e) => { e.stopPropagation(); setVoucher(l.entry.id); }}>{l.entry.number}</button></TableCell>
                      {particulars(l)}
                      <TableCell className="text-xs">{l.reference}</TableCell>
                      {amountCells(l)}
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            )}
            {canPost && ticked.size > 0 && (
              <div className="sticky bottom-0 flex flex-wrap items-center gap-3 rounded-xl border bg-background p-3 shadow-sm">
                <span className="text-sm">{ticked.size} ticked · net <b className="tabular-nums money">{formatPKR(tickedNet)}</b></span>
                <span className="ml-auto text-sm">Cleared on</span>
                <div className="w-44"><DateInput value={clearedOn} onChange={(e) => setClearedOn(e.target.value || asOf)} max={todayISO()} /></div>
                <Button disabled={busy || tooEarly} title={tooEarly ? 'A ticked entry is dated after this' : undefined} onClick={() => mark([...ticked], clearedOn)}>
                  <CheckCircle className="size-4 mr-1" />Mark cleared
                </Button>
              </div>
            )}
            {tooEarly && <p className="text-sm text-destructive">The cleared date is before a ticked entry’s date.</p>}
            {ticked.size > 0 && !tickedCounts && <p className="text-sm text-amber-700 dark:text-amber-400">Cleared after the statement date — these won’t count on this statement.</p>}
          </section>

          {data && data.cleared.length > 0 && (
            <section className="space-y-2">
              <h2 className="text-sm font-semibold">Cleared {formatDate(data.cleared_from)} – {formatDate(data.as_of)} <span className="font-normal text-muted-foreground">({data.cleared.length})</span></h2>
              <Table>
                <TableHeader><TableRow>
                  <TableHead>Cleared on</TableHead><TableHead>Date</TableHead><TableHead>Voucher</TableHead><TableHead>Particulars</TableHead><TableHead>Ref / cheque</TableHead>
                  <TableHead className="text-right">Money in</TableHead><TableHead className="text-right">Money out</TableHead>{canPost && <TableHead className="w-10" />}
                </TableRow></TableHeader>
                <TableBody>
                  {data.cleared.map((l) => (
                    <TableRow key={l.id}>
                      <TableCell className="whitespace-nowrap">{formatDate(l.cleared_on!)}</TableCell>
                      <TableCell className="whitespace-nowrap text-muted-foreground">{formatDate(l.date)}</TableCell>
                      <TableCell><button className="font-mono text-xs hover:underline" onClick={() => setVoucher(l.entry.id)}>{l.entry.number}</button></TableCell>
                      {particulars(l)}
                      <TableCell className="text-xs">{l.reference}</TableCell>
                      {amountCells(l)}
                      {canPost && <TableCell><Button size="icon" variant="ghost" disabled={busy} title="Not cleared — put it back" aria-label="Unclear" onClick={() => mark([l.id], null)}><ArrowCounterClockwise className="size-4" /></Button></TableCell>}
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </section>
          )}
        </>
      )}
      <VoucherView id={voucher} onClose={() => setVoucher(null)} onOpen={setVoucher} />
    </div>
  );
}
