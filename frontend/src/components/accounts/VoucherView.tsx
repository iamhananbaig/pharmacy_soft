import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatDateTime, formatPKR } from '@/lib/format';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { promptDialog } from '@/components/ConfirmHost';
import type { JournalEntry } from '@/types/accounts';

interface Docs {
  kind: 'sales' | 'voids' | 'returns' | null;
  rows: { id: number; number: string; sale_number?: string | null; time: string; customer?: string | null; method?: string; methods?: { method: string; amount: number }[]; total: number }[];
  total: number;
}
import { ArrowUUpLeft, Printer } from '@phosphor-icons/react';
import { printVoucher } from '@/lib/voucherPrint';

/** One voucher with its lines; manual ones can be reversed. */
export function VoucherView({ id, onClose, onChanged, onOpen }: { id: number | null; onClose: () => void; onChanged?: () => void; onOpen?: (id: number) => void }) {
  const { hasPermission, user } = useAuth();
  const [entry, setEntry] = useState<JournalEntry | null>(null);
  const [docs, setDocs] = useState<Docs | null>(null);
  useEffect(() => {
    setEntry(null);
    setDocs(null);
    if (id) api.get<Docs>(`/journal/${id}/documents`).then((r) => setDocs(r.data.kind ? r.data : null)).catch(() => {});
    if (id) api.get<JournalEntry>(`/journal/${id}`).then((r) => setEntry(r.data)).catch((err) => { showErrorToast(err, 'Failed to load the voucher'); onClose(); });
  }, [id]); // eslint-disable-line react-hooks/exhaustive-deps

  const branchName = (bid: number) => user?.branches.find((b) => b.id === bid)?.name ?? `#${bid}`;
  const canReverse = entry && hasPermission('accounts:post') && entry.is_manual && !entry.reversed_by;

  const reverse = async () => {
    if (!entry) return;
    const reason = (await promptDialog(`Reverse ${entry.number}? An opposite entry is posted today; this one stays on record.\n\nReason:`, { minLength: 3 }))?.trim();
    if (!reason) return;
    try {
      const r = await api.post<JournalEntry>(`/journal/${entry.id}/reverse`, { reason });
      showToast(`Reversed by ${r.data.number}`, 'success');
      onChanged?.();
      onOpen?.(r.data.id);
    } catch (err) {
      showErrorToast(err, 'Could not reverse');
    }
  };

  return (
    <Dialog open={id !== null} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle className="flex flex-wrap items-center gap-2">
            {entry ? <>{entry.type_label} <span className="font-mono text-sm font-normal">{entry.number}</span>{entry.reversed_by && <Badge variant="outline">Reversed</Badge>}</> : 'Voucher'}
          </DialogTitle>
          <DialogDescription>{entry ? `${formatDate(entry.entry_date)} · ${entry.branch?.name ?? ''}` : 'Loading…'}</DialogDescription>
        </DialogHeader>
        {entry && (
          <div className="space-y-3 text-sm">
            <div>{entry.memo}</div>
            {(entry.payee || entry.reference || entry.drawer_user) && (
              <div className="text-muted-foreground">
                {entry.payee && <>Paid to / from: {entry.payee} · </>}{entry.reference && <>Ref: {entry.reference} · </>}{entry.drawer_user && <>From {entry.drawer_user.name}’s drawer</>}
              </div>
            )}
            <div className="overflow-x-auto rounded-lg border">
              <Table>
                <TableHeader><TableRow><TableHead>Account</TableHead><TableHead>Branch</TableHead><TableHead className="text-right">Debit</TableHead><TableHead className="text-right">Credit</TableHead></TableRow></TableHeader>
                <TableBody>
                  {entry.lines?.map((l) => (
                    <TableRow key={l.id}>
                      <TableCell><Link to={`/accounts/${l.account.id}`} className="hover:underline">{l.account.code} {l.account.name}</Link>{l.memo && <div className="text-xs text-muted-foreground">{l.memo}</div>}</TableCell>
                      <TableCell className="text-xs">{branchName(l.branch_id)}</TableCell>
                      <TableCell className="text-right tabular-nums money">{l.debit ? formatPKR(l.debit) : ''}</TableCell>
                      <TableCell className="text-right tabular-nums money">{l.credit ? formatPKR(l.credit) : ''}</TableCell>
                    </TableRow>
                  ))}
                  <TableRow className="font-medium"><TableCell colSpan={2}>Total</TableCell><TableCell className="text-right tabular-nums money">{formatPKR(entry.total)}</TableCell><TableCell className="text-right tabular-nums money">{formatPKR(entry.total)}</TableCell></TableRow>
                </TableBody>
              </Table>
            </div>
            {docs && (
              <details className="rounded-lg border" open={docs.rows.length <= 15}>
                <summary className="cursor-pointer px-3 py-2 text-sm font-medium">
                  {docs.kind === 'returns' ? 'Returns' : docs.kind === 'voids' ? 'Voided bills' : 'Bills'} in this voucher ({docs.rows.length}) · {formatPKR(docs.total)}
                </summary>
                <div className="max-h-72 overflow-y-auto border-t">
                  <Table>
                    <TableBody>
                      {docs.rows.map((d) => (
                        <TableRow key={d.id}>
                          <TableCell className="whitespace-nowrap"><Link to={`/sales?search=${encodeURIComponent(d.sale_number ?? d.number)}`} className="font-mono text-xs hover:underline">{d.number}</Link>
                            {d.sale_number && <span className="text-xs text-muted-foreground"> on {d.sale_number}</span>}</TableCell>
                          <TableCell className="text-xs text-muted-foreground">{new Date(d.time).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })}{d.customer && ` · ${d.customer}`}</TableCell>
                          <TableCell className="text-xs">{d.methods ? d.methods.map((m) => m.method).join(' + ') : d.method}</TableCell>
                          <TableCell className="text-right tabular-nums money">{formatPKR(d.total)}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              </details>
            )}
            <div className="text-xs text-muted-foreground">
              Posted {formatDateTime(entry.created_at)}{entry.created_by && ` by ${entry.created_by}`}
              {entry.reversal_of && <> · reverses <button className="underline" onClick={() => onOpen?.(entry.reversal_of!.id)}>{entry.reversal_of.number}</button></>}
              {entry.reversed_by && <> · reversed by <button className="underline" onClick={() => onOpen?.(entry.reversed_by!.id)}>{entry.reversed_by.number}</button></>}
              {!entry.is_manual && entry.type !== 'reversal' && (docs ? ' · posted automatically for the day — a bill voided or returned later goes into that day’s Voids / Refunds voucher' : ' · posted automatically — undo it from its document')}
            </div>
          </div>
        )}
        <DialogFooter>
          {canReverse && <Button variant="outline" onClick={reverse} className="mr-auto"><ArrowUUpLeft className="size-4 mr-1" />Reverse</Button>}
          {entry && <Button variant="outline" onClick={() => printVoucher(entry, { shop: user?.shop_name?.trim() || 'Pharmacy', branchName, printedBy: user?.name }) || showToast('Allow pop-ups to print', 'error')}><Printer className="size-4 mr-1" />Print</Button>}
          <Button variant="outline" onClick={onClose}>Close</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
