import { useEffect, useState } from 'react';
import api from '@/services/api';
import { buttonVariants } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { DownloadSimple } from '@phosphor-icons/react';

interface AppInfo { latest_version: string | null; download_url: string | null; notes: string | null }

/** A QR code (SVG) of `text`, with zxing's writer loaded only when needed; the .wasm is served by this app. */
async function qrSvg(text: string): Promise<string> {
  const [{ prepareZXingModule, writeBarcode }, { default: wasmUrl }] = await Promise.all([
    import('zxing-wasm/writer'),
    import('zxing-wasm/writer/zxing_writer.wasm?url'),
  ]);
  await prepareZXingModule({
    overrides: { locateFile: (path: string, prefix: string) => (path.endsWith('.wasm') ? wasmUrl : prefix + path) },
    fireImmediately: true,
  });
  const res = await writeBarcode(text, { format: 'QRCode' });
  if (res.error) throw new Error(res.error);
  // Zint's SVG has a fixed size and no viewBox: give it one so it scales, and drop the XML prolog.
  const svg = res.svg.slice(res.svg.indexOf('<svg'));
  return svg.replace(/<svg width="(\d+(?:\.\d+)?)" height="(\d+(?:\.\d+)?)"/, '<svg viewBox="0 0 $1 $2" shape-rendering="crispEdges"');
}

/**
 * The Android app: the version and link set under Devices → App updates (public `GET /app/android`),
 * a Download button, and a QR code so a phone can pick the link up from a tablet or PC screen.
 */
export function AppDownloadDialog({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
  const [info, setInfo] = useState<AppInfo | null>(null);
  const [failed, setFailed] = useState(false);
  const [qr, setQr] = useState<string | null>(null);

  useEffect(() => {
    if (!open) return;
    let live = true;
    setFailed(false);
    api.get<AppInfo>('/app/android')
      .then((r) => {
        if (!live) return;
        setInfo(r.data);
        if (r.data.download_url) qrSvg(r.data.download_url).then((s) => live && setQr(s)).catch(() => live && setQr(null));
      })
      .catch(() => live && setFailed(true));
    return () => { live = false; };
  }, [open]);

  const url = info?.download_url;

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-sm">
        <DialogHeader>
          <DialogTitle>Get the phone app</DialogTitle>
          <DialogDescription>The Android app for selling, stock checks and receiving on a phone.</DialogDescription>
        </DialogHeader>
        {failed ? (
          <p className="text-sm text-destructive">Couldn’t reach the server. Try again in a moment.</p>
        ) : !info ? (
          <div className="flex justify-center py-6"><Spinner className="size-5" /></div>
        ) : !url ? (
          <p className="text-sm text-muted-foreground">No download link has been set yet. An admin adds it under <b>Devices → App updates</b>.</p>
        ) : (
          <div className="flex flex-col items-center gap-4">
            {qr
              ? <div className="size-48 rounded-lg bg-white p-2 [&>svg]:size-full" aria-label="QR code of the download link" dangerouslySetInnerHTML={{ __html: qr }} />
              : <div className="flex size-48 items-center justify-center"><Spinner className="size-5" /></div>}
            <p className="text-center text-sm text-muted-foreground">Scan this with the phone’s camera, or open this page on the phone and tap Download.</p>
            <a href={url} rel="noopener" className={cn(buttonVariants({ size: 'lg' }), 'w-full')}>
              <DownloadSimple className="size-4" /> Download{info.latest_version ? ` version ${info.latest_version}` : ''}
            </a>
            {info.notes && <p className="w-full whitespace-pre-line text-xs text-muted-foreground">What’s new: {info.notes}</p>}
            <p className="text-xs text-muted-foreground">On the phone, allow installing from this browser when Android asks, then open the downloaded file.</p>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
