import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDateTime, formatPKR } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import type { VoidRequestRow } from '@/types/sales';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { FilterSelect } from '@/components/ReportFilters';
import { Pager } from '@/components/Pager';
import { promptDialog } from '@/components/ConfirmHost';

const VARIANT = { pending: 'outline', approved: 'destructive', rejected: 'secondary' } as const;

/** Void requests: cashiers ask, managers approve (stock goes back, the bill is marked void) or reject. */
export function VoidsPage() {
  const { hasPermission, branch } = useAuth();
  const canApprove = hasPermission('sales:void-approve');
  const [data, setData] = useState<Paginated<VoidRequestRow> | null>(null);
  const [status, setStatus] = useState('pending');
  const [page, setPage] = useState(1);

  const load = useCallback(async () => {
    try { setData((await api.get<Paginated<VoidRequestRow>>('/void-requests', { params: { status: status || undefined, page } })).data); } catch (err) { showErrorToast(err, 'Failed to load'); }
  }, [status, page]);
  useEffect(() => { load(); }, [load, branch?.id]);

  const review = async (v: VoidRequestRow, action: 'approve' | 'reject') => {
    const note = await promptDialog(action === 'approve' ? `Void ${v.sale.number} (${formatPKR(v.sale.total)})? Stock goes back. Note (optional):` : `Reject the void of ${v.sale.number}? Note (optional):`);
    if (note === null) return;
    try {
      await api.post(`/void-requests/${v.id}/${action}`, { note: note.trim() || null });
      showToast(action === 'approve' ? 'Voided' : 'Rejected', 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Failed');
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Void requests" description={canApprove ? 'Approve to cancel the bill and put its stock back' : 'Your requests to cancel a bill'} />
      <FilterSelect label="Statuses" value={status} onChange={(v) => { setStatus(v); setPage(1); }} options={[{ value: 'pending', label: 'Waiting' }, { value: 'approved', label: 'Approved' }, { value: 'rejected', label: 'Rejected' }]} className="w-44" />
      {data && data.data.length === 0 ? <EmptyState title={status === 'pending' ? 'Nothing waiting' : 'None'} /> : (
        <ul className="space-y-2">
          {data?.data.map((v) => (
            <li key={v.id} className="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card p-3 text-sm">
              <div>
                <div className="font-medium">{v.sale.number} · {formatPKR(v.sale.total)} <StatusBadge status={v.status} variant={VARIANT[v.status]} /></div>
                <div className="text-muted-foreground">“{v.reason}” — {v.requested_by}, {formatDateTime(v.created_at)} · sold by {v.sale.cashier} {formatDateTime(v.sale.created_at)}</div>
                {v.reviewed_by && <div className="text-xs text-muted-foreground">{v.status} by {v.reviewed_by}{v.review_note && `: ${v.review_note}`}</div>}
              </div>
              {canApprove && v.status === 'pending' && (
                <div className="flex gap-2">
                  <Button size="sm" variant="outline" onClick={() => review(v, 'reject')}>Reject</Button>
                  <Button size="sm" variant="destructive" onClick={() => review(v, 'approve')}>Approve void</Button>
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
      {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
    </div>
  );
}
