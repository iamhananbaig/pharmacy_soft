import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { DOSAGE_FORMS, capitalise, type PriceList, type Product, type Ref } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { FormField } from '@/components/FormField';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { FilterSelect } from '@/components/ReportFilters';
import { LookupPicker } from '@/components/LookupPicker';
import { Pager } from '@/components/Pager';
import { Barcode, PencilSimple, Plus, Trash } from '@phosphor-icons/react';

interface UnitRow { id?: number; name: string; multiplier: string; is_sale_unit: boolean; barcodes: string; price: string }
interface FormState {
  code: string; name: string; strength: string; dosage_form: string;
  generic: Ref | null; manufacturer: Ref | null; category: Ref | null;
  allow_loose_sale: boolean; is_prescription: boolean; tax_rate: string; pct_code: string; notes: string; is_active: boolean;
  units: UnitRow[]; purchase: number;
}

const unitRow = (name: string, multiplier: number): UnitRow => ({ name, multiplier: String(multiplier), is_sale_unit: true, barcodes: '', price: '' });
const EMPTY: FormState = {
  code: '', name: '', strength: '', dosage_form: 'tablet', generic: null, manufacturer: null, category: null,
  allow_loose_sale: true, is_prescription: false, tax_rate: '0', pct_code: '', notes: '', is_active: true,
  units: [unitRow('Tablet', 1), unitRow('Strip', 10), unitRow('Box', 100)], purchase: 2,
};
const rupees = (paisa: number | null) => (paisa === null ? '' : String(paisa / 100));
const splitCodes = (s: string) => s.split(/[\s,]+/).map((c) => c.trim()).filter(Boolean);

/** "Tablet ×1 · Strip ×10 · Box ×100" */
const packText = (p: Product) => p.units.filter((u) => u.is_active).map((u) => `${u.name} ×${u.multiplier}`).join(' · ');

export function ProductsPage() {
  const { hasPermission } = useAuth();
  const canEdit = hasPermission('products:edit');
  const canPrice = hasPermission('prices:edit');

  const [data, setData] = useState<Paginated<Product> | null>(null);
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [form, setFormFilter] = useState('');
  const [status, setStatus] = useState('active');
  const [page, setPage] = useState(1);
  const [mainListId, setMainListId] = useState<number | null>(null);

  const [editing, setEditing] = useState<Product | 'new' | null>(null);
  const [f, setF] = useState<FormState>(EMPTY);
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const r = await api.get<Paginated<Product>>('/products', {
        params: { page, per_page: 50, status, search: search.trim() || undefined, dosage_form: form || undefined },
      });
      setData(r.data);
    } catch (err) {
      showErrorToast(err, 'Failed to load products');
    } finally {
      setLoading(false);
    }
  }, [page, status, search, form]);

  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);
  useEffect(() => { setPage(1); }, [search, form, status]);
  useEffect(() => {
    api.get<PriceList[]>('/price-lists').then((r) => setMainListId(r.data.find((l) => l.is_main)?.id ?? null)).catch(() => {});
  }, []);

  const open = (p: Product | 'new') => {
    if (p === 'new') {
      setF(EMPTY);
    } else {
      const units = p.units.filter((u) => u.is_active);
      setF({
        code: p.code, name: p.name, strength: p.strength ?? '', dosage_form: p.dosage_form ?? '',
        generic: p.generic, manufacturer: p.manufacturer, category: p.category,
        allow_loose_sale: p.allow_loose_sale, is_prescription: p.is_prescription, tax_rate: String(p.tax_rate),
        pct_code: p.pct_code ?? '', notes: p.notes ?? '', is_active: p.is_active,
        units: units.map((u) => ({ id: u.id, name: u.name, multiplier: String(u.multiplier), is_sale_unit: u.is_sale_unit, barcodes: u.barcodes.map((b) => b.barcode).join(' '), price: rupees(u.price) })),
        purchase: Math.max(0, units.findIndex((u) => u.is_purchase_unit)),
      });
    }
    setEditing(p);
  };

  const setUnit = (i: number, patch: Partial<UnitRow>) => setF({ ...f, units: f.units.map((u, j) => (j === i ? { ...u, ...patch } : u)) });
  const removeUnit = (i: number) => setF({ ...f, units: f.units.filter((_, j) => j !== i), purchase: f.purchase === i ? 0 : f.purchase > i ? f.purchase - 1 : f.purchase });

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    const body = {
      ...(f.code.trim() && { code: f.code.trim() }),
      name: f.name.trim(), strength: f.strength.trim() || null, dosage_form: f.dosage_form || null,
      generic_id: f.generic?.id ?? null, manufacturer_id: f.manufacturer?.id ?? null, category_id: f.category?.id ?? null,
      allow_loose_sale: f.allow_loose_sale, is_prescription: f.is_prescription, tax_rate: Number(f.tax_rate) || 0,
      pct_code: f.pct_code.trim() || null, notes: f.notes.trim() || null, is_active: f.is_active,
      units: f.units.map((u, i) => ({
        ...(u.id && { id: u.id }), name: u.name.trim(), multiplier: Number(u.multiplier),
        is_purchase_unit: i === f.purchase, is_sale_unit: u.is_sale_unit, barcodes: splitCodes(u.barcodes),
      })),
    };
    try {
      const saved = editing === 'new'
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
        if (items.length) await api.put(`/price-lists/${mainListId}/items`, { items });
      }
      showToast(editing === 'new' ? `Added ${saved.display_name} (${saved.code})` : 'Saved', 'success');
      setEditing(null);
      load();
    } catch (err) {
      showErrorToast(err, 'Failed to save product');
    } finally {
      setSaving(false);
    }
  };

  const products = data?.data ?? [];

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader
        title="Products"
        description="One catalogue for every branch: pack units, barcodes and main-list prices"
        action={canEdit && (
          <Button onClick={() => open('new')} className="bg-accent hover:bg-accent/90 text-accent-foreground">
            <Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">Add product</span>
          </Button>
        )}
      />
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="Name, generic, code or scan a barcode…" /></div>
        <FilterSelect label="Forms" value={form} onChange={setFormFilter} options={DOSAGE_FORMS.map((d) => ({ value: d, label: capitalise(d) }))} />
        <FilterSelect label="Statuses" value={status === 'all' ? '' : status} onChange={(v) => setStatus(v || 'all')} options={[{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }]} />
      </div>

      {loading && !data ? <TableSkeleton columns={5} /> : products.length === 0 ? (
        <EmptyState title="No products found" description={search ? 'Try a different search' : 'Add products one by one, or import a distributor list'} />
      ) : (
        <>
          <ul className="md:hidden space-y-2">
            {products.map((p) => (
              <li key={p.id} className={`rounded-xl border bg-card p-3 space-y-1 ${p.is_active ? '' : 'opacity-60'}`}>
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0">
                    <div className="font-medium">{p.display_name}</div>
                    <div className="text-xs text-muted-foreground">{p.code}{p.generic && ` · ${p.generic.name}`}{p.manufacturer && ` · ${p.manufacturer.name}`}</div>
                  </div>
                  {canEdit && <Button variant="outline" size="sm" className="h-9" onClick={() => open(p)} aria-label="Edit"><PencilSimple className="size-4" /></Button>}
                </div>
                <div className="flex flex-wrap gap-x-3 text-xs">
                  {p.units.map((u) => <span key={u.id}>{u.name} ×{u.multiplier}: <b>{u.price !== null ? formatPKR(u.price) : '—'}</b></span>)}
                </div>
              </li>
            ))}
          </ul>
          <div className="hidden md:block">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead className="w-24">Code</TableHead>
                  <TableHead>Product</TableHead>
                  <TableHead>Packs</TableHead>
                  <TableHead>Main price</TableHead>
                  <TableHead>Status</TableHead>
                  {canEdit && <TableHead className="w-12" />}
                </TableRow>
              </TableHeader>
              <TableBody>
                {products.map((p) => (
                  <TableRow key={p.id} className={p.is_active ? '' : 'opacity-60'}>
                    <TableCell className="font-mono text-xs">{p.code}</TableCell>
                    <TableCell>
                      <div className="font-medium">{p.display_name} {p.is_prescription && <StatusBadge status="Rx" variant="outline" />}</div>
                      <div className="text-xs text-muted-foreground">{[p.dosage_form && capitalise(p.dosage_form), p.generic?.name, p.manufacturer?.name].filter(Boolean).join(' · ')}</div>
                    </TableCell>
                    <TableCell className="text-xs">
                      {packText(p)}
                      {p.units.some((u) => u.barcodes.length) && <Barcode className="inline size-3.5 ml-1 text-muted-foreground" aria-label="Has barcode" />}
                    </TableCell>
                    <TableCell className="text-xs">
                      {p.units.map((u) => <div key={u.id}>{u.name}: {u.price !== null ? formatPKR(u.price) : <span className="text-muted-foreground">—</span>}</div>)}
                    </TableCell>
                    <TableCell><StatusBadge status={p.is_active ? 'Active' : 'Inactive'} /></TableCell>
                    {canEdit && <TableCell><Button variant="ghost" size="sm" onClick={() => open(p)} aria-label="Edit"><PencilSimple className="size-4" /></Button></TableCell>}
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
        </>
      )}

      <Dialog open={editing !== null} onOpenChange={(o) => !o && setEditing(null)}>
        <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-2xl">
          <DialogHeader>
            <DialogTitle>{editing === 'new' ? 'Add product' : `Edit ${(editing as Product | null)?.display_name ?? ''}`}</DialogTitle>
            <DialogDescription>Stock is counted in the base unit (×1). Prices are per pack, on the main price list.</DialogDescription>
          </DialogHeader>
          <form onSubmit={save} className="space-y-4">
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
              <div className="col-span-2">
                <FormField label="Brand name" required>
                  <Input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} minLength={2} required autoFocus />
                </FormField>
              </div>
              <FormField label="Strength"><Input value={f.strength} onChange={(e) => setF({ ...f, strength: e.target.value })} placeholder="500mg" /></FormField>
              <FormField label="Code"><Input value={f.code} onChange={(e) => setF({ ...f, code: e.target.value })} placeholder="Automatic" /></FormField>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <FormField label="Generic (salt)"><LookupPicker endpoint="generics" value={f.generic} onChange={(v) => setF({ ...f, generic: v })} placeholder="e.g. Paracetamol" canCreate /></FormField>
              <FormField label="Manufacturer"><LookupPicker endpoint="manufacturers" value={f.manufacturer} onChange={(v) => setF({ ...f, manufacturer: v })} canCreate /></FormField>
              <FormField label="Category"><LookupPicker endpoint="categories" value={f.category} onChange={(v) => setF({ ...f, category: v })} canCreate /></FormField>
              <FormField label="Dosage form">
                <NativeSelect className="w-full" value={f.dosage_form} onChange={(e) => setF({ ...f, dosage_form: e.target.value })}>
                  <NativeSelectOption value="">—</NativeSelectOption>
                  {DOSAGE_FORMS.map((d) => <NativeSelectOption key={d} value={d}>{capitalise(d)}</NativeSelectOption>)}
                </NativeSelect>
              </FormField>
            </div>

            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <span className="text-sm font-medium">Pack units</span>
                {f.units.length < 5 && <Button type="button" variant="outline" size="sm" onClick={() => setF({ ...f, units: [...f.units, unitRow('', 0)] })}><Plus className="size-3.5 mr-1" />Unit</Button>}
              </div>
              <div className="grid grid-cols-[1fr_4.5rem_1fr_5rem_auto] gap-x-2 gap-y-1.5 items-center text-xs">
                <span className="text-muted-foreground">Name</span>
                <span className="text-muted-foreground">× base</span>
                <span className="text-muted-foreground">Barcodes (scan or type)</span>
                <span className="text-muted-foreground">{canPrice ? 'Price Rs' : 'Price'}</span>
                <span />
                {f.units.map((u, i) => (
                  <UnitFields key={i} u={u} i={i} purchase={f.purchase === i} canPrice={canPrice}
                    onChange={(patch) => setUnit(i, patch)} onPurchase={() => setF({ ...f, purchase: i })}
                    onRemove={f.units.length > 1 ? () => removeUnit(i) : undefined} />
                ))}
              </div>
              <p className="text-xs text-muted-foreground">● = unit you buy in. Leave a smaller pack's price empty and it is worked out from the larger one.</p>
            </div>

            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
              <FormField label="Sales tax %"><Input type="number" min={0} max={100} step="0.01" value={f.tax_rate} onChange={(e) => setF({ ...f, tax_rate: e.target.value })} /></FormField>
              <FormField label="PCT code"><Input value={f.pct_code} onChange={(e) => setF({ ...f, pct_code: e.target.value })} /></FormField>
              <div className="col-span-2 flex flex-col justify-end gap-1.5 text-sm">
                <label className="flex items-center gap-2"><input type="checkbox" className="size-4" checked={f.allow_loose_sale} onChange={(e) => setF({ ...f, allow_loose_sale: e.target.checked })} />Can sell loose (single units)</label>
                <label className="flex items-center gap-2"><input type="checkbox" className="size-4" checked={f.is_prescription} onChange={(e) => setF({ ...f, is_prescription: e.target.checked })} />Prescription only (Rx)</label>
              </div>
            </div>
            <FormField label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} /></FormField>
            {editing !== 'new' && (
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={f.is_active} onChange={(e) => setF({ ...f, is_active: e.target.checked })} />Active</label>
            )}
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
              <Button type="submit" className="bg-accent hover:bg-accent/90 text-accent-foreground" disabled={saving}>Save</Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function UnitFields({ u, i, purchase, canPrice, onChange, onPurchase, onRemove }: {
  u: UnitRow; i: number; purchase: boolean; canPrice: boolean;
  onChange: (patch: Partial<UnitRow>) => void; onPurchase: () => void; onRemove?: () => void;
}) {
  return (
    <>
      <div className="flex items-center gap-1.5">
        <input type="radio" name="purchase-unit" className="size-3.5 shrink-0" checked={purchase} onChange={onPurchase} aria-label="Purchase unit" title="Purchase unit" />
        <Input value={u.name} onChange={(e) => onChange({ name: e.target.value })} required placeholder={i === 0 ? 'Tablet' : 'Strip'} />
      </div>
      <Input type="number" min={1} value={u.multiplier} onChange={(e) => onChange({ multiplier: e.target.value })} required />
      {/* A scanner types the code and presses Enter: keep the form open and add a space instead. */}
      <Input value={u.barcodes} onChange={(e) => onChange({ barcodes: e.target.value })}
        onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); onChange({ barcodes: u.barcodes.trim() + ' ' }); } }} />
      <Input type="number" min={0} step="0.01" value={u.price} disabled={!canPrice} onChange={(e) => onChange({ price: e.target.value })} />
      {onRemove ? <Button type="button" variant="ghost" size="sm" onClick={onRemove} aria-label="Remove unit"><Trash className="size-3.5" /></Button> : <span />}
    </>
  );
}
