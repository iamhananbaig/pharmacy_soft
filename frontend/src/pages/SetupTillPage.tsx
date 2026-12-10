import { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { showErrorToast, showToast } from '@/lib/toast';
import { printReceipt } from '@/lib/receiptPrint';
import { sampleReceipt } from '@/lib/sampleReceipt';
import { getTillSetup, saveTillSetup, type TillSetup } from '@/lib/tillSetup';
import type { ReceiptSettings } from '@/types/receipt';
import { usePrinterStatus } from '@/hooks/usePrinterStatus';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PrinterConnectPanel } from '@/components/PrinterConnectPanel';
import { CameraScanButton } from '@/components/CameraScanButton';
import { Tip, Wizard } from '@/components/setup/Wizard';
import { cn } from '@/lib/utils';
import { CheckCircle, Printer, WarningCircle } from '@phosphor-icons/react';
import { confirmDialog } from '@/components/ConfirmHost';

const STEPS = ['Receipt printer', 'Barcode scanner', 'Camera (optional)'];

interface ScanTest { code: string; gapMs: number; product: string | null }

/**
 * Guide 5, once per tablet: pair and test the receipt printer, check the barcode scanner
 * really types like a scanner (fast, ending with Enter), and try the camera. Kept in this
 * browser — every device is its own.
 */
export function SetupTillPage() {
  const navigate = useNavigate();
  const [step, setStep] = useState(0);
  const [setup, setSetup] = useState<TillSetup>(getTillSetup());
  const [receipt, setReceipt] = useState<ReceiptSettings | null>(null);
  const [name, setName] = useState('');
  const [prefix, setPrefix] = useState('');
  const [printed, setPrinted] = useState(false);
  const { state, name: printerName } = usePrinterStatus();
  const [scan, setScan] = useState<ScanTest | null>(null);
  const [cameraCode, setCameraCode] = useState('');
  const box = useRef<HTMLInputElement>(null);
  const keys = useRef<number[]>([]);

  useEffect(() => {
    api.get<{ receipt: ReceiptSettings; sales: { invoice_prefix: string } }>('/settings/till')
      .then((r) => { setReceipt(r.data.receipt); setPrefix(r.data.sales.invoice_prefix); }).catch(() => undefined);
    api.get<Record<string, { pharmacy_name?: string }>>('/settings').then((r) => setName(r.data.general?.pharmacy_name ?? '')).catch(() => undefined);
  }, []);
  useEffect(() => { if (step === 1) box.current?.focus(); }, [step]);

  const update = (patch: Partial<TillSetup>) => setSetup(saveTillSetup(patch));

  const testPrint = async () => {
    if (!receipt) return;
    try {
      await printReceipt(sampleReceipt(receipt, name, prefix));
      setPrinted(true);
    } catch (err) {
      showErrorToast(err, 'Test print failed');
    }
  };

  /** A scanner types ~13 characters in well under a second, then Enter; a person can't. */
  const onKey = (e: React.KeyboardEvent<HTMLInputElement>) => {
    const now = performance.now();
    if (e.key !== 'Enter') { keys.current.push(now); return; }
    e.preventDefault();
    const code = e.currentTarget.value.trim();
    const times = keys.current;
    keys.current = [];
    e.currentTarget.value = '';
    if (!code) return;
    const gapMs = times.length > 1 ? (times[times.length - 1] - times[0]) / (times.length - 1) : 999;
    api.get<{ product: { name: string } }>('/products/lookup', { params: { code } })
      .then((r) => setScan({ code, gapMs, product: r.data.product.name }))
      .catch(() => setScan({ code, gapMs, product: null }));
    if (gapMs < 40) update({ scanner: true });
  };

  const onNext = async () => {
    if (step === 0 && !setup.printed) {
      return await confirmDialog('The test receipt hasn’t been confirmed. Carry on without a working printer?');
    }
    if (step === STEPS.length - 1) {
      update({ done_at: new Date().toISOString() });
      showToast('This till is set up', 'success');
      navigate('/setup');
    }
    return true;
  };

  return (
    <Wizard title="Set up this till" intro="Do this once on every tablet or computer that bills. It only takes a few minutes."
      steps={STEPS} step={step} onStep={setStep} onNext={onNext}>
      {step === 0 && (
        <div className="space-y-4 text-sm">
          <p>Which kind of receipt printer does this till have?</p>
          <div className="grid gap-3 sm:grid-cols-2">
            <button type="button" onClick={() => update({ printer: 'paired' })} className={cn('rounded-xl border p-3 text-left', setup.printer === 'paired' && 'border-accent bg-accent/10')}>
              <div className="font-medium">Bluetooth or USB thermal printer</div>
              <div className="text-muted-foreground">Paired straight to this browser. Fastest — prints without a dialog.</div>
            </button>
            <button type="button" onClick={() => update({ printer: 'browser' })} className={cn('rounded-xl border p-3 text-left', setup.printer === 'browser' && 'border-accent bg-accent/10')}>
              <div className="font-medium">A printer installed on this computer</div>
              <div className="text-muted-foreground">Set up in Windows; each receipt opens the print dialog.</div>
            </button>
          </div>
          {setup.printer === 'paired' && (
            <div className="space-y-2">
              <PrinterConnectPanel />
              <Tip>Use Chrome or Edge. Turn the printer on (and charge it) before pairing. On a tablet, pair it in this screen — not in the tablet's Bluetooth settings.</Tip>
            </div>
          )}
          {setup.printer && (
            <div className="flex flex-wrap items-center gap-3">
              <Button variant="outline" onClick={testPrint} disabled={setup.printer === 'paired' && state !== 'ready'}><Printer className="size-4 mr-1" />Print a test receipt</Button>
              {setup.printer === 'paired' && state === 'ready' && <span className="text-muted-foreground">Connected to {printerName}</span>}
            </div>
          )}
          {printed && !setup.printed && (
            <div className="flex flex-wrap items-center gap-2 rounded-lg border p-3">
              <span className="flex-1">Did it come out complete, with the text across the paper?</span>
              <Button size="sm" onClick={() => update({ printed: true })}>Yes, it's right</Button>
              <Button size="sm" variant="outline" onClick={() => showToast('Check the paper width (58 / 80 mm) in Till & receipt, and that the paper roll is the right way round.', 'info')}>No</Button>
            </div>
          )}
          {setup.printed && <p className="flex items-center gap-2 text-accent"><CheckCircle className="size-5" weight="fill" />Printer works.</p>}
        </div>
      )}

      {step === 1 && (
        <div className="space-y-4 text-sm">
          <p>Click the box below, then <b>scan any product's barcode</b> with the scanner.</p>
          <Input ref={box} onKeyDown={onKey} placeholder="Scan here…" className="h-12 text-lg" autoComplete="off" />
          {scan && (
            scan.gapMs < 40 ? (
              <div className="flex items-start gap-2 rounded-lg bg-accent/10 p-3">
                <CheckCircle className="size-5 shrink-0 text-accent" weight="fill" />
                <div>
                  <b>The scanner works.</b> Read <span className="font-mono">{scan.code}</span>
                  {scan.product ? <> — that's <b>{scan.product}</b>.</> : <> — not in your products yet, which is fine (add it, or it's a pack you don't stock).</>}
                </div>
              </div>
            ) : (
              <div className="flex items-start gap-2 rounded-lg bg-amber-500/10 p-3">
                <WarningCircle className="size-5 shrink-0 text-amber-600" weight="fill" />
                <div className="space-y-1">
                  <b>That looked typed by hand</b> (about {Math.round(scan.gapMs)} ms between characters). If it was the scanner:
                  <ul className="list-disc pl-5">
                    <li>It may be set to a slow “keyboard” speed — scan the “fast / full speed” code in its manual.</li>
                    <li>It must end with <b>Enter</b> — scan the “add Enter suffix” code in its manual.</li>
                  </ul>
                </div>
              </div>
            )
          )}
          {!scan && (
            <Tip>
              <b>Nothing happens when you scan?</b> Check it beeps and its light comes on; try another USB port; open Notepad and scan there — if digits appear in Notepad, the scanner is fine and only this box needs the focus. If they appear in the wrong letters, set the scanner to a <b>US keyboard</b> layout.
            </Tip>
          )}
        </div>
      )}

      {step === 2 && (
        <div className="space-y-4 text-sm">
          <p>Tablets and phones can scan with the <b>camera</b> — handy for a second counter or stock taking. Press the camera button and hold a barcode in front of it.</p>
          <div className="flex items-center gap-3">
            <CameraScanButton onScan={(c) => { setCameraCode(c); update({ camera: true }); }} />
            {cameraCode && <span className="flex items-center gap-1 text-accent"><CheckCircle className="size-5" weight="fill" />Read <span className="font-mono">{cameraCode}</span></span>}
          </div>
          <Tip>The camera only works on the secure (https://) address of the app. If the button says the camera isn't allowed, allow it in the browser's address bar. You can skip this step — a barcode scanner is faster at a busy counter.</Tip>
        </div>
      )}
    </Wizard>
  );
}
