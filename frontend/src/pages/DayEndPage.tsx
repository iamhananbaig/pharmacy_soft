import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { format, subDays } from 'date-fns';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { formatPKR, parseLocal } from '@/lib/format';
import type { ExportDocument } from '@/lib/exporters';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/PageHeader';
import { BranchFilter } from '@/components/BranchFilter';
import { useBranchChoice } from '@/hooks/useBranchChoice';
import { ExportMenu } from '@/components/ExportMenu';
import { StatusBadge } from '@/components/StatusBadge';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import { CaretLeft, CaretRight, Warning } from '@phosphor-icons/react';
import { DateInput } from '@/components/DateInput';

interface Cash { expected: number; counted: number; floats: number; variance: number; drawers: number; closed: number; not_counted: number }
interface DayEnd {
  date: string;
  is_today: boolean;
  branches: { id: number; code: string; name: string }[];
  sales: {
    bills: number; gross: number; discount: number; returns: number; net: number; cost: number | null; profit: number | null; margin: number | null;
    rounding: number; voided_bills: number; voided_amount: number; returns_count: number; credit: number;
  };
  payments: { method: string; label: string; bills: number; amount: number; refunds: number; net: number }[];
  receipts: { method: string; label: string; count: number; amount: number }[];
  cash: Cash;
  drawers: { branch_code: string; user_id: number; name: string; sales_count: number; expected_cash: number; counted_cash: number | null; opening_float: number | null; variance: number | null; closed: boolean; shifts: number; open_expected_cash: number; changed_since_close: boolean; pending_voids: number }[];
  purchases: { received_count: number; received_amount: number; reversed_count: number; reversed_amount: number; drafts: number; supplier_payments_count: number; supplier_payments: number; supplier_payments_cash: number } | null;
  stock: { adjustments: number; lost_value: number; found_value: number; written_off: number } | null;
  pending_voids: number;
  by_branch: { id: number; code: string; name: string; bills: number; returns: number; net: number; profit: number | null; cash: Cash }[];
}

const ymd = (d: Date) => format(d, 'yyyy-MM-dd');
const signed = (n: number) => (n === 0 ? 'Balanced' : n < 0 ? `Short ${formatPKR(-n)}` : `Over ${formatPKR(n)}`);
const r = (paisa: number | null | undefined) => (paisa === null || paisa === undefined ? null : paisa / 100);

/** One day on one page: sales, takings, drawers, purchases and what is still open. */
export function DayEndPage() {
  const { branch, hasPermission } = useAuth();
  const branches = useBranchChoice(hasPermission('reports:view'));
  const scope = branches.choice.param;
  const [date, setDate] = useState(ymd(new Date()));
  const [day, setDay] = useState<DayEnd | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let live = true;
    setLoading(true);
    api.get<DayEnd>('/reports/day-end', { params: { date, branches: scope } })
      .then((res) => { if (live) setDay(res.data); })
      .catch((err) => { if (live) { setDay(null); showErrorToast(err, 'Failed to load the day'); } })
      .finally(() => { if (live) setLoading(false); });
    return () => { live = false; };
  }, [date, scope, branch?.id]);

  const shift = (days: number) => {
    const next = ymd(subDays(parseLocal(date), -days));
    if (next <= ymd(new Date())) setDate(next);
  };
  const title = format(parseLocal(date), 'EEEE d MMMM yyyy');

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Day end" description={branches.choice.label} action={
        <div className="flex gap-2">
          <BranchFilter {...branches} />
          <ExportMenu build={() => day && exportDoc(day, title, branches.choice.label)} disabled={!day} />
        </div>
      } />
      <div className="flex items-center gap-2">
        <Button variant="outline" size="icon" onClick={() => shift(-1)} aria-label="Previous day"><CaretLeft className="size-4" /></Button>
        <DateInput required value={date} max={ymd(new Date())} onChange={(e) => e.target.value && setDate(e.target.value)} className="w-44" />
        <Button variant="outline" size="icon" onClick={() => shift(1)} disabled={day?.is_today ?? true} aria-label="Next day"><CaretRight className="size-4" /></Button>
        <span className="hidden sm:inline text-sm text-muted-foreground">{title}</span>
      </div>

      {loading && !day ? <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">{[0, 1, 2].map((i) => <Skeleton key={i} className="h-48 rounded-xl" />)}</div> : day && <DayView d={day} />}
    </div>
  );
}

function DayView({ d }: { d: DayEnd }) {
  const s = d.sales;
  const open = d.cash.drawers - d.cash.closed;
  const counted = d.drawers.some((w) => w.shifts > 0);
  const todo = [
    open > 0 && { text: `${open} drawer${open === 1 ? '' : 's'} not counted yet (${formatPKR(d.cash.not_counted)} cash)`, to: '/cash-closing' },
    d.pending_voids > 0 && { text: `${d.pending_voids} void request${d.pending_voids === 1 ? '' : 's'} waiting`, to: '/voids' },
    d.purchases && d.purchases.drafts > 0 && { text: `${d.purchases.drafts} goods-received note${d.purchases.drafts === 1 ? '' : 's'} not posted`, to: '/grns' },
  ].filter(Boolean) as { text: string; to: string }[];

  return (
    <div className="space-y-4">
      {todo.length > 0 && (
        <div className="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm dark:border-amber-900 dark:bg-amber-950/40">
          <div className="mb-1 flex items-center gap-2 font-medium text-amber-800 dark:text-amber-300"><Warning className="size-4" /> Still open</div>
          <ul className="space-y-0.5">{todo.map((t) => <li key={t.text}><Link to={t.to} className="hover:underline">{t.text}</Link></li>)}</ul>
        </div>
      )}

      <div className="grid gap-3 grid-cols-2 lg:grid-cols-4">
        <Kpi title="Net sales" value={formatPKR(s.net)} sub={`${s.bills} bill${s.bills === 1 ? '' : 's'}`} />
        {s.profit !== null ? <Kpi title="Profit" value={formatPKR(s.profit)} sub={s.margin !== null ? `${s.margin}% margin` : '—'} /> : <Kpi title="Returns" value={formatPKR(s.returns)} sub={`${s.returns_count} return${s.returns_count === 1 ? '' : 's'}`} />}
        <Kpi title="Cash expected" value={formatPKR(d.cash.expected)} sub={`${d.cash.closed} of ${d.cash.drawers} drawers counted`} />
        <Kpi title="Cash difference" value={counted ? signed(d.cash.variance) : '—'} sub={counted ? `counted ${formatPKR(d.cash.counted - d.cash.floats)}` : 'nothing counted yet'}
          tone={counted ? (d.cash.variance < 0 ? 'bad' : d.cash.variance > 0 ? 'warn' : 'ok') : undefined} />
      </div>

      <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
        <Section title="Sales">
          <Row l="Gross (before discount)" r={formatPKR(s.gross)} />
          {s.discount > 0 && <Row l="Discounts" r={`${formatPKR(-(s.discount))}`} />}
          {s.returns > 0 && <Row l={`Returns (${s.returns_count})`} r={`${formatPKR(-(s.returns))}`} />}
          <Row l={<b>Net sales</b>} r={<b>{formatPKR(s.net)}</b>} line />
          {s.rounding !== 0 && <Row l="Bill rounding" r={formatPKR(s.rounding)} muted />}
          {s.credit > 0 && <Row l="Sold on account" r={formatPKR(s.credit)} muted />}
          {s.voided_bills > 0 && <Row l={`Voided bills (${s.voided_bills}) — not counted`} r={formatPKR(s.voided_amount)} muted />}
          {s.cost !== null && <Row l="Cost of goods sold" r={formatPKR(s.cost)} muted />}
        </Section>

        <Section title="Takings by method">
          {d.payments.length === 0 && <p className="text-muted-foreground">Nothing taken.</p>}
          {d.payments.map((p) => (
            <Row key={p.method} l={`${p.label} (${p.bills})`} r={p.refunds ? <span>{formatPKR(p.net)} <span className="text-xs text-muted-foreground">after {formatPKR(p.refunds)} back</span></span> : formatPKR(p.net)} />
          ))}
          {d.receipts.length > 0 && <div className="pt-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">Received on accounts</div>}
          {d.receipts.map((p) => <Row key={p.method} l={`${p.label} (${p.count})`} r={formatPKR(p.amount)} />)}
        </Section>

        <Section title="Drawers" action={<Link to="/cash-closing" className="text-xs text-accent hover:underline">Cash closing</Link>}>
          {d.drawers.length === 0 && <p className="text-muted-foreground">No drawer used.</p>}
          {d.drawers.map((w) => (
            <div key={`${w.branch_code}-${w.user_id}`} className="flex items-start justify-between gap-2 py-0.5">
              <div>
                <div>{d.branches.length > 1 && <span className="mr-1 font-mono text-xs text-muted-foreground">{w.branch_code}</span>}{w.name}</div>
                <div className="text-xs text-muted-foreground">
                  Expected {formatPKR(w.expected_cash)}
                  {w.shifts > 0 && ` · counted ${formatPKR((w.counted_cash ?? 0) - (w.opening_float ?? 0))}${w.shifts > 1 ? ` in ${w.shifts} shifts` : ''}`}
                  {w.shifts > 0 && !w.closed && ` · ${formatPKR(w.open_expected_cash)} since, not counted`}
                </div>
              </div>
              <div className="flex flex-col items-end gap-0.5">
                {w.shifts > 0 && <span className={cn('text-right text-sm font-medium', (w.variance ?? 0) < 0 && 'text-destructive', (w.variance ?? 0) > 0 && 'text-amber-600')}>{signed(w.variance ?? 0)}</span>}
                {!w.closed && <StatusBadge status={w.shifts > 0 ? 'Shift open' : 'Not counted'} variant="outline" />}
              </div>
            </div>
          ))}
        </Section>

        {d.purchases && (
          <Section title="Purchasing">
            <Row l={`Goods received (${d.purchases.received_count})`} r={formatPKR(d.purchases.received_amount)} />
            {d.purchases.reversed_count > 0 && <Row l={`Reversed (${d.purchases.reversed_count})`} r={`${formatPKR(-(d.purchases.reversed_amount))}`} />}
            <Row l={`Paid to suppliers (${d.purchases.supplier_payments_count})`} r={formatPKR(d.purchases.supplier_payments)} />
            {d.purchases.supplier_payments_cash > 0 && <Row l="of which cash" r={formatPKR(d.purchases.supplier_payments_cash)} muted />}
          </Section>
        )}

        {d.stock && (
          <Section title="Stock corrections">
            {d.stock.adjustments === 0 ? <p className="text-muted-foreground">None.</p> : <>
              <Row l={`Corrections (${d.stock.adjustments})`} r="" />
              {d.stock.lost_value > 0 && <Row l="Lost, damaged, expired (at cost)" r={`${formatPKR(-(d.stock.lost_value))}`} />}
              {d.stock.written_off > 0 && <Row l="of which expired" r={formatPKR(d.stock.written_off)} muted />}
              {d.stock.found_value > 0 && <Row l="Found (at cost)" r={`+ ${formatPKR(d.stock.found_value)}`} />}
            </>}
          </Section>
        )}
      </div>

      {d.by_branch.length > 0 && (
        <Section title="By branch">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="text-xs text-muted-foreground"><tr className="text-left">
                <th className="py-1 pr-3 font-medium">Branch</th><th className="py-1 pr-3 text-right font-medium">Bills</th><th className="py-1 pr-3 text-right font-medium">Net sales</th>
                {d.sales.profit !== null && <th className="py-1 pr-3 text-right font-medium">Profit</th>}
                <th className="py-1 pr-3 text-right font-medium">Cash expected</th><th className="py-1 text-right font-medium">Drawers</th>
              </tr></thead>
              <tbody>{d.by_branch.map((b) => (
                <tr key={b.id} className="border-t">
                  <td className="py-1.5 pr-3"><span className="font-mono text-xs text-muted-foreground mr-1">{b.code}</span>{b.name}</td>
                  <td className="py-1.5 pr-3 text-right tabular-nums">{b.bills}</td>
                  <td className="py-1.5 pr-3 text-right tabular-nums money">{formatPKR(b.net)}</td>
                  {d.sales.profit !== null && <td className="py-1.5 pr-3 text-right tabular-nums money">{formatPKR(b.profit ?? 0)}</td>}
                  <td className="py-1.5 pr-3 text-right tabular-nums money">{formatPKR(b.cash.expected)}</td>
                  <td className={cn('py-1.5 text-right', b.cash.closed < b.cash.drawers && 'text-amber-600')}>{b.cash.closed}/{b.cash.drawers}{b.cash.variance !== 0 && ` · ${signed(b.cash.variance)}`}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        </Section>
      )}
    </div>
  );
}

function exportDoc(d: DayEnd, title: string, scope: string): ExportDocument {
  const s = d.sales;
  type Line = { k: string; v: number | null | string };
  const kv = [{ header: 'Item', value: (x: Line) => x.k, width: 36 }, { header: 'Amount', value: (x: Line) => x.v, type: 'money' as const }];
  const sales: Line[] = [
    { k: `Bills`, v: String(s.bills) }, { k: 'Gross', v: r(s.gross) }, { k: 'Discounts', v: r(-s.discount) }, { k: `Returns (${s.returns_count})`, v: r(-s.returns) },
    { k: 'Net sales', v: r(s.net) }, ...(s.profit !== null ? [{ k: 'Cost', v: r(s.cost) }, { k: 'Profit', v: r(s.profit) }] : []),
    { k: 'Sold on account', v: r(s.credit) }, { k: `Voided bills (${s.voided_bills}), not counted`, v: r(s.voided_amount) },
  ];
  const tables: ExportDocument['tables'] = [
    { title: 'Sales', columns: kv, rows: sales },
    { title: 'Takings', columns: [{ header: 'Method', value: (p: DayEnd['payments'][number]) => p.label, width: 20 }, { header: 'Bills', value: (p) => p.bills, type: 'number' }, { header: 'Taken', value: (p) => r(p.amount), type: 'money' }, { header: 'Refunded', value: (p) => r(p.refunds), type: 'money' }, { header: 'Net', value: (p) => r(p.net), type: 'money' }], rows: d.payments },
    { title: 'Drawers', columns: [
      ...(d.branches.length > 1 ? [{ header: 'Branch', value: (w: DayEnd['drawers'][number]) => w.branch_code }] : []),
      { header: 'Cashier', value: (w: DayEnd['drawers'][number]) => w.name, width: 24 }, { header: 'Bills', value: (w) => w.sales_count, type: 'number' },
      { header: 'Cash expected', value: (w) => r(w.expected_cash), type: 'money' }, { header: 'Counted (less float)', value: (w) => (w.shifts > 0 ? r((w.counted_cash ?? 0) - (w.opening_float ?? 0)) : 'not counted'), type: 'money' },
      { header: 'Difference', value: (w) => (w.shifts > 0 ? r(w.variance) : ''), type: 'money' },
      { header: 'Not counted yet', value: (w) => (w.closed ? '' : r(w.open_expected_cash)), type: 'money' },
    ], rows: d.drawers, totals: [...(d.branches.length > 1 ? [''] : []), 'Total', '', r(d.cash.expected)!, r(d.cash.counted - d.cash.floats)!, r(d.cash.variance)!, r(d.cash.not_counted)!] },
  ];
  if (d.purchases) {
    tables.push({ title: 'Purchasing', columns: kv, rows: [
      { k: `Goods received (${d.purchases.received_count})`, v: r(d.purchases.received_amount) }, { k: `Reversed (${d.purchases.reversed_count})`, v: r(-d.purchases.reversed_amount) },
      { k: `Paid to suppliers (${d.purchases.supplier_payments_count})`, v: r(d.purchases.supplier_payments) },
    ] });
  }
  if (d.by_branch.length) {
    tables.push({ title: 'By branch', columns: [
      { header: 'Branch', value: (b: DayEnd['by_branch'][number]) => `${b.code} ${b.name}`, width: 24 }, { header: 'Bills', value: (b) => b.bills, type: 'number' }, { header: 'Net sales', value: (b) => r(b.net), type: 'money' },
      ...(s.profit !== null ? [{ header: 'Profit', value: (b: DayEnd['by_branch'][number]) => r(b.profit), type: 'money' as const }] : []),
      { header: 'Cash expected', value: (b) => r(b.cash.expected), type: 'money' }, { header: 'Difference', value: (b) => r(b.cash.variance), type: 'money' },
    ], rows: d.by_branch });
  }
  return { filename: `day_end_${d.date}`, heading: `Day end — ${title}`, subheading: scope, tables };
}

function Kpi({ title, value, sub, tone }: { title: string; value: string; sub: string; tone?: 'ok' | 'warn' | 'bad' }) {
  return (
    <div className="rounded-xl border bg-card p-4">
      <div className="text-xs text-muted-foreground">{title}</div>
      <div className={cn('mt-1 text-xl font-semibold tabular-nums', tone === 'bad' && 'text-destructive', tone === 'warn' && 'text-amber-600', tone === 'ok' && 'text-emerald-600 dark:text-emerald-400')}>{value}</div>
      <div className="mt-0.5 text-xs text-muted-foreground">{sub}</div>
    </div>
  );
}

function Section({ title, action, children }: { title: string; action?: React.ReactNode; children: React.ReactNode }) {
  return (
    <div className="space-y-1 rounded-xl border bg-card p-4 text-sm">
      <div className="mb-1 flex items-center justify-between"><h3 className="font-semibold">{title}</h3>{action}</div>
      {children}
    </div>
  );
}

function Row({ l, r: right, muted, line }: { l: React.ReactNode; r: React.ReactNode; muted?: boolean; line?: boolean }) {
  return <div className={cn('flex justify-between gap-3', muted && 'text-muted-foreground', line && 'border-t pt-1')}><span>{l}</span><span className="tabular-nums text-right">{right}</span></div>;
}
