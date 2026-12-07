import { useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatPKR } from '@/lib/format';
import { ean13Modules, isEan13 } from '@/lib/ean13';
import type { Paginated } from '@/types/auth';
import type { Product } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { Printer, Plus, Trash } from '@phosphor-icons/react';

interface Label { product_unit_id: number; code: string; name: string; unit_name: string; barcode: string | null; barcode_is_ean13: boolean; price: number | null }
interface QueueItem { product_unit_id: number; title: string; qty: number }

/** Label stock: one label per page on a roll printer, or a grid on A4 sheets. Sizes in mm. */
const LAYOUTS = {
  'roll-38x25': { label: 'Label roll 38 × 25 mm', w: 38, h: 25, cols: 1, rows: 1, page: [38, 25] },
  'roll-50x25': { label: 'Label roll 50 × 25 mm', w: 50, h: 25, cols: 1, rows: 1, page: [50, 25] },
  'a4-24': { label: 'A4 sheet, 24 labels (70 × 37 mm)', w: 70, h: 37, cols: 3, rows: 8, page: [210, 297] },
} as const;
type LayoutKey = keyof typeof LAYOUTS;

export function LabelsPage() {
  const { hasPermission, branch } = useAuth();
  const canGenerate = hasPermission('products:edit');
  const [search, setSearch] = useState('');
  const [results, setResults] = useState<Product[]>([]);
  const [queue, setQueue] = useState<QueueItem[]>([]);
  const [layout, setLayout] = useState<LayoutKey>('roll-38x25');
  const [showPrice, setShowPrice] = useState(true);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (search.trim().length < 2) { setResults([]); return; }
    const t = setTimeout(() => {
      api.get<Paginated<Product>>('/products', { params: { search: search.trim(), per_page: 10 } })
        .then((r) => setResults(r.data.data)).catch(() => setResults([]));
    }, 250);
    return () => clearTimeout(t);
  }, [search]);

  const add = (p: Product, unitId: number, unitName: string) => {
    setQueue((q) => q.some((i) => i.product_unit_id === unitId) ? q : [...q, { product_unit_id: unitId, title: `${p.display_name} — ${unitName}`, qty: 1 }]);
  };

  const print = async () => {
    setBusy(true);
    try {
      const ids = queue.map((q) => q.product_unit_id);
      if (canGenerate) await api.post('/barcodes/generate', { product_unit_ids: ids });
      const labels = (await api.get<Label[]>('/labels', { params: { product_unit_ids: ids } })).data;
      const byId = new Map(labels.map((l) => [l.product_unit_id, l]));
      const missing = labels.filter((l) => !l.barcode).length;

      const L = LAYOUTS[layout];
      const { jsPDF } = await import('jspdf');
      const doc = new jsPDF({ unit: 'mm', format: [...L.page], orientation: L.page[0] > L.page[1] ? 'landscape' : 'portrait' });
      const perPage = L.cols * L.rows;
      const offsetX = (L.page[0] - L.cols * L.w) / 2;
      const offsetY = (L.page[1] - L.rows * L.h) / 2;
      let n = 0;
      for (const item of queue) {
        const label = byId.get(item.product_unit_id);
        if (!label) continue;
        for (let k = 0; k < item.qty; k++) {
          if (n > 0 && n % perPage === 0) doc.addPage([...L.page], L.page[0] > L.page[1] ? 'landscape' : 'portrait');
          const slot = n % perPage;
          drawLabel(doc, label, offsetX + (slot % L.cols) * L.w, offsetY + Math.floor(slot / L.cols) * L.h, L.w, L.h, showPrice);
          n++;
        }
      }
      window.open(doc.output('bloburl'), '_blank');
      if (missing) showToast(`${missing} item(s) have no barcode, so their labels show text only`, 'info');
    } catch (err) {
      showErrorToast(err, 'Could not make labels');
    } finally {
      setBusy(false);
    }
  };

  const total = queue.reduce((s, q) => s + q.qty, 0);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Labels" description={`Shelf and item labels with barcode and ${branch ? `${branch.name}'s` : 'the'} price. Items without a barcode get an in-store one.`} />

      <div className="grid gap-4 lg:grid-cols-2">
        <div className="space-y-2">
          <SearchInput value={search} onChange={setSearch} placeholder="Find a product to label…" />
          {results.length > 0 && (
            <ul className="divide-y rounded-xl border bg-card">
              {results.map((p) => (
                <li key={p.id} className="px-3 py-2">
                  <div className="text-sm font-medium">{p.display_name} <span className="font-mono text-xs text-muted-foreground">{p.code}</span></div>
                  <div className="flex flex-wrap gap-1 mt-1">
                    {p.units.filter((u) => u.is_sale_unit).map((u) => (
                      <Button key={u.id} variant="outline" size="sm" onClick={() => add(p, u.id, u.name)}><Plus className="size-3.5 mr-1" />{u.name}</Button>
                    ))}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </div>

        <div className="space-y-3">
          {queue.length === 0 ? <EmptyState title="No labels yet" description="Search for products and add the packs to label" /> : (
            <ul className="divide-y rounded-xl border bg-card">
              {queue.map((q) => (
                <li key={q.product_unit_id} className="flex items-center gap-2 px-3 py-2">
                  <span className="flex-1 text-sm">{q.title}</span>
                  <Input type="number" min={1} max={500} value={q.qty} className="w-20"
                    onChange={(e) => setQueue(queue.map((x) => x === q ? { ...x, qty: Math.max(1, Number(e.target.value) || 1) } : x))} aria-label="Number of labels" />
                  <Button variant="ghost" size="sm" onClick={() => setQueue(queue.filter((x) => x !== q))} aria-label="Remove"><Trash className="size-4" /></Button>
                </li>
              ))}
            </ul>
          )}
          <div className="flex flex-wrap items-end gap-3">
            <FormField label="Label stock">
              <NativeSelect value={layout} onChange={(e) => setLayout(e.target.value as LayoutKey)}>
                {Object.entries(LAYOUTS).map(([k, v]) => <NativeSelectOption key={k} value={k}>{v.label}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            <label className="flex items-center gap-2 text-sm h-7"><input type="checkbox" className="size-4" checked={showPrice} onChange={(e) => setShowPrice(e.target.checked)} />Print price</label>
            <Button onClick={print} disabled={busy || queue.length === 0} className="bg-accent hover:bg-accent/90 text-accent-foreground">
              <Printer className="size-4 mr-1" />Make {total} label{total === 1 ? '' : 's'} (PDF)
            </Button>
          </div>
        </div>
      </div>
    </div>
  );
}

type Doc = InstanceType<typeof import('jspdf').jsPDF>;

/** Name on top, unit and price, then the EAN-13 bars with digits underneath. */
function drawLabel(doc: Doc, l: Label, x: number, y: number, w: number, h: number, showPrice: boolean) {
  const pad = 1.5;
  const inner = w - pad * 2;
  const small = h < 30;
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(small ? 7 : 9);
  doc.text(doc.splitTextToSize(l.name, inner)[0], x + pad, y + pad + 2.5);
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(small ? 6.5 : 8);
  const priceText = showPrice && l.price !== null ? formatPKR(l.price) : '';
  doc.text(l.unit_name, x + pad, y + pad + (small ? 5.5 : 6.5));
  if (priceText) {
    doc.setFont('helvetica', 'bold');
    doc.text(priceText, x + w - pad, y + pad + (small ? 5.5 : 6.5), { align: 'right' });
  }

  const top = y + pad + (small ? 7 : 9);
  const digitsSpace = 2.8;
  const barHeight = Math.min(14, y + h - pad - digitsSpace - top);
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(small ? 6 : 7);
  if (l.barcode && isEan13(l.barcode)) {
    const module = Math.min(0.33, inner / 95);
    const left = x + (w - module * 95) / 2;
    const bits = ean13Modules(l.barcode);
    doc.setFillColor(0, 0, 0);
    for (let i = 0; i < bits.length; i++) {
      if (bits[i] === '1') doc.rect(left + i * module, top, module, barHeight, 'F');
    }
    doc.text(l.barcode, x + w / 2, top + barHeight + digitsSpace - 0.3, { align: 'center' });
  } else {
    doc.text(l.barcode ?? l.code, x + w / 2, top + barHeight / 2, { align: 'center' });
  }
}
