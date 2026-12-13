import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { formatPKR } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { DOSAGE_FORMS, capitalise, type Product } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { FilterSelect } from '@/components/ReportFilters';
import { Pager } from '@/components/Pager';
import { Barcode, PencilSimple, Plus } from '@phosphor-icons/react';
import { ProductDialog } from '@/components/ProductDialog';

/** "Tablet ×1 · Strip ×10 · Box ×100" */
const packText = (p: Product) => p.units.filter((u) => u.is_active).map((u) => `${u.name} ×${u.multiplier}`).join(' · ');

/**
 * A pack without its own price sells at the price worked out from a priced pack (as the
 * till does): show that, marked "≈", instead of a dash that reads as "no price".
 */
function derived(units: { multiplier: number; price: number | null }[], u: { multiplier: number }): string {
  const from = units.filter((x) => x.price !== null).sort((a, b) => b.multiplier - a.multiplier)[0];
  return from ? `≈${formatPKR(Math.round((from.price! / from.multiplier) * u.multiplier))}` : '—';
}

export function ProductsPage() {
  const { hasPermission } = useAuth();
  const canEdit = hasPermission('products:edit');
  const navigate = useNavigate();

  const [data, setData] = useState<Paginated<Product> | null>(null);
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [form, setFormFilter] = useState('');
  const [status, setStatus] = useState('active');
  const [page, setPage] = useState(1);

  const [editing, setEditing] = useState<Product | 'new' | null>(null);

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

  const open = (p: Product | 'new') => setEditing(p);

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
        <EmptyState title="No products found" description={search ? 'Try a different search' : 'Add products one by one, or import a distributor list'}
          action={!search && canEdit && (
            <div className="flex gap-2">
              <Button onClick={() => open('new')} className="bg-accent text-accent-foreground hover:bg-accent/90">Add a product</Button>
              {hasPermission('catalog:import') && <Button variant="outline" onClick={() => navigate('/import')}>Import a list</Button>}
            </div>
          )} />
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
                  {p.units.map((u) => <span key={u.id}>{u.name} ×{u.multiplier}: <b>{u.price !== null ? formatPKR(u.price) : derived(p.units, u)}</b></span>)}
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
                      {p.units.map((u) => <div key={u.id}>{u.name}: {u.price !== null ? formatPKR(u.price) : <span className="text-muted-foreground">{derived(p.units, u)}</span>}</div>)}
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

      <ProductDialog editing={editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); load(); }} />
    </div>
  );
}
