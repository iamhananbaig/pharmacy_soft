import { useEffect, useMemo, useState } from 'react';
import { encodeReceipt } from '@/lib/escpos';
import { fetchReceipt, noteReprint, printReceipt } from '@/lib/receiptPrint';
import { showErrorToast, showToast } from '@/lib/toast';
import { printer } from '@/services/printer';
import type { ReceiptData } from '@/types/receipt';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { SlipPreview } from '@/components/SlipPreview';
import { PrinterConnectPanel } from '@/components/PrinterConnectPanel';
import { Printer } from '@phosphor-icons/react';

/** Preview a sale's receipt as the printer will print it, and print it again (marked DUPLICATE). */
export function ReceiptDialog({ saleId, onClose }: { saleId: number | null; onClose: () => void }) {
  const [data, setData] = useState<ReceiptData | null>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (!saleId) { setData(null); return; }
    fetchReceipt(saleId).then(setData).catch((err) => { showErrorToast(err, 'Could not load the receipt'); onClose(); });
  }, [saleId, onClose]);
  const bytes = useMemo(() => (data ? encodeReceipt(data, { reprint: true, autoCut: printer.autoCut }) : null), [data]);

  const print = async () => {
    if (!data) return;
    setBusy(true);
    try {
      const how = await printReceipt(data, { reprint: true });
      if (saleId) noteReprint(saleId);
      if (how === 'thermal') showToast('Printed', 'success');
    } catch (err) {
      showErrorToast(err, 'Printing failed');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={saleId !== null} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="flex max-h-[92dvh] flex-col sm:max-w-lg">
        <DialogHeader><DialogTitle>Receipt {data?.number}</DialogTitle></DialogHeader>
        <div className="min-h-0 flex-1 overflow-auto rounded-md bg-muted p-3">{bytes && <SlipPreview bytes={bytes} />}</div>
        <details className="text-sm"><summary className="cursor-pointer text-muted-foreground">Thermal printer (USB / Bluetooth)</summary><div className="pt-2"><PrinterConnectPanel /></div></details>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>Close</Button>
          <Button onClick={print} disabled={!data || busy} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Printer className="size-4 mr-1" />Print</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
