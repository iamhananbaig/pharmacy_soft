import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import type { PriceList } from '@/types/catalog';
import type { Customer, CustomerDetail } from '@/types/sales';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { TableSkeleton } from '@/components/TableSkeleton';
import { Pager } from '@/components/Pager';
import { FilterSelect } from '@/components/ReportFilters';
import { cn } from '@/lib/utils';
import { Plus, AddressBook, Scales, HandCoins, Warning } from '@phosphor-icons/react';
import { StatTiles } from '@/components/StatTiles';
import { useNavigate } from 'react-router';

/** Credit (udhaar) and corporate accounts — one account usable at every branch. */
export function CustomersPage() {
  const { hasPermission } = useAuth();
  const canManage = hasPermission('customers:manage');
  const navigate = useNavigate();
  const [data, setData] = useState<Paginated<Customer> | null>(null);
  const [search, setSearch] = useState('');
  const [type, setType] = useState('');
  const [onlyDue, setOnlyDue] = useState(false);
  const [summary, setSummary] = useState<{ customers: number; due: number; balance: number; overdue: number } | null>(null);
  useEffect(() => {
    Promise.all([
      api.get<Paginated<Customer>>('/customers', { params: { per_page: 1 } }).then((r) => r.data.total),
      api.get<{ items: unknown[]; totals: { balance: number; overdue: number } }>('/customer-receivables').then((r) => r.data).catch(() => null),
    ]).then(([customers, rec]) => setSummary({ customers, due: rec?.items.length ?? 0, balance: rec?.totals.balance ?? 0, overdue: rec?.totals.overdue ?? 0 }))
      .catch(() => setSummary(null));
  }, []);
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<CustomerDetail | 'new' | null>(null);

  const load = useCallback(async () => {
    try {
      setData((await api.get<Paginated<Customer>>('/customers', { params: { page, per_page: 50, search: search.trim() || undefined, type: type || undefined, only_due: onlyDue ? 1 : undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load customers');
    }
  }, [page, search, type, onlyDue]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load]);
  useEffect(() => { setPage(1); }, [search, type, onlyDue]);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Customers" description="Credit and corporate accounts: limits, terms, corporate rates and what they owe"
        action={canManage && <Button onClick={() => setEditing('new')} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">Add customer</span></Button>} />
      {summary && (
        <StatTiles tiles={[
          { key: 'all', icon: AddressBook, label: 'Customers', value: String(summary.customers), sub: 'active accounts' },
          { key: 'due', icon: Scales, tone: 'warn', quiet: !summary.due, label: 'With a balance', value: String(summary.due), sub: 'show only these',
            onClick: () => setOnlyDue(!onlyDue), active: onlyDue },
          { key: 'owed', icon: HandCoins, tone: 'good', quiet: !summary.balance, label: 'Owed to you', value: formatPKR(summary.balance), sub: 'see receivables',
            onClick: () => navigate('/receivables') },
          { key: 'over', icon: Warning, tone: 'bad', quiet: !summary.overdue, label: 'Overdue', value: formatPKR(summary.overdue), sub: 'past their credit terms',
            onClick: () => navigate('/receivables') },
        ]} />
      )}
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="Name, code, phone or CNIC…" /></div>
        <FilterSelect label="Types" value={type} onChange={setType} options={[{ value: 'credit', label: 'Credit' }, { value: 'corporate', label: 'Corporate' }]} />
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={onlyDue} onChange={(e) => setOnlyDue(e.target.checked)} />Only with a balance</label>
      </div>
      {!data ? <TableSkeleton columns={6} /> : data.data.length === 0 ? <EmptyState title="No customers" description={canManage ? 'Add credit and corporate customers here' : undefined}
        action={canManage && !search && <Button onClick={() => setEditing('new')} className="bg-accent text-accent-foreground hover:bg-accent/90">Add customer</Button>} /> : (
        <>
          <div className="overflow-x-auto">
            <Table>
              <TableHeader><TableRow><TableHead>Customer</TableHead><TableHead>Type</TableHead><TableHead>Terms</TableHead><TableHead className="text-right">Limit</TableHead><TableHead className="text-right">Overdue</TableHead><TableHead className="text-right">Balance</TableHead></TableRow></TableHeader>
              <TableBody>
                {data.data.map((c) => (
                  <TableRow key={c.id} className={cn('cursor-pointer', !c.is_active && 'opacity-60')} onClick={() => navigate(`/customers/${c.id}`)}>
                    <TableCell><div className="font-medium">{c.name} {c.is_on_hold && <StatusBadge status="On hold" variant="destructive" />}</div><div className="text-xs text-muted-foreground">{c.code}{c.phone && ` · ${c.phone}`}</div></TableCell>
                    <TableCell className="text-sm capitalize">{c.type}</TableCell>
                    <TableCell className="text-sm">{c.payment_terms_days} days</TableCell>
                    <TableCell className="text-right tabular-nums money">{c.credit_limit !== null ? formatPKR(c.credit_limit) : 'None'}</TableCell>
                    <TableCell className={cn('text-right tabular-nums', (c.overdue ?? 0) > 0 && 'text-destructive')}>{c.overdue ? formatPKR(c.overdue) : '—'}</TableCell>
                    <TableCell className="text-right font-medium tabular-nums money">{formatPKR(c.balance ?? 0)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </>
      )}
      <CustomerDialog editing={editing} onClose={() => setEditing(null)} onSaved={(c) => { setEditing(null); navigate(`/customers/${c.id}`); }} />
    </div>
  );
}

/** Add or edit a customer's account settings. */
export function CustomerDialog({ editing, onClose, onSaved }: { editing: CustomerDetail | 'new' | null; onClose: () => void; onSaved: (c: CustomerDetail) => void }) {
  const [lists, setLists] = useState<PriceList[]>([]);
  const [f, setF] = useState({ type: 'credit', name: '', phone: '', cnic: '', ntn: '', address: '', limit: '', terms: '30', list: '', hold: false, notes: '', active: true });
  const [busy, setBusy] = useState(false);
  useEffect(() => { api.get<PriceList[]>('/price-lists').then((r) => setLists(r.data.filter((l) => !l.is_main && l.is_active))).catch(() => setLists([])); }, []);
  useEffect(() => {
    if (editing === null) return;
    const c = editing === 'new' ? null : editing;
    setF({
      type: c?.type ?? 'credit', name: c?.name ?? '', phone: c?.phone ?? '', cnic: c?.cnic ?? '', ntn: c?.ntn ?? '', address: c?.address ?? '',
      limit: c?.credit_limit != null ? String(c.credit_limit / 100) : '', terms: String(c?.payment_terms_days ?? 30), list: c?.price_list_id ? String(c.price_list_id) : '',
      hold: c?.is_on_hold ?? false, notes: c?.notes ?? '', active: c?.is_active ?? true,
    });
  }, [editing]);

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    const body = {
      type: f.type, name: f.name.trim(), phone: f.phone.trim() || null, cnic: f.cnic.trim() || null, ntn: f.ntn.trim() || null, address: f.address.trim() || null,
      credit_limit: f.limit === '' ? null : toPaisa(f.limit), payment_terms_days: Number(f.terms) || 0, price_list_id: f.list ? Number(f.list) : null,
      is_on_hold: f.hold, notes: f.notes.trim() || null, is_active: f.active,
    };
    try {
      const r = editing === 'new' ? await api.post<CustomerDetail>('/customers', body) : await api.put<CustomerDetail>(`/customers/${(editing as CustomerDetail).id}`, body);
      showToast(editing === 'new' ? `Added ${r.data.name} (${r.data.code})` : 'Saved', 'success');
      onSaved(r.data);
    } catch (err) {
      showErrorToast(err, 'Failed to save');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={editing !== null} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-xl">
        <DialogHeader><DialogTitle>{editing === 'new' ? 'Add customer' : 'Edit customer'}</DialogTitle><DialogDescription>Leave the limit empty for no limit. Corporate rates come from the price list chosen here.</DialogDescription></DialogHeader>
        <form onSubmit={save} className="space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Type"><NativeSelect className="w-full" value={f.type} onChange={(e) => setF({ ...f, type: e.target.value })}><NativeSelectOption value="credit">Credit (person)</NativeSelectOption><NativeSelectOption value="corporate">Corporate</NativeSelectOption></NativeSelect></FormField>
            <FormField label="Name" required><Input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} required minLength={2} maxLength={150} autoFocus /></FormField>
            <FormField label="Phone"><Input value={f.phone} onChange={(e) => setF({ ...f, phone: e.target.value })} maxLength={30} /></FormField>
            <FormField label={f.type === 'corporate' ? 'NTN' : 'CNIC'}>{f.type === 'corporate'
              ? <Input value={f.ntn} onChange={(e) => setF({ ...f, ntn: e.target.value })} maxLength={30} />
              : <Input value={f.cnic} onChange={(e) => setF({ ...f, cnic: e.target.value })} maxLength={20} placeholder="35202-1234567-1" />}</FormField>
            <FormField label="Credit limit (Rs)"><Input type="number" min={0} step="0.01" value={f.limit} onChange={(e) => setF({ ...f, limit: e.target.value })} placeholder="No limit" /></FormField>
            <FormField label="Payment terms (days)"><Input type="number" min={0} max={365} value={f.terms} onChange={(e) => setF({ ...f, terms: e.target.value })} /></FormField>
          </div>
          <FormField label="Rates">
            <NativeSelect className="w-full" value={f.list} onChange={(e) => setF({ ...f, list: e.target.value })}>
              <NativeSelectOption value="">Normal prices</NativeSelectOption>
              {lists.map((l) => <NativeSelectOption key={l.id} value={String(l.id)}>{l.name}{l.discount_percent ? ` (−${l.discount_percent}%)` : ''}</NativeSelectOption>)}
            </NativeSelect>
          </FormField>
          <FormField label="Address"><Input value={f.address} onChange={(e) => setF({ ...f, address: e.target.value })} maxLength={255} /></FormField>
          <FormField label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} maxLength={500} /></FormField>
          <div className="flex gap-4 text-sm">
            <label className="flex items-center gap-2"><input type="checkbox" className="size-4" checked={f.hold} onChange={(e) => setF({ ...f, hold: e.target.checked })} />On hold (no more credit)</label>
            {editing !== 'new' && <label className="flex items-center gap-2"><input type="checkbox" className="size-4" checked={f.active} onChange={(e) => setF({ ...f, active: e.target.checked })} />Active</label>}
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={busy} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
