import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import type { Paginated } from '@/types/auth';
import type { Lookup } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { Pager } from '@/components/Pager';
import { Check, PencilSimple, Plus, X } from '@phosphor-icons/react';

const KINDS = [
  { key: 'generics', label: 'Generics', one: 'generic', hint: 'Salt / formula, e.g. Paracetamol — lets staff find alternatives' },
  { key: 'manufacturers', label: 'Manufacturers', one: 'manufacturer', hint: 'Pharma companies, e.g. GSK' },
  { key: 'categories', label: 'Categories', one: 'category', hint: 'Your own grouping, e.g. Antibiotics, Baby care' },
] as const;
type Kind = (typeof KINDS)[number]['key'];

/** Generics, manufacturers and categories: short name lists, edited inline. */
export function CatalogSetupPage() {
  const { hasPermission } = useAuth();
  const canEdit = hasPermission('products:edit');
  const [kind, setKind] = useState<Kind>('generics');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Paginated<Lookup> | null>(null);
  const [loading, setLoading] = useState(true);
  const [newName, setNewName] = useState('');
  const [editing, setEditing] = useState<{ id: number; name: string } | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setData((await api.get<Paginated<Lookup>>(`/${kind}`, { params: { status: 'all', page, per_page: 100, search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load');
    } finally {
      setLoading(false);
    }
  }, [kind, page, search]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load]);
  useEffect(() => { setPage(1); setEditing(null); }, [kind, search]);

  const add = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      await api.post(`/${kind}`, { name: newName.trim() });
      setNewName('');
      showToast('Added', 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Failed to add');
    }
  };

  const update = async (id: number, body: { name?: string; is_active?: boolean }) => {
    try {
      await api.put(`/${kind}/${id}`, body);
      setEditing(null);
      load();
    } catch (err) {
      showErrorToast(err, 'Failed to save');
    }
  };

  const current = KINDS.find((k) => k.key === kind)!;
  const rows = data?.data ?? [];

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Catalogue setup" description="Lists used when entering products. Deactivate entries you no longer use." />
      <Tabs value={kind} onValueChange={(v) => setKind(v as Kind)}>
        <TabsList>{KINDS.map((k) => <TabsTrigger key={k.key} value={k.key}>{k.label}</TabsTrigger>)}</TabsList>
      </Tabs>
      <p className="text-sm text-muted-foreground -mt-2">{current.hint}</p>
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} /></div>
        {canEdit && (
          <form onSubmit={add} className="flex gap-2">
            <Input value={newName} onChange={(e) => setNewName(e.target.value)} placeholder={`New ${current.one}`} minLength={2} required className="w-56" />
            <Button type="submit" className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4" /></Button>
          </form>
        )}
      </div>

      {loading && !data ? <TableSkeleton columns={3} /> : rows.length === 0 ? <EmptyState title="Nothing here yet" /> : (
        <ul className="divide-y rounded-xl border bg-card">
          {rows.map((r) => (
            <li key={r.id} className={`flex items-center gap-2 px-3 py-2 ${r.is_active ? '' : 'opacity-60'}`}>
              {editing?.id === r.id ? (
                <form className="flex flex-1 gap-1" onSubmit={(e) => { e.preventDefault(); update(r.id, { name: editing.name.trim() }); }}>
                  <Input value={editing.name} onChange={(e) => setEditing({ ...editing, name: e.target.value })} autoFocus minLength={2} required />
                  <Button type="submit" variant="ghost" size="sm" aria-label="Save"><Check className="size-4" /></Button>
                  <Button type="button" variant="ghost" size="sm" onClick={() => setEditing(null)} aria-label="Cancel"><X className="size-4" /></Button>
                </form>
              ) : (
                <>
                  <span className="flex-1 text-sm">{r.name}</span>
                  <span className="text-xs text-muted-foreground">{r.products_count} product{r.products_count === 1 ? '' : 's'}</span>
                  {canEdit && (
                    <>
                      <Button variant="ghost" size="sm" onClick={() => setEditing({ id: r.id, name: r.name })} aria-label="Rename"><PencilSimple className="size-4" /></Button>
                      <Button variant="outline" size="sm" onClick={() => update(r.id, { is_active: !r.is_active })}>{r.is_active ? 'Deactivate' : 'Activate'}</Button>
                    </>
                  )}
                </>
              )}
            </li>
          ))}
        </ul>
      )}
      {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
    </div>
  );
}
