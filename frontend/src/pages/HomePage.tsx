import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { format, subDays } from 'date-fns';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { formatPKR, parseLocal } from '@/lib/format';
import type { Dashboard, SalesSummary } from '@/types/reports';
import { PageHeader } from '@/components/PageHeader';
import { SetupCard } from '@/components/setup/SetupCard';
import { CounterHome } from '@/components/CounterHome';
import { TodoCard } from '@/components/TodoCard';
import { BranchFilter } from '@/components/BranchFilter';
import { useBranchChoice } from '@/hooks/useBranchChoice';
import { Card, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { cn } from '@/lib/utils';
import { ArrowUUpLeft, CalendarBlank, CashRegister, ChartBar, CalendarX, HandCoins, Package, Receipt, Storefront, TrendUp, Truck, Warning } from '@phosphor-icons/react';
import { HUE_CHIP, type Hue } from '@/lib/tones';

interface Alerts {
  out_of_stock: number;
  low_stock: number;
  expired: { batches: number; value?: number };
  near_expiry: { days: number; batches: number; value?: number }[];
}

const compact = (paisa: number) => {
  const r = paisa / 100;
  return r >= 1_000_000 ? `${(r / 1_000_000).toFixed(1)}M` : r >= 1000 ? `${Math.round(r / 1000)}k` : String(Math.round(r));
};
/** "+12%" against a comparison figure, or nothing when there's nothing to compare. */
function change(now: number, before: number) {
  if (!before) return null;
  const pct = Math.round(((now - before) / before) * 100);
  return <span className={cn(pct >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-destructive')}>{pct >= 0 ? '▲' : '▼'} {Math.abs(pct)}%</span>;
}

/** Landing page: what needs attention at the branch, the day and month at a glance (reports:view), plus stock alerts. */
export function HomePage() {
  const { user, branch, hasPermission } = useAuth();
  const canStock = hasPermission('stock:view');
  const canReports = hasPermission('reports:view');
  const branches = useBranchChoice(canReports);
  const scope = branches.choice.param;
  const [alerts, setAlerts] = useState<Alerts | null>(null);
  const [dash, setDash] = useState<Dashboard | null>(null);

  useEffect(() => {
    if (!canStock || !branch) { setAlerts(null); return; }
    api.get<Alerts>('/stock/alerts').then((r) => setAlerts(r.data)).catch(() => setAlerts(null));
  }, [canStock, branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (!canReports || !branch) { setDash(null); return; }
    api.get<Dashboard>('/dashboard', { params: { branches: scope } }).then((r) => setDash(r.data)).catch(() => setDash(null));
  }, [canReports, branch?.id, scope]); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title={`Welcome, ${user?.name.split(' ')[0] ?? ''}`} description={branch ? `${branch.name} (${branch.code}) · ${format(new Date(), 'EEEE d MMMM')}` : 'Pharmacy management'}
        action={canReports && <BranchFilter {...branches} />} />

      <SetupCard />

      {!branch && (
        <Card className="max-w-md">
          <CardHeader>
            <CardTitle className="flex items-center gap-2"><Storefront className="size-5" /> No branch</CardTitle>
            <CardDescription>
              {hasPermission('branches:manage') && user?.all_branches
                ? 'There are no branches yet. Every sale, stock and cash count belongs to a branch — create the first one.'
                : 'You are not assigned to any branch yet. Ask an admin to add you to one.'}
            </CardDescription>
          </CardHeader>
          {hasPermission('branches:manage') && user?.all_branches && (
            <div className="px-6 pb-6"><Link to="/setup/branches" className="inline-flex h-9 items-center rounded-md bg-accent px-4 text-sm font-medium text-accent-foreground hover:bg-accent/90">Create the first branch</Link></div>
          )}
        </Card>
      )}

      {branch && <TodoCard showAllClear={canReports} />}

      {branch && !canReports && <CounterHome />}

      {dash && <DashboardView d={dash} />}

      {alerts && scope === undefined && (
        <div className="grid gap-3 grid-cols-2 lg:grid-cols-4">
          <AlertCard to="/stock?status=out" icon={Package} title="Out of stock" value={alerts.out_of_stock} tone={alerts.out_of_stock ? 'bad' : 'ok'} hint="products this branch carries" />
          <AlertCard to="/reorder" icon={Warning} title="Low stock" value={alerts.low_stock} tone={alerts.low_stock ? 'warn' : 'ok'} hint="at or below minimum — see the short list" />
          <AlertCard to="/expiry" icon={CalendarX} title="Expired" value={alerts.expired.batches} tone={alerts.expired.batches ? 'bad' : 'ok'}
            hint={`batches${alerts.expired.value ? ` · ${formatPKR(alerts.expired.value)}` : ''} — write off or return`} />
          <AlertCard to="/expiry" icon={CalendarX} title="Expiring soon" value={alerts.near_expiry[0]?.batches ?? 0} tone={alerts.near_expiry[0]?.batches ? 'warn' : 'ok'}
            hint={alerts.near_expiry.map((n) => `${n.batches} in ${n.days}d`).join(' · ')} />
        </div>
      )}
    </div>
  );
}

function DashboardView({ d }: { d: Dashboard }) {
  const { hasPermission } = useAuth();
  // Every one of the 30 days, so quiet days show as gaps rather than disappearing.
  const byDay = new Map(d.daily.map((r) => [String(r.key), r]));
  const daily = Array.from({ length: 30 }, (_, i) => {
    const date = format(subDays(new Date(), 29 - i), 'yyyy-MM-dd');
    const r = byDay.get(date);
    return { date, sales: r ? r.net / 100 : 0, profit: r && r.profit !== null ? r.profit / 100 : d.month.profit !== null ? 0 : undefined };
  });
  const avg = (s: SalesSummary) => (s.bills ? Math.round(s.net / s.bills) : 0);

  return (
    <div className="space-y-4">
      <div className="grid gap-3 grid-cols-2 lg:grid-cols-4">
        <Kpi icon={CashRegister} hue="brand" title="Sales today" value={formatPKR(d.today.net)} sub={<>{d.today.bills} bills · yesterday {formatPKR(d.yesterday.net)} {change(d.today.net, d.yesterday.net)}</>} />
        <Kpi icon={CalendarBlank} hue="sky" title="This month" value={formatPKR(d.month.net)} sub={<>same days last month {formatPKR(d.last_month_to_date.net)} {change(d.month.net, d.last_month_to_date.net)}</>} />
        {d.month.profit !== null
          ? <Kpi icon={TrendUp} hue="teal" title="Profit this month" value={formatPKR(d.month.profit)} sub={`${d.month.margin ?? 0}% margin · today ${formatPKR(d.today.profit ?? 0)}`} />
          : <Kpi icon={Receipt} hue="teal" title="Average bill" value={formatPKR(avg(d.month))} sub="this month" />}
        <Kpi icon={ArrowUUpLeft} hue="violet" title="Returns this month" value={formatPKR(d.month.returns)} sub={`${d.month.voided_bills} bills voided (${formatPKR(d.month.voided_amount)})${d.pending_voids ? ` · ${d.pending_voids} void request(s) waiting` : ''}`}
          to={d.pending_voids ? '/voids' : undefined} />
      </div>

      <div className="grid gap-3 lg:grid-cols-3">
        <div className="viz-root rounded-xl border bg-card p-4 lg:col-span-2">
          <div className="mb-2 flex items-center justify-between text-sm">
            <span className="font-medium">Last 30 days</span>
            <span className="flex gap-3 text-xs text-muted-foreground">
              <span className="flex items-center gap-1"><span className="size-2.5 rounded-sm" style={{ background: 'var(--series-revenue)' }} />Sales</span>
              {d.month.profit !== null && <span className="flex items-center gap-1"><span className="size-2.5 rounded-sm" style={{ background: 'var(--series-profit)' }} />Profit</span>}
            </span>
          </div>
          {daily.every((x) => !x.sales) ? (
            <div className="flex h-56 flex-col items-center justify-center gap-2 text-center">
              <ChartBar className="size-10 text-muted-foreground/40" />
              <p className="text-sm text-muted-foreground">No sales in the last 30 days yet. Each day’s sales and profit show here.</p>
              {hasPermission('sales:create') && <Link to="/pos" className="text-sm font-medium text-primary hover:underline">Open the till</Link>}
            </div>
          ) : <div className="h-56">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={daily} margin={{ top: 8, right: 8, bottom: 0, left: 0 }} barCategoryGap={3}>
                <CartesianGrid vertical={false} stroke="var(--viz-grid)" />
                <XAxis dataKey="date" tickLine={false} axisLine={false} minTickGap={24} tick={{ fontSize: 11, fill: 'var(--viz-axis)' }} tickFormatter={(v: string) => format(parseLocal(v), 'd MMM')} />
                <YAxis width={40} tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: 'var(--viz-axis)' }} tickFormatter={(v: number) => compact(v * 100)} />
                <Tooltip cursor={{ fill: 'var(--viz-grid)' }} content={({ active, payload, label }) => active && payload?.length ? (
                  <div className="rounded-md border bg-popover px-2.5 py-1.5 text-xs shadow-md">
                    <div className="mb-1 font-medium">{format(parseLocal(String(label)), 'EEE d MMM')}</div>
                    {payload.map((p) => <div key={String(p.dataKey)} className="flex gap-3"><span className="text-muted-foreground">{p.name}</span><span className="ml-auto tabular-nums">{formatPKR(Math.round(Number(p.value) * 100))}</span></div>)}
                  </div>
                ) : null} />
                <Bar dataKey="sales" name="Sales" fill="var(--series-revenue)" radius={[3, 3, 0, 0]} maxBarSize={22} />
                {d.month.profit !== null && <Bar dataKey="profit" name="Profit" fill="var(--series-profit)" radius={[3, 3, 0, 0]} maxBarSize={22} />}
              </BarChart>
            </ResponsiveContainer>
          </div>}
        </div>
        <div className="space-y-2 rounded-xl border bg-card p-4 text-sm">
          <div className="font-medium">Top sellers this month</div>
          {d.top_products.length === 0 ? <p className="text-muted-foreground">No sales yet.</p> : d.top_products.map((p, i) => (
            <div key={String(p.key)} className="flex justify-between gap-2"><span className="truncate"><span className="text-muted-foreground">{i + 1}.</span> {p.label}</span><span className="shrink-0 tabular-nums">{formatPKR(p.net)}</span></div>
          ))}
          <Link to="/reports" className="block pt-1 text-xs underline">All reports</Link>
        </div>
      </div>

      <div className="grid gap-3 grid-cols-2 lg:grid-cols-4">
        <div className="rounded-xl border bg-card p-4 text-sm">
          <div className="text-muted-foreground">Taken today</div>
          {d.payments_today.length === 0 && !d.receipts_today?.length ? <div className="mt-1">—</div> : d.payments_today.map((p) => (
            <div key={p.method} className="flex justify-between"><span>{p.label}</span><span className="tabular-nums">{formatPKR(p.net)}</span></div>
          ))}
          {d.receipts_today?.map((p) => (
            <div key={`r-${p.method}`} className="flex justify-between text-muted-foreground"><span>{p.label} from accounts</span><span className="tabular-nums">{formatPKR(p.amount)}</span></div>
          ))}
        </div>
        {d.receivables && <Kpi icon={HandCoins} hue="sky" title="Customers owe" value={formatPKR(d.receivables.balance)} sub={<>{d.receivables.customers} account{d.receivables.customers === 1 ? '' : 's'}{d.receivables.overdue > 0 && <span className="text-destructive"> · {formatPKR(d.receivables.overdue)} overdue</span>}</>} to="/receivables" />}
        {d.payables !== null && <Kpi icon={Truck} hue="orange" title="We owe suppliers" value={formatPKR(d.payables)} sub={d.scope === 'all' ? 'all branches' : 'this branch'} to="/supplier-balances" />}
        {d.stock && <Kpi icon={Package} hue="teal" title="Stock at cost" value={formatPKR(d.stock.value)} sub={<>{d.stock.expired > 0 && <span className="text-destructive">{formatPKR(d.stock.expired)} expired · </span>}written off this month {formatPKR(d.stock.written_off_month)}</>} to="/reports?tab=stock" />}
      </div>

      {d.branches.length > 0 && (
        <div className="overflow-x-auto rounded-xl border bg-card">
          <table className="w-full text-sm">
            <thead className="text-xs text-muted-foreground"><tr><th className="p-3 text-left">Branch</th><th className="p-3 text-right">Today</th><th className="p-3 text-right">This month</th><th className="p-3 text-right">Bills</th><th className="p-3 text-right">Profit</th></tr></thead>
            <tbody>
              {d.branches.map((b) => (
                <tr key={b.id} className="border-t"><td className="p-3">{b.code} · {b.name}</td><td className="p-3 text-right tabular-nums money">{formatPKR(b.today)}</td><td className="p-3 text-right tabular-nums money">{formatPKR(b.month.net)}</td><td className="p-3 text-right tabular-nums">{b.month.bills}</td><td className="p-3 text-right tabular-nums money">{b.month.profit !== null ? formatPKR(b.month.profit) : '—'}</td></tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}

function Kpi({ title, value, sub, to, icon: Icon, hue }: { title: string; value: string; sub?: React.ReactNode; to?: string; icon: typeof Package; hue: Hue }) {
  const body = (
    <>
      <div className="flex items-center gap-2">
        <span className={cn('flex size-8 items-center justify-center rounded-lg', HUE_CHIP[hue])}><Icon weight="duotone" className="size-4.5" /></span>
        <span className="text-sm text-muted-foreground">{title}</span>
      </div>
      <div className="money mt-2 text-2xl font-semibold tabular-nums tracking-tight">{value}</div>
      {sub && <div className="mt-1 text-xs text-muted-foreground">{sub}</div>}
    </>
  );
  return to ? <Link to={to} className="rounded-xl border bg-card p-4 shadow-xs transition-colors hover:border-primary/40">{body}</Link> : <div className="rounded-xl border bg-card p-4 shadow-xs">{body}</div>;
}

function AlertCard({ to, icon: Icon, title, value, hint, tone }: {
  to: string; icon: typeof Package; title: string; value: number; hint: string; tone: 'ok' | 'warn' | 'bad';
}) {
  return (
    <Link to={to} className="rounded-xl border bg-card p-4 hover:bg-muted/40 transition-colors">
      <div className="flex items-center gap-2 text-sm text-muted-foreground">
        <span className={cn('flex size-8 items-center justify-center rounded-lg', tone === 'bad' ? 'bg-red-500/12 text-red-700 dark:text-red-300' : tone === 'warn' ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300' : 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-300')}><Icon weight="duotone" className="size-4.5" /></span>{title}
      </div>
      <div className={cn('mt-2 text-2xl font-semibold', tone === 'bad' && 'text-destructive', tone === 'warn' && 'text-amber-600 dark:text-amber-400')}>{value}</div>
      <div className="text-xs text-muted-foreground">{hint}</div>
    </Link>
  );
}
