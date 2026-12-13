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
import { cn } from '@/lib/utils';
import { todayISO, type Account } from '@/types/accounts';
import { DateInput } from '@/components/DateInput';

interface Row { account: Account; opening: number; in: number; out: number; closing: number }
interface Book { rows: Row[]; totals: { opening: number; in: number; out: number; closing: number } }

const monthStart = () => { const d = new Date(); return new Date(d.getFullYear(), d.getMonth(), 1).toLocaleDateString('en-CA'); };
const KIND: Record<string, string> = { cash: 'Cash', bank: 'Bank', wallet: 'Wallet' };

/** Every cash, bank and wallet account for a period: what it started with, took in, paid out and ended with. */
export function CashBankPage() {
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(todayISO());
  const [branchId, setBranchId] = useState<number | null>(null);
  const [data, setData] = useState<Book | null>(null);

  useEffect(() => {
    setData(null);
    api.get<Book>('/accounts/cash-book', { params: { from, to, branch_id: branchId ?? undefined } })
      .then((r) => setData(r.data)).catch((err) => showErrorToast(err, 'Failed to load cash & bank'));
  }, [from, to, branchId]);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Cash & bank" description="Each branch’s cash, the bank accounts and wallets: opening, money in, money out and closing. Open one for its full statement." />
      <div className="flex flex-wrap items-center gap-2">
        <DateInput required value={from} onChange={(e) => setFrom(e.target.value)} className="w-40" aria-label="From" />
        <DateInput required value={to} onChange={(e) => setTo(e.target.value)} className="w-40" aria-label="To" />
        <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
        <div className="flex-1" />
        <ExportMenu disabled={!data} build={() => data && ({
          filename: `cash-bank-${from}-${to}`, heading: 'Cash & bank', subheading: `${formatDate(from)} – ${formatDate(to)}`,
          tables: [{ title: 'Cash & bank', columns: [
            { header: 'Account', value: (r: Row) => `${r.account.code} ${r.account.name}`, width: 36 },
            { header: 'Opening', value: (r: Row) => r.opening / 100, type: 'money' },
            { header: 'In', value: (r: Row) => r.in / 100, type: 'money' },
            { header: 'Out', value: (r: Row) => r.out / 100, type: 'money' },
            { header: 'Closing', value: (r: Row) => r.closing / 100, type: 'money' },
          ], rows: data.rows, totals: ['Total', data.totals.opening / 100, data.totals.in / 100, data.totals.out / 100, data.totals.closing / 100] }],
        })} />
      </div>

      {!data ? <TableSkeleton columns={5} /> : data.rows.length === 0 ? <EmptyState title="No cash or bank accounts" description="Add bank accounts in the chart of accounts" /> : (
        <div className="overflow-x-auto rounded-xl border">
          <Table>
            <TableHeader><TableRow>
              <TableHead>Account</TableHead><TableHead className="text-right">Opening</TableHead><TableHead className="text-right">In</TableHead>
              <TableHead className="text-right">Out</TableHead><TableHead className="text-right">Closing</TableHead>
            </TableRow></TableHeader>
            <TableBody>
              {data.rows.map((r) => (
                <TableRow key={r.account.id}>
                  <TableCell>
                    <Link to={`/accounts/${r.account.id}`} className="hover:underline">{r.account.code} {r.account.name}</Link>{' '}
                    <Badge variant="outline">{KIND[r.account.kind]}</Badge>
                    {(r.account.bank_name || r.account.account_number) && <div className="text-xs text-muted-foreground">{[r.account.bank_name, r.account.account_number].filter(Boolean).join(' · ')}</div>}
                  </TableCell>
                  <TableCell className="text-right tabular-nums money">{formatPKR(r.opening)}</TableCell>
                  <TableCell className="text-right tabular-nums text-emerald-600">{r.in ? formatPKR(r.in) : ''}</TableCell>
                  <TableCell className="text-right tabular-nums money">{r.out ? formatPKR(r.out) : ''}</TableCell>
                  <TableCell className={cn('text-right tabular-nums font-medium', r.closing < 0 && 'text-destructive')}>{formatPKR(r.closing)}</TableCell>
                </TableRow>
              ))}
              <TableRow className="bg-muted/40 font-semibold">
                <TableCell>Total</TableCell>
                <TableCell className="text-right tabular-nums money">{formatPKR(data.totals.opening)}</TableCell>
                <TableCell className="text-right tabular-nums money">{formatPKR(data.totals.in)}</TableCell>
                <TableCell className="text-right tabular-nums money">{formatPKR(data.totals.out)}</TableCell>
                <TableCell className="text-right tabular-nums money">{formatPKR(data.totals.closing)}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      )}
    </div>
  );
}
