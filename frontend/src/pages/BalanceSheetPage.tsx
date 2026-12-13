import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { showErrorToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import { Badge } from '@/components/ui/badge';
import { Table, TableBody, TableCell, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { TableSkeleton } from '@/components/TableSkeleton';
import { ExportMenu } from '@/components/ExportMenu';
import { BranchSelect } from '@/components/accounts/AccountsBits';
import { cn } from '@/lib/utils';
import { todayISO } from '@/types/accounts';
import { DateInput } from '@/components/DateInput';

interface BsRow { account: { id: number | null; code: string; name: string; is_group: boolean }; depth: number; amount: number }
interface BsSection { key: string; label: string; rows: BsRow[]; total: number }
interface BS { to: string; year_start: string; sections: BsSection[]; profit_this_year: number; profit_earlier: number; balanced: boolean }

/** What the business has, owes and owns on a date. Assets = liabilities + equity. */
export function BalanceSheetPage() {
  const [to, setTo] = useState(todayISO());
  const [branchId, setBranchId] = useState<number | null>(null);
  const [data, setData] = useState<BS | null>(null);

  useEffect(() => {
    setData(null);
    api.get<BS>('/accounts/balance-sheet', { params: { to, branch_id: branchId ?? undefined } })
      .then((r) => setData(r.data)).catch((err) => showErrorToast(err, 'Failed to load the balance sheet'));
  }, [to, branchId]);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6 max-w-4xl">
      <PageHeader title="Balance sheet" description="What the business has (assets), owes (liabilities) and owns (equity) on a date." />
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-sm text-muted-foreground">As of</span>
        <DateInput required value={to} onChange={(e) => setTo(e.target.value)} className="w-40" aria-label="As of" />
        <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
        {data && <Badge variant={data.balanced ? 'outline' : 'destructive'}>{data.balanced ? 'Assets = liabilities + equity' : 'Doesn’t balance'}</Badge>}
        <div className="flex-1" />
        <ExportMenu disabled={!data} build={() => data && ({
          filename: `balance-sheet-${data.to}`, heading: 'Balance sheet', subheading: `As of ${formatDate(data.to)}`,
          tables: data.sections.map((s) => ({
            title: s.label,
            columns: [{ header: 'Account', value: (r: BsRow) => `${'  '.repeat(r.depth)}${r.account.code} ${r.account.name}`.trim(), width: 50 }, { header: 'Amount', value: (r: BsRow) => r.amount / 100, type: 'money' as const }],
            rows: s.rows, totals: [`Total ${s.label.toLowerCase()}`, s.total / 100],
          })),
        })} />
      </div>
      {branchId && data && !data.balanced && (
        <p className="text-sm text-muted-foreground">One branch alone may not balance when an entry touches two branches (e.g. one branch’s cash paying another’s bill). All branches together always balance.</p>
      )}

      {!data ? <TableSkeleton columns={2} /> : (
        <div className="overflow-x-auto rounded-xl border">
          <Table>
            <TableBody>
              {data.sections.map((s) => (
                <SectionBlock key={s.key} s={s} />
              ))}
              <TableRow className="bg-muted/40 font-semibold">
                <TableCell>Liabilities + equity</TableCell>
                <TableCell className="text-right tabular-nums money">{formatPKR(data.sections[1].total + data.sections[2].total)}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      )}
    </div>
  );
}

function SectionBlock({ s }: { s: BsSection }) {
  return (
    <>
      <TableRow><TableCell colSpan={2} className="pt-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{s.label}</TableCell></TableRow>
      {s.rows.filter((r) => r.depth > 0).map((r, i) => (
        <TableRow key={r.account.id ?? `x${i}`}>
          <TableCell style={{ paddingLeft: `${0.75 + (r.depth - 1) * 1.25}rem` }} className={cn(r.account.is_group && 'font-medium')}>
            {r.account.id && !r.account.is_group ? <Link to={`/accounts/${r.account.id}`} className="hover:underline">{r.account.name}</Link> : r.account.name}
          </TableCell>
          <TableCell className={cn('text-right tabular-nums', r.account.is_group && 'font-medium', r.amount < 0 && 'text-destructive')}>{formatPKR(r.amount)}</TableCell>
        </TableRow>
      ))}
      <TableRow className="bg-muted/40 font-semibold">
        <TableCell>Total {s.label.toLowerCase()}</TableCell>
        <TableCell className="text-right tabular-nums money">{formatPKR(s.total)}</TableCell>
      </TableRow>
    </>
  );
}
