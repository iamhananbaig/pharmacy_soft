import { useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { toPaisa } from '@/lib/format';
import { DOSAGE_FORMS, capitalise, type PriceList, type Product, type Ref } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { FormField } from '@/components/FormField';
import { LookupPicker } from '@/components/LookupPicker';
import { CaretDown, Plus, Trash } from '@phosphor-icons/react';
import { cn } from '@/lib/utils';

interface UnitRow { id?: number; name: string; multiplier: string; is_sale_unit: boolean; barcodes: string; price: string }
interface FormState {
  code: string; name: string; strength: string; dosage_form: string;
  generic: Ref | null; manufacturer: Ref | null; category: Ref | null;
  allow_loose_sale: boolean; is_discountable: boolean; is_prescription: boolean; tax_rate: string; pct_code: string; notes: string; is_active: boolean;
  units: UnitRow[]; purchase: number;
}

const unitRow = (name: string, multiplier: number): UnitRow => ({ name, multiplier: String(multiplier), is_sale_unit: true, barcodes: '', price: '' });
const EMPTY: FormState = {
  code: '', name: '', strength: '', dosage_form: 'tablet', generic: null, manufacturer: null, category: null,
  allow_loose_sale: true, is_discountable: true, is_prescription: false, tax_rate: '0', pct_code: '', notes: '', is_active: true,
  units: [unitRow('Tablet', 1), unitRow('Strip', 10), unitRow('Box', 100)], purchase: 2,
};
/** Common pack shapes, one tap to fill the pack rows (then type the counts). */
const PRESETS: { label: string; form: string; units: [string, number][] }[] = [
  { label: 'Tablets', form: 'tablet', units: [['Tablet', 1], ['Strip', 10], ['Box', 100]] },
  { label: 'Capsules', form: 'capsule', units: [['Capsule', 1], ['Strip', 10], ['Box', 100]] },
  { label: 'Bottle', form: 'solution', units: [['Bottle', 1], ['Box', 12]] },
  { label: 'Tube', form: 'cream', units: [['Tube', 1], ['Box', 12]] },
  { label: 'Jar', form: 'other', units: [['Tablet', 1], ['Jar', 30]] },
  { label: 'Single item', form: 'other', units: [['Piece', 1]] },
];

const rupees = (paisa: number | null) => (paisa === null ? '' : String(paisa / 100));
const splitCodes = (s: string) => s.split(/[\s,]+/).map((c) => c.trim()).filter(Boolean);

/**
 * Add or edit a product: units, barcodes and main-list prices. `preset` fills a new product
 * (e.g. the barcode just scanned while receiving goods: it goes on the purchase pack).
 */
export function ProductDialog({ editing, preset, onClose, onSaved }: {
  editing: Product | 'new' | null;
  preset?: { barcode?: string; name?: string };
  onClose: () => void;
  onSaved: (product: Product) => void;
}) {
  const { hasPermission } = useAuth();
  const canPrice = hasPermission('prices:edit');
  const [f, setF] = useState<FormState>(EMPTY);
  const [saving, setSaving] = useState(false);
  const [mainListId, setMainListId] = useState<number | null>(null);
  const [more, setMore] = useState(false);

  useEffect(() => {
    if (!canPrice) return;
    api.get<PriceList[]>('/price-lists').then((r) => setMainListId(r.data.find((l) => l.is_main)?.id ?? null)).catch(() => {});
  }, [canPrice]);

  useEffect(() => {
    if (editing === null) return;
    if (editing === 'new') {
      setMore(false);
      setF({
        ...EMPTY,
        name: preset?.name ?? '',
        units: EMPTY.units.map((u, i) => (i === EMPTY.purchase && preset?.barcode ? { ...u, barcodes: preset.barcode } : u)),
      });
      return;
    }
    const p = editing;
    const units = p.units.filter((u) => u.is_active);
    setMore(Number(p.tax_rate) > 0 || !!p.pct_code || !!p.notes);
    setF({
      code: p.code, name: p.name, strength: p.strength ?? '', dosage_form: p.dosage_form ?? '',
      generic: p.generic, manufacturer: p.manufacturer, category: p.category,
      allow_loose_sale: p.allow_loose_sale, is_discountable: p.is_discountable ?? true, is_prescription: p.is_prescription, tax_rate: String(p.tax_rate),
      pct_code: p.pct_code ?? '', notes: p.notes ?? '', is_active: p.is_active,
      units: units.map((u) => ({ id: u.id, name: u.name, multiplier: String(u.multiplier), is_sale_unit: u.is_sale_unit, barcodes: u.barcodes.map((b) => b.barcode).join(' '), price: rupees(u.price) })),
      purchase: Math.max(0, units.findIndex((u) => u.is_purchase_unit)),
    });
  }, [editing, preset?.barcode, preset?.name]);

  const setUnit = (i: number, patch: Partial<UnitRow>) => setF({ ...f, units: f.units.map((u, j) => (j === i ? { ...u, ...patch } : u)) });
  const removeUnit = (i: number) => setF({ ...f, units: f.units.filter((_, j) => j !== i), purchase: f.purchase === i ? 0 : f.purchase > i ? f.purchase - 1 : f.purchase });

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    const body = {
      ...(f.code.trim() && { code: f.code.trim() }),
      name: f.name.trim(), strength: f.strength.trim() || null, dosage_form: f.dosage_form || null,
      generic_id: f.generic?.id ?? null, manufacturer_id: f.manufacturer?.id ?? null, category_id: f.category?.id ?? null,
      allow_loose_sale: f.allow_loose_sale, is_discountable: f.is_discountable, is_prescription: f.is_prescription, tax_rate: Number(f.tax_rate) || 0,
      pct_code: f.pct_code.trim() || null, notes: f.notes.trim() || null, is_active: f.is_active,
      units: f.units.map((u, i) => ({
        ...(u.id && { id: u.id }), name: u.name.trim(), multiplier: Number(u.multiplier),
        is_purchase_unit: i === f.purchase, is_sale_unit: u.is_sale_unit, barcodes: splitCodes(u.barcodes),
      })),
    };
    try {
      let saved = editing === 'new'
        ? (await api.post<Product>('/products', body)).data
        : (await api.put<Product>(`/products/${(editing as Product).id}`, body)).data;

      // Main-list prices typed in the dialog, matched to the saved units by multiplier.
      if (canPrice && mainListId) {
        const items = f.units.flatMap((u) => {
          const unit = saved.units.find((s) => s.is_active && s.multiplier === Number(u.multiplier));
          if (!unit) return [];
          const price = u.price.trim() === '' ? null : toPaisa(u.price);
          return price === unit.price ? [] : [{ product_unit_id: unit.id, price }];
        });
        if (items.length) {
          await api.put(`/price-lists/${mainListId}/items`, { items });
          saved = (await api.get<Product>(`/products/${saved.id}`)).data;
        }
      }
      showToast(editing === 'new' ? `Added ${saved.display_name} (${saved.code})` : 'Saved', 'success');
      onSaved(saved);
    } catch (err) {
      showErrorToast(err, 'Failed to save product');
    } finally {
      setSaving(false);
    }
  };

  const base = f.units.find((u) => Number(u.multiplier) === 1)?.name.trim() || f.units[0]?.name.trim() || 'unit';
  const applyPreset = (p: (typeof PRESETS)[number]) => {
    // A scanned barcode (quick add on a GRN) stays on the pack you buy in.
    const code = f.units[f.purchase]?.barcodes ?? '';
    setF({ ...f, dosage_form: p.form, purchase: p.units.length - 1,
      units: p.units.map(([n, m], i) => ({ ...unitRow(n, m), barcodes: i === p.units.length - 1 ? code : '' })) });
  };
  const check = (key: 'allow_loose_sale' | 'is_discountable' | 'is_prescription' | 'is_active', label: string, title?: string) => (
    <label className="flex items-center gap-2 text-sm" title={title}>
      <input type="checkbox" className="size-4" checked={f[key]} onChange={(e) => setF({ ...f, [key]: e.target.checked })} />{label}
    </label>
  );

  return (
    <Dialog open={editing !== null} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>
            {editing === 'new' ? 'Add product' : `Edit ${(editing as Product | null)?.display_name ?? ''}`}
            {editing && editing !== 'new' && <span className="ml-2 font-mono text-xs font-normal text-muted-foreground">{editing.code}</span>}
          </DialogTitle>
          <DialogDescription>What it is, how it is packed and what each pack sells for.</DialogDescription>
        </DialogHeader>
        <form onSubmit={save} className="space-y-5">
          <Section title="Product">
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
              <div className="col-span-2">
                <FormField label="Brand name" required>
                  <Input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} minLength={2} required autoFocus />
                </FormField>
              </div>
              <FormField label="Strength"><Input value={f.strength} onChange={(e) => setF({ ...f, strength: e.target.value })} placeholder="500mg" /></FormField>
              <FormField label="Dosage form">
                <NativeSelect className="w-full" value={f.dosage_form} onChange={(e) => setF({ ...f, dosage_form: e.target.value })}>
                  <NativeSelectOption value="">—</NativeSelectOption>
                  {DOSAGE_FORMS.map((d) => <NativeSelectOption key={d} value={d}>{capitalise(d)}</NativeSelectOption>)}
                </NativeSelect>
              </FormField>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <FormField label="Generic (salt)"><LookupPicker endpoint="generics" value={f.generic} onChange={(v) => setF({ ...f, generic: v })} placeholder="e.g. Paracetamol" canCreate /></FormField>
              <FormField label="Manufacturer"><LookupPicker endpoint="manufacturers" value={f.manufacturer} onChange={(v) => setF({ ...f, manufacturer: v })} canCreate /></FormField>
              <FormField label="Category"><LookupPicker endpoint="categories" value={f.category} onChange={(v) => setF({ ...f, category: v })} canCreate /></FormField>
            </div>
          </Section>

          <Section title="Packs & prices" action={f.units.length < 5 && (
            <Button type="button" variant="outline" size="sm" onClick={() => setF({ ...f, units: [...f.units, unitRow('', 0)] })}><Plus className="size-3.5 mr-1" />Add pack</Button>
          )}>
            {editing === 'new' && (
              <div className="flex flex-wrap items-center gap-1.5">
                <span className="text-xs text-muted-foreground">Start from:</span>
                {PRESETS.map((p) => (
                  <Button key={p.label} type="button" variant="outline" size="sm" className="h-7 text-xs" onClick={() => applyPreset(p)}>{p.label}</Button>
                ))}
              </div>
            )}
            <div className="overflow-x-auto">
            <div className="grid min-w-[36rem] grid-cols-[minmax(6rem,1fr)_8.5rem_minmax(8rem,1.4fr)_7rem_4.5rem_2rem] gap-x-2 gap-y-1.5 items-center text-xs">
              <span className="text-muted-foreground">Pack</span>
              <span className="text-muted-foreground">Contains</span>
              <span className="text-muted-foreground">Barcodes (scan or type)</span>
              <span className="text-muted-foreground">Selling price</span>
              <span className="text-muted-foreground" title="The pack you order from suppliers">We buy</span>
              <span />
              {f.units.map((u, i) => (
                <UnitFields key={i} u={u} i={i} base={base} purchase={f.purchase === i} canPrice={canPrice}
                  onChange={(patch) => setUnit(i, patch)} onPurchase={() => setF({ ...f, purchase: i })}
                  onRemove={f.units.length > 1 ? () => removeUnit(i) : undefined} />
              ))}
            </div>
            </div>
            <p className="text-xs text-muted-foreground">
              Stock is counted in {base}s. Leave a smaller pack&apos;s price empty and it is worked out from the larger one.
              {!canPrice && ' Prices need the “edit prices” permission.'}
            </p>
            {check('allow_loose_sale', `Can sell loose (single ${base}s)`)}
          </Section>

          <Section title="At the till">
            <div className="flex flex-wrap gap-x-6 gap-y-2">
              {check('is_prescription', 'Prescription only (Rx)')}
              {check('is_discountable', 'Can be discounted', 'Off: no line or bill discount at the till, and bill offers skip it (deals that name it still apply)')}
            </div>
          </Section>

          <div className="rounded-lg border">
            <button type="button" onClick={() => setMore(!more)} aria-expanded={more}
              className="flex w-full items-center justify-between px-3 py-2 text-sm font-medium">
              <span>More details <span className="font-normal text-muted-foreground">— product code, sales tax, PCT code, notes</span></span>
              <CaretDown className={cn('size-4 transition-transform', more && 'rotate-180')} />
            </button>
            {more && (
              <div className="space-y-3 border-t p-3">
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                  <FormField label="Product code"><Input value={f.code} onChange={(e) => setF({ ...f, code: e.target.value })} placeholder="Automatic" /></FormField>
                  <FormField label="Sales tax %"><Input type="number" min={0} max={100} step="0.01" value={f.tax_rate} onChange={(e) => setF({ ...f, tax_rate: e.target.value })} /></FormField>
                  <FormField label="PCT code"><Input value={f.pct_code} onChange={(e) => setF({ ...f, pct_code: e.target.value })} /></FormField>
                </div>
                <FormField label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} /></FormField>
              </div>
            )}
          </div>

          <DialogFooter className="items-center">
            {editing !== 'new' && <div className="mr-auto">{check('is_active', 'Active')}</div>}
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" className="bg-accent hover:bg-accent/90 text-accent-foreground" disabled={saving}>Save</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

function Section({ title, action, children }: { title: string; action?: React.ReactNode; children: React.ReactNode }) {
  return (
    <section className="space-y-3">
      <div className="flex items-center justify-between border-b pb-1.5">
        <h3 className="text-sm font-semibold">{title}</h3>
        {action}
      </div>
      {children}
    </section>
  );
}

function UnitFields({ u, i, base, purchase, canPrice, onChange, onPurchase, onRemove }: {
  u: UnitRow; i: number; base: string; purchase: boolean; canPrice: boolean;
  onChange: (patch: Partial<UnitRow>) => void; onPurchase: () => void; onRemove?: () => void;
}) {
  const isBase = Number(u.multiplier) === 1;
  return (
    <>
      <Input value={u.name} onChange={(e) => onChange({ name: e.target.value })} required placeholder={i === 0 ? 'Tablet' : 'Strip'} aria-label="Pack name" />
      <div className="flex items-center gap-1.5">
        <Input type="number" min={1} value={u.multiplier} onChange={(e) => onChange({ multiplier: e.target.value })} required className="w-16" aria-label={`${u.name || 'Pack'} contains how many ${base}s`} />
        <span className="truncate text-muted-foreground">{isBase ? 'stock unit' : base}</span>
      </div>
      {/* A scanner types the code and presses Enter: keep the form open and add a space instead. */}
      <Input value={u.barcodes} onChange={(e) => onChange({ barcodes: e.target.value })} aria-label={`${u.name || 'Pack'} barcodes`}
        onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); onChange({ barcodes: u.barcodes.trim() + ' ' }); } }} />
      <div className="relative">
        <span className="pointer-events-none absolute left-2 top-1/2 -translate-y-1/2 text-muted-foreground">Rs.</span>
        <Input type="number" min={0} step="0.01" value={u.price} disabled={!canPrice} onChange={(e) => onChange({ price: e.target.value })} className="pl-8" aria-label={`${u.name || 'Pack'} selling price`} />
      </div>
      <Button type="button" size="sm" variant={purchase ? 'default' : 'outline'} onClick={onPurchase} aria-pressed={purchase}
        className={cn('h-8 text-xs', !purchase && 'text-muted-foreground/70')} title="The pack you order from suppliers">
        Buy in
      </Button>
      {onRemove ? <Button type="button" variant="ghost" size="icon" onClick={onRemove} aria-label={`Remove ${u.name || 'pack'}`}><Trash className="size-3.5" /></Button> : <span />}
    </>
  );
}
