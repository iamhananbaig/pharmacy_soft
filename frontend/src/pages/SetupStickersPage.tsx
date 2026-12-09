import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { LAYOUTS, stickerPdf, type LayoutKey, type Sticker } from '@/lib/batchSticker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Tip, Wizard } from '@/components/setup/Wizard';
import { cn } from '@/lib/utils';
import { CheckCircle, MapPin, Printer, WarningCircle } from '@phosphor-icons/react';

const STEPS = ['Sticker printer', 'Test sticker', 'Stock on the shelf', 'From now on'];
interface Rack { rack: string | null; products: number; batches: number }

/**
 * Guide 7: batch stickers, so the till knows which batch leaves the shop. Set the label
 * stock, print and scan a test sticker, sticker the stock already on the shelves rack by
 * rack, then the routine after every delivery.
 */
export function SetupStickersPage() {
  const navigate = useNavigate();
  const { branch } = useAuth();
  const [step, setStep] = useState(0);
  const [layout, setLayoutState] = useState<LayoutKey>(() => (localStorage.getItem('label-layout') as LayoutKey | null) ?? 'roll-38x25');
  const [test, setTest] = useState<Sticker | null>(null);
  const [scanned, setScanned] = useState<'ok' | 'wrong' | null>(null);
  const [racks, setRacks] = useState<Rack[]>([]);
  const [printed, setPrinted] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const setLayout = (l: LayoutKey) => { localStorage.setItem('label-layout', l); setLayoutState(l); };

  useEffect(() => {
    api.get<Rack[]>('/labels/racks').then((r) => setRacks(r.data)).catch(() => setRacks([]));
  }, [branch?.id]);

  const printTest = async () => {
    setBusy(true);
    try {
      // A real batch, so scanning the test sticker exercises the whole chain.
      const first = racks[0];
      const real = first ? (await api.get<Sticker[]>('/labels/batches', { params: { rack: first.rack ?? '-' } })).data[0] : undefined;
      const sticker = real ? { ...real, count: 1 } : null;
      if (!sticker) { showToast('No stock here yet to make a test sticker from — load opening stock first.', 'error'); return; }
      setTest(sticker);
      setScanned(null);
      await stickerPdf([sticker], layout, true);
    } catch (err) {
      showErrorToast(err, 'Could not make the test sticker');
    } finally {
      setBusy(false);
    }
  };

  const printRack = async (rack: Rack) => {
    const key = rack.rack ?? '-';
    setBusy(true);
    try {
      const stickers = (await api.get<Sticker[]>('/labels/batches', { params: { rack: key } })).data;
      await stickerPdf(stickers, layout, true);
      setPrinted((p) => [...p, key]);
    } catch (err) {
      showErrorToast(err, 'Could not make the stickers');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Wizard title="Batch stickers" intro="Packs here carry plain barcodes that don't say the batch. A sticker with the batch's own barcode lets the till record exactly which box was sold."
      steps={STEPS} step={step} onStep={setStep} busy={busy} finishLabel="Done"
      onNext={() => { if (step === STEPS.length - 1) navigate('/setup'); return true; }}>
      {step === 0 && (
        <div className="space-y-3 text-sm">
          <p>Which labels does your sticker printer use?</p>
          <div className="grid gap-2 sm:grid-cols-3">
            {(Object.keys(LAYOUTS) as LayoutKey[]).map((k) => (
              <button key={k} type="button" onClick={() => setLayout(k)} className={cn('rounded-xl border p-3 text-left', layout === k && 'border-accent bg-accent/10')}>
                <div className="font-medium">{LAYOUTS[k].label}</div>
              </button>
            ))}
          </div>
          <Tip>A small label printer (Xprinter, TSC, Zebra…) with a 38 × 25 mm roll is ideal. Install it in Windows and set its paper size to the roll; stickers open as a PDF to print. No label printer? A4 sticker sheets on an ordinary printer work too.</Tip>
        </div>
      )}

      {step === 1 && (
        <div className="space-y-3 text-sm">
          <p>Print one sticker, stick it on anything, and scan it in the box below.</p>
          <Button variant="outline" onClick={printTest} disabled={busy}><Printer className="size-4 mr-1" />Print a test sticker</Button>
          {test && (
            <>
              <Input autoFocus placeholder="Scan the test sticker…" className="h-11" onKeyDown={(e) => {
                if (e.key !== 'Enter') return;
                const code = e.currentTarget.value.replace(/\D/g, '').replace(/^0(?=\d{13}$)/, '');
                e.currentTarget.value = '';
                setScanned(code === test.barcode ? 'ok' : 'wrong');
              }} />
              {scanned === 'ok' && <p className="flex items-center gap-2 text-accent"><CheckCircle className="size-5" weight="fill" />Read correctly — {test.name}, batch {test.batch_no}.</p>}
              {scanned === 'wrong' && (
                <p className="flex items-start gap-2 text-amber-700"><WarningCircle className="size-5 shrink-0" weight="fill" />
                  That wasn't the test sticker's code. If the bars look squashed or cut off, the printer's paper size doesn't match the label — fix it in the printer's settings and print again.</p>
              )}
            </>
          )}
        </div>
      )}

      {step === 2 && (
        <div className="space-y-3 text-sm">
          <p>Now sticker what is already on the shelves of <b>{branch?.name}</b>, one location at a time: print, walk to that rack, and put each sticker on the matching batch (the sticker shows the batch and expiry).</p>
          {racks.length === 0 ? <Tip>No stock in this branch yet.</Tip> : (
            <ul className="divide-y rounded-lg border">
              {racks.map((r) => {
                const key = r.rack ?? '-';
                return (
                  <li key={key} className="flex items-center gap-3 px-3 py-2">
                    <MapPin className="size-4 text-muted-foreground" />
                    <span className="flex-1"><b>{r.rack ?? 'No location'}</b> <span className="text-muted-foreground">· {r.products} products, {r.batches} batches</span></span>
                    {printed.includes(key) && <CheckCircle className="size-5 text-accent" weight="fill" />}
                    <Button size="sm" variant="outline" onClick={() => printRack(r)} disabled={busy}><Printer className="size-4 mr-1" />Print</Button>
                  </li>
                );
              })}
            </ul>
          )}
          <Tip>Each print makes one sticker per pack in stock. Products without a location are grouped under “No location” — giving them one (Stock levels) makes this walk easier.</Tip>
        </div>
      )}

      {step === 3 && (
        <ul className="list-disc space-y-2 pl-5 text-sm">
          <li><b>Every delivery:</b> after posting a GRN, press <b>Print batch stickers</b> and sticker the packs while shelving them.</li>
          <li><b>At the till:</b> scan the sticker, not the maker's barcode. The bill then records that exact batch; an expired one is refused.</li>
          <li><b>“System shows no stock left of this batch”</b> at the till means an earlier sale went out as the wrong batch. The bill still goes through; the product goes on the next Shelf count.</li>
          <li><b>Shelf count</b> regularly: it finds batches that went out as the wrong one, and corrects them.</li>
        </ul>
      )}
    </Wizard>
  );
}
