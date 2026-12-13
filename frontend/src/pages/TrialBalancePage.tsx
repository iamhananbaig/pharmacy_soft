import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { showErrorToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import { Badge } from '@/components/ui/badge';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { ExportMenu } from '@/components/ExportMenu';
import { BranchSelect } from '@/components/accounts/AccountsBits';
import { todayISO, TYPE_LABEL, type Account } from '@/types/accounts';
import { DateInput } from '@/components/DateInput';

interface Row { account: Account; debit: number; credit: number }
interface TB { to: string; rows: Row[]; total_debit: number; total_credit: number }
interface Check { rows: { key: string; label: string; books: number; records: number; difference: number }[]; balanced: boolean; start_date: string | null; pending: { days: number; sales: number; voids: number; returns: number; vouchers: number; review: boolean } }

/** Every account's balance on its debit or credit side, as of a date: the two columns must agree. */
export function TrialBalancePage() {
  const [to, setTo] = useState(todayISO());
  const [branchId, setBranchId] = useState<number | null>(null);
  const [data, setData] = useState<TB | null>(null);
  const [check, setCheck] = useState<Check | null>(null);

  useEffect(() => {
    setData(null);
    api.get<TB>('/accounts/trial-balance', { params: { to, branch_id: branchId ?? undefined } })
      .then((r) => setData(r.data)).catch((err) => showErrorToast(err, 'Failed to load the trial balance'));
  }, [to, branchId]);
  useEffect(() => {
    api.get<Check>('/accounts/books-check', { params: { branch_id: branchId ?? undefined } }).then((r) => setCheck(r.data)).catch(() => setCheck(null));
  }, [branchId]);

  const balanced = data && data.total_debit === data.total_credit;
  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Trial balance" description="Each account’s balance as debit or credit. If the totals agree, every entry in the books balances." />
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-sm text-muted-foreground">As of</span>
        <DateInput required value={to} onChange={(e) => setTo(e.target.value)} className="w-40" aria-label="As of" />
        <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
        {data && <Badge variant={balanced ? 'outline' : 'destructive'}>{balanced ? 'Balanced' : 'Not balanced'}</Badge>}
        <div className="flex-1" />
        <ExportMenu disabled={!data} build={() => data && ({
          filename: `trial-balance-${data.to}`, heading: 'Trial balance', subheading: `As of ${formatDate(data.to)}`,
          tables: [{ title: 'Trial balance', columns: [
            { header: 'Code', value: (r: Row) => r.account.code, width: 10 },
            { header: 'Account', value: (r: Row) => r.account.name, width: 40 },
            { header: 'Type', value: (r: Row) => TYPE_LABEL[r.account.type] },
            { header: 'Debit', value: (r: Row) => r.debit / 100, type: 'money' },
            { header: 'Credit', value: (r: Row) => r.credit / 100, type: 'money' },
          ], rows: data.rows, totals: ['', 'Total', '', data.total_debit / 100, data.total_credit / 100] }],
        })} />
      </div>

      {check && check.start_date && (
        <section className="rounded-xl border bg-card p-3">
          <div className="mb-2 text-sm font-medium">Books check — the books against the app’s own records, today</div>
          <div className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[1fr_auto_auto_auto]">
            <span className="hidden text-xs text-muted-foreground sm:block" />
            <span className="hidden text-right text-xs text-muted-foreground sm:block">In the books</span>
            <span className="hidden text-right text-xs text-muted-foreground sm:block">App records</span>
            <span className="hidden text-right text-xs text-muted-foreground sm:block">Difference</span>
            {check.rows.filter((r) => r.key !== 'till_suspense' || r.books !== 0).map((r) => (
              <div key={r.key} className="contents">
                <span>{r.label}</span>
                <span className="text-right tabular-nums">{formatPKR(r.books)}</span>
                <span className="text-right tabular-nums">{r.key === 'till_suspense' ? '—' : formatPKR(r.records)}</span>
                <span className={`text-right tabular-nums font-medium ${r.difference ? 'text-destructive' : 'text-emerald-600'}`}>{r.difference ? formatPKR(r.difference) : 'agrees'}</span>
              </div>
            ))}
          </div>
          {check.pending.days > 0 && !check.pending.review && (
            <p className="mt-2 text-sm text-amber-600">
              {check.pending.sales} bill(s), {check.pending.voids} void(s) and {check.pending.returns} return(s) aren’t in the books yet — they post after midnight (or Vouchers → Post sales now).
              Until then customers, stock and cash differ by them.
            </p>
          )}
          {check.pending.vouchers > 0 && (
            <p className="mt-2 text-sm text-amber-600">
              {check.pending.vouchers} voucher{check.pending.vouchers === 1 ? '' : 's'} for sales, goods received, returns or stock changes wait in <Link to="/vouchers-to-post" className="underline">Vouchers to post</Link> — stock and suppliers differ by them until they’re posted.
            </p>
          )}
          <p className="mt-2 text-xs text-muted-foreground">A difference usually means the opening entry didn’t match the customer, supplier or stock figures on the start date. Fix it with another opening entry.</p>
        </section>
      )}

      {!data ? <TableSkeleton columns={4} /> : data.rows.length === 0 ? <EmptyState title="Nothing posted yet" description="Balances appear once entries are posted" /> : (
        <div className="overflow-x-auto rounded-xl border">
          <Table>
            <TableHeader><TableRow><TableHead className="w-24">Code</TableHead><TableHead>Account</TableHead><TableHead className="text-right">Debit</TableHead><TableHead className="text-right">Credit</TableHead></TableRow></TableHeader>
            <TableBody>
              {data.rows.map((r) => (
                <TableRow key={r.account.id}>
                  <TableCell className="font-mono text-xs">{r.account.code}</TableCell>
                  <TableCell><Link to={`/accounts/${r.account.id}`} className="hover:underline">{r.account.name}</Link> <span className="text-xs text-muted-foreground">{TYPE_LABEL[r.account.type]}</span></TableCell>
                  <TableCell className="text-right tabular-nums money">{r.debit ? formatPKR(r.debit) : ''}</TableCell>
                  <TableCell className="text-right tabular-nums money">{r.credit ? formatPKR(r.credit) : ''}</TableCell>
                </TableRow>
              ))}
              <TableRow className="bg-muted/40 font-semibold">
                <TableCell colSpan={2}>Total</TableCell>
                <TableCell className="text-right tabular-nums money">{formatPKR(data.total_debit)}</TableCell>
                <TableCell className="text-right tabular-nums money">{formatPKR(data.total_credit)}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      )}
    </div>
  );
}
