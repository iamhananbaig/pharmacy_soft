import { useEffect, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import { format, startOfMonth } from 'date-fns';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import { packBreakdown } from '@/lib/qty';
import type { ExportColumn, ExportDocument } from '@/lib/exporters';
import type { Paginated } from '@/types/auth';
import type { PaymentRow, PriceCompareRow, PurchaseRow, SalesRow, SalesSummary, SlowRow, ValuationRow } from '@/types/reports';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { BranchFilter } from '@/components/BranchFilter';
import { useBranchChoice } from '@/hooks/useBranchChoice';
import { DateRangeFilter, FilterSelect, type DateRange } from '@/components/ReportFilters';
import { ExportMenu } from '@/components/ExportMenu';
import { SearchInput } from '@/components/SearchInput';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { TableSkeleton } from '@/components/TableSkeleton';
import { Pager } from '@/components/Pager';
import { cn } from '@/lib/utils';

type Tab = 'sales' | 'register' | 'stock' | 'movement' | 'slow' | 'purchases' | 'prices';
const TABS: { key: Tab; label: string; need?: string }[] = [
  { key: 'sales', label: 'Sales & profit' },
  { key: 'register', label: 'Sales register' },
  { key: 'stock', label: 'Stock value', need: 'stock:view-cost' },
  { key: 'movement', label: 'Stock movement' },
  { key: 'slow', label: 'Dead & slow stock' },
  { key: 'purchases', label: 'Purchases', need: 'purchases:view' },
  { key: 'prices', label: 'Price lists' },
];
const ymd = (d: Date) => format(d, 'yyyy-MM-dd');
const rupees = (paisa: number | null | undefined) => (paisa === null || paisa === undefined ? null : paisa / 100);

/** Reports for one branch or several combined (split "by branch" where it helps). Every table exports to Excel / PDF. */
export function ReportsPage() {
  const { hasPermission } = useAuth();
  const [params, setParams] = useSearchParams();
  const tabs = TABS.filter((t) => !t.need || hasPermission(t.need));
  const tab = (tabs.find((t) => t.key === params.get('tab'))?.key ?? 'sales') as Tab;
  const branches = useBranchChoice();
  const { param: scopeParam, label: scopeLabel, several } = branches.choice;

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Reports" description={scopeLabel}
        action={<BranchFilter {...branches} />} />
      <Tabs value={tab} onValueChange={(v) => setParams({ tab: String(v) }, { replace: true })}>
        <TabsList className="flex-wrap">{tabs.map((t) => <TabsTrigger key={t.key} value={t.key}>{t.label}</TabsTrigger>)}</TabsList>
      </Tabs>
      {tab === 'sales' && <SalesReport scope={scopeParam} scopeLabel={scopeLabel} several={several} />}
      {tab === 'register' && <RegisterReport scope={scopeParam} scopeLabel={scopeLabel} several={several} />}
      {tab === 'stock' && <StockReport scope={scopeParam} scopeLabel={scopeLabel} several={several} />}
      {tab === 'movement' && <MovementReport scope={scopeParam} scopeLabel={scopeLabel} several={several} />}
      {tab === 'slow' && <SlowReport scope={scopeParam} scopeLabel={scopeLabel} several={several} />}
      {tab === 'purchases' && <PurchaseReport scope={scopeParam} scopeLabel={scopeLabel} several={several} />}
      {tab === 'prices' && <PriceReport />}
    </div>
  );
}

interface Props { scope?: string; scopeLabel: string; several: boolean }

/** The report's grouping: "by branch" when several branches are picked, until the user chooses another. */
function useGroup(fallback: string, several: boolean): [string, (g: string) => void] {
  const [pick, setPick] = useState<string | null>(null);
  const group = pick && (pick !== 'branch' || several) ? pick : several ? 'branch' : fallback;
  return [group, setPick];
}

function useLoad<T>(url: string, params: Record<string, unknown>, deps: unknown[]) {
  const { branch } = useAuth();
  const [data, setData] = useState<T | null>(null);
  useEffect(() => {
    setData(null);
    api.get<T>(url, { params }).then((r) => setData(r.data)).catch((err) => showErrorToast(err, 'Failed to load the report'));
  }, [branch?.id, ...deps]); // eslint-disable-line react-hooks/exhaustive-deps
  return data;
}

const SALES_GROUPS = [
  { value: 'day', label: 'By day' }, { value: 'product', label: 'By product' }, { value: 'category', label: 'By category' },
  { value: 'manufacturer', label: 'By manufacturer' }, { value: 'cashier', label: 'By cashier' }, { value: 'customer', label: 'By customer' },
  { value: 'payment', label: 'By payment method' }, { value: 'branch', label: 'By branch' },
];

function SalesReport({ scope, scopeLabel, several }: Props) {
  const { hasPermission } = useAuth();
  const canCost = hasPermission('stock:view-cost');
  const [range, setRange] = useState<DateRange>({ from: startOfMonth(new Date()), to: new Date() });
  const [group, setGroup] = useGroup('day', several);
  const from = ymd(range.from), to = ymd(range.to);
  const data = useLoad<{ summary: SalesSummary; rows: (SalesRow | PaymentRow)[] }>('/reports/sales', { from, to, group, branches: scope }, [from, to, group, scope]);
  const isPayment = group === 'payment';
  const s = data?.summary;
  const groupLabel = SALES_GROUPS.find((g) => g.value === group)!.label;

  const columns: ExportColumn<SalesRow>[] = [
    { header: group === 'day' ? 'Date' : groupLabel.replace('By ', '').replace(/^\w/, (c) => c.toUpperCase()), value: (r) => (group === 'day' ? formatDate(String(r.key)) : r.label), width: 32 },
    ...(group === 'product' ? [{ header: 'Code', value: (r: SalesRow) => r.code }] : []),
    { header: 'Bills', value: (r) => r.bills, type: 'number' },
    { header: 'Gross', value: (r) => rupees(r.gross), type: 'money' },
    { header: 'Discount', value: (r) => rupees(r.discount), type: 'money' },
    { header: 'Returns', value: (r) => rupees(r.returns), type: 'money' },
    { header: 'Net sales', value: (r) => rupees(r.net), type: 'money' },
    ...(canCost ? [
      { header: 'Cost', value: (r: SalesRow) => rupees(r.cost), type: 'money' as const },
      { header: 'Profit', value: (r: SalesRow) => rupees(r.profit), type: 'money' as const },
      { header: 'Margin %', value: (r: SalesRow) => r.margin, type: 'number' as const },
    ] : []),
  ];
  const payColumns: ExportColumn<PaymentRow>[] = [
    { header: 'Method', value: (r) => r.label }, { header: 'Bills', value: (r) => r.bills, type: 'number' },
    { header: 'Taken', value: (r) => rupees(r.amount), type: 'money' }, { header: 'Refunded', value: (r) => rupees(r.refunds), type: 'money' }, { header: 'Net', value: (r) => rupees(r.net), type: 'money' },
  ];

  const doc = (): ExportDocument | null => data && ({
    filename: `sales_${group}_${from}_${to}`,
    heading: `Sales ${groupLabel.toLowerCase()} — ${format(range.from, 'dd MMM yyyy')} to ${format(range.to, 'dd MMM yyyy')}`,
    subheading: scopeLabel,
    tables: [isPayment
      ? { title: 'Sales by payment', columns: payColumns, rows: data.rows as PaymentRow[] }
      : { title: 'Sales', columns, rows: data.rows as SalesRow[], totals: s ? ['Total', ...(group === 'product' ? [''] : []), s.bills, rupees(s.gross)!, rupees(s.discount)!, rupees(s.returns)!, rupees(s.net)!, ...(canCost ? [rupees(s.cost)!, rupees(s.profit)!, s.margin ?? ''] : [])] : undefined }],
  });

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end justify-between gap-3 rounded-xl border bg-card p-3">
        <DateRangeFilter value={range} onChange={setRange} />
        <div className="flex gap-2"><FilterSelect label="Group" value={group} onChange={(v) => setGroup(v || 'day')} options={SALES_GROUPS} className="w-48" /><ExportMenu build={doc} disabled={!data?.rows.length} /></div>
      </div>
      {s && (
        <div className="grid gap-3 grid-cols-2 lg:grid-cols-5">
          <Stat label="Net sales" value={formatPKR(s.net)} sub={`${s.bills} bills · avg ${formatPKR(s.bills ? Math.round(s.net / s.bills) : 0)}`} />
          <Stat label="Discounts" value={formatPKR(s.discount)} sub={`gross ${formatPKR(s.gross)}`} />
          <Stat label="Returns" value={formatPKR(s.returns)} sub={`${s.voided_bills} voided (${formatPKR(s.voided_amount)})`} />
          {s.profit !== null && <Stat label="Profit" value={formatPKR(s.profit)} sub={`${s.margin ?? 0}% · cost ${formatPKR(s.cost ?? 0)}`} />}
          <Stat label="Rounding" value={formatPKR(s.rounding)} sub="to whole rupees, on top of net" />
        </div>
      )}
      {!data ? <TableSkeleton columns={6} /> : data.rows.length === 0 ? <EmptyState title="Nothing in this period" /> : isPayment ? (
        <DataTable columns={payColumns} rows={data.rows as PaymentRow[]} />
      ) : (
        <DataTable columns={columns} rows={data.rows as SalesRow[]} totals={s ? ['Total', ...(group === 'product' ? [''] : []), s.bills, formatPKR(s.gross), formatPKR(s.discount), formatPKR(s.returns), formatPKR(s.net), ...(canCost ? [formatPKR(s.cost ?? 0), formatPKR(s.profit ?? 0), s.margin !== null ? `${s.margin}` : ''] : [])] : undefined} />
      )}
      <p className="text-xs text-muted-foreground">Net sales = after discounts and returns. Each figure stays on the day it was entered: a return lowers the day it was taken back, never the day of the sale, so past days don’t change. Profit uses the cost of the batches actually sold.</p>
    </div>
  );
}

function StockReport({ scope, scopeLabel, several }: Props) {
  const [group, setGroup] = useGroup('product', several);
  const data = useLoad<{ rows: ValuationRow[]; totals: Record<string, number> }>('/reports/stock-valuation', { group, branches: scope }, [group, scope]);
  const columns: ExportColumn<ValuationRow>[] = [
    { header: { product: 'Product', category: 'Category', manufacturer: 'Manufacturer', branch: 'Branch' }[group] ?? '', value: (r) => r.label, width: 32 },
    ...(group === 'product' ? [{ header: 'Code', value: (r: ValuationRow) => r.code }, { header: 'Sellable qty', value: (r: ValuationRow) => r.sellable, type: 'number' as const }, { header: 'Expired qty', value: (r: ValuationRow) => r.expired, type: 'number' as const }]
      : [{ header: 'Products', value: (r: ValuationRow) => r.products, type: 'number' as const }]),
    { header: 'Value at cost', value: (r) => rupees(r.cost_value), type: 'money' },
    { header: 'of which expired', value: (r) => rupees(r.expired_value), type: 'money' },
    { header: 'Value at MRP', value: (r) => rupees(r.mrp_value), type: 'money' },
    { header: 'Value at selling price', value: (r) => rupees(r.retail_value), type: 'money' },
  ];
  const t = data?.totals;
  const totals = t ? ['Total', ...(group === 'product' ? ['', '', ''] : ['']), t.cost_value / 100, t.expired_value / 100, t.mrp_value / 100, t.retail_value / 100] : undefined;
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <FilterSelect label="Group" value={group} onChange={(v) => setGroup(v || 'product')} options={[{ value: 'product', label: 'By product' }, { value: 'category', label: 'By category' }, { value: 'manufacturer', label: 'By manufacturer' }, ...(several ? [{ value: 'branch', label: 'By branch' }] : [])]} className="w-48" />
        <ExportMenu build={() => data && { filename: `stock_value_${group}_${ymd(new Date())}`, heading: `Stock value — ${format(new Date(), 'dd MMM yyyy')}`, subheading: scopeLabel, tables: [{ title: 'Stock value', columns, rows: data.rows, totals }] }} disabled={!data?.rows.length} />
      </div>
      {t && (
        <div className="grid gap-3 grid-cols-2 lg:grid-cols-4">
          <Stat label="At cost" value={formatPKR(t.cost_value)} /><Stat label="Expired (at cost)" value={formatPKR(t.expired_value)} />
          <Stat label="At MRP" value={formatPKR(t.mrp_value)} /><Stat label="At selling price" value={formatPKR(t.retail_value)} sub={t.cost_value ? `${Math.round(((t.retail_value - t.cost_value) / Math.max(1, t.retail_value)) * 100)}% potential margin` : undefined} />
        </div>
      )}
      {!data ? <TableSkeleton columns={6} /> : data.rows.length === 0 ? <EmptyState title="No stock" /> : (
        <DataTable columns={columns} rows={data.rows} totals={totals?.map((v) => (typeof v === 'number' ? formatPKR(Math.round(v * 100)) : v))} />
      )}
    </div>
  );
}

type RegisterType = 'sale' | 'void' | 'return';
const TYPE_LABEL: Record<RegisterType, string> = { sale: 'Sale', void: 'Void', return: 'Return' };
interface RegisterRow {
  type: RegisterType; sale_id: number; number: string; date: string; time: string; branch: string; cashier: string | null; customer: string | null;
  code: string; product: string; unit: string; quantity: number; rate: number; gross: number; discount_percent: number;
  deal_discount: number; bill_discount: number; discount: number; amount: number; cost: number | null; profit: number | null;
  payment: string; payments: Record<string, number>;
}
interface RegisterTotals {
  lines: number; bills: number; gross: number; discount: number; amount: number; cost: number | null; profit: number | null;
  sales: number; voids: number; void_bills: number; returns: number; return_count: number; payments: Record<string, number>;
}
interface PayMethod { method: string; label: string }

/** Every line sold (+), voided (−) and returned (−, on the day of the return), each with its bill number and type — searchable, paged, exportable in full. */
function RegisterReport({ scope, scopeLabel, several }: Props) {
  const { hasPermission } = useAuth();
  const canCost = hasPermission('stock:view-cost');
  const navigate = useNavigate();
  const [range, setRange] = useState<DateRange>({ from: new Date(), to: new Date() });
  const [search, setSearch] = useState('');
  const [q, setQ] = useState('');
  const [type, setType] = useState('');
  const [page, setPage] = useState(1);
  useEffect(() => { const t = setTimeout(() => { setQ(search.trim()); setPage(1); }, 300); return () => clearTimeout(t); }, [search]);
  const from = ymd(range.from), to = ymd(range.to);
  const params = { from, to, branches: scope, search: q || undefined, type: type || undefined };
  const data = useLoad<Paginated<RegisterRow> & { totals: RegisterTotals; methods: PayMethod[] }>('/reports/sales-register', { ...params, page }, [from, to, scope, q, type, page]);
  const t = data?.totals;
  const discountText = (r: RegisterRow) => [r.discount_percent ? `${r.discount_percent}%` : '', r.deal_discount ? `deal ${formatPKR(r.deal_discount)}` : '', r.bill_discount ? `bill ${formatPKR(r.bill_discount)}` : ''].filter(Boolean).join(' · ');
  const columns: ExportColumn<RegisterRow>[] = [
    { header: 'Date', value: (r) => formatDate(r.date) }, { header: 'Time', value: (r) => r.time }, { header: 'Type', value: (r) => TYPE_LABEL[r.type] }, { header: 'Bill no.', value: (r) => r.number },
    ...(several ? [{ header: 'Branch', value: (r: RegisterRow) => r.branch }] : []),
    { header: 'Cashier', value: (r) => r.cashier ?? '' }, { header: 'Customer / patient', value: (r) => r.customer ?? '' },
    { header: 'Code', value: (r) => r.code }, { header: 'Product', value: (r) => r.product, width: 30 }, { header: 'Pack', value: (r) => r.unit },
    { header: 'Qty', value: (r) => r.quantity, type: 'number' }, { header: 'Rate', value: (r) => rupees(r.rate), type: 'money' },
    { header: 'Gross', value: (r) => rupees(r.gross), type: 'money' }, { header: 'Discount', value: (r) => rupees(r.discount), type: 'money' },
    { header: 'Discount detail', value: discountText }, { header: 'Amount', value: (r) => rupees(r.amount), type: 'money' },
    ...(canCost ? [{ header: 'Cost', value: (r: RegisterRow) => rupees(r.cost), type: 'money' as const }, { header: 'Profit', value: (r: RegisterRow) => rupees(r.profit), type: 'money' as const }] : []),
  ];
  // One amount column per payment method used in the period (Cash, Card, JazzCash…).
  const payColumns = (methods: PayMethod[]): ExportColumn<RegisterRow>[] =>
    methods.map((m) => ({ header: m.label, value: (r: RegisterRow) => (r.payments[m.method] ? rupees(r.payments[m.method]) : ''), type: 'money' as const }));
  const exportDoc = async (): Promise<ExportDocument | null> => {
    const res = (await api.get<{ data: RegisterRow[]; methods: PayMethod[] }>('/reports/sales-register', { params: { ...params, all: 1 } })).data;
    const all = res.data;
    return { filename: `sales_register_${from}_${to}`, heading: `Sales register — ${format(range.from, 'dd MMM yyyy')} to ${format(range.to, 'dd MMM yyyy')}`, subheading: scopeLabel,
      tables: [{ title: 'Sales register', columns: [...columns, ...payColumns(res.methods)], rows: all }] };
  };
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end justify-between gap-3 rounded-xl border bg-card p-3">
        <DateRangeFilter value={range} onChange={(r) => { setRange(r); setPage(1); }} />
        <div className="flex flex-1 flex-wrap justify-end gap-2">
          <div className="w-64"><SearchInput value={search} onChange={setSearch} placeholder="Bill no., product, customer…" /></div>
          <FilterSelect label="Sales, voids & returns" value={type} onChange={(v) => { setType(v); setPage(1); }} options={[{ value: 'sale', label: 'Sales only' }, { value: 'void', label: 'Voids only' }, { value: 'return', label: 'Returns only' }]} className="w-52" />
          <ExportMenu build={exportDoc} disabled={!data?.total} />
        </div>
      </div>
      {t && (
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
          <Stat label="Sales" value={formatPKR(t.sales)} sub={`${t.bills} bills`} />
          <Stat label="Voids" value={formatPKR(t.voids)} sub={`${t.void_bills} bill${t.void_bills === 1 ? '' : 's'}`} />
          <Stat label="Returns" value={formatPKR(t.returns)} sub={`${t.return_count} return${t.return_count === 1 ? '' : 's'}`} />
          <Stat label="Net" value={formatPKR(t.amount)} sub={`discounts ${formatPKR(t.discount)} · ${t.lines} lines`} />
          {t.profit !== null && <Stat label="Profit" value={formatPKR(t.profit)} sub={`cost ${formatPKR(t.cost ?? 0)}`} />}
        </div>
      )}
      {data && data.methods.length > 0 && (
        <div className="flex flex-wrap gap-x-6 gap-y-1 rounded-xl border bg-card px-4 py-2.5 text-sm">
          <span className="text-muted-foreground">Taken, net of voids and refunds:</span>
          {data.methods.map((m) => <span key={m.method}>{m.label} <b className={cn('tabular-nums', (t?.payments[m.method] ?? 0) < 0 && 'text-destructive')}>{formatPKR(t?.payments[m.method] ?? 0)}</b></span>)}
        </div>
      )}
      {!data ? <TableSkeleton columns={10} /> : data.data.length === 0 ? <EmptyState title="Nothing in this period" /> : (
        <div className="overflow-x-auto rounded-xl border">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Bill</TableHead><TableHead>Type</TableHead><TableHead>Product</TableHead><TableHead className="text-right">Qty</TableHead><TableHead className="text-right">Rate</TableHead>
<TableHead className="text-right">Discount</TableHead><TableHead className="text-right">Amount</TableHead>
                {canCost && <TableHead className="text-right">Profit</TableHead>}
                {data.methods.map((m) => <TableHead key={m.method} className="text-right">{m.label}</TableHead>)}
              </TableRow>
            </TableHeader>
            <TableBody>
              {data.data.map((r, i) => {
                const prev = data.data[i - 1];
                // One bill's lines of one kind at one moment are grouped under a single heading.
                const first = i === 0 || prev.sale_id !== r.sale_id || prev.type !== r.type || prev.date !== r.date || prev.time !== r.time;
                const minus = r.type !== 'sale';
                return (
                  <TableRow key={`${r.sale_id}-${r.type}-${i}`} className={cn(minus && 'bg-destructive/5', !first && 'border-t-0')}>
                    <TableCell className="whitespace-nowrap text-sm">
                      {first && <>
                        <button type="button" className="font-mono text-xs underline" onClick={() => navigate(`/sales?search=${encodeURIComponent(r.number)}`)}>{r.number}</button>
                        {several && <StatusBadge status={r.branch} variant="outline" className="ml-1" />}
                        <div className="text-xs text-muted-foreground">{formatDate(r.date)} {r.time} · {r.cashier}{r.customer && ` · ${r.customer}`}</div>
                      </>}
                    </TableCell>
                    <TableCell className="text-sm">{first && <StatusBadge status={TYPE_LABEL[r.type]} variant={r.type === 'sale' ? 'outline' : 'destructive'} />}</TableCell>
                    <TableCell className="text-sm"><div className="font-medium">{r.product}</div><div className="text-xs text-muted-foreground">{r.code}</div></TableCell>
                    <TableCell className="text-right text-sm tabular-nums whitespace-nowrap">{r.quantity} {r.unit}</TableCell>
                    <TableCell className="text-right text-sm tabular-nums money">{formatPKR(r.rate)}</TableCell>
                    <TableCell className="text-right text-sm tabular-nums money">{r.discount ? <>{formatPKR(-r.discount)}<div className="text-xs text-muted-foreground">{discountText(r)}</div></> : '—'}</TableCell>
                    <TableCell className={cn('text-right text-sm font-medium tabular-nums', minus && 'text-destructive')}>{formatPKR(r.amount)}</TableCell>
                    {canCost && <TableCell className="text-right text-sm tabular-nums money">{r.profit !== null ? formatPKR(r.profit) : '—'}</TableCell>}
                    {data.methods.map((m) => (
                      <TableCell key={m.method} className={cn('text-right text-sm tabular-nums', (r.payments[m.method] ?? 0) < 0 && 'text-destructive')}>
                        {r.payments[m.method] ? formatPKR(r.payments[m.method]) : ''}
                      </TableCell>
                    ))}
                  </TableRow>
                );
              })}
            </TableBody>
          </Table>
        </div>
      )}
      {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
      <p className="text-xs text-muted-foreground">Sales are plus; voids and returns are minus, on the day they happened, with the bill’s own number — a return counts on the day it is taken back, not the day of the sale. Amounts are before bill rounding. Payment columns spread each bill’s payments over its lines in proportion to their amounts; a return is refunded in its refund method’s column. Export gives every row of the period, not just this page.</p>
    </div>
  );
}

interface MovementRow {
  product_id: number; code: string; name: string; units: { name: string; multiplier: number }[];
  opening: number; purchased: number; sold: number; customer_returns: number; supplier_returns: number; expired: number; adjusted: number; closing: number;
}

/** Opening → in / out by kind → closing per product, in packs. Every column comes from the stock ledger, so each row adds up. */
function MovementReport({ scope, scopeLabel }: Props) {
  const [range, setRange] = useState<DateRange>({ from: startOfMonth(new Date()), to: new Date() });
  const [search, setSearch] = useState('');
  const [q, setQ] = useState('');
  useEffect(() => { const t = setTimeout(() => setQ(search.trim()), 300); return () => clearTimeout(t); }, [search]);
  const from = ymd(range.from), to = ymd(range.to);
  const data = useLoad<{ rows: MovementRow[] }>('/reports/stock-movement', { from, to, branches: scope, search: q || undefined }, [from, to, scope, q]);
  const packs = (n: number, r: MovementRow) => (n === 0 ? '' : (n < 0 ? '−' : '') + packBreakdown(Math.abs(n), r.units));
  const cols: { key: keyof MovementRow; label: string; sign?: '+' | '−' }[] = [
    { key: 'opening', label: 'Opening' }, { key: 'purchased', label: 'Purchased', sign: '+' }, { key: 'customer_returns', label: 'Customer returns', sign: '+' },
    { key: 'sold', label: 'Sold', sign: '−' }, { key: 'supplier_returns', label: 'Returned to supplier', sign: '−' }, { key: 'expired', label: 'Expired', sign: '−' },
    { key: 'adjusted', label: 'Adjusted / entered', sign: '+' }, { key: 'closing', label: 'Closing' },
  ];
  const columns: ExportColumn<MovementRow>[] = [
    { header: 'Product', value: (r) => r.name, width: 30 }, { header: 'Code', value: (r) => r.code },
    ...cols.map((c) => ({ header: c.label, value: (r: MovementRow) => packs(r[c.key] as number, r) })),
    ...cols.map((c) => ({ header: `${c.label} (units)`, value: (r: MovementRow) => r[c.key] as number, type: 'number' as const })),
  ];
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end justify-between gap-3 rounded-xl border bg-card p-3">
        <DateRangeFilter value={range} onChange={setRange} />
        <div className="flex flex-1 justify-end gap-2">
          <div className="w-64"><SearchInput value={search} onChange={setSearch} placeholder="Product name or code…" /></div>
          <ExportMenu build={() => data && { filename: `stock_movement_${from}_${to}`, heading: `Stock movement — ${format(range.from, 'dd MMM yyyy')} to ${format(range.to, 'dd MMM yyyy')}`, subheading: scopeLabel, tables: [{ title: 'Stock movement', columns, rows: data.rows }] }} disabled={!data?.rows.length} />
        </div>
      </div>
      {!data ? <TableSkeleton columns={9} /> : data.rows.length === 0 ? <EmptyState title="No stock in this period" /> : (
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead className="min-w-48">Product</TableHead>
                {cols.map((c) => <TableHead key={c.key} className={cn('text-right whitespace-nowrap', (c.key === 'opening' || c.key === 'closing') && 'bg-muted/50')}>{c.sign && <span className="text-muted-foreground">{c.sign} </span>}{c.label}</TableHead>)}
              </TableRow>
            </TableHeader>
            <TableBody>
              {data.rows.map((r) => (
                <TableRow key={r.product_id}>
                  <TableCell><div className="font-medium">{r.name}</div><div className="text-xs text-muted-foreground">{r.code}</div></TableCell>
                  {cols.map((c) => {
                    const v = r[c.key] as number;
                    return <TableCell key={c.key} className={cn('text-right text-sm tabular-nums whitespace-nowrap', (c.key === 'opening' || c.key === 'closing') && 'bg-muted/50 font-medium', c.key === 'expired' && v > 0 && 'text-destructive')}>{c.key === 'opening' || c.key === 'closing' ? packBreakdown(Math.max(0, v), r.units) || '0' : packs(v, r) || '—'}</TableCell>;
                  })}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}
      <p className="text-xs text-muted-foreground">Opening + purchased + customer returns − sold − returned to supplier − expired ± adjusted = closing. Sold is net of voided bills; purchased is net of reversed GRNs; “adjusted / entered” covers stock adjustments, shelf counts and opening stock entered.</p>
    </div>
  );
}

function SlowReport({ scope, scopeLabel }: Props) {
  const [days, setDays] = useState('90');
  const [only, setOnly] = useState('');
  const data = useLoad<{ days: number; rows: SlowRow[]; dead_value: number | null }>('/reports/slow-moving', { days, branches: scope }, [days, scope]);
  const rows = (data?.rows ?? []).filter((r) => !only || r.status === only);
  const columns: ExportColumn<SlowRow>[] = [
    { header: 'Product', value: (r) => r.name, width: 32 }, { header: 'Code', value: (r) => r.code },
    { header: 'On hand', value: (r) => packBreakdown(r.on_hand, r.units) }, { header: 'Value at cost', value: (r) => rupees(r.value), type: 'money' },
    { header: `Sold in ${days} days`, value: (r) => packBreakdown(r.sold, r.units) }, { header: 'Last sold', value: (r) => (r.last_sold ? formatDate(r.last_sold) : 'Never') },
    { header: 'Days of stock', value: (r) => r.cover_days ?? '∞' }, { header: 'Next expiry', value: (r) => (r.next_expiry ? formatDate(r.next_expiry) : '') },
    { header: 'Days in stock', value: (r) => r.days_in_stock, type: 'number' }, { header: 'Status', value: (r) => r.status },
  ];
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <FilterSelect label="Period" value={days} onChange={(v) => setDays(v || '90')} options={[{ value: '30', label: 'Last 30 days' }, { value: '60', label: 'Last 60 days' }, { value: '90', label: 'Last 90 days' }, { value: '180', label: 'Last 180 days' }]} className="w-44" />
        <FilterSelect label="Products" value={only} onChange={setOnly} options={[{ value: 'dead', label: 'Dead (no sales)' }, { value: 'slow', label: 'Slow (over twice the period in stock)' }, { value: 'moving', label: 'Moving' }, { value: 'new', label: 'New (too recent to judge)' }]} className="w-64" />
        <div className="flex-1" />
        <ExportMenu build={() => data && { filename: `slow_stock_${days}d_${ymd(new Date())}`, heading: `Dead & slow stock — sales in the last ${days} days`, subheading: scopeLabel, tables: [{ title: 'Dead & slow', columns, rows }] }} disabled={!rows.length} />
      </div>
      {data?.dead_value != null && <p className="text-sm">Money tied up in stock that hasn’t sold for {days} days: <b>{formatPKR(data.dead_value)}</b>. Return it to the supplier, move it to a branch that sells it, or stop reordering.</p>}
      {!data ? <TableSkeleton columns={7} /> : rows.length === 0 ? <EmptyState title="Nothing here" /> : (
        <div className="overflow-x-auto">
          <Table>
            <TableHeader><TableRow><TableHead>Product</TableHead><TableHead>On hand</TableHead><TableHead className="text-right">Value</TableHead><TableHead>Sold</TableHead><TableHead>Last sold</TableHead><TableHead className="text-right">Days of stock</TableHead><TableHead>Status</TableHead></TableRow></TableHeader>
            <TableBody>
              {rows.map((r) => (
                <TableRow key={r.product_id}>
                  <TableCell><div className="font-medium">{r.name}</div><div className="text-xs text-muted-foreground">{r.code}{r.next_expiry && ` · next expiry ${formatDate(r.next_expiry)}`}</div></TableCell>
                  <TableCell className="text-sm">{packBreakdown(r.on_hand, r.units)}</TableCell>
                  <TableCell className="text-right tabular-nums money">{r.value !== null ? formatPKR(r.value) : '—'}</TableCell>
                  <TableCell className="text-sm">{r.sold ? packBreakdown(r.sold, r.units) : '—'}</TableCell>
                  <TableCell className="text-sm">{r.last_sold ? formatDate(r.last_sold) : 'Never'}</TableCell>
                  <TableCell className="text-right tabular-nums">{r.cover_days ?? '∞'}</TableCell>
                  <TableCell><StatusBadge status={r.status} variant={r.status === 'dead' ? 'destructive' : r.status === 'slow' ? 'outline' : 'secondary'} />{r.days_in_stock < Number(days) && <div className="text-xs text-muted-foreground">{r.days_in_stock} days in stock</div>}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}
    </div>
  );
}

function PurchaseReport({ scope, scopeLabel, several }: Props) {
  const [range, setRange] = useState<DateRange>({ from: startOfMonth(new Date()), to: new Date() });
  const [group, setGroup] = useGroup('supplier', several);
  const from = ymd(range.from), to = ymd(range.to);
  const data = useLoad<{ rows: PurchaseRow[]; totals: { amount: number; bonus_value: number; lines: number } }>('/reports/purchases', { from, to, group, branches: scope }, [from, to, group, scope]);
  const columns: ExportColumn<PurchaseRow>[] = [
    { header: { supplier: 'Supplier', product: 'Product', branch: 'Branch' }[group] ?? '', value: (r) => r.label, width: 32 },
    ...(group === 'product' ? [{ header: 'Code', value: (r: PurchaseRow) => r.code }] : []),
    { header: 'GRNs', value: (r) => r.grns, type: 'number' }, { header: 'Lines', value: (r) => r.lines, type: 'number' },
    { header: 'Units received', value: (r) => r.qty, type: 'number' }, { header: 'of which free', value: (r) => r.bonus_qty, type: 'number' },
    { header: 'Amount', value: (r) => rupees(r.amount), type: 'money' }, { header: 'Value of free goods', value: (r) => rupees(r.bonus_value), type: 'money' },
  ];
  const t = data?.totals;
  const totals = t ? ['Total', ...(group === 'product' ? [''] : []), '', t.lines, '', '', formatPKR(t.amount), formatPKR(t.bonus_value)] : undefined;
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end justify-between gap-3 rounded-xl border bg-card p-3">
        <DateRangeFilter value={range} onChange={setRange} />
        <div className="flex gap-2">
          <FilterSelect label="Group" value={group} onChange={(v) => setGroup(v || 'supplier')} options={[{ value: 'supplier', label: 'By supplier' }, { value: 'product', label: 'By product' }, ...(several ? [{ value: 'branch', label: 'By branch' }] : [])]} className="w-44" />
          <ExportMenu build={() => data && { filename: `purchases_${group}_${from}_${to}`, heading: `Purchases by ${group} — ${format(range.from, 'dd MMM yyyy')} to ${format(range.to, 'dd MMM yyyy')}`, subheading: scopeLabel,
            tables: [{ title: 'Purchases', columns, rows: data.rows, totals: t ? ['Total', ...(group === 'product' ? [''] : []), '', t.lines, '', '', t.amount / 100, t.bonus_value / 100] : undefined }] }} disabled={!data?.rows.length} />
        </div>
      </div>
      {!data ? <TableSkeleton columns={6} /> : data.rows.length === 0 ? <EmptyState title="Nothing received in this period" /> : <DataTable columns={columns} rows={data.rows} totals={totals} />}
      <p className="text-xs text-muted-foreground">Goods received by invoice date; a GRN reversed later shows as a minus on the day it was reversed. Units are base units (tablets, bottles…). Free goods are valued at the invoice rate.</p>
    </div>
  );
}

function PriceReport() {
  const { hasPermission } = useAuth();
  const [search, setSearch] = useState('');
  const [onlyOverridden, setOnlyOverridden] = useState(false);
  const [allPacks, setAllPacks] = useState(false);
  const [page, setPage] = useState(1);
  const [data, setData] = useState<{ lists: { id: number; name: string; is_main: boolean; discount_percent: number | null }[]; rows: Paginated<PriceCompareRow> } | null>(null);
  useEffect(() => { setPage(1); }, [search, onlyOverridden, allPacks]);
  useEffect(() => {
    const t = setTimeout(() => api.get('/reports/price-lists', { params: { search: search.trim() || undefined, only_overridden: onlyOverridden ? 1 : undefined, all_packs: allPacks ? 1 : undefined, page } })
      .then((r) => setData(r.data)).catch((err) => showErrorToast(err, 'Failed to load')), 200);
    return () => clearTimeout(t);
  }, [search, onlyOverridden, allPacks, page]);
  const canCost = hasPermission('stock:view-cost');
  const main = data?.lists.find((l) => l.is_main);
  const columns: ExportColumn<PriceCompareRow>[] = data ? [
    { header: 'Product', value: (r) => r.name, width: 30 }, { header: 'Code', value: (r) => r.code }, { header: 'Pack', value: (r) => `${r.unit} x${r.multiplier}` },
    ...data.lists.map((l) => ({ header: l.name, value: (r: PriceCompareRow) => rupees(r.prices[l.id]), type: 'money' as const })),
    ...(canCost ? [{ header: 'Latest cost', value: (r: PriceCompareRow) => rupees(r.cost), type: 'money' as const }, { header: 'Margin %', value: (r: PriceCompareRow) => r.margin, type: 'number' as const }] : []),
  ] : [];
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <div className="min-w-48 flex-1"><SearchInput value={search} onChange={setSearch} placeholder="Product…" /></div>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={onlyOverridden} onChange={(e) => setOnlyOverridden(e.target.checked)} />Only packs with an override price</label>
        <label className="flex items-center gap-2 text-sm" title="Packs without a price of their own are worked out from another pack (a strip from its box)"><input type="checkbox" className="size-4" checked={allPacks} onChange={(e) => setAllPacks(e.target.checked)} />Also packs priced from another pack</label>
        <ExportMenu build={() => data && { filename: `price_lists_${ymd(new Date())}`, heading: 'Price list comparison', subheading: data.rows.last_page > 1 ? `Page ${data.rows.current_page} of ${data.rows.last_page}` : undefined, tables: [{ title: 'Prices', columns, rows: data.rows.data }] }} disabled={!data?.rows.data.length} />
      </div>
      {!data ? <TableSkeleton columns={5} /> : data.rows.data.length === 0 ? <EmptyState title="No products" /> : (
        <>
          <div className="overflow-x-auto">
            <Table>
              <TableHeader><TableRow><TableHead>Product</TableHead><TableHead>Pack</TableHead>{data.lists.map((l) => <TableHead key={l.id} className="text-right">{l.name}{l.discount_percent ? ` (−${l.discount_percent}%)` : ''}</TableHead>)}{canCost && <><TableHead className="text-right">Latest cost</TableHead><TableHead className="text-right">Margin</TableHead></>}</TableRow></TableHeader>
              <TableBody>
                {data.rows.data.map((r) => (
                  <TableRow key={r.product_unit_id}>
                    <TableCell><div className="font-medium">{r.name}</div><div className="text-xs text-muted-foreground">{r.code}</div></TableCell>
                    <TableCell className="text-sm">{r.unit} ×{r.multiplier}</TableCell>
                    {data.lists.map((l) => {
                      const p = r.prices[l.id];
                      const m = main ? r.prices[main.id] : null;
                      return <TableCell key={l.id} className={cn('text-right tabular-nums', !l.is_main && p !== null && m !== null && p !== m && (p < m ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600'))}>{p !== null ? formatPKR(p) : <span className="text-muted-foreground">{l.is_main ? '—' : 'main'}</span>}</TableCell>;
                    })}
                    {canCost && <><TableCell className="text-right tabular-nums money">{r.cost !== null ? formatPKR(r.cost) : '—'}</TableCell><TableCell className={cn('text-right tabular-nums', r.margin !== null && r.margin < 10 && 'text-destructive')}>{r.margin !== null ? `${r.margin}%` : '—'}</TableCell></>}
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          <Pager page={data.rows.current_page} lastPage={data.rows.last_page} total={data.rows.total} onChange={setPage} />
        </>
      )}
      <p className="text-xs text-muted-foreground">Override lists show only their own prices (“main” = falls back to the main list, before any list discount). Packs without a price of their own (a strip when only the box is priced) are hidden — the till works their price out from the priced pack. Margins under 10% are red.</p>
    </div>
  );
}

function Stat({ label, value, sub }: { label: string; value: string; sub?: string }) {
  return <div className="rounded-xl border bg-card p-3"><div className="text-xs text-muted-foreground">{label}</div><div className="text-xl font-semibold tabular-nums">{value}</div>{sub && <div className="text-xs text-muted-foreground">{sub}</div>}</div>;
}

/** A plain table driven by the same column list the export uses, so screen and file always match. */
function DataTable<T>({ columns, rows, totals }: { columns: ExportColumn<T>[]; rows: T[]; totals?: (string | number)[] }) {
  const right = (c: ExportColumn<T>) => c.type === 'money' || c.type === 'number';
  const show = (c: ExportColumn<T>, r: T) => {
    const v = c.value(r);
    if (v === null || v === undefined || v === '') return '—';
    return c.type === 'money' ? formatPKR(Math.round(Number(v) * 100)) : typeof v === 'number' ? v.toLocaleString('en-PK') : v;
  };
  return (
    <div className="overflow-x-auto">
      <Table>
        <TableHeader><TableRow>{columns.map((c) => <TableHead key={c.header} className={cn(right(c) && 'text-right')}>{c.header}</TableHead>)}</TableRow></TableHeader>
        <TableBody>
          {rows.map((r, i) => <TableRow key={i}>{columns.map((c, j) => <TableCell key={c.header} className={cn('text-sm', right(c) && 'text-right tabular-nums', j === 0 && 'font-medium')}>{show(c, r)}</TableCell>)}</TableRow>)}
          {totals && <TableRow className="font-semibold">{totals.map((v, i) => <TableCell key={i} className={cn('text-sm', i > 0 && 'text-right tabular-nums')}>{typeof v === 'number' ? v.toLocaleString('en-PK') : v}</TableCell>)}</TableRow>}
        </TableBody>
      </Table>
    </div>
  );
}
