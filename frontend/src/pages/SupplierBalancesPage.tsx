import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import type { SupplierBalance } from '@/types/purchasing';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { cn } from '@/lib/utils';

/** What this branch owes each supplier (party balances). Click a supplier for its ledger and payments. */
export function SupplierBalancesPage() {
  const { branch } = useAuth();
  const navigate = useNavigate();
  const [data, setData] = useState<{ items: SupplierBalance[]; total: number; overdue: number } | null>(null);
  const [search, setSearch] = useState('');
  const [onlyDue, setOnlyDue] = useState(true);

  const load = useCallback(async () => {
    try {
      setData((await api.get('/supplier-balances', { params: { search: search.trim() || undefined, only_due: onlyDue ? 1 : undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load balances');
    }
  }, [search, onlyDue]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load, branch?.id]);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Supplier balances" description={`What ${branch?.name ?? 'this branch'} owes its suppliers`} />
      {data && (
        <div className="grid grid-cols-2 gap-3 sm:max-w-md">
          <div className="rounded-xl border bg-card p-3"><div className="text-sm text-muted-foreground">Total owed</div><div className="text-2xl font-semibold">{formatPKR(data.total)}</div></div>
          <div className="rounded-xl border bg-card p-3"><div className="text-sm text-muted-foreground">Due now</div><div className={cn('text-2xl font-semibold', data.overdue > 0 && 'text-destructive')}>{formatPKR(data.overdue)}</div></div>
        </div>
      )}
      <div className="flex flex-wrap items-center gap-3">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="Supplier…" /></div>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={onlyDue} onChange={(e) => setOnlyDue(e.target.checked)} />Only with a balance</label>
      </div>
      {!data ? <TableSkeleton columns={5} /> : data.items.length === 0 ? <EmptyState title={onlyDue ? 'Nothing owed' : 'No suppliers'} /> : (
        <div className="overflow-x-auto">
          <Table>
            <TableHeader><TableRow><TableHead>Supplier</TableHead><TableHead>Terms</TableHead><TableHead>Last delivery</TableHead><TableHead>Last payment</TableHead><TableHead className="text-right">Due now</TableHead><TableHead className="text-right">Balance</TableHead></TableRow></TableHeader>
            <TableBody>
              {data.items.map((s) => (
                <TableRow key={s.id} className={cn('cursor-pointer', !s.is_active && 'opacity-60')} onClick={() => navigate(`/supplier-balances/${s.id}`)}>
                  <TableCell><div className="font-medium">{s.name}</div>{s.phone && <div className="text-xs text-muted-foreground">{s.phone}</div>}</TableCell>
                  <TableCell className="text-sm">{s.payment_terms_days ? `${s.payment_terms_days} days` : 'Cash'}</TableCell>
                  <TableCell className="text-sm">{s.last_grn_at ? formatDate(s.last_grn_at) : '—'}</TableCell>
                  <TableCell className="text-sm">{s.last_payment_at ? formatDate(s.last_payment_at) : '—'}</TableCell>
                  <TableCell className={cn('text-right tabular-nums', s.overdue > 0 && 'text-destructive')}>{s.overdue ? formatPKR(s.overdue) : '—'}</TableCell>
                  <TableCell className={cn('text-right tabular-nums font-medium', s.balance < 0 && 'text-emerald-600')}>{formatPKR(s.balance)}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}
      <p className="text-xs text-muted-foreground">Due now = bills older than the supplier’s payment terms that payments haven’t covered yet (oldest paid first). A negative balance is credit with the supplier.</p>
    </div>
  );
}
