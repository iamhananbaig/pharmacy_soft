import { useEffect, useMemo, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { encodeReceipt, PRINT_WIDTHS_80MM } from '@/lib/escpos';
import { printReceipt } from '@/lib/receiptPrint';
import type { ReceiptData, ReceiptSettings } from '@/types/receipt';
import { METHOD_LABELS } from '@/types/sales';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { SlipPreview } from '@/components/SlipPreview';
import { PrinterConnectPanel } from '@/components/PrinterConnectPanel';

interface SalesSettings { payment_methods: string[]; max_discount_percent: number; above_mrp: string; round_to_rupee: boolean; invoice_prefix: string }
const METHODS = ['cash', 'card', 'jazzcash', 'easypaisa', 'bank_transfer'];

const sample = (s: ReceiptSettings, name: string): ReceiptData => ({
  pharmacy_name: name || 'Pharmacy', branch: { name: 'Main Branch', address: 'Shop 4, Main Boulevard', phone: '042-1234567', licence_no: 'DSL-0001' },
  number: 'IW-BR1-2612-42', date: '08-Dec-2026', time: '10:15 AM', cashier: 'Ali', customer: null, patient_name: 'Ayesha', doctor_name: null,
  items: [
    { name: 'Panadol 500mg', quantity: 2, unit: 'Strip', rate: 3300, discount_percent: 0, amount: 6600, batch: 'A12 exp 06/27' },
    { name: 'Augmentin 625mg', quantity: 1, unit: 'Box', rate: 64500, discount_percent: 5, amount: 61275, batch: 'K88 exp 01/28' },
  ],
  subtotal: 71100, discount_total: 3225, tax_total: 0, rounding: 25, total: 67900,
  payments: [{ label: 'Cash', amount: 67900, reference: null }], amount_received: 70000, change: 2100, voided: false, fiscal_invoice_no: null, settings: s,
});

/** Settings → Till & receipt: payment methods, discount limit, MRP rule, receipt layout and the thermal printer. */
export function TillSettingsPage() {
  const { hasPermission } = useAuth();
  const canEdit = hasPermission('settings:edit');
  const [sales, setSales] = useState<SalesSettings | null>(null);
  const [receipt, setReceipt] = useState<ReceiptSettings | null>(null);
  const [name, setName] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api.get<Record<string, Record<string, unknown>>>('/settings').then((r) => {
      setSales(r.data.sales as unknown as SalesSettings);
      setReceipt(r.data.receipt as unknown as ReceiptSettings);
      setName(String(r.data.general?.pharmacy_name ?? ''));
    }).catch((err) => showErrorToast(err, 'Failed to load settings'));
  }, []);
  const bytes = useMemo(() => (receipt ? encodeReceipt(sample(receipt, name)) : null), [receipt, name]);

  if (!sales || !receipt) return null;
  const now = new Date();
  const yymm = `${String(now.getFullYear()).slice(2)}${String(now.getMonth() + 1).padStart(2, '0')}`;

  const save = async () => {
    setBusy(true);
    try {
      await api.put('/settings/sales', { ...sales, max_discount_percent: Math.round(Number(sales.max_discount_percent) || 0) });
      await api.put('/settings/receipt', { ...receipt, print_width_mm: Number(receipt.print_width_mm), tear_feed_lines: Number(receipt.tear_feed_lines) });
      showToast('Saved', 'success');
    } catch (err) {
      showErrorToast(err, 'Failed to save');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Till & receipt" description="How the POS takes money and what the receipt looks like" action={canEdit && <Button onClick={save} disabled={busy} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save</Button>} />
      <div className="grid gap-6 lg:grid-cols-2">
        <div className="space-y-5">
          <section className="space-y-3">
            <h2 className="font-semibold">Till</h2>
            <FormField label="Payment methods (credit is always available for customers with an account)">
              <div className="flex flex-wrap gap-3 text-sm">
                {METHODS.map((m) => (
                  <label key={m} className="flex items-center gap-2"><input type="checkbox" className="size-4" disabled={!canEdit || m === 'cash'} checked={sales.payment_methods.includes(m)}
                    onChange={(e) => setSales({ ...sales, payment_methods: e.target.checked ? [...sales.payment_methods, m] : sales.payment_methods.filter((x) => x !== m) })} />{METHOD_LABELS[m]}</label>
                ))}
              </div>
            </FormField>
            <div className="grid grid-cols-2 gap-3">
              <FormField label="Highest discount % without a manager"><Input type="number" min={0} max={100} disabled={!canEdit} value={sales.max_discount_percent} onChange={(e) => setSales({ ...sales, max_discount_percent: Number(e.target.value) })} /></FormField>
              <FormField label="Price above the batch MRP">
                <NativeSelect className="w-full" disabled={!canEdit} value={sales.above_mrp} onChange={(e) => setSales({ ...sales, above_mrp: e.target.value })}>
                  <NativeSelectOption value="warn">Warn, allow and flag</NativeSelectOption>
                  <NativeSelectOption value="block">Block the sale</NativeSelectOption>
                </NativeSelect>
              </FormField>
            </div>
            <FormField label={`Invoice prefix — numbers look like ${sales.invoice_prefix || 'IW'}-BR1-${yymm}-1 (branch, year + month, count restarts monthly)`}>
              <Input className="max-w-40 uppercase" maxLength={10} disabled={!canEdit} value={sales.invoice_prefix} onChange={(e) => setSales({ ...sales, invoice_prefix: e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '') })} />
            </FormField>
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" disabled={!canEdit} checked={sales.round_to_rupee} onChange={(e) => setSales({ ...sales, round_to_rupee: e.target.checked })} />Round bills to the whole rupee</label>
          </section>

          <section className="space-y-3">
            <h2 className="font-semibold">Receipt</h2>
            <FormField label="Extra header lines (NTN, timings…)"><Textarea rows={2} disabled={!canEdit} value={receipt.header_lines} onChange={(e) => setReceipt({ ...receipt, header_lines: e.target.value })} /></FormField>
            <FormField label="Footer"><Textarea rows={2} disabled={!canEdit} value={receipt.footer_text} onChange={(e) => setReceipt({ ...receipt, footer_text: e.target.value })} /></FormField>
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
              <FormField label="Paper"><NativeSelect className="w-full" disabled={!canEdit} value={receipt.paper_width} onChange={(e) => setReceipt({ ...receipt, paper_width: e.target.value as '58' | '80' })}><NativeSelectOption value="80">80 mm</NativeSelectOption><NativeSelectOption value="58">58 mm</NativeSelectOption></NativeSelect></FormField>
              <FormField label="Text"><NativeSelect className="w-full" disabled={!canEdit || receipt.paper_width === '58'} value={receipt.text_size} onChange={(e) => setReceipt({ ...receipt, text_size: e.target.value as 'large' | 'compact' })}><NativeSelectOption value="large">Large</NativeSelectOption><NativeSelectOption value="compact">Compact</NativeSelectOption></NativeSelect></FormField>
              <FormField label="Print width"><NativeSelect className="w-full" disabled={!canEdit || receipt.paper_width === '58'} value={String(receipt.print_width_mm)} onChange={(e) => setReceipt({ ...receipt, print_width_mm: Number(e.target.value) })}>{PRINT_WIDTHS_80MM.map((w) => <NativeSelectOption key={w} value={String(w)}>{w} mm</NativeSelectOption>)}</NativeSelect></FormField>
              <FormField label="Feed after"><Input type="number" min={0} max={10} disabled={!canEdit} value={receipt.tear_feed_lines} onChange={(e) => setReceipt({ ...receipt, tear_feed_lines: Number(e.target.value) })} /></FormField>
            </div>
            <div className="flex flex-wrap gap-4 text-sm">
              <label className="flex items-center gap-2"><input type="checkbox" className="size-4" disabled={!canEdit} checked={receipt.show_batch} onChange={(e) => setReceipt({ ...receipt, show_batch: e.target.checked })} />Batch and expiry on each line</label>
              <label className="flex items-center gap-2"><input type="checkbox" className="size-4" disabled={!canEdit} checked={receipt.auto_print} onChange={(e) => setReceipt({ ...receipt, auto_print: e.target.checked })} />Print as soon as a bill is saved</label>
            </div>
          </section>

          <section className="space-y-2">
            <h2 className="font-semibold">Thermal printer on this computer</h2>
            <p className="text-sm text-muted-foreground">Pair a USB-serial or Bluetooth ESC/POS printer here. Without one, receipts go to the browser’s print dialog (a USB receipt printer installed in Windows works that way).</p>
            <PrinterConnectPanel />
            <Button variant="outline" size="sm" onClick={() => printReceipt(sample(receipt, name)).catch((err) => showErrorToast(err, 'Test print failed'))}>Print a test receipt</Button>
          </section>
        </div>
        <div className="rounded-xl bg-muted p-3">{bytes && <SlipPreview bytes={bytes} />}</div>
      </div>
    </div>
  );
}
