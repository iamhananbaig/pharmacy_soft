import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDateTime, formatPKR } from '@/lib/format';
import type { DiscountRequest } from '@/types/sales';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { FilterSelect } from '@/components/ReportFilters';
import { promptDialog } from '@/components/ConfirmHost';
import { cn } from '@/lib/utils';

const VARIANT = { pending: 'outline', approved: 'default', rejected: 'destructive', used: 'secondary', cancelled: 'secondary' } as const;
const LABEL = { pending: 'Waiting', approved: 'Approved', rejected: 'Turned down', used: 'Sold', cancelled: 'Withdrawn' } as const;

/**
 * Discounts over the branch limit, asked from the till. Managers approve or turn them down
 * (the till sees the answer within seconds); cashiers see their own requests.
 */
export function DiscountApprovalsPage() {
  const { hasPermission, branch } = useAuth();
  const canApprove = hasPermission('sales:discount-override');
  const [rows, setRows] = useState<DiscountRequest[] | null>(null);
  const [status, setStatus] = useState('pending');

  const load = useCallback(async () => {
    try { setRows((await api.get<DiscountRequest[]>('/discount-requests', { params: { status: status || undefined } })).data); } catch (err) { showErrorToast(err, 'Failed to load'); }
  }, [status]);
  useEffect(() => {
    load();
    const t = setInterval(load, 10000);
    return () => clearInterval(t);
  }, [load, branch?.id]);

  const review = async (r: DiscountRequest, action: 'approve' | 'reject') => {
    const note = await promptDialog(action === 'approve'
      ? `Approve ${formatPKR(r.discount)} off (${r.discount_percent}%) for ${r.requested_by}?\n\nNote (optional):`
      : `Turn down the discount for ${r.requested_by}?\n\nReason (optional):`, { minLength: 0 });
    if (note === null) return;
    try {
      await api.post(`/discount-requests/${r.id}/${action}`, { note: note.trim() || null });
      showToast(action === 'approve' ? 'Approved — the till can sell it now' : 'Turned down', 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Failed');
      load();
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Discount approvals" description={canApprove ? 'Discounts over the branch limit, waiting for you' : 'Discounts you asked a manager to approve'} />
      <FilterSelect label="Statuses" value={status} onChange={setStatus} className="w-44"
        options={(Object.keys(LABEL) as (keyof typeof LABEL)[]).map((k) => ({ value: k, label: LABEL[k] }))} />
      {rows && rows.length === 0 ? <EmptyState title={status === 'pending' ? 'Nothing waiting' : 'None in the last week'} /> : (
        <ul className="space-y-3">
          {rows?.map((r) => (
            <li key={r.id} className="space-y-2 rounded-xl border bg-card p-3 text-sm">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <div className="font-medium">
                    {formatPKR(r.discount)} off a {formatPKR(r.gross)} bill <span className="text-muted-foreground">({r.discount_percent}%, limit {r.limit_percent}%)</span>{' '}
                    <StatusBadge status={LABEL[r.status]} variant={VARIANT[r.status]} />
                  </div>
                  <div className="text-muted-foreground">
                    {r.requested_by} · {formatDateTime(r.created_at)}{r.customer && ` · for ${r.customer}`}{r.sale && ` · sold as ${r.sale.number}`}
                  </div>
                  {r.bill_discount && <div className="mt-1">Bill discount: <b>{r.bill_discount.type === 'percent' ? `${r.bill_discount.value}%` : formatPKR(r.bill_discount.value)}</b> (spread over the items)</div>}
                  {r.note && <div className="mt-1">“{r.note}”</div>}
                  {r.reviewed_by && <div className="text-xs text-muted-foreground">{LABEL[r.status] === 'Waiting' ? '' : `${r.status === 'rejected' ? 'Turned down' : 'Approved'} by ${r.reviewed_by}`}{r.review_note && `: ${r.review_note}`}</div>}
                </div>
                {canApprove && r.status === 'pending' && (
                  <div className="flex gap-2">
                    <Button size="sm" variant="outline" onClick={() => review(r, 'reject')}>Turn down</Button>
                    <Button size="sm" className="bg-accent text-accent-foreground hover:bg-accent/90" onClick={() => review(r, 'approve')}>Approve</Button>
                  </div>
                )}
              </div>
              <table className="w-full text-xs">
                <thead className="text-muted-foreground"><tr><th className="py-1 text-left font-normal">Item</th><th className="text-right font-normal">Qty</th><th className="text-right font-normal">Rate</th><th className="text-right font-normal">Disc %</th><th className="text-right font-normal">Bill share</th><th className="text-right font-normal">Amount</th></tr></thead>
                <tbody>
                  {r.lines.map((l, i) => (
                    <tr key={i} className={cn('border-t', l.over_limit && 'bg-amber-500/10 font-medium')}>
                      <td className="py-1">{l.name}</td>
                      <td className="text-right">{l.quantity} {l.unit}</td>
                      <td className="text-right tabular-nums money">{formatPKR(l.unit_price)}</td>
                      <td className="text-right">{l.discount_percent || '—'}</td>
                      <td className="text-right tabular-nums money">{l.bill_discount ? formatPKR(l.bill_discount) : '—'}</td>
                      <td className="text-right tabular-nums money">{formatPKR(l.total)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
