import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { formatDateTime, formatPKR } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import type { Product } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { FilterSelect } from '@/components/ReportFilters';
import { ProductSearch } from '@/components/ProductSearch';
import { Pager } from '@/components/Pager';
import { cn } from '@/lib/utils';
import { X } from '@phosphor-icons/react';

interface Movement {
  id: number; created_at: string; source: string; qty: number; reserve_change: number; balance_after: number; unit_cost: number | null;
  product: { id: number; code: string; name: string }; batch: { batch_no: string; expiry_date: string | null };
  reference_type: string | null; reference_id: number | null; note: string | null; user: string | null;
}
const SOURCES = ['opening', 'grn', 'sale', 'sale-return', 'void', 'adjustment', 'expiry', 'purchase-return', 'count', 'transfer-out', 'transfer-in', 'move'];
const label = (s: string) => s.charAt(0).toUpperCase() + s.slice(1).replace('-', ' ');

/** Every stock change in this branch, newest first. Base units; balance is the batch's after the change. */
export function StockLedgerPage() {
  const { hasPermission, branch } = useAuth();
  const canCost = hasPermission('stock:view-cost');
  const [params, setParams] = useSearchParams();
  const productId = params.get('product_id');
  const [productName, setProductName] = useState('');
  const [source, setSource] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Paginated<Movement> | null>(null);
  const [loading, setLoading] = useState(true);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setData((await api.get<Paginated<Movement>>('/stock/movements', { params: { page, product_id: productId || undefined, source: source || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the ledger');
    } finally {
      setLoading(false);
    }
  }, [page, productId, source, branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { load(); }, [load]);
  useEffect(() => { setPage(1); }, [productId, source, branch?.id]);
  useEffect(() => { if (data?.data[0] && productId) setProductName(data.data[0].product.name); }, [data, productId]);

  const pick = (p: Product) => { setProductName(p.display_name); setParams({ product_id: String(p.id) }); };
  const rows = data?.data ?? [];

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Stock ledger" description="Every stock change, by batch. Quantities in each product's smallest unit." />
      <div className="flex flex-wrap items-center gap-2">
        {productId ? (
          <div className="flex items-center gap-1 rounded-md border px-2 h-9 text-sm">{productName || `Product #${productId}`}<Button variant="ghost" size="sm" onClick={() => { setParams({}); setProductName(''); }} aria-label="Clear"><X className="size-3.5" /></Button></div>
        ) : <div className="w-72"><ProductSearch onPick={pick} placeholder="Filter by product…" /></div>}
        <FilterSelect label="Types" value={source} onChange={setSource} options={SOURCES.map((s) => ({ value: s, label: label(s) }))} />
      </div>

      {loading && !data ? <TableSkeleton columns={6} /> : rows.length === 0 ? <EmptyState title="No movements" /> : (
        <>
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>When</TableHead><TableHead>Product</TableHead><TableHead>Batch</TableHead><TableHead>Type</TableHead>
                <TableHead className="text-right">Change</TableHead><TableHead className="text-right">Balance</TableHead>
                {canCost && <TableHead className="text-right">Cost / unit</TableHead>}<TableHead>By</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((m) => (
                <TableRow key={m.id}>
                  <TableCell className="text-xs whitespace-nowrap">{formatDateTime(m.created_at)}</TableCell>
                  <TableCell className="text-sm">{m.product.name}<div className="text-xs text-muted-foreground">{m.product.code}</div></TableCell>
                  <TableCell className="text-sm">{m.batch.batch_no || '—'}</TableCell>
                  <TableCell className="text-sm">{label(m.source)}{m.reference_id && <span className="text-xs text-muted-foreground"> #{m.reference_id}</span>}{m.note && <div className="text-xs text-muted-foreground">{m.note}</div>}</TableCell>
                  <TableCell className={cn('text-right tabular-nums', m.qty < 0 ? 'text-destructive' : 'text-emerald-600 dark:text-emerald-400')}>
                    {m.source === 'move'
                      ? <span className="text-muted-foreground">{Math.abs(m.reserve_change)} {m.reserve_change < 0 ? '→ shelf' : '→ back store'}</span>
                      : <>{m.qty > 0 ? '+' : ''}{m.qty}</>}
                  </TableCell>
                  <TableCell className="text-right tabular-nums">{m.balance_after}</TableCell>
                  {canCost && <TableCell className="text-right text-sm money">{m.unit_cost !== null ? formatPKR(Math.round(m.unit_cost)) : '—'}</TableCell>}
                  <TableCell className="text-sm text-muted-foreground">{m.user ?? '—'}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
          {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
        </>
      )}
    </div>
  );
}
