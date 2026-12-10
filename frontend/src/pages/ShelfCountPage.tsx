import { useCallback, useEffect, useMemo, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatPKR } from '@/lib/format';
import { packBreakdown, type UnitLike } from '@/lib/qty';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { ExpiryText } from '@/components/ExpiryText';
import { CheckCircle, MapPin, Printer, WarningCircle } from '@phosphor-icons/react';
import { confirmDialog } from '@/components/ConfirmHost';

interface SheetBatch { id: number; batch_no: string; expiry_date: string | null; days_left: number | null; expired: boolean; expected: number; expected_shelf: number; expected_reserve: number }
interface SheetRow {
  product: { id: number; code: string; name: string; units: UnitLike[] };
  rack: string | null;
  reason: 'expiry' | 'sticker';
  sticker_mismatches: number;
  batches: SheetBatch[];
}
interface CountResult {
  checked: number; differences: number; adjustment_id: number | null; value_short: number | null; value_over: number | null;
  lines: { batch_id: number; product_id: number; product: string; batch_no: string; location: 'shelf' | 'store' | 'all'; expected: number; counted: number; diff: number }[];
  swapped: { product_id: number; product: string; qty: number }[];
}
/** What was typed for a batch, per pack size (multiplier → text, so empty ≠ 0): "2 Box 3 Strip 4 Tablet". */
type Entry = Record<number, string>;

/**
 * Shelf count of near-expiry stock, done blind: staff see the batches, not the system's
 * quantities, and type what is on the shelf. Every batch of the product is listed, so a box
 * handed over as the wrong batch shows up as one batch short and another over.
 */
export function ShelfCountPage() {
  const { branch } = useAuth();
  const [within, setWithin] = useState('90');
  const [search, setSearch] = useState('');
  const [rows, setRows] = useState<SheetRow[] | null>(null);
  const [entries, setEntries] = useState<Record<number, Entry>>({});
  const [note, setNote] = useState('');
  const [result, setResult] = useState<CountResult | null>(null);
  const [busy, setBusy] = useState(false);
  const twoPlaces = !!branch?.has_back_store;
  const [place, setPlace] = useState<'shelf' | 'store'>('shelf');
  /** What the system has where we count: the whole batch, or the shelf / back store part. */
  const expectedHere = (b: SheetBatch) => (!twoPlaces ? b.expected : place === 'store' ? b.expected_reserve : b.expected_shelf);

  const load = useCallback(async () => {
    try {
      setRows((await api.get<SheetRow[]>('/stock/count-sheet', { params: { within, search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the count sheet');
    }
  }, [within, search, branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);
  useEffect(() => { setEntries({}); setResult(null); }, [within, place, branch?.id]);

  const packs = (units: UnitLike[]) => [...units].sort((a, b) => b.multiplier - a.multiplier);
  /** Base units typed for a batch, or null when nothing was typed (not counted yet). */
  const counted = (b: SheetBatch): number | null => {
    const e = entries[b.id];
    if (!e || Object.values(e).every((v) => v.trim() === '')) return null;
    return Object.entries(e).reduce((sum, [mult, v]) => sum + (Number(v) || 0) * Number(mult), 0);
  };

  const all = useMemo(() => (rows ?? []).flatMap((r) => r.batches.map((b) => ({ row: r, b }))), [rows]);
  const done = all.filter(({ b }) => counted(b) !== null);
  const set = (id: number, multiplier: number, value: string) => setEntries((e) => ({ ...e, [id]: { ...e[id], [multiplier]: value } }));

  const post = async () => {
    const lines = done.map(({ b }) => ({ batch_id: b.id, location: twoPlaces ? place : undefined, expected: expectedHere(b), counted: counted(b)! }));
    const missing = all.length - lines.length;
    if (!await confirmDialog(`Post the count of ${lines.length} batch${lines.length === 1 ? '' : 'es'}?${missing ? `\n${missing} not counted will be left as they are.` : ''}\nDifferences become a stock adjustment in your name.`)) return;
    setBusy(true);
    try {
      const r = (await api.post<CountResult>('/stock/counts', { lines, note: note.trim() || null })).data;
      setResult(r);
      setEntries({});
      setNote('');
      showToast(r.differences ? `${r.differences} difference${r.differences === 1 ? '' : 's'} posted` : 'Everything matched', r.differences ? 'info' : 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Could not post the count');
    } finally {
      setBusy(false);
    }
  };

  const unitsOf = (productId: number) => rows?.find((r) => r.product.id === productId)?.product.units ?? [];

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Shelf count" description="Count every batch of products expiring soon. The system's quantities stay hidden until you post — type what is on the shelf." />

      <div className="flex flex-wrap items-center gap-2 print:hidden">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="Product…" /></div>
        <NativeSelect value={within} onChange={(e) => setWithin(e.target.value)} aria-label="Expiring within">
          {['30', '60', '90', '180', '365'].map((d) => <NativeSelectOption key={d} value={d}>Expiring in {d} days</NativeSelectOption>)}
        </NativeSelect>
        {twoPlaces && (
          <NativeSelect value={place} onChange={(e) => setPlace(e.target.value as 'shelf' | 'store')} aria-label="Where you are counting">
            <NativeSelectOption value="shelf">Counting the shelf</NativeSelectOption>
            <NativeSelectOption value="store">Counting the back store</NativeSelectOption>
          </NativeSelect>
        )}
        <Button variant="outline" onClick={() => window.print()}><Printer className="size-4 mr-1" />Print sheet</Button>
      </div>

      {result && (
        <section className="space-y-2 rounded-xl border bg-card p-3 print:hidden">
          <div className="flex items-center gap-2 font-medium">
            {result.differences ? <WarningCircle className="size-5 text-amber-600" /> : <CheckCircle className="size-5 text-accent" />}
            {result.checked} batches checked, {result.differences} different
            {result.value_short !== null && result.differences > 0 && (
              <span className="text-sm font-normal text-muted-foreground">· short {formatPKR(result.value_short)} · over {formatPKR(result.value_over ?? 0)} at cost</span>
            )}
          </div>
          {result.swapped.length > 0 && (
            <p className="rounded-lg bg-amber-500/10 p-2 text-sm">
              <b>Wrong batch sold:</b> {result.swapped.map((s) => `${s.product} (${packBreakdown(s.qty, unitsOf(s.product_id))})`).join(', ')} —
              the total matches, but a newer batch was handed over while the older one stayed on the shelf. The batches are now corrected; remind staff to sell the batch the till shows, or scan the batch sticker.
            </p>
          )}
          {result.lines.length > 0 && (
            <ul className="divide-y text-sm">
              {result.lines.map((l) => (
                <li key={l.batch_id} className="flex flex-wrap justify-between gap-2 py-1">
                  <span>{l.product} · batch {l.batch_no || '—'}{l.location === 'store' ? ' · back store' : l.location === 'shelf' ? ' · shelf' : ''}</span>
                  <span>system {packBreakdown(l.expected, unitsOf(l.product_id))} · shelf {packBreakdown(l.counted, unitsOf(l.product_id))} ·{' '}
                    <b className={l.diff < 0 ? 'text-destructive' : 'text-accent'}>{l.diff > 0 ? '+' : ''}{packBreakdown(l.diff, unitsOf(l.product_id))}</b></span>
                </li>
              ))}
            </ul>
          )}
        </section>
      )}

      {rows === null ? <TableSkeleton columns={4} /> : rows.length === 0 ? <EmptyState title="Nothing to count" description="No stock expires in this window" /> : (
        <>
          <div className="space-y-3">
            {rows.map((r) => (
              <div key={r.product.id} className="rounded-xl border bg-card p-3 break-inside-avoid">
                <div className="flex flex-wrap items-center gap-2">
                  <span className="font-medium">{r.product.name}</span>
                  <span className="font-mono text-xs text-muted-foreground">{r.product.code}</span>
                  <span className="text-sm"><MapPin className="inline size-3.5" /> {r.rack ?? 'no location'}</span>
                  {r.sticker_mismatches > 0 && <Badge variant="destructive">{r.sticker_mismatches} sticker scan{r.sticker_mismatches === 1 ? '' : 's'} of a sold-out batch</Badge>}
                </div>
                <div className="mt-2 grid gap-2">
                  {r.batches.map((b) => (
                    <div key={b.id} className="flex flex-wrap items-center gap-2">
                      <span className="w-32 text-sm">Batch <b>{b.batch_no || '—'}</b></span>
                      <span className="w-32 text-sm"><ExpiryText date={b.expiry_date} days={b.days_left} /></span>
                      {packs(r.product.units).map((u) => (
                        <Input key={u.multiplier} type="number" inputMode="numeric" min={0} value={entries[b.id]?.[u.multiplier] ?? ''}
                          onChange={(ev) => set(b.id, u.multiplier, ev.target.value)} className="h-10 w-24" aria-label={`${u.name} counted`} placeholder={u.name} />
                      ))}
                    </div>
                  ))}
                </div>
              </div>
            ))}
          </div>
          <div className="sticky bottom-0 flex flex-wrap items-center gap-2 border-t bg-background py-3 print:hidden">
            <span className="text-sm text-muted-foreground">{done.length} of {all.length} batches counted</span>
            <Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={300} placeholder="Note (optional)" className="h-9 max-w-xs flex-1" />
            <Button onClick={post} disabled={busy || done.length === 0} className="bg-accent hover:bg-accent/90 text-accent-foreground">
              <CheckCircle className="size-4 mr-1" />Post count
            </Button>
          </div>
        </>
      )}
    </div>
  );
}
