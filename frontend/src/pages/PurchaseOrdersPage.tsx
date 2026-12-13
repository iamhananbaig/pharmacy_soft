import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { PO_STATUS, type PurchaseOrderSummary } from '@/types/purchasing';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { PoBadge } from '@/components/purchasing/PoBadge';
import { TableSkeleton } from '@/components/TableSkeleton';
import { Pager } from '@/components/Pager';
import { FilterSelect } from '@/components/ReportFilters';
import { SupplierSelect } from '@/components/purchasing/SupplierSelect';
import { ListChecks, Plus } from '@phosphor-icons/react';

/** Purchase orders of this branch. Most start from the short list; "New order" starts an empty one. */
export function PurchaseOrdersPage() {
  const { hasPermission, branch } = useAuth();
  const canOrder = hasPermission('purchases:order');
  const navigate = useNavigate();
  const [data, setData] = useState<Paginated<PurchaseOrderSummary> | null>(null);
  const [status, setStatus] = useState('open');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState(false);
  const [supplierId, setSupplierId] = useState('');

  const load = useCallback(async () => {
    try {
      setData((await api.get<Paginated<PurchaseOrderSummary>>('/purchase-orders', { params: { page, status: status || undefined, search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load purchase orders');
    }
  }, [page, status, search]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load, branch?.id]);
  useEffect(() => { setPage(1); }, [status, search]);

  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      const r = await api.post<{ id: number }>('/purchase-orders', { supplier_id: Number(supplierId), items: [] });
      navigate(`/purchase-orders/${r.data.id}`);
    } catch (err) {
      showErrorToast(err, 'Failed to create the order');
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Purchase orders" description="What this branch has ordered from suppliers, and what has arrived"
        action={canOrder && (
          <div className="flex gap-2">
            <Button variant="outline" onClick={() => navigate('/reorder')}><ListChecks className="size-4 sm:mr-1" /><span className="hidden sm:inline">Short list</span></Button>
            <Button onClick={() => { setSupplierId(''); setCreating(true); }} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">New order</span></Button>
          </div>
        )} />
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="PO number…" /></div>
        <FilterSelect label="Statuses" value={status} onChange={setStatus}
          options={[{ value: 'open', label: 'Open (not fully received)' }, ...Object.entries(PO_STATUS).map(([value, s]) => ({ value, label: s.label }))]} />
      </div>

      {!data ? <TableSkeleton columns={6} /> : data.data.length === 0 ? <EmptyState title="No purchase orders" description={canOrder ? 'Build orders from the short list, or start a new one' : undefined} /> : (
        <>
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow><TableHead>Order</TableHead><TableHead>Supplier</TableHead><TableHead>Lines</TableHead><TableHead className="text-right">Value</TableHead><TableHead>Expected</TableHead><TableHead>Status</TableHead></TableRow>
              </TableHeader>
              <TableBody>
                {data.data.map((o) => (
                  <TableRow key={o.id} className="cursor-pointer" onClick={() => navigate(`/purchase-orders/${o.id}`)}>
                    <TableCell className="font-mono text-xs">{o.number}<div className="text-muted-foreground">{formatDate(o.created_at)}</div></TableCell>
                    <TableCell>{o.supplier.name}</TableCell>
                    <TableCell>{o.items}{o.received_lines > 0 && <span className="text-xs text-muted-foreground"> ({o.received_lines} received)</span>}</TableCell>
                    <TableCell className="text-right tabular-nums money">{o.total ? formatPKR(o.total) : '—'}</TableCell>
                    <TableCell className="text-sm">{o.expected_date ? formatDate(o.expected_date) : '—'}</TableCell>
                    <TableCell><PoBadge status={o.status} /></TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </>
      )}

      <Dialog open={creating} onOpenChange={setCreating}>
        <DialogContent>
          <DialogHeader><DialogTitle>New purchase order</DialogTitle><DialogDescription>Add the items on the next screen.</DialogDescription></DialogHeader>
          <form onSubmit={create} className="space-y-3">
            <FormField label="Supplier" required><SupplierSelect value={supplierId} onChange={setSupplierId} required /></FormField>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setCreating(false)}>Cancel</Button>
              <Button type="submit" disabled={!supplierId} className="bg-accent hover:bg-accent/90 text-accent-foreground">Create</Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
