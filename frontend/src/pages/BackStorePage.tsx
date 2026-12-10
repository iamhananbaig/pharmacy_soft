import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { packBreakdown, type UnitLike } from '@/lib/qty';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { MoveStockPanel } from '@/components/MoveStockPanel';
import { ArrowUp, MapPin } from '@phosphor-icons/react';

interface RefillRow {
  product: { id: number; code: string; name: string; units: UnitLike[] };
  rack: string | null; shelf: number; reserve: number; shelf_min: number | null;
  reason: 'empty' | 'low' | 'older_in_store';
  batches: { id: number; batch_no: string; expiry_date: string | null; shelf: number; reserve: number }[];
  suggest: { batch_id: number; qty: number }[];
}

const REASON: Record<RefillRow['reason'], string> = { empty: 'Shelf empty', low: 'Below shelf minimum', older_in_store: 'Older batch in the back store' };


/**
 * Back store → shelf. The refill list says what to bring out (shelf empty, below its minimum,
 * or an older batch waiting in the back store); scan or search a product to move any batch.
 */
export function BackStorePage() {
  const { branch } = useAuth();
  const [search, setSearch] = useState('');
  const [rows, setRows] = useState<RefillRow[] | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    try {
      setRows((await api.get<RefillRow[]>('/stock/refill', { params: { search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the refill list');
    }
  }, [search, branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);

  const move = async (to: 'shelf' | 'store', items: { batch_id: number; qty: number }[], what: string) => {
    if (!items.length) return;
    setBusy(true);
    try {
      await api.post('/stock/moves', { to, items });
      showToast(`${what} moved ${to === 'shelf' ? 'to the shelf' : 'to the back store'}`, 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Could not move the stock');
    } finally {
      setBusy(false);
    }
  };

  if (branch && !branch.has_back_store) {
    return (
      <div className="flex flex-col gap-4 p-3 sm:p-6">
        <PageHeader title="Back store" description="Stock kept away from the counter." />
        <EmptyState title={`${branch.name} has no back store`} description="Turn it on in Branches if you keep reserve stock in a store room." />
        <Link to="/branches" className="text-sm text-primary underline">Go to Branches</Link>
      </div>
    );
  }

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Back store" description="What to bring to the shelf, and moving stock between the back store and the shelf." />

      <MoveStockPanel onMoved={load} />

      <div className="flex flex-wrap items-center gap-2">
        <div className="text-sm font-medium flex-1">To bring to the shelf</div>
        <div className="min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="Product…" /></div>
      </div>
      {rows === null ? <TableSkeleton columns={4} /> : rows.length === 0 ? <EmptyState title="Shelves are stocked" description="Nothing needs bringing out of the back store" /> : (
        <div className="space-y-2">
          {rows.map((r) => {
            const suggested = r.suggest.reduce((s, x) => s + x.qty, 0);
            return (
              <div key={r.product.id} className="flex flex-wrap items-center gap-3 rounded-xl border bg-card p-3">
                <div className="min-w-56 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium">{r.product.name}</span>
                    <Badge variant={r.reason === 'empty' ? 'destructive' : 'outline'}>{REASON[r.reason]}</Badge>
                  </div>
                  <div className="text-xs text-muted-foreground">
                    <MapPin className="inline size-3" /> {r.rack ?? 'no location'} · shelf {packBreakdown(r.shelf, r.product.units)} · back store {packBreakdown(r.reserve, r.product.units)}
                    {r.shelf_min !== null && <> · shelf minimum {packBreakdown(r.shelf_min, r.product.units)}</>}
                  </div>
                  <div className="text-xs">
                    Bring: {r.suggest.map((s) => {
                      const b = r.batches.find((x) => x.id === s.batch_id);
                      return `${packBreakdown(s.qty, r.product.units)} of batch ${b?.batch_no || '—'}`;
                    }).join(', ')}
                  </div>
                </div>
                <Button disabled={busy || suggested === 0} onClick={() => move('shelf', r.suggest, r.product.name)} className="bg-accent hover:bg-accent/90 text-accent-foreground">
                  <ArrowUp className="size-4 mr-1" />Mark as moved to shelf
                </Button>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}
