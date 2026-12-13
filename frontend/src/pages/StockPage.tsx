import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatDateTime, formatPKR } from '@/lib/format';
import { packBreakdown, qtyText } from '@/lib/qty';
import type { Paginated } from '@/types/auth';
import { STOCK_STATUS, type BatchRow, type StockRow } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PurchaseHistory } from '@/components/purchasing/PurchaseHistory';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { FormField } from '@/components/FormField';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { ExpiryText } from '@/components/ExpiryText';
import { FilterSelect } from '@/components/ReportFilters';
import { Pager } from '@/components/Pager';
import { cn } from '@/lib/utils';
import { StatTiles } from '@/components/StatTiles';
import { Package, Warning, XCircle, CalendarX } from '@phosphor-icons/react';

interface Alerts { in_stock: number; value?: number; out_of_stock: number; low_stock: number; expired: { batches: number }; near_expiry: { days: number; batches: number }[] }

interface Detail extends StockRow {
  batches: BatchRow[];
  other_branches: { id: number; code: string; name: string; sellable: number }[];
}
interface Movement { id: number; created_at: string; source: string; qty: number; balance_after: number; batch: { batch_no: string }; note: string | null; user: string | null }

const STATUSES = [
  { value: 'in_stock', label: 'In stock' },
  { value: 'low', label: 'Low stock' },
  { value: 'out', label: 'Out of stock' },
  { value: 'expired', label: 'Has expired stock' },
];

export function StockPage() {
  const { hasPermission, branch } = useAuth();
  const canLevels = hasPermission('stock:levels');
  const canCost = hasPermission('stock:view-cost');
  const [params, setParams] = useSearchParams();
  const status = params.get('status') ?? '';
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Paginated<StockRow> | null>(null);
  const [loading, setLoading] = useState(true);
  const [openId, setOpenId] = useState<number | null>(null);
  const [alerts, setAlerts] = useState<Alerts | null>(null);
  const navigate = useNavigate();
  useEffect(() => {
    api.get<Alerts>('/stock/alerts').then((r) => setAlerts(r.data)).catch(() => setAlerts(null));
  }, [branch?.id]);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setData((await api.get<Paginated<StockRow>>('/stock', { params: { page, per_page: 50, status: status || undefined, search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load stock');
    } finally {
      setLoading(false);
    }
  }, [page, status, search, branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);
  useEffect(() => { setPage(1); }, [search, status, branch?.id]);

  const rows = data?.data ?? [];

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Stock" description={`What ${branch?.name ?? 'this branch'} has on hand. Expired stock is not counted as sellable.`} />
      {alerts && (() => {
        const filter = (v: string) => setParams(status === v ? {} : { status: v });
        const soon = alerts.near_expiry[alerts.near_expiry.length - 1];
        return (
          <StatTiles tiles={[
            { key: 'in', icon: Package, tone: 'good', label: alerts.value !== undefined ? 'Stock value' : 'In stock',
              value: alerts.value !== undefined ? formatPKR(alerts.value) : String(alerts.in_stock),
              sub: alerts.value !== undefined ? `${alerts.in_stock} products in stock` : 'products', onClick: () => filter('in_stock'), active: status === 'in_stock' },
            { key: 'low', icon: Warning, tone: 'warn', quiet: !alerts.low_stock, label: 'Low stock', value: String(alerts.low_stock), sub: 'at or below the min level',
              onClick: () => filter('low'), active: status === 'low' },
            { key: 'out', icon: XCircle, tone: 'bad', quiet: !alerts.out_of_stock, label: 'Out of stock', value: String(alerts.out_of_stock), sub: 'products this branch carries',
              onClick: () => filter('out'), active: status === 'out' },
            { key: 'exp', icon: CalendarX, tone: alerts.expired.batches ? 'bad' : 'warn', quiet: !alerts.expired.batches && !soon?.batches,
              label: soon ? `Expiring in ${soon.days} days` : 'Expiring', value: String(soon?.batches ?? 0),
              sub: alerts.expired.batches ? `${alerts.expired.batches} batches already expired` : 'batches · see the Expiry page', onClick: () => navigate('/expiry') },
          ]} />
        );
      })()}
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="Product, generic or code…" /></div>
        <FilterSelect label="Products" value={status} onChange={(v) => setParams(v ? { status: v } : {})} options={STATUSES} />
      </div>

      {loading && !data ? <TableSkeleton columns={5} /> : rows.length === 0 ? <EmptyState title="Nothing to show" description={status ? 'No products match this filter' : 'Enter opening stock to get started'}
        action={!status && !search && hasPermission('stock:opening-import') && <Link to="/opening-stock" className="inline-flex h-9 items-center rounded-md bg-accent px-4 text-sm font-medium text-accent-foreground hover:bg-accent/90">Enter opening stock</Link>} /> : (
        <>
          <ul className="md:hidden space-y-2">
            {rows.map((r) => (
              <li key={r.product_id}>
                <button type="button" onClick={() => setOpenId(r.product_id)} className="w-full text-left rounded-xl border bg-card p-3 space-y-1">
                  <div className="flex items-start justify-between gap-2">
                    <div className="font-medium">{r.name}</div>
                    <StatusBadge status={STOCK_STATUS[r.status].label} variant={STOCK_STATUS[r.status].variant} />
                  </div>
                  <div className="text-sm">{qtyText(r.sellable, r.units)}{r.in_reserve > 0 && <span className="text-xs text-muted-foreground"> · {packBreakdown(r.in_reserve, r.units)} in back store</span>}</div>
                  <div className="text-xs text-muted-foreground">{r.next_expiry && <>Next expiry <ExpiryText date={r.next_expiry} /> · </>}{r.rack && `Location ${r.rack}`}</div>
                </button>
              </li>
            ))}
          </ul>
          <div className="hidden md:block">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Product</TableHead>
                  <TableHead>Sellable</TableHead>
                  <TableHead>Min level</TableHead>
                  <TableHead>Next expiry</TableHead>
                  <TableHead>Location</TableHead>
                  {canCost && <TableHead className="text-right">Value</TableHead>}
                  <TableHead>Status</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {rows.map((r) => (
                  <TableRow key={r.product_id} className="cursor-pointer" onClick={() => setOpenId(r.product_id)}>
                    <TableCell>
                      <div className="font-medium">{r.name}</div>
                      <div className="text-xs text-muted-foreground">{r.code}{r.generic && ` · ${r.generic}`}</div>
                    </TableCell>
                    <TableCell className="text-sm">
                      {qtyText(r.sellable, r.units)}
                      {r.in_reserve > 0 && <div className="text-xs text-muted-foreground">{packBreakdown(r.in_reserve, r.units)} in back store</div>}
                      {r.expired_qty > 0 && <div className="text-xs text-destructive">+ {r.expired_qty.toLocaleString()} expired</div>}
                    </TableCell>
                    <TableCell className="text-sm text-muted-foreground">{r.min_stock ? packBreakdown(r.min_stock, r.units) : '—'}</TableCell>
                    <TableCell className="text-sm">{r.next_expiry ? <ExpiryText date={r.next_expiry} /> : '—'}</TableCell>
                    <TableCell className="text-sm">{r.rack ?? '—'}</TableCell>
                    {canCost && <TableCell className="text-right text-sm money">{r.value ? formatPKR(r.value) : '—'}</TableCell>}
                    <TableCell><StatusBadge status={STOCK_STATUS[r.status].label} variant={STOCK_STATUS[r.status].variant} /></TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
        </>
      )}

      <StockDetailSheet productId={openId} onClose={() => setOpenId(null)} canLevels={canLevels} canCost={canCost} onChanged={load} />
    </div>
  );
}

function StockDetailSheet({ productId, onClose, canLevels, canCost, onChanged }: {
  productId: number | null; onClose: () => void; canLevels: boolean; canCost: boolean; onChanged: () => void;
}) {
  const [detail, setDetail] = useState<Detail | null>(null);
  const [movements, setMovements] = useState<Movement[]>([]);
  const [levels, setLevels] = useState({ min: '', max: '', rack: '' });
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!productId) { setDetail(null); return; }
    Promise.all([
      api.get<Detail>(`/stock/products/${productId}`),
      api.get<Paginated<Movement>>('/stock/movements', { params: { product_id: productId, per_page: 15 } }),
    ]).then(([d, m]) => {
      setDetail(d.data);
      setMovements(m.data.data);
      setLevels({ min: String(d.data.min_stock || ''), max: d.data.max_stock === null ? '' : String(d.data.max_stock), rack: d.data.rack ?? '' });
    }).catch((err) => showErrorToast(err, 'Failed to load product stock'));
  }, [productId]);

  const saveLevels = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!detail) return;
    setSaving(true);
    try {
      await api.put('/stock/levels', { items: [{ product_id: detail.product_id, min_stock: Number(levels.min) || 0, max_stock: levels.max === '' ? null : Number(levels.max), rack: levels.rack.trim() || null }] });
      showToast('Levels saved', 'success');
      onChanged();
    } catch (err) {
      showErrorToast(err, 'Failed to save levels');
    } finally {
      setSaving(false);
    }
  };

  const smallest = detail?.units.slice().sort((a, b) => a.multiplier - b.multiplier)[0]?.name ?? 'units';
  const purchase = detail?.units.find((u) => u.is_purchase_unit) ?? detail?.units.slice().sort((a, b) => b.multiplier - a.multiplier)[0];

  return (
    <Sheet open={productId !== null} onOpenChange={(o) => !o && onClose()}>
      <SheetContent className="w-full sm:max-w-xl overflow-y-auto">
        <SheetHeader>
          <SheetTitle>{detail?.name ?? 'Loading…'}</SheetTitle>
          <SheetDescription>{detail && `${detail.code}${detail.manufacturer ? ` · ${detail.manufacturer}` : ''} · ${detail.units.map((u) => `${u.name} ×${u.multiplier}`).join(', ')}`}</SheetDescription>
        </SheetHeader>
        {detail && (
          <div className="space-y-5 px-4 pb-6 text-sm">
            <div className="grid grid-cols-2 gap-2">
              <div className="rounded-lg border p-3"><div className="text-xs text-muted-foreground">Sellable here</div><div className="font-semibold">{qtyText(detail.sellable, detail.units)}</div></div>
              <div className="rounded-lg border p-3"><div className="text-xs text-muted-foreground">Expired (not sellable)</div><div className={cn('font-semibold', detail.expired_qty > 0 && 'text-destructive')}>{qtyText(detail.expired_qty, detail.units)}</div></div>
            </div>
            {detail.other_branches.length > 0 && (
              <div className="text-xs text-muted-foreground">Other branches: {detail.other_branches.map((b) => `${b.code} ${packBreakdown(b.sellable, detail.units)}`).join(' · ')}</div>
            )}

            <div className="space-y-2">
              <div className="font-medium">Batches</div>
              {detail.batches.length === 0 ? <p className="text-muted-foreground">No stock in any batch.</p> : (
                <Table>
                  <TableHeader><TableRow><TableHead>Batch</TableHead><TableHead>Expiry</TableHead><TableHead className="text-right">Qty</TableHead>{canCost && <TableHead className="text-right">Cost / {smallest}</TableHead>}</TableRow></TableHeader>
                  <TableBody>
                    {detail.batches.map((b) => (
                      <TableRow key={b.id}>
                        <TableCell>{b.batch_no || '—'}</TableCell>
                        <TableCell><ExpiryText date={b.expiry_date} days={b.days_left} /></TableCell>
                        <TableCell className="text-right">{packBreakdown(b.qty_on_hand, detail.units)}{b.reserve_qty > 0 && <div className="text-xs text-muted-foreground">{packBreakdown(b.reserve_qty, detail.units)} in back store</div>}</TableCell>
                        {canCost && <TableCell className="text-right money">{b.unit_cost !== null ? formatPKR(Math.round(b.unit_cost)) : '—'}</TableCell>}
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              )}
            </div>

            <PurchaseHistory productId={detail.product_id} purchaseMultiplier={purchase?.multiplier ?? 1} purchaseUnit={purchase?.name ?? smallest} />

            <form onSubmit={saveLevels} className="space-y-2">
              <div className="font-medium">Levels in this branch <span className="font-normal text-muted-foreground">(in {smallest}s)</span></div>
              <div className="grid grid-cols-3 gap-2">
                <FormField label="Minimum"><Input type="number" min={0} value={levels.min} disabled={!canLevels} onChange={(e) => setLevels({ ...levels, min: e.target.value })} /></FormField>
                <FormField label="Maximum"><Input type="number" min={0} value={levels.max} disabled={!canLevels} onChange={(e) => setLevels({ ...levels, max: e.target.value })} /></FormField>
                <FormField label="Rack"><Input value={levels.rack} disabled={!canLevels} maxLength={30} onChange={(e) => setLevels({ ...levels, rack: e.target.value })} /></FormField>
              </div>
              <p className="text-xs text-muted-foreground">Minimum {Number(levels.min) ? `= ${packBreakdown(Number(levels.min), detail.units)}` : '0 = no low-stock alert'}.</p>
              {canLevels && <Button type="submit" size="sm" disabled={saving}>Save levels</Button>}
            </form>

            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <span className="font-medium">Recent movements</span>
                <Link to={`/stock-ledger?product_id=${detail.product_id}`} className="text-xs underline">Full ledger</Link>
              </div>
              {movements.length === 0 ? <p className="text-muted-foreground">None yet.</p> : (
                <ul className="divide-y rounded-lg border">
                  {movements.map((m) => (
                    <li key={m.id} className="flex items-center justify-between gap-2 px-3 py-1.5">
                      <div>
                        <div className="capitalize">{m.source.replace('-', ' ')} <span className="text-muted-foreground">· {m.batch.batch_no || 'no batch'}</span></div>
                        <div className="text-xs text-muted-foreground">{formatDateTime(m.created_at)}{m.user && ` · ${m.user}`}</div>
                      </div>
                      <div className={cn('font-medium tabular-nums', m.qty < 0 ? 'text-destructive' : 'text-emerald-600 dark:text-emerald-400')}>{m.qty > 0 ? '+' : ''}{m.qty}</div>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>
        )}
      </SheetContent>
    </Sheet>
  );
}
