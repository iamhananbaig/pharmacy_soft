import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { packBreakdown } from '@/lib/qty';
import type { Paginated } from '@/types/auth';
import type { StockRow } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { SearchInput } from '@/components/SearchInput';
import { MoveStockPanel } from '@/components/MoveStockPanel';
import { Tip, Wizard } from '@/components/setup/Wizard';
import { CheckCircle, Warehouse, WarningCircle } from '@phosphor-icons/react';

const STEPS = ['Turn it on', 'Move store-room stock', 'Shelf minimums', 'Day to day'];

/**
 * Guide 6, per branch: switch on the back store, then tell the system what is really in the
 * store room by MOVING it (never by counting it as found — that would add it twice), and set
 * shelf minimums so the refill list knows when to ask.
 */
export function SetupBackStorePage() {
  const navigate = useNavigate();
  const { branch, hasPermission, reload } = useAuth();
  const [step, setStep] = useState(0);
  const [busy, setBusy] = useState(false);
  const [search, setSearch] = useState('');
  const [rows, setRows] = useState<StockRow[]>([]);
  const [mins, setMins] = useState<Record<number, string>>({}); // product id → packs
  const on = !!branch?.has_back_store;

  useEffect(() => {
    if (step !== 2) return;
    const t = setTimeout(() => {
      api.get<Paginated<StockRow>>('/stock', { params: { search: search.trim() || undefined, status: 'in_stock', per_page: 30 } })
        .then((r) => setRows(r.data.data)).catch(() => setRows([]));
    }, 250);
    return () => clearTimeout(t);
  }, [step, search, branch?.id]);

  const turnOn = async () => {
    if (!branch) return;
    setBusy(true);
    try {
      await api.put(`/branches/${branch.id}`, { has_back_store: true });
      await reload();
      showToast(`Back store on for ${branch.name}`, 'success');
    } catch (err) {
      showErrorToast(err, 'Could not turn it on');
    } finally {
      setBusy(false);
    }
  };

  const saveMins = async () => {
    const items = Object.entries(mins).map(([id, v]) => ({ product_id: Number(id), shelf_min: v === '' ? null : Number(v) }));
    if (!items.length) return true;
    setBusy(true);
    try {
      await api.put('/stock/levels', { in_purchase_units: true, items });
      setMins({});
      showToast(`${items.length} shelf minimum(s) saved`, 'success');
      return true;
    } catch (err) {
      showErrorToast(err, 'Could not save');
      return false;
    } finally {
      setBusy(false);
    }
  };

  const onNext = async () => {
    if (step === 0 && !on) { showToast('Turn the back store on first', 'error'); return false; }
    if (step === 2) return saveMins();
    if (step === STEPS.length - 1) navigate('/back-store');
    return true;
  };
  const packOf = (r: StockRow) => r.units.find((u) => u.is_purchase_unit) ?? [...r.units].sort((a, b) => b.multiplier - a.multiplier)[0];

  return (
    <Wizard title="Back store" intro={`For ${branch?.name ?? 'this branch'}: reserve stock kept in a store room, away from the counter.`}
      steps={STEPS} step={step} onStep={setStep} onNext={onNext} busy={busy} finishLabel="Open the Back store page">
      {step === 0 && (
        <div className="space-y-3 text-sm">
          <p>With a back store, <b>goods received go to the store room</b>, the till <b>sells from the shelf first</b>, and a <b>refill list</b> tells staff what to bring out — including when an older batch is waiting in the store while a newer one is on the shelf.</p>
          {on
            ? <p className="flex items-center gap-2 text-accent"><CheckCircle className="size-5" weight="fill" />The back store is on for {branch?.name}.</p>
            : hasPermission('branches:manage')
              ? <Button onClick={turnOn} disabled={busy}><Warehouse className="size-4 mr-1" />Turn it on for {branch?.name}</Button>
              : <Tip>Turning it on needs an admin (the branches permission).</Tip>}
          <Tip>Another branch? Switch branch at the top right, then run this guide again.</Tip>
        </div>
      )}

      {step === 1 && (
        <div className="space-y-3 text-sm">
          <p>Right now the system thinks <b>everything is on the shelf</b>. Go to the store room and, for each product kept there, add it to the list (search by name or scan a pack) with what is there, then <b>Move all to the back store</b>.</p>
          <div className="flex items-start gap-2 rounded-lg bg-amber-500/10 p-3">
            <WarningCircle className="size-5 shrink-0 text-amber-600" weight="fill" />
            <span><b>Move it — don't count it.</b> A back-store count would treat these packs as newly found and add them a second time.</span>
          </div>
          <MoveStockPanel title="Products in the store room" defaultTo="store" />
        </div>
      )}

      {step === 2 && (
        <div className="space-y-3 text-sm">
          <p>For fast movers, set how much the shelf should hold. When the shelf drops below it, the refill list asks for more. (Products without one appear on the list only when their shelf is empty.)</p>
          <SearchInput value={search} onChange={setSearch} placeholder="Find a product…" />
          <ul className="divide-y rounded-lg border">
            {rows.map((r) => {
              const p = packOf(r);
              const current = r.shelf_min !== null && p ? String(r.shelf_min / p.multiplier) : '';
              return (
                <li key={r.product_id} className="flex flex-wrap items-center gap-2 px-3 py-2">
                  <span className="flex-1">{r.name} <span className="text-xs text-muted-foreground">· in stock {packBreakdown(r.sellable, r.units)}</span></span>
                  <Input type="number" min={0} className="h-9 w-24" value={mins[r.product_id] ?? current} placeholder="—"
                    onChange={(e) => setMins({ ...mins, [r.product_id]: e.target.value })} aria-label={`Shelf minimum in ${p?.name}`} />
                  <span className="w-14 text-muted-foreground">{p?.name}</span>
                </li>
              );
            })}
          </ul>
          <Tip>Numbers are in the pack you buy (Box, Pack…). Next saves them; you can change them later in Stock levels.</Tip>
        </div>
      )}

      {step === 3 && (
        <ul className="list-disc space-y-2 pl-5 text-sm">
          <li><b>Receiving:</b> posted goods go to the store room. Tick “Straight onto the shelf” on a GRN when they don't.</li>
          <li><b>Selling:</b> the till sells the shelf first. If it has to take from the store, it says so — bring that product out.</li>
          <li><b>Refilling:</b> Stock → Back store lists what to bring out and how many packs; press “Moved to shelf” once done.</li>
          <li><b>Counting:</b> Shelf count can count the shelf or the back store, separately.</li>
        </ul>
      )}
    </Wizard>
  );
}
