import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { showErrorToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { ExportMenu } from '@/components/ExportMenu';
import { BranchSelect } from '@/components/accounts/AccountsBits';
import { todayISO, TYPE_LABEL, type Account } from '@/types/accounts';

interface Row { account: Account; debit: number; credit: number }
interface TB { to: string; rows: Row[]; total_debit: number; total_credit: number }

/** Every account's balance on its debit or credit side, as of a date: the two columns must agree. */
export function TrialBalancePage() {
  const [to, setTo] = useState(todayISO());
  const [branchId, setBranchId] = useState<number | null>(null);
  const [data, setData] = useState<TB | null>(null);

  useEffect(() => {
    setData(null);
    api.get<TB>('/accounts/trial-balance', { params: { to, branch_id: branchId ?? undefined } })
      .then((r) => setData(r.data)).catch((err) => showErrorToast(err, 'Failed to load the trial balance'));
  }, [to, branchId]);

  const balanced = data && data.total_debit === data.total_credit;
  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Trial balance" description="Each account’s balance as debit or credit. If the totals agree, every entry in the books balances." />
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-sm text-muted-foreground">As of</span>
        <Input type="date" value={to} onChange={(e) => setTo(e.target.value)} className="w-40" aria-label="As of" />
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

      {!data ? <TableSkeleton columns={4} /> : data.rows.length === 0 ? <EmptyState title="Nothing posted yet" description="Balances appear once entries are posted" /> : (
        <div className="overflow-x-auto rounded-xl border">
          <Table>
            <TableHeader><TableRow><TableHead className="w-24">Code</TableHead><TableHead>Account</TableHead><TableHead className="text-right">Debit</TableHead><TableHead className="text-right">Credit</TableHead></TableRow></TableHeader>
            <TableBody>
              {data.rows.map((r) => (
                <TableRow key={r.account.id}>
                  <TableCell className="font-mono text-xs">{r.account.code}</TableCell>
                  <TableCell><Link to={`/accounts/${r.account.id}`} className="hover:underline">{r.account.name}</Link> <span className="text-xs text-muted-foreground">{TYPE_LABEL[r.account.type]}</span></TableCell>
                  <TableCell className="text-right tabular-nums">{r.debit ? formatPKR(r.debit) : ''}</TableCell>
                  <TableCell className="text-right tabular-nums">{r.credit ? formatPKR(r.credit) : ''}</TableCell>
                </TableRow>
              ))}
              <TableRow className="bg-muted/40 font-semibold">
                <TableCell colSpan={2}>Total</TableCell>
                <TableCell className="text-right tabular-nums">{formatPKR(data.total_debit)}</TableCell>
                <TableCell className="text-right tabular-nums">{formatPKR(data.total_credit)}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      )}
    </div>
  );
}
