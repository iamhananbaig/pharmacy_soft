import { useEffect, useState } from 'react';
import api from '@/services/api';
import { showErrorToast } from '@/lib/toast';
import { formatPKR, toPaisa } from '@/lib/format';
import type { Grn } from '@/types/purchasing';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { EmptyState } from '@/components/EmptyState';
import { Plus, Trash } from '@phosphor-icons/react';

interface Category { id: number; name: string; rate: number; is_active: boolean }
const EMPTY = { description: '', category: '', quantity: '1', cost: '', serial: '', location: '' };

/** Lines of a fixed-asset GRN: typed descriptions with a category, quantity, cost, serial and location. */
export function AssetGrnLines({ grn, draft, onChange }: { grn: Grn; draft: boolean; onChange: (g: Grn) => void }) {
  const [categories, setCategories] = useState<Category[]>([]);
  const [f, setF] = useState(EMPTY);
  const [busy, setBusy] = useState(false);
  useEffect(() => { api.get<Category[]>('/asset-categories').then((r) => setCategories(r.data.filter((c) => c.is_active))).catch(() => {}); }, []);

  const add = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const r = await api.post<Grn>(`/grns/${grn.id}/asset-items`, {
        description: f.description.trim(), asset_category_id: Number(f.category), quantity: Number(f.quantity), unit_cost: toPaisa(f.cost),
        serial_no: f.serial.trim() || null, location: f.location.trim() || null,
      });
      onChange(r.data);
      setF({ ...EMPTY, category: f.category });
    } catch (err) {
      showErrorToast(err, 'Could not add the asset');
    } finally {
      setBusy(false);
    }
  };
  const remove = async (id: number) => {
    try { onChange((await api.delete<Grn>(`/grns/${grn.id}/asset-items/${id}`)).data); } catch (err) { showErrorToast(err, 'Could not remove it'); }
  };
  const items = grn.asset_items ?? [];

  return (
    <div className="space-y-3">
      {draft && (
        <form onSubmit={add} className="grid grid-cols-2 gap-2 rounded-xl border bg-card p-3 md:grid-cols-[2fr_1.4fr_5rem_8rem_1fr_1fr_auto]">
          <Input className="col-span-2 md:col-span-1" placeholder="What it is (e.g. Haier AC 1.5 ton)" value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} maxLength={200} required autoFocus />
          <NativeSelect value={f.category} onChange={(e) => setF({ ...f, category: e.target.value })} required aria-label="Category">
            <NativeSelectOption value="">Category…</NativeSelectOption>
            {categories.map((c) => <NativeSelectOption key={c.id} value={String(c.id)}>{c.name} ({c.rate}%/yr)</NativeSelectOption>)}
          </NativeSelect>
          <Input type="number" min={1} value={f.quantity} onChange={(e) => setF({ ...f, quantity: e.target.value })} aria-label="Quantity" required />
          <Input inputMode="decimal" placeholder="Cost each (Rs)" value={f.cost} onChange={(e) => setF({ ...f, cost: e.target.value })} required />
          <Input placeholder="Serial / tag" value={f.serial} onChange={(e) => setF({ ...f, serial: e.target.value })} maxLength={100} />
          <Input placeholder="Where it is" value={f.location} onChange={(e) => setF({ ...f, location: e.target.value })} maxLength={100} />
          <Button type="submit" disabled={busy || !f.description.trim() || !f.category || !(Number(f.cost) > 0)}><Plus className="mr-1 size-4" />Add</Button>
          <p className="col-span-full text-xs text-muted-foreground">Fixed assets don’t go into stock: each unit becomes an entry in the asset register when the GRN is posted, and is depreciated monthly at its category’s rate.</p>
        </form>
      )}
      {items.length === 0 ? <EmptyState title="No assets yet" description={draft ? 'Add what was delivered' : undefined} /> : (
        <Table>
          <TableHeader><TableRow><TableHead>Asset</TableHead><TableHead>Category</TableHead><TableHead className="text-right">Qty</TableHead><TableHead className="text-right">Cost each</TableHead><TableHead className="text-right">Amount</TableHead>{draft && <TableHead className="w-10" />}</TableRow></TableHeader>
          <TableBody>
            {items.map((i) => (
              <TableRow key={i.id}>
                <TableCell>{i.description}<div className="text-xs text-muted-foreground">{[i.serial_no && `S/N ${i.serial_no}`, i.location].filter(Boolean).join(' · ')}</div></TableCell>
                <TableCell>{i.category.name}</TableCell>
                <TableCell className="text-right tabular-nums">{i.quantity}</TableCell>
                <TableCell className="money text-right tabular-nums">{formatPKR(i.unit_cost)}</TableCell>
                <TableCell className="money text-right font-medium tabular-nums">{formatPKR(i.amount)}</TableCell>
                {draft && <TableCell><Button variant="ghost" size="icon-sm" aria-label="Remove" onClick={() => void remove(i.id)}><Trash className="size-4" /></Button></TableCell>}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}
    </div>
  );
}
