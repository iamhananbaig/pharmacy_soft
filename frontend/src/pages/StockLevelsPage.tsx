import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { packBreakdown, qtyText } from '@/lib/qty';
import { cellText, findHeader, guessColumns, readSheets, type Cell } from '@/lib/sheet';
import type { Paginated } from '@/types/auth';
import type { StockRow } from '@/types/catalog';
import { Button, buttonVariants } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { FormField } from '@/components/FormField';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { FilterSelect } from '@/components/ReportFilters';
import { Pager } from '@/components/Pager';
import { cn } from '@/lib/utils';
import { FileArrowUp, FloppyDisk } from '@phosphor-icons/react';

interface Edit { min: string; max: string; rack: string; shelf: string }
const IMPORT_FIELDS = [
  { key: 'code', label: 'Barcode or product code', guess: /barcode|code|ean/i },
  { key: 'min', label: 'Minimum', guess: /min|reorder/i },
  { key: 'max', label: 'Maximum', guess: /max/i },
  { key: 'rack', label: 'Location (rack / shelf)', guess: /rack|shelf|location/i },
] as const;
type ImportKey = (typeof IMPORT_FIELDS)[number]['key'];

/**
 * Per-branch minimum / maximum (reorder) levels and racks, edited as a grid. Numbers are in
 * the product's smallest unit; the hint shows them in packs.
 */
export function StockLevelsPage() {
  const { branch } = useAuth();
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Paginated<StockRow> | null>(null);
  const [loading, setLoading] = useState(true);
  const [edits, setEdits] = useState<Record<number, Edit>>({});
  const [saving, setSaving] = useState(false);
  const [importing, setImporting] = useState<{ data: Cell[][]; header: number; map: Partial<Record<ImportKey, number>>; packs: boolean } | null>(null);
  const dirty = Object.keys(edits).length;

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setData((await api.get<Paginated<StockRow>>('/stock', { params: { page, per_page: 50, status: status || undefined, search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load products');
    } finally {
      setLoading(false);
    }
  }, [page, status, search, branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);
  // Unsaved edits are kept per product, so searching or paging doesn't lose them; a branch switch does.
  useEffect(() => { setPage(1); }, [search, status, branch?.id]);
  useEffect(() => { setEdits({}); }, [branch?.id]);

  // Levels are typed in the pack you buy (Box, Pack…) — shops think in packs — and stored in base units.
  const packOf = (r: StockRow) => r.units.find((u) => u.is_purchase_unit) ?? [...r.units].sort((a, b) => b.multiplier - a.multiplier)[0];
  const per = (r: StockRow) => packOf(r)?.multiplier ?? 1;
  const inPacks = (base: number, r: StockRow) => String(Math.round((base / per(r)) * 100) / 100);
  const value = (r: StockRow): Edit => edits[r.product_id] ?? { min: r.min_stock ? inPacks(r.min_stock, r) : '', max: r.max_stock === null ? '' : inPacks(r.max_stock, r), rack: r.rack ?? '', shelf: r.shelf_min === null ? '' : inPacks(r.shelf_min, r) };
  const twoPlaces = !!branch?.has_back_store;
  const set = (r: StockRow, patch: Partial<Edit>) => setEdits((e) => ({ ...e, [r.product_id]: { ...value(r), ...patch } }));

  const save = async () => {
    setSaving(true);
    try {
      const items = Object.entries(edits).map(([id, e]) => ({ product_id: Number(id), min_stock: Number(e.min) || 0, max_stock: e.max === '' ? null : Number(e.max), rack: e.rack.trim() || null, ...(twoPlaces && { shelf_min: e.shelf === '' ? null : Number(e.shelf) }) }));
      const r = await api.put<{ changed: number }>('/stock/levels', { in_purchase_units: true, items });
      showToast(`${r.data.changed} product(s) updated`, 'success');
      setEdits({});
      load();
    } catch (err) {
      showErrorToast(err, 'Failed to save levels');
    } finally {
      setSaving(false);
    }
  };

  const openFile = async (file: File) => {
    try {
      const sheet = (await readSheets(file))[0];
      const header = findHeader(sheet.data);
      setImporting({ data: sheet.data, header, map: guessColumns((sheet.data[header] ?? []).map(cellText), IMPORT_FIELDS), packs: true });
    } catch (err) {
      showErrorToast(err, 'Could not read that file');
    }
  };

  const runImport = async () => {
    if (!importing || importing.map.code === undefined) return;
    const { data: rows, header, map, packs } = importing;
    const num = (v: Cell) => { const t = cellText(v).replace(/,/g, ''); return t === '' ? undefined : Number(t); };
    const items = rows.slice(header + 1).map((r) => ({
      code: cellText(r[map.code!]),
      ...(map.min !== undefined && num(r[map.min]) !== undefined && { min_stock: num(r[map.min]) }),
      ...(map.max !== undefined && { max_stock: num(r[map.max]) ?? null }),
      ...(map.rack !== undefined && { rack: cellText(r[map.rack]) || null }),
    })).filter((i) => i.code);
    setSaving(true);
    try {
      let changed = 0;
      const missing: string[] = [];
      for (let i = 0; i < items.length; i += 2000) {
        const r = await api.put<{ changed: number; not_found: string[] }>('/stock/levels', { items: items.slice(i, i + 2000), in_purchase_units: packs });
        changed += r.data.changed;
        missing.push(...r.data.not_found);
      }
      showToast(`${changed} product(s) updated${missing.length ? `; not found: ${missing.slice(0, 5).join(', ')}${missing.length > 5 ? '…' : ''}` : ''}`, missing.length ? 'info' : 'success');
      setImporting(null);
      load();
    } catch (err) {
      showErrorToast(err, 'Import failed — nothing was changed in that batch');
    } finally {
      setSaving(false);
    }
  };

  const rows = data?.data ?? [];

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Stock levels" description={`Minimum and maximum stock for ${branch?.name ?? 'this branch'}. In the pack you buy. At or below the minimum, a product shows as low stock and goes on the short list.`}
        action={<label className={cn(buttonVariants({ variant: 'outline' }), 'cursor-pointer')}><FileArrowUp className="size-4 sm:mr-1" /><span className="hidden sm:inline">Import from Excel</span>
          <input type="file" accept=".xlsx,.csv" className="hidden" onChange={(e) => { if (e.target.files?.[0]) openFile(e.target.files[0]); e.target.value = ''; }} /></label>} />
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="Product…" /></div>
        <FilterSelect label="Products" value={status} onChange={setStatus} options={[{ value: 'in_stock', label: 'In stock' }, { value: 'low', label: 'Low stock' }, { value: 'out', label: 'Out of stock' }]} />
        {dirty > 0 && <Button onClick={save} disabled={saving} className="bg-accent hover:bg-accent/90 text-accent-foreground"><FloppyDisk className="size-4 mr-1" />Save {dirty}</Button>}
      </div>

      {loading && !data ? <TableSkeleton columns={5} /> : rows.length === 0 ? <EmptyState title="No products" /> : (
        <>
          <Table>
            <TableHeader>
              <TableRow><TableHead>Product</TableHead><TableHead>On hand</TableHead><TableHead className="w-32">Minimum</TableHead><TableHead className="w-32">Maximum</TableHead><TableHead className="w-28">Location</TableHead>{twoPlaces && <TableHead className="w-32" title="The refill list asks for more when the shelf drops below this">Shelf minimum</TableHead>}</TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((r) => {
                const v = value(r);
                const changed = edits[r.product_id] !== undefined;
                const unit = r.units.slice().sort((a, b) => a.multiplier - b.multiplier)[0]?.name;
                return (
                  <TableRow key={r.product_id}>
                    <TableCell><div className="text-sm font-medium">{r.name}</div><div className="text-xs text-muted-foreground">{r.code} · levels in {packOf(r)?.name ?? unit}s</div></TableCell>
                    <TableCell className={cn('text-sm', r.status === 'low' && 'text-amber-600 dark:text-amber-400', r.status === 'out' && 'text-destructive')}>{qtyText(r.sellable, r.units)}{r.in_reserve > 0 && <div className="text-xs text-muted-foreground">{packBreakdown(r.in_reserve, r.units)} in back store</div>}</TableCell>
                    <TableCell>
                      <Input type="number" min={0} value={v.min} onChange={(e) => set(r, { min: e.target.value })} className={cn(changed && 'border-accent')} />
                      {Number(v.min) > 0 && per(r) > 1 && <div className="text-[10px] text-muted-foreground mt-0.5">{packBreakdown(Math.round(Number(v.min) * per(r)), r.units)} = {Math.round(Number(v.min) * per(r))} {unit}s</div>}
                    </TableCell>
                    <TableCell>
                      <Input type="number" min={0} value={v.max} onChange={(e) => set(r, { max: e.target.value })} className={cn(changed && 'border-accent')} />
                      {Number(v.max) > 0 && per(r) > 1 && <div className="text-[10px] text-muted-foreground mt-0.5">= {Math.round(Number(v.max) * per(r))} {unit}s</div>}
                    </TableCell>
                    <TableCell><Input value={v.rack} maxLength={30} onChange={(e) => set(r, { rack: e.target.value })} className={cn(changed && 'border-accent')} /></TableCell>
                    {twoPlaces && (
                      <TableCell>
                        <Input type="number" min={0} value={v.shelf} onChange={(e) => set(r, { shelf: e.target.value })} className={cn(changed && 'border-accent')} />
                        {Number(v.shelf) > 0 && per(r) > 1 && <div className="text-[10px] text-muted-foreground mt-0.5">= {Math.round(Number(v.shelf) * per(r))} {unit}s</div>}
                      </TableCell>
                    )}
                  </TableRow>
                );
              })}
            </TableBody>
          </Table>
          {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
        </>
      )}

      <Dialog open={importing !== null} onOpenChange={(o) => !o && setImporting(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Import stock levels</DialogTitle>
            <DialogDescription>One row per product. Products are found by barcode or product code.</DialogDescription>
          </DialogHeader>
          {importing && (
            <div className="space-y-3">
              {IMPORT_FIELDS.map((f) => (
                <FormField key={f.key} label={f.label} required={f.key === 'code'}>
                  <NativeSelect className="w-full" value={importing.map[f.key] === undefined ? '' : String(importing.map[f.key])}
                    onChange={(e) => setImporting({ ...importing, map: { ...importing.map, [f.key]: e.target.value === '' ? undefined : Number(e.target.value) } })}>
                    <NativeSelectOption value="">— not in file —</NativeSelectOption>
                    {(importing.data[importing.header] ?? []).map((h, i) => <NativeSelectOption key={i} value={String(i)}>{cellText(h) || `Column ${i + 1}`}</NativeSelectOption>)}
                  </NativeSelect>
                </FormField>
              ))}
              <FormField label="Numbers in the file are">
                <NativeSelect className="w-full" value={importing.packs ? 'packs' : 'base'} onChange={(e) => setImporting({ ...importing, packs: e.target.value === 'packs' })}>
                  <NativeSelectOption value="packs">Purchase packs (e.g. boxes)</NativeSelectOption>
                  <NativeSelectOption value="base">Smallest units (e.g. tablets)</NativeSelectOption>
                </NativeSelect>
              </FormField>
            </div>
          )}
          <DialogFooter>
            <Button variant="outline" onClick={() => setImporting(null)}>Cancel</Button>
            <Button onClick={runImport} disabled={saving || importing?.map.code === undefined} className="bg-accent hover:bg-accent/90 text-accent-foreground">Import {Math.max(0, (importing?.data.length ?? 0) - (importing?.header ?? 0) - 1)} rows</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
