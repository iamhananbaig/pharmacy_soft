import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { CameraScanButton } from '@/components/CameraScanButton';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatDateTime, formatPKR, toPaisa } from '@/lib/format';
import { cellText, findHeader, guessColumns, moneyCell, readSheets, type SheetData } from '@/lib/sheet';
import type { Paginated } from '@/types/auth';
import type { Product } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { ExpiryText } from '@/components/ExpiryText';
import { ProductSearch } from '@/components/ProductSearch';
import { Pager } from '@/components/Pager';
import { cn } from '@/lib/utils';
import { ArrowLeft, Barcode, CheckCircle, FileArrowUp, LockSimple, LockSimpleOpen, PencilSimple, Plus, Trash, WarningCircle } from '@phosphor-icons/react';
import { confirmDialog } from '@/components/ConfirmHost';

interface ImportSummary {
  id: number; name: string; status: 'draft' | 'posted' | 'reversed';
  rows: number; errors: number; warnings: number; base_qty: number; value: number | null;
  created_by: string | null; created_at: string; posted_at: string | null; reversed_at: string | null;
}
interface ImportRow {
  id: number; row_no: number; raw: Record<string, unknown> | null;
  product: { id: number; code: string; name: string } | null;
  unit: { id: number; name: string; multiplier: number } | null;
  batch_no: string; expiry_date: string | null; quantity: number;
  unit_cost: number | null; mrp: number | null; rack: string | null;
  errors: string[]; warnings: string[];
  /** Several products matched the name: pick one. */
  candidates?: { id: number; code: string; name: string; packs: string }[];
}

/** What the file said for a row, in words: money as rupees (it arrives in paisa), labels for the fields. */
const RAW_LABELS: Record<string, string> = { code: 'Code', name: 'Product', strength: 'Strength', unit: 'Unit', quantity: 'Qty', batch_no: 'Batch', expiry: 'Expiry', unit_cost: 'Cost', mrp: 'MRP', rack: 'Rack', location: 'Place' };
const rawText = (raw: Record<string, unknown>) => Object.entries(raw)
  .filter(([k, v]) => v !== null && v !== '' && RAW_LABELS[k])
  .map(([k, v]) => `${RAW_LABELS[k]} ${(k === 'unit_cost' || k === 'mrp') && typeof v === 'number' ? formatPKR(v) : String(v)}`)
  .join(' · ');
/** GET /stock-imports/{id}: the summary with `rows` paginated and the total in `row_count`. */
type Detail = Omit<ImportSummary, 'rows'> & { rows: Paginated<ImportRow>; row_count: number };

const FIELDS = [
  { key: 'code', label: 'Barcode or product code', guess: /barcode|ean|gtin|^code|item code/i },
  { key: 'name', label: 'Product name', guess: /product|item|name|description/i },
  { key: 'strength', label: 'Strength', guess: /strength/i },
  { key: 'unit', label: 'Unit (Box, Strip…)', guess: /^unit|uom|pack/i },
  { key: 'quantity', label: 'Quantity', required: true, guess: /qty|quantity|stock|count/i },
  { key: 'batch_no', label: 'Batch no.', guess: /batch|lot/i },
  { key: 'expiry', label: 'Expiry', guess: /exp/i },
  { key: 'unit_cost', label: 'Cost per unit (Rs)', guess: /cost|purchase|t\.?p|trade/i },
  { key: 'mrp', label: 'MRP per unit (Rs)', guess: /m\.?\s*r\.?\s*p|retail|price/i },
  { key: 'rack', label: 'Location (rack / shelf)', guess: /rack|shelf|location/i },
  { key: 'location', label: 'Back store or shelf (“store” = back store)', guess: /godown|^store|place|kept/i },
] as const;
type FieldKey = (typeof FIELDS)[number]['key'];
const STATUS_VARIANT = { draft: 'outline', posted: 'default', reversed: 'secondary' } as const;

export function OpeningStockPage() {
  const { hasPermission, branch } = useAuth();
  const canLock = hasPermission('settings:edit');
  const [imports, setImports] = useState<ImportSummary[]>([]);
  const [locked, setLocked] = useState(false);
  const [openId, setOpenId] = useState<number | null>(null);
  const [creating, setCreating] = useState(false);

  const load = useCallback(async () => {
    try {
      const r = await api.get<{ locked: boolean; imports: ImportSummary[] }>('/stock-imports');
      setImports(r.data.imports);
      setLocked(r.data.locked);
    } catch (err) {
      showErrorToast(err, 'Failed to load opening stock');
    }
  }, []);
  useEffect(() => { setOpenId(null); setCreating(false); load(); }, [load, branch?.id]);

  const toggleLock = async () => {
    if (!await confirmDialog(locked ? `Reopen opening stock for ${branch?.code}?` : `Lock opening stock for ${branch?.code}? Do this once the branch has gone live.`)) return;
    try {
      await api.put('/stock-imports/lock', { locked: !locked });
      setLocked(!locked);
    } catch (err) {
      showErrorToast(err, 'Failed to change the lock');
    }
  };

  if (openId) return <ImportDetailView id={openId} onBack={() => { setOpenId(null); load(); }} locked={locked} />;
  if (creating) return <NewImport onCancel={() => setCreating(false)} onCreated={(id) => { setCreating(false); setOpenId(id); }} />;

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader
        title="Opening stock"
        description={`Stock ${branch?.name ?? 'this branch'} starts with: upload a spreadsheet or scan packs, fix any problems, then post.`}
        action={!locked && <Button onClick={() => setCreating(true)} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">New import</span></Button>}
      />
      {(locked || canLock) && (
        <div className={cn('flex flex-wrap items-center gap-3 rounded-xl border p-3 text-sm', locked && 'bg-muted')}>
          {locked ? <LockSimple className="size-5" /> : <LockSimpleOpen className="size-5 text-muted-foreground" />}
          <span className="flex-1">{locked ? 'Opening stock is locked for this branch. New stock comes in through purchases and adjustments.' : 'Lock opening stock once this branch goes live, so it can\'t be used to slip stock in later.'}</span>
          {canLock && <Button variant="outline" size="sm" onClick={toggleLock}>{locked ? 'Unlock' : 'Lock'}</Button>}
        </div>
      )}
      {imports.length === 0 ? <EmptyState title="No opening stock yet" description="Start a new import from a spreadsheet (there's a sample sheet), or by scanning" /> : (
        <ul className="space-y-2">
          {imports.map((i) => (
            <li key={i.id}>
              <button type="button" onClick={() => setOpenId(i.id)} className="w-full rounded-xl border bg-card p-3 text-left hover:bg-muted/40">
                <div className="flex items-center justify-between gap-2">
                  <span className="font-medium">{i.name}</span>
                  <StatusBadge status={i.status} variant={STATUS_VARIANT[i.status]} />
                </div>
                <div className="text-sm text-muted-foreground">
                  {i.rows} rows{i.value !== null && ` · ${formatPKR(i.value)} at cost`}
                  {i.status === 'draft' && i.errors > 0 && <span className="text-destructive"> · {i.errors} with errors</span>}
                  {' · '}{i.posted_at ? `posted ${formatDateTime(i.posted_at)}` : `started ${formatDateTime(i.created_at)}`}{i.created_by && ` by ${i.created_by}`}
                </div>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

/** File → column mapping → draft; or an empty draft to fill by scanning. */
function NewImport({ onCancel, onCreated }: { onCancel: () => void; onCreated: (id: number) => void }) {
  const [name, setName] = useState(`Opening stock ${new Date().toLocaleDateString('en-GB')}`);
  const [sheets, setSheets] = useState<SheetData[]>([]);
  const [sheetIndex, setSheetIndex] = useState(0);
  const [headerRow, setHeaderRow] = useState(0);
  const [mapping, setMapping] = useState<Partial<Record<FieldKey, number>>>({});
  const [busy, setBusy] = useState(false);

  const data = useMemo(() => sheets[sheetIndex]?.data ?? [], [sheets, sheetIndex]);
  const headers = useMemo(() => (data[headerRow] ?? []).map((c, i) => cellText(c) || `Column ${i + 1}`), [data, headerRow]);

  const chooseSheet = (index: number, all = sheets) => {
    const d = all[index]?.data ?? [];
    const h = findHeader(d);
    setSheetIndex(index);
    setHeaderRow(h);
    setMapping(guessColumns((d[h] ?? []).map(cellText), FIELDS));
  };

  const readFile = async (file: File) => {
    setBusy(true);
    try {
      const all = await readSheets(file);
      setSheets(all);
      setName(file.name.replace(/\.(xlsx|csv)$/i, ''));
      chooseSheet(0, all);
    } catch (err) {
      showErrorToast(err, 'Could not read that file. Save it as .xlsx or .csv and try again.');
    } finally {
      setBusy(false);
    }
  };

  const rows = useMemo(() => {
    if (mapping.quantity === undefined || (mapping.code === undefined && mapping.name === undefined)) return [];
    return data.slice(headerRow + 1).map((r, i) => {
      const row: Record<string, unknown> = { row: headerRow + i + 2 };
      for (const f of FIELDS) {
        const idx = mapping[f.key];
        if (idx === undefined) continue;
        row[f.key] = f.key === 'unit_cost' || f.key === 'mrp' ? moneyCell(r[idx]) : cellText(r[idx]);
      }
      return row;
    }).filter((r) => (r.code || r.name) && r.quantity !== '');
  }, [data, headerRow, mapping]);

  const create = async (withRows: boolean) => {
    setBusy(true);
    try {
      const r = await api.post<ImportSummary>('/stock-imports', { name: name.trim(), rows: withRows ? rows : [] });
      showToast(withRows ? `${r.data.rows} rows loaded${r.data.errors ? ` — ${r.data.errors} need fixing` : ''}` : 'Ready to scan', r.data.errors ? 'info' : 'success');
      onCreated(r.data.id);
    } catch (err) {
      showErrorToast(err, 'Could not create the import');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="New opening stock import" description="Quantity, cost and MRP are per unit in the Unit column — blank unit means the pack you buy in (e.g. Box)." />
      <div className="flex flex-wrap items-end gap-3">
        <FormField label="Name"><Input value={name} onChange={(e) => setName(e.target.value)} className="w-72" /></FormField>
        <Button variant="outline" onClick={onCancel}><ArrowLeft className="size-4 mr-1" />Back</Button>
      </div>

      {sheets.length === 0 ? (
        <div className="grid gap-3 sm:grid-cols-2">
          <label className={cn('flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed p-8 text-center cursor-pointer hover:bg-muted/40', busy && 'opacity-60')}>
            <FileArrowUp className="size-9 text-muted-foreground" />
            <span className="font-medium">From a spreadsheet (.xlsx / .csv)</span>
            <span className="text-xs text-muted-foreground">Product (barcode, code or name + strength), unit, quantity, batch, expiry, cost, MRP, location</span>
            <input type="file" accept=".xlsx,.csv" className="hidden" disabled={busy} onChange={(e) => e.target.files?.[0] && readFile(e.target.files[0])} />
            <a href="/samples/opening-stock-sample.csv" download className="text-sm text-primary underline">Download a sample sheet</a>
          </label>
          <button type="button" onClick={() => create(false)} disabled={busy || name.trim().length < 2} className="flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed p-8 text-center hover:bg-muted/40">
            <Barcode className="size-9 text-muted-foreground" />
            <span className="font-medium">By scanning packs</span>
            <span className="text-xs text-muted-foreground">Scan each pack and type the quantity, batch and expiry (2D codes fill batch and expiry in)</span>
          </button>
        </div>
      ) : (
        <div className="space-y-4">
          <div className="flex flex-wrap items-end gap-3">
            {sheets.length > 1 && (
              <FormField label="Sheet">
                <NativeSelect value={String(sheetIndex)} onChange={(e) => chooseSheet(Number(e.target.value))}>
                  {sheets.map((s, i) => <NativeSelectOption key={i} value={String(i)}>{s.sheet}</NativeSelectOption>)}
                </NativeSelect>
              </FormField>
            )}
            <FormField label="Header row"><Input type="number" min={1} value={headerRow + 1} onChange={(e) => setHeaderRow(Math.max(0, Number(e.target.value) - 1))} className="w-20" /></FormField>
            <Button variant="outline" onClick={() => setSheets([])}>Choose another file</Button>
          </div>
          <div className="rounded-xl border bg-card p-4">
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
          </div>
          {rows.length > 0 && (
            <div className="overflow-x-auto rounded-xl border">
              <div className="px-3 pt-2 text-xs text-muted-foreground">First rows as read ({rows.length} in the file):</div>
              <table className="w-full text-sm">
                <thead><tr>{FIELDS.filter((f) => mapping[f.key] !== undefined).map((f) => <th key={f.key} className="p-2 text-left text-xs font-medium text-muted-foreground">{f.label}</th>)}</tr></thead>
                <tbody>
                  {rows.slice(0, 5).map((r, i) => (
                    <tr key={i} className="border-t">{FIELDS.filter((f) => mapping[f.key] !== undefined).map((f) => {
                      const v = (r as Record<string, unknown>)[f.key];
                      return <td key={f.key} className="p-2">{(f.key === 'unit_cost' || f.key === 'mrp') && typeof v === 'number' ? formatPKR(v) : String(v ?? '')}</td>;
                    })}</tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <Button onClick={() => create(true)} disabled={busy || rows.length === 0 || name.trim().length < 2} className="bg-accent hover:bg-accent/90 text-accent-foreground">
            Load {rows.length} rows and check them
          </Button>
          {rows.length === 0 && <p className="text-sm text-muted-foreground">Pick the quantity column and a product column (barcode / code or name).</p>}
        </div>
      )}
    </div>
  );
}

function ImportDetailView({ id, onBack, locked }: { id: number; onBack: () => void; locked: boolean }) {
  const { hasPermission } = useAuth();
  const canCost = hasPermission('stock:view-cost');
  const [detail, setDetail] = useState<Detail | null>(null);
  const [filter, setFilter] = useState<'all' | 'errors' | 'warnings'>('all');
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<ImportRow | null>(null);
  const [busy, setBusy] = useState(false);
  const [scan, setScan] = useState({ code: '', quantity: '1', unit_cost: '' });
  const scanInput = useRef<HTMLInputElement>(null);

  const load = useCallback(async () => {
    try {
      setDetail((await api.get<Detail>(`/stock-imports/${id}`, { params: { filter, page } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the import');
    }
  }, [id, filter, page]);
  useEffect(() => { load(); }, [load]);

  if (!detail) return null;
  const draft = detail.status === 'draft';

  const addScanned = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!scan.code.trim()) return;
    try {
      const r = await api.post<{ errors: string[] }>(`/stock-imports/${id}/rows`, {
        code: scan.code.trim(), quantity: Number(scan.quantity) || 0, unit_cost: scan.unit_cost ? toPaisa(scan.unit_cost) : null,
      });
      if (r.data.errors.length) showToast(r.data.errors[0], 'error');
      setScan({ code: '', quantity: '1', unit_cost: '' });
      await load();
    } catch (err) {
      showErrorToast(err, 'Could not add the row');
    } finally {
      scanInput.current?.focus();
    }
  };

  const act = async (action: 'post' | 'reverse' | 'delete') => {
    const question = {
      post: `Post ${detail.row_count} rows into stock? Posted stock can only be reversed while untouched.`,
      reverse: 'Reverse this import and take its stock back out?',
      delete: 'Delete this draft? Its rows are thrown away.',
    }[action];
    if (!await confirmDialog(question)) return;
    setBusy(true);
    try {
      if (action === 'delete') await api.delete(`/stock-imports/${id}`);
      else await api.post(`/stock-imports/${id}/${action}`);
      showToast({ post: 'Posted to stock', reverse: 'Reversed', delete: 'Draft deleted' }[action], 'success');
      if (action === 'delete') onBack(); else await load();
    } catch (err) {
      showErrorToast(err, 'Failed');
    } finally {
      setBusy(false);
    }
  };

  const removeRow = async (row: ImportRow) => {
    try {
      await api.delete(`/stock-imports/${id}/rows/${row.id}`);
      await load();
    } catch (err) {
      showErrorToast(err, 'Failed to delete the row');
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title={detail.name} description={`${detail.status === 'draft' ? 'Draft' : detail.status === 'posted' ? `Posted ${formatDateTime(detail.posted_at!)}` : `Reversed ${formatDateTime(detail.reversed_at!)}`}`}
        action={<Button variant="outline" onClick={onBack}><ArrowLeft className="size-4 mr-1" />All imports</Button>} />

      <div className="flex flex-wrap gap-2">
        {([['all', `${detail.row_count} rows`], ['errors', `${detail.errors} with errors`], ['warnings', `${detail.warnings} with warnings`]] as const).map(([key, label]) => (
          <button key={key} type="button" onClick={() => { setFilter(key); setPage(1); }}
            className={cn('rounded-xl border px-3 py-2 text-sm', filter === key ? 'border-foreground bg-muted' : 'hover:bg-muted/50', key === 'errors' && detail.errors > 0 && 'text-destructive')}>
            {label}
          </button>
        ))}
        {detail.value !== null && <div className="rounded-xl border px-3 py-2 text-sm">Value at cost <b>{formatPKR(detail.value)}</b></div>}
        <div className="flex-1" />
        {draft && <Button variant="outline" onClick={() => act('delete')} disabled={busy}><Trash className="size-4 mr-1" />Delete draft</Button>}
        {draft && <Button onClick={() => act('post')} disabled={busy || locked || detail.errors > 0 || detail.row_count === 0} className="bg-accent hover:bg-accent/90 text-accent-foreground"><CheckCircle className="size-4 mr-1" />Post to stock</Button>}
        {detail.status === 'posted' && <Button variant="outline" onClick={() => act('reverse')} disabled={busy}>Reverse</Button>}
      </div>
      {draft && detail.errors > 0 && <p className="text-sm text-destructive -mt-2">Fix or delete the rows with errors before posting.</p>}

      {draft && (
        <form onSubmit={addScanned} className="flex flex-wrap items-end gap-2 rounded-xl border bg-card p-3">
          <div className="flex-1 min-w-56"><FormField label="Scan or type barcode / code"><div className="flex gap-1"><Input ref={scanInput} value={scan.code} onChange={(e) => setScan({ ...scan, code: e.target.value })} autoFocus autoComplete="off" /><CameraScanButton onScan={(c) => setScan((s) => ({ ...s, code: c }))} /></div></FormField></div>
          <FormField label="Qty"><Input type="number" min={1} value={scan.quantity} onChange={(e) => setScan({ ...scan, quantity: e.target.value })} className="w-20" /></FormField>
          {canCost && <FormField label="Cost Rs"><Input type="number" min={0} step="0.01" value={scan.unit_cost} onChange={(e) => setScan({ ...scan, unit_cost: e.target.value })} className="w-28" /></FormField>}
          <Button type="submit"><Plus className="size-4 mr-1" />Add</Button>
        </form>
      )}

      {detail.rows.data.length === 0 ? <EmptyState title="No rows" description={draft ? 'Scan packs to add them' : undefined} /> : (
        <>
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead className="w-12">Row</TableHead><TableHead>Product</TableHead><TableHead>Qty</TableHead><TableHead>Batch</TableHead><TableHead>Expiry</TableHead>
                  {canCost && <TableHead className="text-right">Cost</TableHead>}<TableHead className="text-right">MRP</TableHead>{draft && <TableHead className="w-20" />}
                </TableRow>
              </TableHeader>
              <TableBody>
                {detail.rows.data.map((r) => (
                  <TableRow key={r.id} className={cn(r.errors.length > 0 && 'bg-destructive/5')}>
                    <TableCell className="text-xs text-muted-foreground">{r.row_no}</TableCell>
                    <TableCell className="text-sm">
                      {r.product ? <>{r.product.name} <span className="text-xs text-muted-foreground">{r.product.code}</span></> : <span className="text-muted-foreground">{String(r.raw?.name ?? r.raw?.code ?? '—')}</span>}
                      {r.errors.map((e) => <div key={e} className="flex items-start gap-1 text-xs text-destructive"><WarningCircle className="size-3.5 mt-0.5 shrink-0" />{e}</div>)}
                      {r.warnings.map((w) => <div key={w} className="text-xs text-amber-600 dark:text-amber-400">{w}</div>)}
                    </TableCell>
                    <TableCell className="text-sm whitespace-nowrap">{r.errors.some((e) => e.startsWith('Quantity')) && r.raw?.quantity !== undefined ? <span className="text-destructive">“{String(r.raw.quantity)}”</span> : r.quantity} {r.unit?.name ?? ''}</TableCell>
                    <TableCell className="text-sm">{r.batch_no || '—'}</TableCell>
                    <TableCell className="text-sm whitespace-nowrap">{r.expiry_date ? <ExpiryText date={r.expiry_date} /> : '—'}</TableCell>
                    {canCost && <TableCell className="text-right text-sm money">{r.unit_cost !== null ? formatPKR(r.unit_cost) : '—'}</TableCell>}
                    <TableCell className="text-right text-sm money">{r.mrp !== null ? formatPKR(r.mrp) : '—'}</TableCell>
                    {draft && (
                      <TableCell>
                        <div className="flex">
                          <Button variant="ghost" size="sm" onClick={() => setEditing(r)} aria-label="Edit"><PencilSimple className="size-4" /></Button>
                          <Button variant="ghost" size="sm" onClick={() => removeRow(r)} aria-label="Delete"><Trash className="size-4" /></Button>
                        </div>
                      </TableCell>
                    )}
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          <Pager page={detail.rows.current_page} lastPage={detail.rows.last_page} total={detail.rows.total} onChange={setPage} />
        </>
      )}

      <RowDialog importId={id} row={editing} canCost={canCost} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); load(); }} />
    </div>
  );
}

function RowDialog({ importId, row, canCost, onClose, onSaved }: { importId: number; row: ImportRow | null; canCost: boolean; onClose: () => void; onSaved: () => void }) {
  const [product, setProduct] = useState<{ id: number; name: string; code?: string } | null>(null);
  const [units, setUnits] = useState<{ id: number; name: string; multiplier: number }[]>([]);
  const [f, setF] = useState({ unit: '', batch_no: '', expiry_date: '', quantity: '', unit_cost: '', mrp: '', rack: '' });
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!row) return;
    setProduct(row.product ? { id: row.product.id, name: row.product.name, code: row.product.code } : null);
    setF({
      unit: row.unit ? String(row.unit.id) : '', batch_no: row.batch_no, expiry_date: row.expiry_date ?? '', quantity: String(row.quantity || ''),
      unit_cost: row.unit_cost !== null ? String(row.unit_cost / 100) : '', mrp: row.mrp !== null ? String(row.mrp / 100) : '', rack: row.rack ?? '',
    });
  }, [row]);
  useEffect(() => {
    if (!product) { setUnits([]); return; }
    api.get<Product>(`/products/${product.id}`).then((r) => setUnits(r.data.units.filter((u) => u.is_active))).catch(() => setUnits([]));
  }, [product]);

  const pick = (p: Product) => {
    setProduct({ id: p.id, name: p.display_name, code: p.code });
    const purchase = p.units.find((u) => u.is_purchase_unit && u.is_active);
    setF((x) => ({ ...x, unit: purchase ? String(purchase.id) : '' }));
  };

  const pickId = (id: number) => api.get<Product>(`/products/${id}`).then((r) => pick(r.data)).catch((err) => showErrorToast(err, 'Could not load the product'));

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!row || !product) return;
    setSaving(true);
    try {
      const r = await api.put<{ errors: string[] }>(`/stock-imports/${importId}/rows/${row.id}`, {
        product_id: product.id, ...(f.unit && { product_unit_id: Number(f.unit) }),
        batch_no: f.batch_no.trim(), expiry_date: f.expiry_date || null, quantity: Number(f.quantity),
        ...(canCost && { unit_cost: f.unit_cost === '' ? null : toPaisa(f.unit_cost) }),
        mrp: f.mrp === '' ? null : toPaisa(f.mrp), rack: f.rack.trim() || null,
      });
      if (r.data.errors.length) showToast(r.data.errors[0], 'error'); else showToast('Row fixed', 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Failed to save the row');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open={row !== null} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[90dvh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Row {row?.row_no}</DialogTitle>
          {row?.raw && <DialogDescription>The file said: {rawText(row.raw)}</DialogDescription>}
        </DialogHeader>
        <form onSubmit={save} className="space-y-3">
          <FormField label="Product" required>
            {product ? (
              <div className="flex items-center justify-between rounded-md border px-2 py-1 text-sm"><span>{product.name} <span className="text-xs text-muted-foreground">{product.code}</span></span><Button type="button" variant="ghost" size="sm" onClick={() => setProduct(null)}>Change</Button></div>
            ) : (
              <div className="space-y-2">
                {row?.candidates && row.candidates.length > 0 && (
                  <div className="flex flex-col gap-1.5">
                    {row.candidates.map((c) => (
                      <Button key={c.id} type="button" variant="outline" className="h-auto justify-start py-2 text-left" onClick={() => pickId(c.id)}>
                        <span><b>{c.name}</b> <span className="text-xs text-muted-foreground">{c.code} · {c.packs}</span></span>
                      </Button>
                    ))}
                  </div>
                )}
                <ProductSearch onPick={pick} autoFocus={!row?.candidates?.length} />
              </div>
            )}
          </FormField>
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Unit" required>
              <NativeSelect className="w-full" value={f.unit} onChange={(e) => setF({ ...f, unit: e.target.value })} required>
                <NativeSelectOption value="">—</NativeSelectOption>
                {units.map((u) => <NativeSelectOption key={u.id} value={String(u.id)}>{u.name} ×{u.multiplier}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            <FormField label="Quantity" required><Input type="number" min={1} value={f.quantity} onChange={(e) => setF({ ...f, quantity: e.target.value })} required /></FormField>
            <FormField label="Batch no."><Input value={f.batch_no} onChange={(e) => setF({ ...f, batch_no: e.target.value })} maxLength={50} /></FormField>
            <FormField label="Expiry"><Input type="date" value={f.expiry_date} onChange={(e) => setF({ ...f, expiry_date: e.target.value })} /></FormField>
            {canCost && <FormField label="Cost per unit (Rs)"><Input type="number" min={0} step="0.01" value={f.unit_cost} onChange={(e) => setF({ ...f, unit_cost: e.target.value })} /></FormField>}
            <FormField label="MRP per unit (Rs)"><Input type="number" min={0} step="0.01" value={f.mrp} onChange={(e) => setF({ ...f, mrp: e.target.value })} /></FormField>
            <FormField label="Rack"><Input value={f.rack} onChange={(e) => setF({ ...f, rack: e.target.value })} maxLength={30} /></FormField>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={saving || !product} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
