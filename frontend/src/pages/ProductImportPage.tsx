import { useEffect, useMemo, useState } from 'react';
import api from '@/services/api';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatPKR } from '@/lib/format';
import { cellText as text, findHeader, guessColumns, moneyCell as priceCell, readSheets, type Cell } from '@/lib/sheet';
import type { PriceList } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { StatusBadge } from '@/components/StatusBadge';
import { cn } from '@/lib/utils';
import { ArrowLeft, FileArrowUp, MagnifyingGlass, UploadSimple } from '@phosphor-icons/react';

const FIELDS = [
  // Not "Item Code" / "Product ID": distributor lists put a code column before the name.
  { key: 'name', label: 'Product name', required: true, guess: /^(?!.*\b(code|id|no)\b)(product|item|name|description|brand|medicine)/i },
  { key: 'strength', label: 'Strength', guess: /strength|potency/i },
  { key: 'pack', label: 'Pack size', guess: /pack|packing|size/i },
  { key: 'price', label: 'Retail price (Rs, per pack)', guess: /retail|m\.?\s*r\.?\s*p|^r\.?\s*p\.?$|sal(e|ing)\s*price|^price/i },
  { key: 'manufacturer', label: 'Manufacturer', guess: /manufact|company|principal|mfg/i },
  { key: 'generic', label: 'Generic / formula', guess: /generic|formula|salt|composition/i },
  { key: 'category', label: 'Category', guess: /categ|group|class/i },
  { key: 'dosage_form', label: 'Dosage form', guess: /form|type/i },
  { key: 'barcode', label: 'Barcode', guess: /barcode|ean|gtin/i },
  { key: 'discountable', label: 'Discountable (Yes / No)', guess: /discountable|non[- ]?disc/i },
] as const;
type FieldKey = (typeof FIELDS)[number]['key'];

interface PreviewRow {
  row: number;
  status: 'new' | 'update' | 'unchanged' | 'duplicate' | 'error';
  errors: string[];
  product: string | null;
  unit: string | null;
  units: { name: string; multiplier: number }[];
  price_from: number | null;
  price_to: number | null;
  /** The "can be discounted" switch this row sets (null = left as it is). */
  discountable_to?: boolean | null;
}
interface Summary { total: number; new: number; update: number; unchanged: number; duplicate: number; error: number }

const STATUS_LABEL: Record<PreviewRow['status'], string> = { new: 'New product', update: 'Price update', unchanged: 'No change', duplicate: 'Duplicate', error: 'Error' };
const STATUS_VARIANT: Record<PreviewRow['status'], 'default' | 'secondary' | 'outline' | 'destructive'> = { new: 'default', update: 'outline', unchanged: 'secondary', duplicate: 'secondary', error: 'destructive' };

export function ProductImportPage() {
  const [fileName, setFileName] = useState('');
  const [sheets, setSheets] = useState<{ sheet: string; data: Cell[][] }[]>([]);
  const [sheetIndex, setSheetIndex] = useState(0);
  const [headerRow, setHeaderRow] = useState(0);
  const [mapping, setMapping] = useState<Partial<Record<FieldKey, number>>>({});
  const [lists, setLists] = useState<PriceList[]>([]);
  const [listId, setListId] = useState<number | null>(null);
  const [preview, setPreview] = useState<{ summary: Summary; rows: PreviewRow[] } | null>(null);
  const [statusFilter, setStatusFilter] = useState<PreviewRow['status'] | ''>('');
  const [busy, setBusy] = useState(false);
  // A company's own price list rarely names the company on every row: one maker for all of them.
  const [maker, setMaker] = useState('');

  useEffect(() => {
    api.get<PriceList[]>('/price-lists').then((r) => {
      setLists(r.data);
      setListId(r.data.find((l) => l.is_main)?.id ?? null);
    }).catch((err) => showErrorToast(err, 'Failed to load price lists'));
  }, []);

  const data = useMemo(() => sheets[sheetIndex]?.data ?? [], [sheets, sheetIndex]);
  const headers = useMemo(() => (data[headerRow] ?? []).map((c, i) => text(c) || `Column ${i + 1}`), [data, headerRow]);

  const chooseSheet = (index: number, all = sheets) => {
    const d = all[index]?.data ?? [];
    const h = findHeader(d);
    setSheetIndex(index);
    setHeaderRow(h);
    setMapping(guessColumns((d[h] ?? []).map(text), FIELDS));
    setPreview(null);
  };

  const readFile = async (file: File) => {
    setBusy(true);
    try {
      const all = await readSheets(file);
      setFileName(file.name);
      setSheets(all);
      chooseSheet(0, all);
    } catch (err) {
      showErrorToast(err, 'Could not read that file. Save it as .xlsx or .csv and try again.');
    } finally {
      setBusy(false);
    }
  };

  const rows = useMemo(() => {
    if (mapping.name === undefined) return [];
    return data.slice(headerRow + 1).map((r, i) => {
      const get = (k: FieldKey) => (mapping[k] === undefined ? undefined : r[mapping[k]!]);
      const row: Record<string, unknown> = { row: headerRow + i + 2 };
      for (const f of FIELDS) {
        const v = get(f.key);
        if (v === undefined) continue;
        row[f.key] = f.key === 'price' ? priceCell(v) : text(v);
      }
      if (!row.manufacturer && maker.trim()) row.manufacturer = maker.trim();
      return row;
    }).filter((r) => text(r.name as Cell) !== '');
  }, [data, headerRow, mapping, maker]);

  const send = async (commit: boolean) => {
    setBusy(true);
    try {
      const body = { price_list_id: listId, rows };
      if (commit) {
        const r = await api.post<{ summary: Summary }>('/catalog-import/commit', body);
        showToast(`Imported: ${r.data.summary.new} new products, ${r.data.summary.update} updated`, 'success');
        setPreview(null);
        setSheets([]);
        setFileName('');
      } else {
        setPreview((await api.post<{ summary: Summary; rows: PreviewRow[] }>('/catalog-import/preview', body)).data);
        setStatusFilter('');
      }
    } catch (err) {
      showErrorToast(err, commit ? 'Import failed — nothing was changed' : 'Could not check the file');
    } finally {
      setBusy(false);
    }
  };

  const shown = preview?.rows.filter((r) => !statusFilter || r.status === statusFilter) ?? [];
  const listName = lists.find((l) => l.id === listId)?.name ?? '';

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Import product list" description="Load a distributor's Excel price list: new products are created, known ones get the new price. Nothing changes until you press Import." />

      {sheets.length === 0 ? (
        <label className={cn('flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed p-10 text-center cursor-pointer hover:bg-muted/40', busy && 'opacity-60')}>
          <FileArrowUp className="size-10 text-muted-foreground" />
          <span className="font-medium">Choose an Excel (.xlsx) or CSV file</span>
          <span className="text-sm text-muted-foreground">Columns needed: product name; ideally strength, pack (e.g. 10x10) and retail price per pack.</span>
          <input type="file" accept=".xlsx,.csv" className="hidden" disabled={busy} onChange={(e) => e.target.files?.[0] && readFile(e.target.files[0])} />
          <a href="/samples/product-import-sample.csv" download className="text-sm text-primary underline" onClick={(e) => e.stopPropagation()}>Download a sample file</a>
        </label>
      ) : !preview ? (
        <div className="space-y-4">
          <div className="flex flex-wrap items-end gap-3">
            <div className="text-sm"><span className="text-muted-foreground">File:</span> <b>{fileName}</b></div>
            {sheets.length > 1 && (
              <FormField label="Sheet">
                <NativeSelect value={String(sheetIndex)} onChange={(e) => chooseSheet(Number(e.target.value))}>
                  {sheets.map((s, i) => <NativeSelectOption key={i} value={String(i)}>{s.sheet}</NativeSelectOption>)}
                </NativeSelect>
              </FormField>
            )}
            <FormField label="Header row">
              <Input type="number" min={1} max={data.length} value={headerRow + 1} onChange={(e) => setHeaderRow(Math.max(0, Number(e.target.value) - 1))} className="w-20" />
            </FormField>
            <FormField label="Prices go on">
              <NativeSelect value={String(listId ?? '')} onChange={(e) => setListId(Number(e.target.value))}>
                {lists.map((l) => <NativeSelectOption key={l.id} value={String(l.id)}>{l.name}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            <Button variant="outline" onClick={() => { setSheets([]); setFileName(''); }}>Choose another file</Button>
          </div>

          <div className="rounded-xl border bg-card p-4 space-y-3">
            <div className="text-sm font-medium">Which column holds what?</div>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {FIELDS.map((f) => (
                <FormField key={f.key} label={f.label} required={'required' in f && f.required}>
                  <NativeSelect className="w-full" value={mapping[f.key] === undefined ? '' : String(mapping[f.key])}
                    onChange={(e) => setMapping({ ...mapping, [f.key]: e.target.value === '' ? undefined : Number(e.target.value) })}>
                    <NativeSelectOption value="">— not in file —</NativeSelectOption>
                    {headers.map((h, i) => <NativeSelectOption key={i} value={String(i)}>{h}</NativeSelectOption>)}
                  </NativeSelect>
                </FormField>
              ))}
            </div>
            {mapping.manufacturer === undefined && (
              <FormField label="Manufacturer for every row (the file has no manufacturer column)">
                <Input value={maker} onChange={(e) => setMaker(e.target.value)} placeholder="e.g. Nutrifactor" className="max-w-sm" />
              </FormField>
            )}
            <p className="text-xs text-muted-foreground">Use the retail price (MRP), not the trade price. Pack sizes like “10x10” become Tablet / Strip ×10 / Box ×100. “Discountable”: Yes / No — No means the till gives no discount on it; leave it empty to keep a product as it is.</p>
          </div>

          {rows.length > 0 && (
            <div className="space-y-2">
              <div className="text-sm text-muted-foreground">First rows as read ({rows.length} products in the file):</div>
              <div className="overflow-x-auto rounded-xl border">
                <Table>
                  <TableHeader><TableRow><TableHead>Row</TableHead>{FIELDS.filter((f) => mapping[f.key] !== undefined).map((f) => <TableHead key={f.key}>{f.label}</TableHead>)}</TableRow></TableHeader>
                  <TableBody>
                    {rows.slice(0, 5).map((r) => (
                      <TableRow key={r.row as number}>
                        <TableCell className="text-xs text-muted-foreground">{r.row as number}</TableCell>
                        {FIELDS.filter((f) => mapping[f.key] !== undefined).map((f) => (
                          <TableCell key={f.key} className="text-sm">{f.key === 'price' && typeof r.price === 'number' ? formatPKR(r.price) : String(r[f.key] ?? '')}</TableCell>
                        ))}
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </div>
            </div>
          )}

          <Button onClick={() => send(false)} disabled={busy || rows.length === 0} className="bg-accent hover:bg-accent/90 text-accent-foreground">
            <MagnifyingGlass className="size-4 mr-1" />Check {rows.length} rows
          </Button>
        </div>
      ) : (
        <div className="space-y-4">
          <div className="flex flex-wrap gap-2">
            {(['new', 'update', 'unchanged', 'duplicate', 'error'] as const).map((s) => (
              <button key={s} type="button" onClick={() => setStatusFilter(statusFilter === s ? '' : s)}
                className={cn('rounded-xl border px-3 py-2 text-left', statusFilter === s ? 'border-foreground bg-muted' : 'hover:bg-muted/50')}>
                <div className="text-lg font-semibold">{preview.summary[s]}</div>
                <div className="text-xs text-muted-foreground">{STATUS_LABEL[s]}</div>
              </button>
            ))}
          </div>
          <p className="text-sm text-muted-foreground">
            Importing will add <b>{preview.summary.new}</b> new product{preview.summary.new === 1 ? '' : 's'} and set <b>{preview.rows.filter((r) => (r.status === 'new' || r.status === 'update') && r.price_to !== null).length}</b> price{preview.rows.length === 1 ? '' : 's'} on <b>{listName}</b> ({preview.summary.update} of them changed prices of products you already have). Duplicates and rows with errors are skipped — fix them in the file and import again if needed.
          </p>
          <div className="flex flex-wrap gap-2">
            <Button variant="outline" onClick={() => setPreview(null)}><ArrowLeft className="size-4 mr-1" />Back to columns</Button>
            <Button onClick={() => send(true)} disabled={busy || preview.summary.new + preview.summary.update === 0} className="bg-accent hover:bg-accent/90 text-accent-foreground">
              <UploadSimple className="size-4 mr-1" />Import
            </Button>
          </div>
          <div className="overflow-x-auto rounded-xl border">
            <Table>
              <TableHeader>
                <TableRow><TableHead className="w-14">Row</TableHead><TableHead>Result</TableHead><TableHead>Product</TableHead><TableHead>Packs</TableHead><TableHead className="text-right">Price</TableHead></TableRow>
              </TableHeader>
              <TableBody>
                {shown.slice(0, 500).map((r) => {
                  const source = rows.find((x) => x.row === r.row);
                  return (
                    <TableRow key={r.row}>
                      <TableCell className="text-xs text-muted-foreground">{r.row}</TableCell>
                      <TableCell><StatusBadge status={STATUS_LABEL[r.status]} variant={STATUS_VARIANT[r.status]} /></TableCell>
                      <TableCell className="text-sm">
                        <div>{r.product ?? `${String(source?.name ?? '')} ${String(source?.strength ?? '')}`}</div>
                        {r.discountable_to === false && <StatusBadge status="Not discountable" variant="outline" className="mt-0.5" />}
                        {r.discountable_to === true && r.status === 'update' && <StatusBadge status="Discountable again" variant="outline" className="mt-0.5" />}
                        {r.errors.length > 0 && <div className="text-xs text-destructive">{r.errors.join(' ')}</div>}
                      </TableCell>
                      <TableCell className="text-xs">{r.unit ?? r.units.map((u) => `${u.name} ×${u.multiplier}`).join(' · ')}</TableCell>
                      <TableCell className="text-right text-sm whitespace-nowrap">
                        {r.status === 'update' && r.price_from !== null && <span className="text-muted-foreground line-through mr-1">{formatPKR(r.price_from)}</span>}
                        {r.price_to !== null ? formatPKR(r.price_to) : '—'}
                      </TableCell>
                    </TableRow>
                  );
                })}
              </TableBody>
            </Table>
          </div>
          {shown.length > 500 && <p className="text-xs text-muted-foreground">Showing the first 500 of {shown.length} rows.</p>}
        </div>
      )}
    </div>
  );
}
