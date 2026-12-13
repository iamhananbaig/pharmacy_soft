import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import type { Paginated } from '@/types/auth';
import type { Supplier } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { FormField } from '@/components/FormField';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { FilterSelect } from '@/components/ReportFilters';
import { Pager } from '@/components/Pager';
import { PencilSimple, Plus } from '@phosphor-icons/react';
import { ENTITY_LABEL, type WithholdingTax } from '@/types/payables';

const FIELDS = ['name', 'contact_person', 'phone', 'email', 'address', 'ntn', 'strn', 'notes'] as const;
type FormState = Record<(typeof FIELDS)[number], string> & { payment_terms_days: string; is_active: boolean; income_tax_filer: boolean; sales_tax_filer: boolean; exempt_tax_ids: number[]; entity_type: string };
const EMPTY: FormState = { name: '', contact_person: '', phone: '', email: '', address: '', ntn: '', strn: '', notes: '', payment_terms_days: '0', is_active: true, income_tax_filer: true, sales_tax_filer: true, exempt_tax_ids: [], entity_type: '' };

/** Distributors you buy from. Ledger, payments and orders come with purchasing. */
export function SuppliersPage() {
  const { hasPermission } = useAuth();
  const canManage = hasPermission('suppliers:manage');
  const isAccountant = hasPermission('accounts:post') || hasPermission('accounts:manage');
  const [taxes, setTaxes] = useState<WithholdingTax[]>([]);
  useEffect(() => { if (hasPermission('accounts:view')) api.get<WithholdingTax[]>('/withholding-taxes').then((r) => setTaxes(r.data)).catch(() => {}); }, [hasPermission]);
  const [data, setData] = useState<Paginated<Supplier> | null>(null);
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState('active');
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<Supplier | 'new' | null>(null);
  const [f, setF] = useState<FormState>(EMPTY);
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setData((await api.get<Paginated<Supplier>>('/suppliers', { params: { page, per_page: 50, status, search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load suppliers');
    } finally {
      setLoading(false);
    }
  }, [page, status, search]);
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);
  useEffect(() => { setPage(1); }, [search, status]);

  const open = (s: Supplier | 'new') => {
    setF(s === 'new' ? EMPTY : {
      ...Object.fromEntries(FIELDS.map((k) => [k, s[k] ?? ''])) as Record<(typeof FIELDS)[number], string>,
      payment_terms_days: String(s.payment_terms_days), is_active: s.is_active,
      income_tax_filer: s.income_tax_filer ?? true, sales_tax_filer: s.sales_tax_filer ?? true, exempt_tax_ids: s.exempt_tax_ids ?? [], entity_type: s.entity_type ?? '',
    });
    setEditing(s);
  };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    const body = {
      ...Object.fromEntries(FIELDS.map((k) => [k, f[k].trim() || null])),
      payment_terms_days: Number(f.payment_terms_days) || 0, is_active: f.is_active,
      income_tax_filer: f.income_tax_filer, sales_tax_filer: f.sales_tax_filer, entity_type: f.entity_type || null,
      ...(isAccountant ? { exempt_tax_ids: f.exempt_tax_ids } : {}),
    };
    try {
      if (editing === 'new') await api.post('/suppliers', body);
      else if (editing) await api.put(`/suppliers/${editing.id}`, body);
      showToast('Saved', 'success');
      setEditing(null);
      load();
    } catch (err) {
      showErrorToast(err, 'Failed to save supplier');
    } finally {
      setSaving(false);
    }
  };

  const input = (key: (typeof FIELDS)[number], props: React.ComponentProps<typeof Input> = {}) => (
    <Input value={f[key]} onChange={(e) => setF({ ...f, [key]: e.target.value })} {...props} />
  );
  const rows = data?.data ?? [];

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader
        title="Suppliers"
        description="Distributors and companies you buy from"
        action={canManage && <Button onClick={() => open('new')} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">Add supplier</span></Button>}
      />
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="Name, contact or phone…" /></div>
        <FilterSelect label="Statuses" value={status === 'all' ? '' : status} onChange={(v) => setStatus(v || 'all')} options={[{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }]} />
      </div>

      {loading && !data ? <TableSkeleton columns={4} /> : rows.length === 0 ? <EmptyState title="No suppliers found" /> : (
        <ul className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
          {rows.map((s) => (
            <li key={s.id} className={`rounded-xl border bg-card p-4 space-y-1 ${s.is_active ? '' : 'opacity-60'}`}>
              <div className="flex items-start justify-between gap-2">
                <div className="font-semibold">{s.name}</div>
                <div className="flex items-center gap-1">
                  {!s.is_active && <StatusBadge status="Inactive" />}
                  {canManage && <Button variant="ghost" size="sm" onClick={() => open(s)} aria-label="Edit"><PencilSimple className="size-4" /></Button>}
                </div>
              </div>
              <div className="text-sm text-muted-foreground space-y-0.5">
                {(s.contact_person || s.phone) && <div>{[s.contact_person, s.phone].filter(Boolean).join(' · ')}</div>}
                {s.address && <div>{s.address}</div>}
                <div>{s.payment_terms_days ? `Pays in ${s.payment_terms_days} days` : 'Cash on delivery'}{s.ntn && ` · NTN ${s.ntn}`}</div>
              </div>
            </li>
          ))}
        </ul>
      )}
      {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}

      <Dialog open={editing !== null} onOpenChange={(o) => !o && setEditing(null)}>
        <DialogContent className="max-h-[90dvh] overflow-y-auto">
          <DialogHeader><DialogTitle>{editing === 'new' ? 'Add supplier' : 'Edit supplier'}</DialogTitle></DialogHeader>
          <form onSubmit={save} className="space-y-4">
            <FormField label="Name" required>{input('name', { minLength: 2, required: true, autoFocus: true })}</FormField>
            <div className="grid grid-cols-2 gap-3">
              <FormField label="Contact person">{input('contact_person')}</FormField>
              <FormField label="Phone">{input('phone')}</FormField>
              <FormField label="Email">{input('email', { type: 'email' })}</FormField>
              <FormField label="NTN">{input('ntn')}</FormField>
            </div>
            <FormField label="Address">{input('address')}</FormField>
            <div className="space-y-2 rounded-lg border p-3">
              <div className="text-sm font-medium">Tax</div>
              <div className="grid grid-cols-2 gap-3">
                <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={f.income_tax_filer} onChange={(e) => setF({ ...f, income_tax_filer: e.target.checked })} />Income tax filer (on the ATL)</label>
                <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={f.sales_tax_filer} onChange={(e) => setF({ ...f, sales_tax_filer: e.target.checked })} />Sales tax active (STRN)</label>
                <FormField label="Entity type">
                  <select className="h-9 w-full rounded-md border bg-background px-2 text-sm" value={f.entity_type} onChange={(e) => setF({ ...f, entity_type: e.target.value })}>
                    <option value="">Not set</option>
                    {Object.entries(ENTITY_LABEL).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                  </select>
                </FormField>
                <FormField label="STRN">{input('strn')}</FormField>
              </div>
              {isAccountant && taxes.length > 0 && (
                <div className="space-y-1 text-sm">
                  <div className="text-muted-foreground">Withhold from this supplier’s payments</div>
                  {taxes.map((t) => (
                    <label key={t.id} className="flex items-center gap-2">
                      <input type="checkbox" className="size-4" checked={!f.exempt_tax_ids.includes(t.id)}
                        onChange={(e) => setF({ ...f, exempt_tax_ids: e.target.checked ? f.exempt_tax_ids.filter((x) => x !== t.id) : [...f.exempt_tax_ids, t.id] })} />
                      {t.name}{f.exempt_tax_ids.includes(t.id) && <span className="text-xs text-amber-700 dark:text-amber-300">exempt</span>}
                    </label>
                  ))}
                </div>
              )}
            </div>
            <div className="grid grid-cols-2 gap-3">
              <FormField label="Payment terms (days)">
                <Input type="number" min={0} max={365} value={f.payment_terms_days} onChange={(e) => setF({ ...f, payment_terms_days: e.target.value })} />
              </FormField>
              <FormField label="Notes">{input('notes')}</FormField>
            </div>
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
