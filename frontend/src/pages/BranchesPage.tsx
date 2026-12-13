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
import { Crosshair, MapPin, PencilSimple, Plus } from '@phosphor-icons/react';
import { DateInput } from '@/components/DateInput';

interface Branch {
  id: number;
  code: string;
  name: string;
  type: 'store' | 'warehouse';
  has_back_store: boolean;
  max_discount_percent: number | null;
  address: string | null;
  latitude: number | null;
  longitude: number | null;
  opening_date: string | null;
  phone: string | null;
  licence_no: string | null;
  price_list_id: number | null;
  is_active: boolean;
}

const EMPTY = { code: '', name: '', address: '', location: '', opening_date: '', phone: '', licence_no: '', price_list_id: '', has_back_store: false, max_discount_percent: '', is_active: true };

/** "24.8607, 67.0011" (as Google Maps copies it) → [lat, lng]; '' → null; anything else → undefined. */
function parseLocation(text: string): [number, number] | null | undefined {
  if (!text.trim()) return null;
  const m = text.match(/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/);
  if (!m) return undefined;
  const lat = Number(m[1]), lng = Number(m[2]);
  return Math.abs(lat) <= 90 && Math.abs(lng) <= 180 ? [lat, lng] : undefined;
}

const mapUrl = (lat: number, lng: number) => `https://www.google.com/maps?q=${lat},${lng}`;
const today = () => new Date().toLocaleDateString('en-CA');
const fmtDate = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });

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
    setForm(b === 'new' ? EMPTY : {
      code: b.code, name: b.name, address: b.address ?? '',
      location: b.latitude !== null && b.longitude !== null ? `${b.latitude}, ${b.longitude}` : '', opening_date: b.opening_date ?? '',
      phone: b.phone ?? '', licence_no: b.licence_no ?? '', price_list_id: b.price_list_id ? String(b.price_list_id) : '', has_back_store: b.has_back_store, max_discount_percent: b.max_discount_percent !== null ? String(b.max_discount_percent) : '', is_active: b.is_active,
    });
    setEditing(b);
  };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    const loc = parseLocation(form.location);
    if (loc === undefined) {
      showToast('Location: paste it as “latitude, longitude”, e.g. 24.8607, 67.0011', 'error');
      return;
    }
    setSaving(true);
    const { location: _location, ...rest } = form; // eslint-disable-line @typescript-eslint/no-unused-vars
    const body = {
      ...rest, code: form.code.trim().toUpperCase(), address: form.address || null,
      latitude: loc?.[0] ?? null, longitude: loc?.[1] ?? null, opening_date: form.opening_date || null, phone: form.phone || null, licence_no: form.licence_no || null, price_list_id: form.price_list_id ? Number(form.price_list_id) : null, has_back_store: form.has_back_store,
      max_discount_percent: form.max_discount_percent.trim() === '' ? null : Number(form.max_discount_percent),
    };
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

  const [locating, setLocating] = useState(false);
  const here = () => {
    if (!navigator.geolocation) return showToast('This browser can’t read the location.', 'error');
    setLocating(true);
    navigator.geolocation.getCurrentPosition(
      (p) => { setLocating(false); setForm((f) => ({ ...f, location: `${p.coords.latitude.toFixed(6)}, ${p.coords.longitude.toFixed(6)}` })); },
      () => { setLocating(false); showToast('Couldn’t get the location — allow it in the browser, or paste it from Google Maps.', 'error'); },
      { enableHighAccuracy: true, timeout: 15000 },
    );
  };
  const formLoc = parseLocation(form.location);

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
                  {b.is_active && b.opening_date && b.opening_date > today() && <StatusBadge status="Not open yet" variant="outline" />}
                  <StatusBadge status={b.is_active ? 'Active' : 'Inactive'} />
                  <Button variant="ghost" size="sm" onClick={() => open(b)} aria-label="Edit"><PencilSimple className="size-4" /></Button>
                </div>
              </div>
              <div className="text-sm text-muted-foreground space-y-0.5">
                {b.address && <div>{b.address}</div>}
                {b.latitude !== null && b.longitude !== null && (
                  <a className="inline-flex items-center gap-1 text-accent hover:underline" href={mapUrl(b.latitude, b.longitude)} target="_blank" rel="noreferrer"><MapPin className="size-3.5" />Map</a>
                )}
                {b.opening_date && <div>{b.opening_date > today() ? 'Opens' : 'Opened'} {fmtDate(b.opening_date)}</div>}
                {b.phone && <div>{b.phone}</div>}
                {b.licence_no && <div>Licence {b.licence_no}</div>}
                {b.has_back_store && <div>Has a back store</div>}
                {b.max_discount_percent !== null && <div>Discount limit {b.max_discount_percent}%</div>}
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
              <FormField label="Code (capitals, digits, hyphen; on bill numbers)" required>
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
            <FormField label="Location" hint="Latitude, longitude — in Google Maps, right-click the shop and click the numbers to copy them.">
              <div className="flex gap-2">
                <Input value={form.location} onChange={(e) => setForm({ ...form, location: e.target.value })} placeholder="24.8607, 67.0011" inputMode="decimal" aria-invalid={formLoc === undefined} />
                <Button type="button" variant="outline" onClick={here} disabled={locating} title="Use this device’s location"><Crosshair className="size-4 sm:mr-1" /><span className="hidden sm:inline">{locating ? 'Locating…' : 'Here'}</span></Button>
              </div>
              {formLoc && <a className="text-xs text-accent hover:underline" href={mapUrl(formLoc[0], formLoc[1])} target="_blank" rel="noreferrer">Check on the map</a>}
            </FormField>
            <div className="grid grid-cols-2 gap-3">
              <FormField label="Opening date"><DateInput value={form.opening_date} onChange={(e) => setForm({ ...form, opening_date: e.target.value })} /></FormField>
              <FormField label="Phone"><Input value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} /></FormField>
            </div>
            <FormField label="Drug licence no."><Input value={form.licence_no} onChange={(e) => setForm({ ...form, licence_no: e.target.value })} /></FormField>
            <FormField label="Override price list">
              <NativeSelect className="w-full" value={form.price_list_id} onChange={(e) => setForm({ ...form, price_list_id: e.target.value })}>
                <NativeSelectOption value="">None — main price list only</NativeSelectOption>
                {priceLists.map((l) => <NativeSelectOption key={l.id} value={String(l.id)}>{l.name}{l.is_active ? '' : ' (inactive)'}</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            <FormField label="Discount limit %" hint="Cashiers can give up to this without a manager; more goes to a manager for approval. Empty = the shop-wide limit (Till & receipt).">
              <Input className="w-28" inputMode="decimal" value={form.max_discount_percent} placeholder="Shop-wide" onChange={(e) => setForm({ ...form, max_discount_percent: e.target.value })} />
            </FormField>
            <label className="flex items-start gap-2 text-sm">
              <input type="checkbox" className="size-4 mt-0.5" checked={form.has_back_store} onChange={(e) => setForm({ ...form, has_back_store: e.target.checked })} />
              <span>Has a back store<span className="block text-xs text-muted-foreground">Goods received go to the back store; the till sells from the shelf first, and Stock → Back store lists what to bring out.</span></span>
            </label>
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
