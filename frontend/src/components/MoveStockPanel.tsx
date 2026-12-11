import { useCallback, useImperativeHandle, useRef, useState, type Ref } from 'react';
import api from '@/services/api';
import { showToast, showErrorToast, getErrorMessage } from '@/lib/toast';
import { packBreakdown } from '@/lib/qty';
import { useScanListener } from '@/hooks/useScanListener';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { ExpiryText } from '@/components/ExpiryText';
import { CameraScanButton } from '@/components/CameraScanButton';
import { ProductSearch } from '@/components/ProductSearch';
import { cn } from '@/lib/utils';
import { ArrowDown, ArrowUp, MapPin, Trash } from '@phosphor-icons/react';

type Unit = { name: string; multiplier: number; is_active: boolean; is_purchase_unit?: boolean };
type BatchRow = { id: number; batch_no: string; expiry_date: string | null; days_left: number | null; expired: boolean; qty_on_hand: number; reserve_qty: number };

interface Checked {
  product_id: number; name: string; code: string; rack: string | null;
  batch_id?: number | null;
  product: { units: Unit[] };
  batches: BatchRow[];
}

export type MoveTo = 'shelf' | 'store';

/** One product on the list: what to move of each batch, in a chosen pack. */
interface Line {
  product: Checked;
  qty: Record<number, string>;  // batch id → how many of `unit`
  unit: Record<number, number>; // batch id → multiplier of the pack typed
}

export interface MoveStockHandle {
  /** Put these products on the list with these base-unit quantities (the refill list's suggestions). */
  addSuggested: (items: { product_id: number; batches: { batch_id: number; qty: number }[] }[]) => Promise<void>;
}

/** How much of a batch is on the side we take from. */
const availableOf = (b: BatchRow, to: MoveTo) => (to === 'shelf' ? b.reserve_qty : b.qty_on_hand - b.reserve_qty);
const activeUnits = (c: Checked) => c.product.units.filter((u) => u.is_active).sort((x, y) => x.multiplier - y.multiplier);
/** The pack people count in: the purchase pack, else the largest. */
const defaultPack = (c: Checked) => { const us = activeUnits(c); return us.find((u) => u.is_purchase_unit) ?? us[us.length - 1]; };
const baseOf = (line: Line, batchId: number) => Math.round((Number(line.qty[batchId]) || 0) * (line.unit[batchId] ?? 1));

/** Expresses base units in the largest pack that divides them evenly. */
function asPacks(c: Checked, base: number): { qty: string; unit: number } {
  const unit = [...activeUnits(c)].reverse().find((u) => base % u.multiplier === 0)?.multiplier ?? 1;
  return { qty: String(base / unit), unit };
}

/**
 * Back store ↔ shelf as one list, one direction: search by name or scan products onto it,
 * set how much of each batch to move, then move the whole list in one go.
 */
export function MoveStockPanel({ onMoved, title = 'Move stock', defaultTo = 'shelf', ref }: {
  onMoved?: () => void; title?: string; defaultTo?: MoveTo; ref?: Ref<MoveStockHandle>;
}) {
  const [to, setTo] = useState<MoveTo>(defaultTo);
  const [lines, setLines] = useState<Line[]>([]);
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const scanInput = useRef<HTMLInputElement>(null);
  const toRef = useRef(to);
  toRef.current = to;
  const linesRef = useRef(lines);
  linesRef.current = lines;

  const fetchProduct = (params: { code?: string; product_id?: number }) => api.get<Checked>('/stock/check', { params }).then((r) => r.data);

  /**
   * Adds one pack of the product (another pack if it's already listed): of the scanned batch,
   * else the batch to move first — oldest expiry to the shelf, latest back to the store.
   */
  const addOne = useCallback((c: Checked) => {
    const dir = toRef.current;
    const prev = linesRef.current;
    const avail = c.batches.filter((b) => availableOf(b, dir) > 0);
    const target = avail.find((b) => b.id === c.batch_id) ?? (dir === 'shelf' ? avail[0] : avail[avail.length - 1]);
    const i = prev.findIndex((l) => l.product.product_id === c.product_id);
    const line: Line = i >= 0 ? { product: c, qty: { ...prev[i].qty }, unit: { ...prev[i].unit } } : { product: c, qty: {}, unit: {} };
    if (!target) {
      showToast(`${c.name}: nothing ${dir === 'shelf' ? 'in the back store' : 'on the shelf'}`, 'error');
      if (i < 0) return;
    } else {
      const pack = defaultPack(c)?.multiplier ?? 1;
      const unit = line.unit[target.id] ?? pack;
      const next = (Number(line.qty[target.id]) || 0) + Math.max(1, pack / unit);
      if (next * unit <= availableOf(target, dir)) {
        line.qty[target.id] = String(next);
        line.unit[target.id] = unit;
      } else if (baseOf(line, target.id) < availableOf(target, dir)) {
        const all = asPacks(c, availableOf(target, dir)); // less than a pack left: take what's there
        line.qty[target.id] = all.qty;
        line.unit[target.id] = all.unit;
      } else {
        showToast(`All of batch ${target.batch_no || '—'} is already on the list`, 'error');
      }
    }
    setLines(i >= 0 ? prev.map((l, j) => (j === i ? line : l)) : [line, ...prev]);
  }, []);

  const scan = useCallback(async (c: string) => {
    if (!c.trim()) return;
    try {
      addOne(await fetchProduct({ code: c.trim() }));
      setCode('');
    } catch (err) {
      showToast(getErrorMessage(err, `Nothing found for “${c}”`), 'error');
    }
  }, [addOne]);
  useScanListener(scan, scanInput);

  const pick = async (productId: number) => {
    try {
      addOne(await fetchProduct({ product_id: productId }));
    } catch (err) {
      showErrorToast(err, 'Could not load the product');
    }
  };

  useImperativeHandle(ref, () => ({
    addSuggested: async (items) => {
      const loaded = await Promise.all(items.map((it) => fetchProduct({ product_id: it.product_id }).then((c) => ({ c, it })).catch(() => null)));
      const wasShelf = toRef.current === 'shelf';
      setTo('shelf');
      setLines((prev) => {
        // Quantities typed for the other direction don't carry over (as when switching by hand).
        let next = wasShelf ? [...prev] : prev.map((l) => ({ ...l, qty: {}, unit: {} }));
        for (const x of loaded) {
          if (!x) continue;
          const line: Line = { product: x.c, qty: {}, unit: {} };
          for (const s of x.it.batches) {
            const p = asPacks(x.c, s.qty);
            line.qty[s.batch_id] = p.qty;
            line.unit[s.batch_id] = p.unit;
          }
          next = [line, ...next.filter((l) => l.product.product_id !== x.c.product_id)];
        }
        return next;
      });
    },
  }), []);

  const changeDirection = (d: MoveTo) => {
    if (d === to) return;
    setTo(d);
    setLines((prev) => prev.map((l) => ({ ...l, qty: {}, unit: {} })));
  };

  const setQty = (pid: number, bid: number, qty: string, unit?: number) => setLines((prev) => prev.map((l) => (l.product.product_id === pid
    ? { ...l, qty: { ...l.qty, [bid]: qty }, unit: { ...l.unit, [bid]: unit ?? l.unit[bid] ?? defaultPack(l.product)?.multiplier ?? 1 } } : l)));
  const remove = (pid: number) => setLines((prev) => prev.filter((l) => l.product.product_id !== pid));

  const items = lines.flatMap((l) => l.product.batches.map((b) => ({ batch_id: b.id, qty: baseOf(l, b.id), b, l })).filter((x) => x.qty > 0));
  const tooMuch = items.filter((x) => x.qty > availableOf(x.b, to) || !Number.isInteger(x.qty));
  const productsMoving = new Set(items.map((x) => x.l.product.product_id)).size;

  const moveAll = async () => {
    if (!items.length || tooMuch.length) return;
    setBusy(true);
    try {
      await api.post('/stock/moves', { to, items: items.map(({ batch_id, qty }) => ({ batch_id, qty })) });
      showToast(`${productsMoving} product${productsMoving === 1 ? '' : 's'} moved ${to === 'shelf' ? 'to the shelf' : 'to the back store'}`, 'success');
      setLines([]);
      onMoved?.();
    } catch (err) {
      showErrorToast(err, 'Could not move the stock');
      // Someone may have sold or moved stock meanwhile: refresh what's available.
      const fresh = await Promise.all(lines.map((l) => fetchProduct({ product_id: l.product.product_id }).catch(() => l.product)));
      setLines((prev) => prev.map((l, i) => ({ ...l, product: fresh[i] ?? l.product })));
    } finally {
      setBusy(false);
    }
  };

  const from = to === 'shelf' ? 'back store' : 'shelf';

  return (
    <section className="space-y-3 rounded-xl border bg-card p-3">
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 text-sm font-medium">{title}</div>
        <div className="inline-flex rounded-lg border p-0.5" role="radiogroup" aria-label="Direction">
          {([['shelf', 'Back store → Shelf', ArrowUp], ['store', 'Shelf → Back store', ArrowDown]] as const).map(([d, label, Icon]) => (
            <button key={d} type="button" role="radio" aria-checked={to === d} onClick={() => changeDirection(d)}
              className={cn('flex items-center gap-1 rounded-md px-3 py-1.5 text-sm', to === d ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted')}>
              <Icon className="size-4" />{label}
            </button>
          ))}
        </div>
      </div>

      <div className="grid gap-2 md:grid-cols-2">
        <ProductSearch onPick={(p) => pick(p.id)} placeholder="Add a product by name, generic or code…" />
        <form className="flex gap-2" onSubmit={(e) => { e.preventDefault(); scan(code); }}>
          <Input ref={scanInput} value={code} onChange={(e) => setCode(e.target.value)} placeholder="…or scan a pack / batch sticker" />
          <CameraScanButton onScan={scan} />
        </form>
      </div>

      {lines.length === 0 ? (
        <p className="py-4 text-center text-sm text-muted-foreground">
          The list is empty. Add products to move from the {from} to the {to === 'shelf' ? 'shelf' : 'back store'} — scanning a product again adds another pack.
        </p>
      ) : (
        <div className="divide-y rounded-lg border">
          {lines.map((l) => {
            const units = activeUnits(l.product);
            const batches = l.product.batches.filter((b) => availableOf(b, to) > 0 || l.qty[b.id]);
            return (
              <div key={l.product.product_id} className="space-y-2 p-3">
                <div className="flex flex-wrap items-center gap-2">
                  <span className="font-medium">{l.product.name}</span>
                  <span className="font-mono text-xs text-muted-foreground">{l.product.code}</span>
                  <span className="text-sm text-muted-foreground"><MapPin className="inline size-3.5" /> {l.product.rack ?? 'no location'}</span>
                  <Button size="icon" variant="ghost" className="ml-auto" onClick={() => remove(l.product.product_id)} aria-label={`Remove ${l.product.name}`}>
                    <Trash className="size-4" />
                  </Button>
                </div>
                {batches.length === 0 ? <p className="text-sm text-muted-foreground">Nothing {to === 'shelf' ? 'in the back store' : 'on the shelf'}.</p> : batches.map((b) => {
                  const avail = availableOf(b, to);
                  const base = baseOf(l, b.id);
                  const over = base > avail || !Number.isInteger(base);
                  return (
                    <div key={b.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                      <div className="flex min-w-48 flex-1 flex-wrap items-center gap-x-3 lg:max-w-lg">
                        <span className="w-32">Batch <b>{b.batch_no || '—'}</b></span>
                        <span className="w-28"><ExpiryText date={b.expiry_date} days={b.days_left} /></span>
                        <span className="text-muted-foreground">{from}: {packBreakdown(avail, units)}</span>
                      </div>
                      <div className="flex shrink-0 items-center gap-2">
                        <Input type="number" inputMode="decimal" min={0} value={l.qty[b.id] ?? ''} placeholder="0"
                          onChange={(e) => setQty(l.product.product_id, b.id, e.target.value)}
                          className={cn('h-9 w-20', over && 'border-destructive')} aria-label={`Quantity of batch ${b.batch_no}`} />
                        <select value={l.unit[b.id] ?? defaultPack(l.product)?.multiplier ?? 1} onChange={(e) => setQty(l.product.product_id, b.id, l.qty[b.id] ?? '', Number(e.target.value))}
                          className="h-9 rounded-md border bg-background px-2" aria-label="Pack">
                          {units.map((u) => <option key={u.multiplier} value={u.multiplier}>{u.name}</option>)}
                        </select>
                        <Button type="button" size="sm" variant="outline" className="h-9" onClick={() => { const p = asPacks(l.product, avail); setQty(l.product.product_id, b.id, p.qty, p.unit); }}>
                          All
                        </Button>
                      </div>
                      {over && <span className="text-xs text-destructive">Only {packBreakdown(avail, units)} {to === 'shelf' ? 'in the back store' : 'on the shelf'}</span>}
                    </div>
                  );
                })}
              </div>
            );
          })}
        </div>
      )}

      {lines.length > 0 && (
        <div className="flex flex-wrap items-center gap-2">
          <span className="flex-1 text-sm text-muted-foreground">
            {items.length ? `${productsMoving} product${productsMoving === 1 ? '' : 's'}, ${items.length} batch line${items.length === 1 ? '' : 's'}` : 'Type how much to move'}
            {tooMuch.length > 0 && <span className="text-destructive"> · fix the lines marked in red</span>}
          </span>
          <Button variant="ghost" disabled={busy} onClick={() => setLines([])}>Clear list</Button>
          <Button disabled={busy || !items.length || tooMuch.length > 0} onClick={moveAll} className="bg-accent hover:bg-accent/90 text-accent-foreground">
            {to === 'shelf' ? <ArrowUp className="size-4 mr-1" /> : <ArrowDown className="size-4 mr-1" />}
            Move all {to === 'shelf' ? 'to the shelf' : 'to the back store'}
          </Button>
        </div>
      )}
    </section>
  );
}
