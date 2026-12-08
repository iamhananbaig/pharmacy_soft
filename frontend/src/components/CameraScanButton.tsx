import { useEffect, useRef, useState } from 'react';
import { Camera, Flashlight, SpinnerGap } from '@phosphor-icons/react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cameraError, canUseCamera, loadReader, scanFeedback } from '@/lib/cameraScan';
import { cn } from '@/lib/utils';

/**
 * A camera button for a scan box: opens the camera and hands each barcode read to
 * `onScan`, the same as a scanner would. With `continuous` the camera stays open for the
 * next pack (the same code is ignored for 2 s so one pack isn't counted twice); otherwise
 * it closes after the first read.
 */
export function CameraScanButton({ onScan, continuous = false, className, title = 'Scan with the camera' }: {
  onScan: (code: string) => void | Promise<void>; continuous?: boolean; className?: string; title?: string;
}) {
  const [open, setOpen] = useState(false);
  if (!canUseCamera()) return null;

  return (
    <>
      <Button type="button" variant="ghost" size="icon" title={title} aria-label={title} onClick={() => setOpen(true)} className={className}>
        <Camera className="size-5" />
      </Button>
      {open && <CameraScanDialog onScan={onScan} continuous={continuous} onClose={() => setOpen(false)} />}
    </>
  );
}

function CameraScanDialog({ onScan, continuous, onClose }: { onScan: (code: string) => void | Promise<void>; continuous: boolean; onClose: () => void }) {
  const video = useRef<HTMLVideoElement>(null);
  const [status, setStatus] = useState<'starting' | 'scanning' | 'error'>('starting');
  const [error, setError] = useState('');
  const [last, setLast] = useState<{ code: string; count: number } | null>(null);
  const [torch, setTorch] = useState<{ on: boolean; track: MediaStreamTrack } | null>(null);
  const handler = useRef(onScan);
  handler.current = onScan;
  const close = useRef(onClose);
  close.current = onClose;

  useEffect(() => {
    let stopped = false;
    let stream: MediaStream | null = null;
    let timer = 0;
    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d', { willReadFrequently: true })!;
    let lastCode = '';
    let lastAt = 0;
    let count = 0;
    // A code is only taken when two frames in a row agree: a single frame can misread part
    // of a barcode as another valid code (a UPC or EAN-8 inside an EAN-13).
    let candidate = '';

    (async () => {
      try {
        const [read, s] = await Promise.all([
          loadReader(),
          navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } } }),
        ]);
        stream = s;
        if (stopped) return;
        const track = s.getVideoTracks()[0];
        const caps = (track.getCapabilities?.() ?? {}) as MediaTrackCapabilities & { focusMode?: string[]; torch?: boolean };
        if (caps.focusMode?.includes('continuous')) track.applyConstraints({ advanced: [{ focusMode: 'continuous' } as MediaTrackConstraintSet] }).catch(() => {});
        if (caps.torch) setTorch({ on: false, track });
        const v = video.current!;
        v.srcObject = s;
        await v.play();
        setStatus('scanning');

        const tick = async () => {
          if (stopped) return;
          if (v.videoWidth) {
            // The middle of the picture, where the guide box is: smaller, so faster and the
            // pack's other codes don't get read by mistake.
            const w = Math.round(v.videoWidth * 0.8);
            const h = Math.round(v.videoHeight * 0.6);
            canvas.width = w;
            canvas.height = h;
            ctx.drawImage(v, (v.videoWidth - w) / 2, (v.videoHeight - h) / 2, w, h, 0, 0, w, h);
            const found = (await read(ctx.getImageData(0, 0, w, h)).catch(() => []))[0];
            const now = performance.now();
            const confirmed = !!found?.text && found.text === candidate;
            candidate = found?.text ?? '';
            if (found?.text === lastCode && now - lastAt <= 2000) {
              lastAt = now; // still pointed at the same pack: keep ignoring it
            } else if (confirmed && found?.text && !stopped) {
              lastCode = found.text;
              lastAt = now;
              count += 1;
              scanFeedback();
              setLast({ code: found.text, count });
              await handler.current(found.text);
              if (!continuous) { close.current(); return; }
            }
          }
          timer = window.setTimeout(tick, 100);
        };
        void tick();
      } catch (err) {
        if (stopped) return;
        setStatus('error');
        setError(err instanceof DOMException || !window.isSecureContext ? cameraError(err) : 'The barcode reader could not be loaded. Check the connection and try again.');
      }
    })();

    return () => {
      stopped = true;
      clearTimeout(timer);
      stream?.getTracks().forEach((t) => t.stop());
    };
  }, [continuous]);

  const toggleTorch = () => {
    if (!torch) return;
    const on = !torch.on;
    torch.track.applyConstraints({ advanced: [{ torch: on } as MediaTrackConstraintSet] }).then(() => setTorch({ ...torch, on })).catch(() => setTorch(null));
  };

  return (
    <Dialog open onOpenChange={(o) => { if (!o) onClose(); }}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Scan with the camera</DialogTitle>
          <DialogDescription>Hold the barcode inside the box, about a hand's width away. Small 2D codes need good light.</DialogDescription>
        </DialogHeader>
        <div className="relative aspect-[4/3] overflow-hidden rounded-lg bg-black">
          <video ref={video} muted playsInline className="size-full object-cover" />
          {status === 'scanning' && <div className="pointer-events-none absolute inset-x-[10%] inset-y-[20%] rounded-lg border-2 border-white/80 shadow-[0_0_0_100vmax_rgba(0,0,0,0.35)]" />}
          {status === 'starting' && <div className="absolute inset-0 flex items-center justify-center gap-2 text-sm text-white"><SpinnerGap className="size-5 animate-spin" />Starting the camera…</div>}
          {status === 'error' && <div className="absolute inset-0 flex items-center justify-center p-6 text-center text-sm text-white">{error}</div>}
          {torch && (
            <Button type="button" size="icon" variant="secondary" onClick={toggleTorch} title="Torch" aria-label="Torch" className={cn('absolute right-2 top-2', torch.on && 'bg-yellow-300 text-black hover:bg-yellow-200')}>
              <Flashlight className="size-5" />
            </Button>
          )}
        </div>
        <p className="min-h-5 truncate text-sm text-muted-foreground">
          {last ? <>Read <span className="font-mono text-foreground">{last.code.replaceAll(String.fromCharCode(29), ' ')}</span>{continuous && last.count > 1 && ` · ${last.count} scans`}</> : continuous ? 'The camera stays open — scan the next pack.' : ''}
        </p>
        <DialogFooter>
          <Button type="button" onClick={onClose}>{continuous ? 'Done' : 'Close'}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
