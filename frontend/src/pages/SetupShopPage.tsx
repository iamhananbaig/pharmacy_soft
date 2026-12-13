import { useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { encodeReceipt } from '@/lib/escpos';
import { sampleReceipt } from '@/lib/sampleReceipt';
import type { ReceiptSettings } from '@/types/receipt';
import { METHOD_LABELS } from '@/types/sales';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { FormField } from '@/components/FormField';
import { PageSpinner } from '@/components/PageSpinner';
import { SlipPreview } from '@/components/SlipPreview';
import { Tip, Wizard } from '@/components/setup/Wizard';

interface General { pharmacy_name: string; address: string; phone: string }
interface Sales { payment_methods: string[]; max_discount_percent: number; above_mrp: string; round_to_rupee: boolean; invoice_prefix: string }
const METHODS = ['cash', 'card', 'jazzcash', 'easypaisa', 'bank_transfer'];
const STEPS = ['Your pharmacy', 'Taking money', 'The receipt'];

/** Guide 1: the settings every shop needs before its first bill, in plain words. */
export function SetupShopPage() {
  const navigate = useNavigate();
  const { reload } = useAuth();
  const [step, setStep] = useState(0);
  const [general, setGeneral] = useState<General | null>(null);
  const [sales, setSales] = useState<Sales | null>(null);
  const [receipt, setReceipt] = useState<ReceiptSettings | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api.get<Record<string, Record<string, unknown>>>('/settings').then((r) => {
      setGeneral(r.data.general as unknown as General);
      setSales(r.data.sales as unknown as Sales);
      setReceipt(r.data.receipt as unknown as ReceiptSettings);
    }).catch((err) => showErrorToast(err, 'Failed to load settings'));
  }, []);
  const bytes = useMemo(() => (receipt && general ? encodeReceipt(sampleReceipt(receipt, general.pharmacy_name, sales?.invoice_prefix)) : null), [receipt, general, sales?.invoice_prefix]);

  if (!general || !sales || !receipt) return <PageSpinner />;

  const save = async (key: string, body: object) => {
    setBusy(true);
    try {
      await api.put(`/settings/${key}`, body);
      return true;
    } catch (err) {
      showErrorToast(err, 'Could not save');
      return false;
    } finally {
      setBusy(false);
    }
  };

  const onNext = async () => {
    if (step === 0) {
      if (!general.pharmacy_name.trim()) { showToast('Enter the pharmacy name', 'error'); return false; }
      const ok = (await save('general', { pharmacy_name: general.pharmacy_name, address: general.address, phone: general.phone }))
        && await save('receipt', { header_lines: receipt.header_lines });
      if (ok) void reload().catch(() => {}); // the menu shows the pharmacy name
      return ok;
    }
    if (step === 1) return save('sales', { ...sales, max_discount_percent: Math.round(Number(sales.max_discount_percent) || 0) });
    const ok = (await save('receipt', { ...receipt, print_width_mm: Number(receipt.print_width_mm), tear_feed_lines: Number(receipt.tear_feed_lines) }))
      && save('setup', { shop_done: true });
    if (ok) { showToast('Shop set up', 'success'); navigate('/setup'); }
    return ok;
  };

  const now = new Date();
  const yymm = `${String(now.getFullYear()).slice(2)}${String(now.getMonth() + 1).padStart(2, '0')}`;

  return (
    <Wizard title="Shop setup" intro="Three short steps. Everything here can be changed later in Settings and Till & receipt." steps={STEPS} step={step} onStep={setStep} onNext={onNext} busy={busy}>
      {step === 0 && (
        <div className="space-y-4">
          <FormField label="Pharmacy name (top of every receipt)" required><Input value={general.pharmacy_name} onChange={(e) => setGeneral({ ...general, pharmacy_name: e.target.value })} autoFocus /></FormField>
          <div className="grid gap-4 sm:grid-cols-2">
            <FormField label="Head office address"><Input value={general.address} onChange={(e) => setGeneral({ ...general, address: e.target.value })} /></FormField>
            <FormField label="Phone"><Input value={general.phone} onChange={(e) => setGeneral({ ...general, phone: e.target.value })} placeholder="042-1234567" /></FormField>
          </div>
          <FormField label="Extra lines under the name (NTN, STRN, timings…)">
            <Textarea rows={2} value={receipt.header_lines} onChange={(e) => setReceipt({ ...receipt, header_lines: e.target.value })} placeholder={'NTN 1234567-8\nOpen 9 am – 11 pm'} />
          </FormField>
          <Tip>Each branch's own address, phone and drug licence number are set in Branches — receipts show the branch's when it has one.</Tip>
        </div>
      )}

      {step === 1 && (
        <div className="space-y-4">
          <FormField label="How customers can pay (cash always; “on account” is for credit customers)">
            <div className="flex flex-wrap gap-3 text-sm">
              {METHODS.map((m) => (
                <label key={m} className="flex items-center gap-2"><input type="checkbox" className="size-4" disabled={m === 'cash'} checked={sales.payment_methods.includes(m)}
                  onChange={(e) => setSales({ ...sales, payment_methods: e.target.checked ? [...sales.payment_methods, m] : sales.payment_methods.filter((x) => x !== m) })} />{METHOD_LABELS[m]}</label>
              ))}
            </div>
          </FormField>
          <FormField label={`Invoice prefix — bills will be numbered ${sales.invoice_prefix || 'IW'}-BR1-${yymm}-1, -2, …`}>
            <Input className="max-w-40 uppercase" maxLength={10} value={sales.invoice_prefix} onChange={(e) => setSales({ ...sales, invoice_prefix: e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '') })} />
          </FormField>
          <div className="grid gap-4 sm:grid-cols-2">
            <FormField label="Discount limit % — more needs a manager’s approval"><Input type="number" min={0} max={100} value={sales.max_discount_percent} onChange={(e) => setSales({ ...sales, max_discount_percent: Number(e.target.value) })} /></FormField>
            <FormField label="Selling above the printed MRP">
              <NativeSelect className="w-full" value={sales.above_mrp} onChange={(e) => setSales({ ...sales, above_mrp: e.target.value })}>
                <NativeSelectOption value="warn">Warn, allow and flag it (recommended)</NativeSelectOption>
                <NativeSelectOption value="block">Block the sale</NativeSelectOption>
              </NativeSelect>
            </FormField>
          </div>
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={sales.round_to_rupee} onChange={(e) => setSales({ ...sales, round_to_rupee: e.target.checked })} />Round bills to the whole rupee (loose tablets make paisa)</label>
          <Tip>Pharmacists and managers give discounts up to this limit themselves. A bigger discount — or any discount from a cashier — is sent to a manager, who approves it from their screen; the till waits (or holds the bill). Each branch can have its own limit under Branches.</Tip>
        </div>
      )}

      {step === 2 && (
        <div className="grid gap-4 md:grid-cols-2">
          <div className="space-y-4">
            <FormField label="Receipt paper">
              <NativeSelect className="w-full" value={receipt.paper_width} onChange={(e) => setReceipt({ ...receipt, paper_width: e.target.value as '58' | '80' })}>
                <NativeSelectOption value="80">80 mm (standard)</NativeSelectOption>
                <NativeSelectOption value="58">58 mm (small handheld printers)</NativeSelectOption>
              </NativeSelect>
            </FormField>
            <FormField label="Footer (return policy, thanks…)"><Textarea rows={3} value={receipt.footer_text} onChange={(e) => setReceipt({ ...receipt, footer_text: e.target.value })} /></FormField>
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={receipt.show_batch} onChange={(e) => setReceipt({ ...receipt, show_batch: e.target.checked })} />Show batch and expiry on each line</label>
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={receipt.auto_print} onChange={(e) => setReceipt({ ...receipt, auto_print: e.target.checked })} />Print as soon as a bill is paid</label>
            <Tip>The printer itself is paired per tablet, in the “This till” step.</Tip>
          </div>
          <div className="rounded-xl bg-muted p-3">{bytes && <SlipPreview bytes={bytes} />}</div>
        </div>
      )}
    </Wizard>
  );
}
