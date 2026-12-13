import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatPKR } from '@/lib/format';
import { packBreakdown } from '@/lib/qty';
import type { Paginated } from '@/types/auth';
import type { BatchRow } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { ExpiryText } from '@/components/ExpiryText';
import { Pager } from '@/components/Pager';
import { CheckCircle, Barcode, CheckSquareOffset, Trash } from '@phosphor-icons/react';
import { promptDialog } from '@/components/ConfirmHost';

interface ExpiryRow extends BatchRow { rack: string | null; product: { id: number; code: string; name: string; units: { name: string; multiplier: number }[] } }

/** Batches expiring soon or already expired, soonest first; expired / near-expiry stock can be written off. */
export function ExpiryPage() {
  const { hasPermission, branch } = useAuth();
  const canWriteOff = hasPermission('stock:adjust');
  const canCost = hasPermission('stock:view-cost');
  const canCount = hasPermission('stock:adjust');
  const navigate = useNavigate();
  const [within, setWithin] = useState('90');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Paginated<ExpiryRow> | null>(null);
  const [loading, setLoading] = useState(true);
  const [selected, setSelected] = useState<number[]>([]);
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setData((await api.get<Paginated<ExpiryRow>>('/stock/expiry', { params: { within, page, per_page: 100, search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load expiry list');
    } finally {
      setLoading(false);
    }
  }, [within, page, search, branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);
  useEffect(() => { setPage(1); setSelected([]); }, [within, search, branch?.id]);

  const writeOff = async () => {
    const note = await promptDialog(`Write off ${selected.length} batch(es)? Their whole remaining stock is removed.\n\nNote (optional, e.g. "sent for destruction"):`);
    if (note === null) return;
    setBusy(true);
    try {
      const r = await api.post<{ value: number | null }>('/stock/write-offs', { batch_ids: selected, note: note.trim() || null });
      showToast(`Written off${r.data.value !== null ? ` — ${formatPKR(-r.data.value)} at cost` : ''}`, 'success');
      setSelected([]);
      load();
    } catch (err) {
      showErrorToast(err, 'Write-off failed');
    } finally {
      setBusy(false);
    }
  };

  const rows = data?.data ?? [];
  const toggle = (id: number) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Expiry" description="Return near-expiry stock to suppliers while you can; write off what has expired." />
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="Product…" /></div>
        <NativeSelect value={within} onChange={(e) => setWithin(e.target.value)} aria-label="Expiring within">
          {['0', '30', '60', '90', '180', '365'].map((d) => <NativeSelectOption key={d} value={d}>{d === '0' ? 'Expired only' : `Expired + next ${d} days`}</NativeSelectOption>)}
        </NativeSelect>
        {selected.length > 0 && <Button variant="outline" onClick={() => navigate(`/labels?batches=${selected.join(',')}`)}><Barcode className="size-4 mr-1" />Stickers for {selected.length}</Button>}
        {canWriteOff && selected.length > 0 && <Button variant="destructive" onClick={writeOff} disabled={busy}><Trash className="size-4 mr-1" />Write off {selected.length}</Button>}
        {canCount && <Button variant="outline" onClick={() => navigate('/shelf-count')}><CheckSquareOffset className="size-4 mr-1" />Shelf count</Button>}
      </div>

      {loading && !data ? <TableSkeleton columns={5} /> : rows.length === 0 ? <EmptyState icon={<CheckCircle className="size-12 text-emerald-500/60" weight="duotone" />} title="Nothing expiring" description="No stock expires in this window" /> : (
        <>
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead className="w-8" />
                <TableHead>Product</TableHead><TableHead>Location</TableHead><TableHead>Batch</TableHead><TableHead>Expiry</TableHead><TableHead className="text-right">Qty</TableHead>
                {canCost && <TableHead className="text-right">Value</TableHead>}
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((b) => (
                <TableRow key={b.id} className={b.expired ? 'bg-destructive/5' : ''}>
                  <TableCell><input type="checkbox" className="size-4" checked={selected.includes(b.id)} onChange={() => toggle(b.id)} aria-label="Select" /></TableCell>
                  <TableCell><div className="font-medium text-sm">{b.product.name}</div><div className="text-xs text-muted-foreground">{b.product.code}</div></TableCell>
                  <TableCell className="text-sm">{b.rack ?? '—'}</TableCell>
                  <TableCell className="text-sm">{b.batch_no || '—'}</TableCell>
                  <TableCell className="text-sm whitespace-nowrap"><ExpiryText date={b.expiry_date} days={b.days_left} /></TableCell>
                  <TableCell className="text-right text-sm">{packBreakdown(b.qty_on_hand, b.product.units)}</TableCell>
                  {canCost && <TableCell className="text-right text-sm money">{b.value !== null ? formatPKR(b.value) : '—'}</TableCell>}
                </TableRow>
              ))}
            </TableBody>
          </Table>
          {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
        </>
      )}
    </div>
  );
}
