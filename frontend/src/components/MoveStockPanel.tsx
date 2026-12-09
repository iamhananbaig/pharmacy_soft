import { useCallback, useRef, useState } from 'react';
import api from '@/services/api';
import { showToast, showErrorToast, getErrorMessage } from '@/lib/toast';
import { packBreakdown } from '@/lib/qty';
import { useScanListener } from '@/hooks/useScanListener';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { ExpiryText } from '@/components/ExpiryText';
import { CameraScanButton } from '@/components/CameraScanButton';
import { ArrowDown, ArrowUp, MapPin } from '@phosphor-icons/react';

interface Checked {
  product_id: number; name: string; code: string; rack: string | null;
  product: { units: { name: string; multiplier: number; is_active: boolean }[] };
  batches: { id: number; batch_no: string; expiry_date: string | null; days_left: number | null; expired: boolean; qty_on_hand: number; reserve_qty: number }[];
}

/** Whole packs of the largest unit → base units. */
const packsToBase = (packs: string, units: { multiplier: number }[]) => Math.round((Number(packs) || 0) * Math.max(1, ...units.map((u) => u.multiplier)));

/** Scan or type a product, then move packs of any batch between the back store and the shelf. */
export function MoveStockPanel({ onMoved, title = 'Move stock' }: { onMoved?: () => void; title?: string }) {
  const [code, setCode] = useState('');
  const [checked, setChecked] = useState<Checked | null>(null);
  const [qty, setQty] = useState<Record<number, string>>({}); // batch id → packs to move
  const [busy, setBusy] = useState(false);
  const scanInput = useRef<HTMLInputElement>(null);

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
    setBusy(true);
    try {
      await api.post('/stock/moves', { to, items });
      showToast(`${what} moved ${to === 'shelf' ? 'to the shelf' : 'to the back store'}`, 'success');
      onMoved?.();
      if (checked) lookup(checked.code);
    } catch (err) {
      showErrorToast(err, 'Could not move the stock');
    } finally {
      setBusy(false);
    }
  };

  const units = (checked?.product.units ?? []).filter((u) => u.is_active);

  return (
      <section className="space-y-3 rounded-xl border bg-card p-3">
        <div className="text-sm font-medium">{title}</div>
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
  );
}
