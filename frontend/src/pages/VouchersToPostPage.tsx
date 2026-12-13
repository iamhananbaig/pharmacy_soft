import { Fragment, useCallback, useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Checkbox } from '@/components/ui/checkbox';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { BranchSelect } from '@/components/accounts/AccountsBits';
import { cn } from '@/lib/utils';
import { CaretRight, CheckCircle, Notebook } from '@phosphor-icons/react';

/** A voucher waiting for the accountant (GET /accounts/held-vouchers). */
interface Held {
  key: string;
  type: string;
  label: string;
  number: string;
  date: string;
  /** null: a whole-business day voucher (its lines carry their branches). */
  branch_id: number | null;
  memo: string;
  total: number;
  lines: { account_id: number; account: string; branch_id?: number | null; debit: number; credit: number }[];
  /** Vouchers that must be posted first (a reversal's own document; the Sales day of voided / returned bills). */
  after: string[];
  document: { type: string; id: number };
}

/** Where the document behind a voucher is opened. */
const docLink = (h: Held) => {
  switch (h.document.type) {
    case 'Grn': return `/grns/${h.document.id}`;
    case 'PurchaseReturn': return '/purchase-returns';
    case 'StockAdjustment': return '/adjustments';
    case 'Day': return '/sales';
    default: return '/opening-stock';
  }
};

/**
 * Goods received, purchase returns, stock adjustments and opening stock change the stock at once;
 * their vouchers wait here until the accountant posts them, dated the document's own date.
 */
export function VouchersToPostPage() {
  const { user, hasPermission } = useAuth();
  const canPost = hasPermission('accounts:post');
  const [branchId, setBranchId] = useState<number | null>(null);
  const [rows, setRows] = useState<Held[] | null>(null);
  const [picked, setPicked] = useState<Set<string>>(new Set());
  const [open, setOpen] = useState<Set<string>>(new Set());
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    try {
      const r = await api.get<Held[]>('/accounts/held-vouchers', { params: { branch_id: branchId ?? undefined } });
      setRows(r.data);
      setPicked((p) => new Set([...p].filter((k) => r.data.some((h) => h.key === k))));
    } catch (err) {
      showErrorToast(err, 'Failed to load the vouchers');
    }
  }, [branchId]);
  useEffect(() => { void load(); }, [load]);

  const branchName = (id: number | null) => (id === null ? 'All branches' : user?.branches.find((b) => b.id === id)?.name ?? `#${id}`);
  const total = useMemo(() => (rows ?? []).filter((h) => picked.has(h.key)).reduce((s, h) => s + h.total, 0), [rows, picked]);

  /** Ticking a reversal ticks its document too; unticking a document unticks its reversal. */
  const toggle = (h: Held) => setPicked((p) => {
    const next = new Set(p);
    if (next.has(h.key)) {
      next.delete(h.key);
      // Whatever must follow it comes off too (and what follows those).
      const drop = (key: string) => (rows ?? []).filter((r) => r.after.includes(key) && next.has(r.key)).forEach((r) => { next.delete(r.key); drop(r.key); });
      drop(h.key);
    } else {
      const add = (x: Held) => { next.add(x.key); x.after.forEach((k) => { const f = (rows ?? []).find((r) => r.key === k); if (f && !next.has(k)) add(f); }); };
      add(h);
    }
    return next;
  });
  const allPicked = !!rows?.length && rows.every((h) => picked.has(h.key));
  const toggleAll = () => setPicked(allPicked ? new Set() : new Set((rows ?? []).map((h) => h.key)));
  const toggleOpen = (key: string) => setOpen((o) => { const n = new Set(o); if (n.has(key)) n.delete(key); else n.add(key); return n; });

  const post = async (keys: string[]) => {
    setBusy(true);
    try {
      const r = await api.post<{ vouchers: { number: string }[] }>('/accounts/held-vouchers/post', { keys, note: note.trim() || null });
      const n = r.data.vouchers.length;
      showToast(n ? `Posted ${n} voucher${n === 1 ? '' : 's'}: ${r.data.vouchers.map((v) => v.number).join(', ')}` : 'Nothing to post', 'success');
      setNote('');
      setPicked(new Set());
    } catch (err) {
      showErrorToast(err, 'Could not post');
    } finally {
      setBusy(false);
      void load();
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Vouchers to post"
        description="Each day’s sales, voids and refunds (one voucher each for the whole business, lines by branch), goods received, purchase returns, stock adjustments and opening stock — check each voucher and post it into the books. It is dated the document’s own date." />

      <div className="flex flex-wrap items-center gap-2">
        <BranchSelect value={branchId} onChange={setBranchId} className="w-48" />
        {rows && rows.length > 0 && <span className="text-sm text-muted-foreground">{rows.length} waiting · <span className="money">{formatPKR(rows.reduce((s, h) => s + h.total, 0))}</span></span>}
      </div>

      {rows === null ? <TableSkeleton columns={6} /> : rows.length === 0 ? (
        <EmptyState icon={<CheckCircle className="size-10 text-emerald-600" weight="duotone" />} title="Nothing waiting" description="Every day’s sales, goods-received note, return and stock change is in the books." />
      ) : (
        <>
          <Table>
            <TableHeader><TableRow>
              {canPost && <TableHead className="w-10"><Checkbox checked={allPicked} onCheckedChange={toggleAll} aria-label="Pick all" /></TableHead>}
              <TableHead className="w-8" />
              <TableHead>Date</TableHead><TableHead>Document</TableHead><TableHead>Narration</TableHead><TableHead>Branch</TableHead><TableHead className="text-right">Amount</TableHead>
            </TableRow></TableHeader>
            <TableBody>
              {rows.map((h) => {
                const shown = open.has(h.key);
                return (
                  <Fragment key={h.key}>
                    <TableRow data-state={picked.has(h.key) ? 'selected' : undefined}>
                      {canPost && <TableCell><Checkbox checked={picked.has(h.key)} onCheckedChange={() => toggle(h)} aria-label={`Pick ${h.number}`} /></TableCell>}
                      <TableCell>
                        <button type="button" className="flex size-6 items-center justify-center rounded hover:bg-muted" onClick={() => toggleOpen(h.key)} aria-expanded={shown} aria-label="Show the voucher">
                          <CaretRight className={cn('size-3.5 transition-transform', shown && 'rotate-90')} />
                        </button>
                      </TableCell>
                      <TableCell className="whitespace-nowrap">{formatDate(h.date)}</TableCell>
                      <TableCell className="whitespace-nowrap">
                        <div className="text-xs text-muted-foreground">{h.label}</div>
                        <Link to={docLink(h)} className="hover:underline">{h.number}</Link>
                      </TableCell>
                      <TableCell className="max-w-96">
                        <div className="truncate">{h.memo}</div>
                        {h.after.length > 0 && <div className="text-xs text-amber-700 dark:text-amber-300">Posts after {h.after.map((k) => rows.find((r) => r.key === k)?.number ?? k).join(', ')}</div>}
                      </TableCell>
                      <TableCell>{branchName(h.branch_id)}</TableCell>
                      <TableCell className="money text-right tabular-nums">{formatPKR(h.total)}</TableCell>
                    </TableRow>
                    {shown && (
                      <TableRow className="hover:bg-transparent">
                        <TableCell colSpan={canPost ? 7 : 6} className="bg-muted/30">
                          <div className="ml-14 max-w-xl rounded-lg border bg-card">
                            <div className="grid grid-cols-[1fr_7rem_7rem] gap-2 border-b px-3 py-1.5 text-xs text-muted-foreground"><span>Account</span><span className="text-right">Debit</span><span className="text-right">Credit</span></div>
                            {h.lines.map((l, i) => (
                              <div key={i} className="grid grid-cols-[1fr_7rem_7rem] gap-2 px-3 py-1.5 text-sm">
                                <span className={cn(l.credit > 0 && 'pl-4')}>{l.account}{h.branch_id === null && l.branch_id ? <span className="text-xs text-muted-foreground"> · {branchName(l.branch_id)}</span> : null}</span>
                                <span className="text-right tabular-nums">{l.debit ? formatPKR(l.debit) : ''}</span>
                                <span className="text-right tabular-nums">{l.credit ? formatPKR(l.credit) : ''}</span>
                              </div>
                            ))}
                            <div className="grid grid-cols-[1fr_7rem_7rem] gap-2 border-t px-3 py-1.5 text-sm font-medium"><span>Total</span><span className="text-right tabular-nums">{formatPKR(h.total)}</span><span className="text-right tabular-nums">{formatPKR(h.total)}</span></div>
                          </div>
                        </TableCell>
                      </TableRow>
                    )}
                  </Fragment>
                );
              })}
            </TableBody>
          </Table>

          {canPost && (
            <div className="sticky bottom-0 flex flex-wrap items-center gap-2 rounded-xl border bg-card p-3 shadow-sm">
              <span className="text-sm">{picked.size ? <>{picked.size} picked · <span className="money font-medium">{formatPKR(total)}</span></> : 'Tick the vouchers to post, or open one with ▸ to check it.'}</span>
              <Input className="ml-auto h-9 w-64" placeholder="Note on the vouchers (optional)" value={note} onChange={(e) => setNote(e.target.value)} maxLength={120} />
              <Button disabled={busy || picked.size === 0} onClick={() => void post([...picked])}><Notebook className="mr-1 size-4" />{busy ? 'Posting…' : `Post ${picked.size || ''}`.trim()}</Button>
            </div>
          )}
        </>
      )}
    </div>
  );
}
