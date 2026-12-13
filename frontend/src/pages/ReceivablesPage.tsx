import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { showErrorToast } from '@/lib/toast';
import { formatPKR } from '@/lib/format';
import type { Ageing, Customer } from '@/types/sales';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { cn } from '@/lib/utils';

type Row = Customer & Ageing;
const COLS: [keyof Ageing, string][] = [['current', '0–30'], ['d31_60', '31–60'], ['d61_90', '61–90'], ['d90_plus', '90+'], ['overdue', 'Overdue'], ['balance', 'Balance']];

/** Who owes what, by age (payments settle the oldest bills first). */
export function ReceivablesPage() {
  const navigate = useNavigate();
  const [data, setData] = useState<{ items: Row[]; totals: Ageing } | null>(null);
  const [search, setSearch] = useState('');
  const load = useCallback(async () => {
    try { setData((await api.get('/customer-receivables', { params: { search: search.trim() || undefined } })).data); } catch (err) { showErrorToast(err, 'Failed to load'); }
  }, [search]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load]);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Receivables" description="What credit and corporate customers owe, by age" />
      <div className="max-w-sm"><SearchInput value={search} onChange={setSearch} placeholder="Customer…" /></div>
      {!data ? <TableSkeleton columns={7} /> : data.items.length === 0 ? <EmptyState title="Nobody owes anything" /> : (
        <div className="overflow-x-auto">
          <Table>
            <TableHeader><TableRow><TableHead>Customer</TableHead>{COLS.map(([k, l]) => <TableHead key={k} className="text-right">{l}</TableHead>)}</TableRow></TableHeader>
            <TableBody>
              {data.items.map((c) => (
                <TableRow key={c.id} className="cursor-pointer" onClick={() => navigate(`/customers/${c.id}`)}>
                  <TableCell><div className="font-medium">{c.name}</div><div className="text-xs text-muted-foreground">{c.code} · {c.payment_terms_days} days{c.phone && ` · ${c.phone}`}</div></TableCell>
                  {COLS.map(([k]) => <TableCell key={k} className={cn('text-right tabular-nums', k === 'overdue' && c.overdue > 0 && 'text-destructive', k === 'balance' && 'font-medium')}>{c[k] ? formatPKR(c[k]) : '—'}</TableCell>)}
                </TableRow>
              ))}
              <TableRow className="font-semibold"><TableCell>Total</TableCell>{COLS.map(([k]) => <TableCell key={k} className="text-right tabular-nums money">{formatPKR(data.totals[k])}</TableCell>)}</TableRow>
            </TableBody>
          </Table>
        </div>
      )}
    </div>
  );
}
