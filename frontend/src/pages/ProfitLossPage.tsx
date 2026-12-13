import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { showErrorToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { TableSkeleton } from '@/components/TableSkeleton';
import { ExportMenu } from '@/components/ExportMenu';
import { BranchSelect } from '@/components/accounts/AccountsBits';
import { cn } from '@/lib/utils';
import { todayISO, yearStart } from '@/types/accounts';
import { DateInput } from '@/components/DateInput';

interface PlRow { account: { id: number; code: string; name: string; is_group: boolean }; depth: number; amount: number; months: number[] }
interface PlSection { key: string; label: string; rows: PlRow[]; total: number; months: number[] }
interface PL { from: string; to: string; months: string[]; sections: PlSection[]; gross_profit: number; net_profit: number; net_months: number[] }

const monthLabel = (m: string) => new Date(`${m}-01T00:00:00`).toLocaleDateString('en-GB', { month: 'short', year: '2-digit' });

/** Income − cost of sales = gross profit; − expenses = net profit. For a period, a branch, month by month. */
export function ProfitLossPage() {
  const [from, setFrom] = useState(yearStart());
  const [to, setTo] = useState(todayISO());
  const [branchId, setBranchId] = useState<number | null>(null);
  const [monthly, setMonthly] = useState(false);
  const [data, setData] = useState<PL | null>(null);

  useEffect(() => {
    setData(null);
    api.get<PL>('/accounts/profit-loss', { params: { from, to, branch_id: branchId ?? undefined, by: monthly ? 'month' : undefined } })
      .then((r) => setData(r.data)).catch((err) => showErrorToast(err, 'Failed to load the profit & loss'));
  }, [from, to, branchId, monthly]);

  const months = data?.months ?? [];
  const money = (n: number) => (n ? formatPKR(n) : '—');
  const totalRow = (label: string, value: number, perMonth: number[], strong = false) => (
    <TableRow className={cn('bg-muted/40', strong && 'font-semibold')}>
      <TableCell>{label}</TableCell>
      {months.map((m, i) => <TableCell key={m} className="text-right tabular-nums">{money(perMonth[i] ?? 0)}</TableCell>)}
      <TableCell className={cn('text-right tabular-nums', value < 0 && 'text-destructive')}>{formatPKR(value)}</TableCell>
    </TableRow>
  );

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Profit & loss" description="What the business earned and spent in a period. The financial year runs July to June." />
      <div className="flex flex-wrap items-center gap-2">
        <DateInput required value={from} onChange={(e) => setFrom(e.target.value)} className="w-40" aria-label="From" />
        <DateInput required value={to} onChange={(e) => setTo(e.target.value)} className="w-40" aria-label="To" />
        <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={monthly} onChange={(e) => setMonthly(e.target.checked)} />Month by month</label>
        <div className="flex-1" />
        <ExportMenu disabled={!data} build={() => data && ({
          filename: `profit-loss-${data.from}-${data.to}`, heading: 'Profit & loss', subheading: `${formatDate(data.from)} – ${formatDate(data.to)}`,
          tables: [...data.sections.map((s) => ({
            title: s.label,
            columns: [
              { header: 'Account', value: (r: PlRow) => `${'  '.repeat(r.depth)}${r.account.code} ${r.account.name}`, width: 44 },
              ...data.months.map((m, i) => ({ header: monthLabel(m), value: (r: PlRow) => r.months[i] / 100, type: 'money' as const })),
              { header: 'Total', value: (r: PlRow) => r.amount / 100, type: 'money' as const },
            ],
            rows: s.rows,
            totals: [`Total ${s.label.toLowerCase()}`, ...s.months.map((v) => v / 100), s.total / 100],
          })), {
            title: 'Result',
            columns: [{ header: '', value: (r: [string, number]) => r[0], width: 44 }, { header: 'Amount', value: (r: [string, number]) => r[1] / 100, type: 'money' as const }],
            rows: [['Gross profit', data.gross_profit], ['Net profit', data.net_profit]] as [string, number][],
          }],
        })} />
      </div>

      {!data ? <TableSkeleton columns={3} /> : (
        <div className="overflow-x-auto rounded-xl border">
          <Table>
            <TableHeader><TableRow>
              <TableHead>Account</TableHead>
              {months.map((m) => <TableHead key={m} className="text-right">{monthLabel(m)}</TableHead>)}
              <TableHead className="text-right">{formatDate(data.from)} – {formatDate(data.to)}</TableHead>
            </TableRow></TableHeader>
            <TableBody>
              {data.sections.map((s, si) => (
                <SectionRows key={s.key} s={s} months={months} money={money}>
                  {totalRow(`Total ${s.label.toLowerCase()}`, s.total, s.months)}
                  {si === 1 && totalRow('Gross profit', data.gross_profit, data.months.map((_, i) => data.sections[0].months[i] - data.sections[1].months[i]), true)}
                </SectionRows>
              ))}
              {totalRow(data.net_profit >= 0 ? 'Net profit' : 'Net loss', data.net_profit, data.net_months, true)}
            </TableBody>
          </Table>
        </div>
      )}
    </div>
  );
}

function SectionRows({ s, months, money, children }: { s: PlSection; months: string[]; money: (n: number) => string; children: React.ReactNode }) {
  return (
    <>
      <TableRow><TableCell colSpan={months.length + 2} className="pt-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{s.label}</TableCell></TableRow>
      {s.rows.length === 0 && <TableRow><TableCell colSpan={months.length + 2} className="text-sm text-muted-foreground">Nothing in this period</TableCell></TableRow>}
      {s.rows.filter((r) => r.depth > 0).map((r) => (
        <TableRow key={r.account.id}>
          <TableCell style={{ paddingLeft: `${0.75 + (r.depth - 1) * 1.25}rem` }} className={cn(r.account.is_group && 'font-medium')}>
            {r.account.is_group ? r.account.name : <Link to={`/accounts/${r.account.id}`} className="hover:underline">{r.account.name}</Link>}
          </TableCell>
          {months.map((m, i) => <TableCell key={m} className="text-right tabular-nums text-sm">{money(r.months[i] ?? 0)}</TableCell>)}
          <TableCell className={cn('text-right tabular-nums', r.account.is_group && 'font-medium')}>{formatPKR(r.amount)}</TableCell>
        </TableRow>
      ))}
      {children}
    </>
  );
}
