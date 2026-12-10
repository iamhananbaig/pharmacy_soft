import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import type { PriceList } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { FormField } from '@/components/FormField';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Pager } from '@/components/Pager';
import { cn } from '@/lib/utils';
import { FloppyDisk, GearSix, Plus } from '@phosphor-icons/react';
import { confirmDialog } from '@/components/ConfirmHost';

type Filter = 'all' | 'priced' | 'missing';
interface PackPrice { product_unit_id: number; unit_name: string; multiplier: number; price: number | null; main_price: number | null }
interface ProductPrices { product_id: number; code: string; name: string; strength: string | null; units: PackPrice[] }

/**
 * Main list + override lists (for a branch or a corporate customer). Prices are edited
 * in the grid; changed cells are saved together.
 */
export function PriceListsPage() {
  const { hasPermission } = useAuth();
  const canEdit = hasPermission('prices:edit');

  const [lists, setLists] = useState<PriceList[]>([]);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [rows, setRows] = useState<Paginated<ProductPrices> | null>(null);
  const [loadingRows, setLoadingRows] = useState(true);
  const [search, setSearch] = useState('');
  const [filter, setFilter] = useState<Filter>('all');
  const [page, setPage] = useState(1);
  /** product_unit_id → typed rupees ('' = remove) */
  const [edits, setEdits] = useState<Record<number, string>>({});
  const [saving, setSaving] = useState(false);
  const [listForm, setListForm] = useState<{ id?: number; name: string; discount: string; is_active: boolean } | null>(null);

  const selected = lists.find((l) => l.id === selectedId) ?? null;
  const dirty = Object.keys(edits).length;

  const loadLists = useCallback(async () => {
    try {
      const r = await api.get<PriceList[]>('/price-lists');
      setLists(r.data);
      setSelectedId((id) => id ?? r.data[0]?.id ?? null);
    } catch (err) {
      showErrorToast(err, 'Failed to load price lists');
    }
  }, []);
  useEffect(() => { loadLists(); }, [loadLists]);

  const loadRows = useCallback(async () => {
    if (!selectedId) return;
    setLoadingRows(true);
    try {
      const r = await api.get<Paginated<ProductPrices>>(`/price-lists/${selectedId}/items`, {
        params: { page, per_page: 30, search: search.trim() || undefined, filter, group: 'product' },
      });
      setRows(r.data);
    } catch (err) {
      showErrorToast(err, 'Failed to load prices');
    } finally {
      setLoadingRows(false);
    }
  }, [selectedId, page, search, filter]);
  useEffect(() => { const t = setTimeout(loadRows, 250); return () => clearTimeout(t); }, [loadRows]);
  useEffect(() => { setPage(1); }, [search, filter, selectedId]);
  // Main list: everything (to spot missing prices). Override lists: only their own prices.
  const selectedIsMain = lists.find((l) => l.id === selectedId)?.is_main;
  useEffect(() => { if (selectedIsMain !== undefined) setFilter(selectedIsMain ? 'all' : 'priced'); }, [selectedId, selectedIsMain]);

  const leaveWith = async (fn: () => void) => {
    if (dirty && !await confirmDialog(`Discard ${dirty} unsaved price change(s)?`)) return;
    setEdits({});
    fn();
  };

  const saveEdits = async () => {
    if (!selectedId) return;
    setSaving(true);
    try {
      const items = Object.entries(edits).map(([id, v]) => ({ product_unit_id: Number(id), price: v.trim() === '' ? null : toPaisa(v) }));
      const r = await api.put<{ changed: number }>(`/price-lists/${selectedId}/items`, { items });
      showToast(`${r.data.changed} price(s) saved`, 'success');
      setEdits({});
      await Promise.all([loadRows(), loadLists()]);
    } catch (err) {
      showErrorToast(err, 'Failed to save prices');
    } finally {
      setSaving(false);
    }
  };

  const saveList = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!listForm) return;
    const body = {
      name: listForm.name.trim(),
      ...(!selected?.is_main || !listForm.id ? { discount_percent: listForm.discount.trim() === '' ? null : Number(listForm.discount), is_active: listForm.is_active } : {}),
    };
    try {
      const r = listForm.id ? await api.put<PriceList>(`/price-lists/${listForm.id}`, body) : await api.post<PriceList>('/price-lists', body);
      showToast('Saved', 'success');
      setListForm(null);
      await loadLists();
      setSelectedId(r.data.id);
    } catch (err) {
      showErrorToast(err, 'Failed to save price list');
    }
  };

  const cellValue = (r: PackPrice) => edits[r.product_unit_id] ?? (r.price === null ? '' : String(r.price / 100));
  /** What the till charges for an empty pack: worked out from a priced pack of the same product (as the server does). */
  const derived = (row: ProductPrices, u: PackPrice, key: 'price' | 'main_price'): number | null => {
    const priced = row.units
      .map((x) => ({ x, p: key === 'price' ? (cellValue(x).trim() === '' ? null : toPaisa(cellValue(x))) : x.main_price }))
      .filter((v) => v.p !== null && v.x.product_unit_id !== u.product_unit_id);
    const from = priced.find((v) => v.x.multiplier === 1) ?? priced[0];
    return from ? Math.round((from.p! * u.multiplier) / from.x.multiplier) : null;
  };
  const setCell = (r: PackPrice, v: string) => {
    const original = r.price === null ? '' : String(r.price / 100);
    setEdits((e) => {
      const next = { ...e };
      if (v === original) delete next[r.product_unit_id];
      else next[r.product_unit_id] = v;
      return next;
    });
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader
        title="Price lists"
        description="The main list prices everything. Override lists hold only the prices that differ — assign them to a branch on the Branches page."
        action={canEdit && <Button onClick={() => setListForm({ name: '', discount: '', is_active: true })} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">New override list</span></Button>}
      />

      <div className="flex gap-2 overflow-x-auto no-scrollbar -mx-3 px-3 sm:mx-0 sm:px-0">
        {lists.map((l) => (
          <button key={l.id} type="button" onClick={() => l.id !== selectedId && leaveWith(() => setSelectedId(l.id))}
            className={cn('shrink-0 rounded-xl border px-3 py-2 text-left transition-colors', l.id === selectedId ? 'border-foreground bg-muted' : 'hover:bg-muted/50', !l.is_active && 'opacity-60')}>
            <div className="text-sm font-medium">{l.name}</div>
            <div className="text-xs text-muted-foreground">
              {l.is_main ? 'Main' : l.branches.length ? l.branches.map((b) => b.code).join(', ') : 'Not assigned'}
              {' · '}{l.items_count} price{l.items_count === 1 ? '' : 's'}
              {l.discount_percent ? ` · ${l.discount_percent}% off others` : ''}
            </div>
          </button>
        ))}
      </div>

      {selected && (
        <>
          <div className="flex flex-wrap items-center gap-2">
            <div className="flex-1 min-w-48"><SearchInput value={search} onChange={(v) => leaveWith(() => setSearch(v))} placeholder="Product name or code…" /></div>
            <NativeSelect value={filter} onChange={(e) => { const v = e.target.value as Filter; leaveWith(() => setFilter(v)); }} aria-label="Products">
              <NativeSelectOption value="all">All products</NativeSelectOption>
              <NativeSelectOption value="priced">With a price here</NativeSelectOption>
              <NativeSelectOption value="missing">No price at all here</NativeSelectOption>
            </NativeSelect>
            {!selected.is_active && <StatusBadge status="Inactive" />}
            {canEdit && <Button variant="outline" onClick={() => setListForm({ id: selected.id, name: selected.name, discount: selected.discount_percent === null ? '' : String(selected.discount_percent), is_active: selected.is_active })}><GearSix className="size-4 mr-1" />List settings</Button>}
            {canEdit && dirty > 0 && (
              <Button onClick={saveEdits} disabled={saving} className="bg-accent hover:bg-accent/90 text-accent-foreground"><FloppyDisk className="size-4 mr-1" />Save {dirty} change{dirty === 1 ? '' : 's'}</Button>
            )}
          </div>
          {!selected.is_main && filter === 'priced' && (
            <p className="text-xs text-muted-foreground -mt-2">Showing only this list's own prices. To add a product, filter by “All products” and type its price.</p>
          )}

          {loadingRows && !rows ? <TableSkeleton columns={4} /> : !rows || rows.data.length === 0 ? (
            <EmptyState title="No prices to show" description={selected.is_main ? 'Add products first' : 'This list has no prices yet'} />
          ) : (
            <>
              <p className="-mb-2 text-xs text-muted-foreground">
                One row per product, a box per pack. Price one pack (usually the one you sell most) — the others are worked out from it and shown greyed; type a price only where a pack sells at a different rate.
              </p>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead className="w-1/3">Product</TableHead>
                    <TableHead>Prices (Rs) per pack</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {rows.data.map((row) => (
                    <TableRow key={row.product_id}>
                      <TableCell className="align-top">
                        <div className="font-medium text-sm">{row.name} {row.strength}</div>
                        <div className="font-mono text-xs text-muted-foreground">{row.code}</div>
                      </TableCell>
                      <TableCell>
                        <div className="flex flex-wrap gap-3">
                          {row.units.map((u) => {
                            const auto = derived(row, u, 'price');
                            const fromMain = !selected.is_main ? (u.main_price ?? derived(row, u, 'main_price')) : null;
                            const hint = auto !== null ? `≈ ${(auto / 100).toFixed(auto % 100 ? 2 : 0)}` : fromMain !== null ? `main ${(fromMain / 100).toFixed(fromMain % 100 ? 2 : 0)}` : '—';
                            return (
                              <label key={u.product_unit_id} className="w-32 space-y-1 text-xs">
                                <span className="block text-muted-foreground">{u.unit_name}{u.multiplier > 1 && ` ×${u.multiplier}`}</span>
                                {canEdit ? (
                                  <Input type="number" min={0} step="0.01" value={cellValue(u)} onChange={(e) => setCell(u, e.target.value)}
                                    className={cn('h-8 text-right', edits[u.product_unit_id] !== undefined && 'border-accent ring-1 ring-accent/40')} placeholder={hint}
                                    title={u.price === null && auto !== null ? 'Worked out from another pack — type to set its own price' : undefined} />
                                ) : (
                                  <span className={cn('block text-right text-sm tabular-nums', u.price === null && 'text-muted-foreground')}>{u.price !== null ? formatPKR(u.price) : hint}</span>
                                )}
                              </label>
                            );
                          })}
                        </div>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
              <Pager page={rows.current_page} lastPage={rows.last_page} total={rows.total} onChange={(p) => leaveWith(() => setPage(p))} />
            </>
          )}
        </>
      )}

      <Dialog open={listForm !== null} onOpenChange={(o) => !o && setListForm(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{listForm?.id ? 'Price list settings' : 'New override list'}</DialogTitle>
            <DialogDescription>An override list only needs the prices that differ from the main list.</DialogDescription>
          </DialogHeader>
          {listForm && (
            <form onSubmit={saveList} className="space-y-4">
              <FormField label="Name" required><Input value={listForm.name} onChange={(e) => setListForm({ ...listForm, name: e.target.value })} minLength={2} required autoFocus /></FormField>
              {!(listForm.id && selected?.is_main) && (
                <>
                  <FormField label="Discount % on products this list doesn't price (optional)">
                    <Input type="number" min={0} max={100} step="0.01" value={listForm.discount} onChange={(e) => setListForm({ ...listForm, discount: e.target.value })} placeholder="e.g. 10 for a corporate panel" />
                  </FormField>
                  {listForm.id && (
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={listForm.is_active} onChange={(e) => setListForm({ ...listForm, is_active: e.target.checked })} />Active (inactive lists are ignored at the counter)</label>
                  )}
                </>
              )}
              <DialogFooter>
                <Button type="button" variant="outline" onClick={() => setListForm(null)}>Cancel</Button>
                <Button type="submit" className="bg-accent hover:bg-accent/90 text-accent-foreground">Save</Button>
              </DialogFooter>
            </form>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}
