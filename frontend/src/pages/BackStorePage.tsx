import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast, getErrorMessage } from '@/lib/toast';
import { packBreakdown, type UnitLike } from '@/lib/qty';
import { useScanListener } from '@/hooks/useScanListener';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { ExpiryText } from '@/components/ExpiryText';
import { CameraScanButton } from '@/components/CameraScanButton';
import { ArrowDown, ArrowUp, MapPin } from '@phosphor-icons/react';

interface RefillRow {
  product: { id: number; code: string; name: string; units: UnitLike[] };
  rack: string | null; shelf: number; reserve: number; shelf_min: number | null;
  reason: 'empty' | 'low' | 'older_in_store';
  batches: { id: number; batch_no: string; expiry_date: string | null; shelf: number; reserve: number }[];
  suggest: { batch_id: number; qty: number }[];
}
interface Checked {
  product_id: number; name: string; code: string; rack: string | null;
  product: { units: { name: string; multiplier: number; is_active: boolean }[] };
  batches: { id: number; batch_no: string; expiry_date: string | null; days_left: number | null; expired: boolean; qty_on_hand: number; reserve_qty: number }[];
}

const REASON: Record<RefillRow['reason'], string> = { empty: 'Shelf empty', low: 'Below shelf minimum', older_in_store: 'Older batch in the back store' };

/** Whole packs of the largest unit → base units. */
const packsToBase = (packs: string, units: UnitLike[]) => Math.round((Number(packs) || 0) * Math.max(1, ...units.map((u) => u.multiplier)));

/**
 * Back store → shelf. The refill list says what to bring out (shelf empty, below its minimum,
 * or an older batch waiting in the back store); scan or search a product to move any batch.
 */
export function BackStorePage() {
  const { branch } = useAuth();
  const [search, setSearch] = useState('');
  const [rows, setRows] = useState<RefillRow[] | null>(null);
  const [busy, setBusy] = useState(false);
  const [code, setCode] = useState('');
  const [checked, setChecked] = useState<Checked | null>(null);
  const [qty, setQty] = useState<Record<number, string>>({}); // batch id → packs to move
  const scanInput = useRef<HTMLInputElement>(null);

  const load = useCallback(async () => {
    try {
      setRows((await api.get<RefillRow[]>('/stock/refill', { params: { search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the refill list');
    }
  }, [search, branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);

  const lookup = useCallback(async (c: string) => {
    if (!c.trim()) return;
    try {
      setChecked((await api.get<Checked>('/stock/check', { params: { code: c.trim() } })).data);
      setQty({});
      setCode('');
    } catch (err) {
      showToast(getErrorMessage(err, `Nothing found for “${c}”`), 'error');
    }
  }, []);
  useScanListener(lookup, scanInput);

  const move = async (to: 'shelf' | 'store', items: { batch_id: number; qty: number }[], what: string) => {
    if (!items.length) return;
    setBusy(true);
    try {
      await api.post('/stock/moves', { to, items });
      showToast(`${what} moved ${to === 'shelf' ? 'to the shelf' : 'to the back store'}`, 'success');
      load();
      if (checked) lookup(checked.code);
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

  const units = (checked?.product.units ?? []).filter((u) => u.is_active);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Back store" description="What to bring to the shelf, and moving stock between the back store and the shelf." />

      <section className="space-y-3 rounded-xl border bg-card p-3">
        <div className="text-sm font-medium">Move stock</div>
        <form className="flex gap-2" onSubmit={(e) => { e.preventDefault(); lookup(code); }}>
          <Input ref={scanInput} value={code} onChange={(e) => setCode(e.target.value)} placeholder="Scan a pack or batch sticker, or type a product code…" className="h-10" />
          <CameraScanButton onScan={lookup} />
          <Button type="submit" variant="outline" className="h-10">Find</Button>
        </form>
        {checked && (
          <div className="space-y-2">
            <div className="flex flex-wrap items-center gap-2">
              <span className="font-medium">{checked.name}</span>
              <span className="font-mono text-xs text-muted-foreground">{checked.code}</span>
              <span className="text-sm"><MapPin className="inline size-3.5" /> {checked.rack ?? 'no location'}</span>
            </div>
            {checked.batches.length === 0 ? <p className="text-sm text-muted-foreground">No stock here.</p> : checked.batches.map((b) => (
              <div key={b.id} className="flex flex-wrap items-center gap-2 text-sm">
                <span className="w-28">Batch <b>{b.batch_no || '—'}</b></span>
                <span className="w-28"><ExpiryText date={b.expiry_date} days={b.days_left} /></span>
                <span className="w-56 text-muted-foreground">shelf {packBreakdown(b.qty_on_hand - b.reserve_qty, units)} · store {packBreakdown(b.reserve_qty, units)}</span>
                <Input type="number" inputMode="numeric" min={0} value={qty[b.id] ?? ''} onChange={(e) => setQty({ ...qty, [b.id]: e.target.value })}
                  className="h-10 w-24" placeholder={[...units].sort((x, y) => y.multiplier - x.multiplier)[0]?.name ?? 'Qty'} aria-label="Packs to move" />
                <Button size="sm" variant="outline" disabled={busy || !qty[b.id]} onClick={() => move('shelf', [{ batch_id: b.id, qty: packsToBase(qty[b.id], units) }], `${qty[b.id]} ${checked.name}`)}>
                  <ArrowUp className="size-4 mr-1" />To shelf
                </Button>
                <Button size="sm" variant="ghost" disabled={busy || !qty[b.id]} onClick={() => move('store', [{ batch_id: b.id, qty: packsToBase(qty[b.id], units) }], `${qty[b.id]} ${checked.name}`)}>
                  <ArrowDown className="size-4 mr-1" />To back store
                </Button>
              </div>
            ))}
          </div>
        )}
      </section>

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
                  <ArrowUp className="size-4 mr-1" />Moved to shelf
                </Button>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}
