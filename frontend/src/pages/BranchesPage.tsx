import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import type { PriceList } from '@/types/catalog';
import { PencilSimple, Plus } from '@phosphor-icons/react';

interface Branch {
  id: number;
  code: string;
  name: string;
  type: 'store' | 'warehouse';
  address: string | null;
  phone: string | null;
  licence_no: string | null;
  price_list_id: number | null;
  is_active: boolean;
}

const EMPTY = { code: '', name: '', address: '', phone: '', licence_no: '', price_list_id: '', is_active: true };

export function BranchesPage() {
  const { reload } = useAuth();
  const [branches, setBranches] = useState<Branch[]>([]);
  const [loading, setLoading] = useState(true);
  const [editing, setEditing] = useState<Branch | 'new' | null>(null);
  const [form, setForm] = useState(EMPTY);
  const [saving, setSaving] = useState(false);
  const [priceLists, setPriceLists] = useState<PriceList[]>([]);

  const load = useCallback(async () => {
    try {
      setBranches((await api.get<Branch[]>('/branches')).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load branches');
    } finally {
      setLoading(false);
    }
  }, []);
  useEffect(() => { load(); }, [load]);
  useEffect(() => { api.get<PriceList[]>('/price-lists').then((r) => setPriceLists(r.data.filter((l) => !l.is_main))).catch(() => {}); }, []);

  const open = (b: Branch | 'new') => {
    setForm(b === 'new' ? EMPTY : { code: b.code, name: b.name, address: b.address ?? '', phone: b.phone ?? '', licence_no: b.licence_no ?? '', price_list_id: b.price_list_id ? String(b.price_list_id) : '', is_active: b.is_active });
    setEditing(b);
  };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    const body = { ...form, code: form.code.trim().toUpperCase(), address: form.address || null, phone: form.phone || null, licence_no: form.licence_no || null, price_list_id: form.price_list_id ? Number(form.price_list_id) : null };
    try {
      if (editing === 'new') await api.post('/branches', body);
      else if (editing) await api.put(`/branches/${editing.id}`, body);
      showToast('Saved', 'success');
      setEditing(null);
      await Promise.all([load(), reload()]);
    } catch (err) {
      showErrorToast(err, 'Failed to save branch');
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader
        title="Branches"
        description="Each branch keeps its own stock, sales and cash. Deactivate a branch instead of deleting it."
        action={<Button onClick={() => open('new')} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">Add branch</span></Button>}
      />
      {loading ? <TableSkeleton columns={4} /> : branches.length === 0 ? <EmptyState title="No branches yet" /> : (
        <ul className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
          {branches.map((b) => (
            <li key={b.id} className={`rounded-xl border bg-card p-4 space-y-2 ${b.is_active ? '' : 'opacity-60'}`}>
              <div className="flex items-start justify-between gap-2">
                <div>
                  <div className="font-mono text-xs text-muted-foreground">{b.code}</div>
                  <div className="font-semibold">{b.name}</div>
                </div>
                <div className="flex items-center gap-1">
                  <StatusBadge status={b.is_active ? 'Active' : 'Inactive'} />
                  <Button variant="ghost" size="sm" onClick={() => open(b)} aria-label="Edit"><PencilSimple className="size-4" /></Button>
                </div>
              </div>
              <div className="text-sm text-muted-foreground space-y-0.5">
                {b.address && <div>{b.address}</div>}
                {b.phone && <div>{b.phone}</div>}
                {b.licence_no && <div>Licence {b.licence_no}</div>}
                {b.price_list_id && <div>Prices: {priceLists.find((l) => l.id === b.price_list_id)?.name ?? 'override list'}</div>}
              </div>
            </li>
          ))}
        </ul>
      )}

      <Dialog open={editing !== null} onOpenChange={(o) => !o && setEditing(null)}>
        <DialogContent>
          <DialogHeader><DialogTitle>{editing === 'new' ? 'Add branch' : 'Edit branch'}</DialogTitle></DialogHeader>
          <form onSubmit={save} className="space-y-4">
            <div className="grid grid-cols-3 gap-3">
              <FormField label="Code" required>
                <Input value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value.toUpperCase() })} maxLength={10} pattern="[A-Z0-9\-]+" required autoFocus />
              </FormField>
              <div className="col-span-2">
                <FormField label="Name" required>
                  <Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} minLength={2} required />
                </FormField>
              </div>
            </div>
            <FormField label="Address">
              <Input value={form.address} onChange={(e) => setForm({ ...form, address: e.target.value })} />
            </FormField>
            <div className="grid grid-cols-2 gap-3">
              <FormField label="Phone"><Input value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} /></FormField>
              <FormField label="Drug licence no."><Input value={form.licence_no} onChange={(e) => setForm({ ...form, licence_no: e.target.value })} /></FormField>
            </div>
            <FormField label="Override price list">
              <NativeSelect className="w-full" value={form.price_list_id} onChange={(e) => setForm({ ...form, price_list_id: e.target.value })}>
                <NativeSelectOption value="">None — main price list only</NativeSelectOption>
                {priceLists.map((l) => <NativeSelectOption key={l.id} value={String(l.id)}>{l.name}{l.is_active ? '' : ' (inactive)'}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            {editing !== 'new' && (
              <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" className="size-4" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} />
                Active
              </label>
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
