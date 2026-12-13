import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDateTime, formatPKR } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import type { ReturnRequestRow, VoidRequestRow } from '@/types/sales';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { FilterSelect } from '@/components/ReportFilters';
import { Pager } from '@/components/Pager';
import { confirmDialog, promptDialog } from '@/components/ConfirmHost';
import { cn } from '@/lib/utils';

const VARIANT = { pending: 'outline', approved: 'destructive', rejected: 'secondary', cancelled: 'secondary' } as const;
const STATUSES = [{ value: 'pending', label: 'Waiting' }, { value: 'approved', label: 'Approved' }, { value: 'rejected', label: 'Rejected' }];

/** Void and return requests: staff ask, managers approve (stock goes back; the bill is voided or the items refunded) or reject. */
export function VoidsPage() {
  const [params, setParams] = useSearchParams();
  const tab = params.get('tab') === 'returns' ? 'returns' : 'voids';
  const { hasPermission } = useAuth();
  const approver = hasPermission('sales:void-approve') || hasPermission('sales:return-approve');
  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Void & return requests" description={approver ? 'Approve to cancel a bill or refund returned items — stock goes back' : 'Your requests to cancel a bill or take items back'} />
      <div className="flex w-fit rounded-lg border p-0.5 text-sm">
        {(['voids', 'returns'] as const).map((t) => (
          <button key={t} type="button" onClick={() => setParams(t === 'voids' ? {} : { tab: t }, { replace: true })}
            className={cn('rounded-md px-4 py-1.5', tab === t ? 'bg-accent text-accent-foreground' : 'text-muted-foreground')}>
            {t === 'voids' ? 'Voids' : 'Returns'}
          </button>
        ))}
      </div>
      {tab === 'voids' ? <Voids /> : <Returns />}
    </div>
  );
}

function Voids() {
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
    const note = await promptDialog(action === 'approve' ? `Void ${v.sale.number} (${formatPKR(v.sale.total)})? Stock goes back.\n\nNote (optional):` : `Reject the void of ${v.sale.number}?\n\nNote (optional):`);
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
    <>
      <FilterSelect label="Statuses" value={status} onChange={(v) => { setStatus(v); setPage(1); }} options={STATUSES} className="w-44" />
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
    </>
  );
}

function Returns() {
  const { hasPermission, branch, user } = useAuth();
  const canApprove = hasPermission('sales:return-approve');
  const [data, setData] = useState<Paginated<ReturnRequestRow> | null>(null);
  // Approvers start on what waits for them; staff on all their requests (to see which were approved).
  const [status, setStatus] = useState(canApprove ? 'pending' : '');
  const [page, setPage] = useState(1);

  const load = useCallback(async () => {
    try { setData((await api.get<Paginated<ReturnRequestRow>>('/return-requests', { params: { status: status || undefined, page } })).data); } catch (err) { showErrorToast(err, 'Failed to load'); }
  }, [status, page]);
  useEffect(() => { load(); }, [load, branch?.id]);

  const act = async (r: ReturnRequestRow, action: 'approve' | 'reject' | 'cancel') => {
    let body: { note: string | null } | undefined;
    if (action === 'cancel') {
      if (!await confirmDialog(`Withdraw the return request on ${r.sale.number}?`)) return;
    } else {
      const note = await promptDialog(action === 'approve'
        ? `Approve the return on ${r.sale.number}? Stock goes back and about ${formatPKR(r.amount)} is refunded (${r.refund_label}) by ${r.requested_by}.\n\nNote (optional):`
        : `Reject the return on ${r.sale.number}?\n\nNote (optional):`);
      if (note === null) return;
      body = { note: note.trim() || null };
    }
    try {
      const res = await api.post<ReturnRequestRow>(`/return-requests/${r.id}/${action}`, body ?? {});
      showToast(action === 'approve' ? `${res.data.return?.number}: refund ${formatPKR(res.data.return?.total ?? 0)}` : action === 'reject' ? 'Rejected' : 'Withdrawn', 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Failed');
    }
  };

  return (
    <>
      <FilterSelect label="Statuses" value={status} onChange={(v) => { setStatus(v); setPage(1); }} options={[...STATUSES, { value: 'cancelled', label: 'Withdrawn' }]} className="w-44" />
      {data && data.data.length === 0 ? <EmptyState title={status === 'pending' ? 'Nothing waiting' : 'None'} /> : (
        <ul className="space-y-2">
          {data?.data.map((r) => (
            <li key={r.id} className="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card p-3 text-sm">
              <div className="min-w-0">
                <div className="font-medium">
                  {r.sale.number} · refund {r.return ? formatPKR(r.return.total) : `about ${formatPKR(r.amount)}`} ({r.refund_label}) <StatusBadge status={r.status === 'cancelled' ? 'withdrawn' : r.status} variant={VARIANT[r.status]} />
                  {r.return && <span className="ml-1 font-mono text-xs text-muted-foreground">{r.return.number}</span>}
                </div>
                <div>{r.items.map((i) => `${i.quantity} ${i.unit ?? ''} ${i.product ?? ''}`.trim()).join(' · ')}</div>
                <div className="text-muted-foreground">“{r.reason}” — {r.requested_by}, {formatDateTime(r.created_at)} · sold by {r.sale.cashier} {formatDateTime(r.sale.created_at)}</div>
                {r.reviewed_by && <div className="text-xs text-muted-foreground">{r.status} by {r.reviewed_by}{r.review_note && `: ${r.review_note}`}</div>}
                {r.status === 'approved' && r.refund_method === 'cash' && r.requested_by === user?.name && <div className="text-xs font-medium text-emerald-700">Approved — give the customer {formatPKR(r.return?.total ?? r.amount)} cash.</div>}
              </div>
              {r.status === 'pending' && (
                <div className="flex gap-2">
                  {canApprove ? (
                    <>
                      <Button size="sm" variant="outline" onClick={() => act(r, 'reject')}>Reject</Button>
                      <Button size="sm" variant="destructive" onClick={() => act(r, 'approve')}>Approve return</Button>
                    </>
                  ) : <Button size="sm" variant="outline" onClick={() => act(r, 'cancel')}>Withdraw</Button>}
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
      {data && <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
    </>
  );
}
