/**
 * Reading barcodes from the phone / laptop camera with zxing (WebAssembly), loaded only
 * when the camera is first opened. The .wasm file is served by this app — nothing is
 * fetched from a CDN.
 *
 * GS1 2D codes come back as the raw element string (GS between variable fields), which the server's
 * Gs1 parser reads, so a camera scan goes through exactly the same lookup as a scanner.
 */
import type { ReadResult } from 'zxing-wasm/reader';

type Reader = (image: ImageData) => Promise<ReadResult[]>;

let reader: Promise<Reader> | null = null;

/** Retail barcodes, our receipts (Code 128), in-store labels, QR and GS1 DataMatrix. */
const FORMATS = ['EAN13', 'EAN8', 'UPCA', 'UPCE', 'Code128', 'DataMatrix', 'QRCode'] as const;

export function loadReader(): Promise<Reader> {
  reader ??= (async () => {
    const [{ prepareZXingModule, readBarcodes }, { default: wasmUrl }] = await Promise.all([
      import('zxing-wasm/reader'),
      import('zxing-wasm/reader/zxing_reader.wasm?url'),
    ]);
    await prepareZXingModule({
      overrides: { locateFile: (path: string, prefix: string) => (path.endsWith('.wasm') ? wasmUrl : prefix + path) },
      fireImmediately: true,
    });
    return (image: ImageData) => readBarcodes(image, { formats: [...FORMATS], tryHarder: true, maxNumberOfSymbols: 1, textMode: 'Plain' });
  })();
  reader.catch(() => { reader = null; });
  return reader;
}

/** Why the camera can't be used, in words a cashier understands. */
export function cameraError(err: unknown): string {
  if (!window.isSecureContext) return 'The camera only works when the app is opened over https:// (or on this computer as localhost).';
  const name = err instanceof DOMException ? err.name : '';
  if (name === 'NotAllowedError') return 'Camera permission was refused. Allow the camera for this site in the browser settings, then try again.';
  if (name === 'NotFoundError' || name === 'OverconstrainedError') return 'No camera was found on this device.';
  if (name === 'NotReadableError') return 'The camera is being used by another app. Close it and try again.';
  return 'The camera could not be started.';
}

export function canUseCamera(): boolean {
  return typeof navigator !== 'undefined' && !!navigator.mediaDevices?.getUserMedia;
}

/** Short beep + buzz, so a scan is noticed without looking. */
export function scanFeedback() {
  try {
    navigator.vibrate?.(60);
    const ctx = new AudioContext();
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.frequency.value = 1800;
    gain.gain.value = 0.08;
    osc.connect(gain).connect(ctx.destination);
    osc.start();
    osc.stop(ctx.currentTime + 0.08);
    osc.onended = () => void ctx.close();
  } catch { /* no sound is fine */ }
}
