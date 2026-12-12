import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDateTime, formatPKR, formatTime, toPaisa } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { cn } from '@/lib/utils';

interface Figures {
  sales_count: number; gross_amount: number; voided_count: number; voided_amount: number;
  cash_sales: number; refunds: number; receipts: number; payouts: number; credit_amount: number; non_cash_amount: number;
  non_cash: { method: string; label: string; amount: number }[]; expected_cash: number; pending_voids: number;
}
interface Shift {
  id: number; shift: number; from: string | null; to: string; expected_cash: number; opening_float: number; counted_cash: number; variance: number;
  note: string | null; closed_by: string | null; closed_at: string; live_expected_cash: number; changed_since_close: boolean;
}
/** Whole-day figures, the shifts counted so far and what is still open since the last one (null: all counted). */
interface Drawer extends Figures { user_id: number; name: string; shifts: Shift[]; open: Figures | null; open_from: string | null }
interface Day { date: string; cashiers: Drawer[]; totals: Record<string, number> }

const today = () => new Date().toLocaleDateString('en-CA');
const signed = (n: number) => (n === 0 ? 'Balanced' : n < 0 ? `Short ${formatPKR(-n)}` : `Over ${formatPKR(n)}`);

/** Count each cashier's drawer per shift against cash sales − cash refunds + cash received on accounts − cash paid out. */
export function CashClosingPage() {
  const { branch } = useAuth();
  const [date, setDate] = useState(today());
  const [day, setDay] = useState<Day | null>(null);
  const [closing, setClosing] = useState<Drawer | null>(null);

  const load = useCallback(async () => {
    try { setDay((await api.get<Day>('/cash-closing', { params: { date } })).data); } catch (err) { showErrorToast(err, 'Failed to load'); }
  }, [date]);
  useEffect(() => { load(); }, [load, branch?.id]);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Cash closing" description={`Drawers at ${branch?.name ?? 'this branch'} — close a drawer at the end of each shift`} />
      <div className="flex flex-wrap items-center gap-3">
        <Input type="date" value={date} max={today()} onChange={(e) => setDate(e.target.value)} className="w-44" />
        {day && (
          <span className="text-sm text-muted-foreground">
            {day.totals.closed_count} of {day.totals.cashier_count} drawers counted · cash expected {formatPKR(day.totals.expected_cash)}
            {day.totals.closed_count < day.totals.cashier_count && ` · ${formatPKR(day.totals.open_cash)} not counted yet`}
          </span>
        )}
      </div>
      {day && day.cashiers.length === 0 ? <EmptyState title="No sales that day" /> : (
        <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
          {day?.cashiers.map((d) => (
            <div key={d.user_id} className="space-y-1 rounded-xl border bg-card p-4 text-sm">
              <div className="flex items-center justify-between">
                <span className="font-semibold">{d.name}</span>
                {d.open ? <StatusBadge status={d.shifts.length ? `Shift ${d.shifts.length + 1} open` : 'Open'} variant="outline" /> : <StatusBadge status="Closed" />}
              </div>
              {d.shifts.map((s) => <ShiftRow key={s.id} s={s} />)}
              {d.open ? (
                <>
                  {d.shifts.length > 0 && <div className="pt-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">Since {formatTime(d.open_from!)}</div>}
                  <Breakdown f={d.open} />
                  {d.open.pending_voids > 0 && <p className="text-xs text-destructive">{d.open.pending_voids} void request(s) waiting — settle them before closing.</p>}
                  <Button className="mt-2 w-full" disabled={d.open.pending_voids > 0} onClick={() => setClosing(d)}>
                    {d.shifts.length ? `Count & close shift ${d.shifts.length + 1}` : 'Count & close'}
                  </Button>
                </>
              ) : (
                <>
                  {d.shifts.length > 1 && <div className="pt-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">Whole day</div>}
                  <Breakdown f={d} />
                </>
              )}
            </div>
          ))}
        </div>
      )}
      <CloseDialog drawer={closing} date={date} onClose={() => setClosing(null)} onDone={() => { setClosing(null); load(); }} />
    </div>
  );
}

/** What went through the drawer (in a shift or the whole day), down to the cash expected. */
function Breakdown({ f }: { f: Figures }) {
  return (
    <>
      <R l={`Bills (${f.sales_count})`} r={formatPKR(f.gross_amount - f.voided_amount)} />
      {f.voided_count > 0 && <R l={`Voided (${f.voided_count})`} r={`${formatPKR(-(f.voided_amount))}`} muted />}
      {f.non_cash.map((m) => <R key={m.method} l={`${m.label} (not in drawer)`} r={formatPKR(m.amount)} muted />)}
      {f.credit_amount > 0 && <R l="On account (not in drawer)" r={formatPKR(f.credit_amount)} muted />}
      <R l="Cash sales" r={formatPKR(f.cash_sales)} />
      {f.refunds > 0 && <R l="Cash refunds" r={`${formatPKR(-(f.refunds))}`} />}
      {f.receipts > 0 && <R l="Cash received on accounts" r={`+ ${formatPKR(f.receipts)}`} />}
      {f.payouts !== 0 && <R l="Paid out of the drawer (suppliers, expenses)" r={formatPKR(-f.payouts)} />}
      <div className="border-t pt-1"><R l={<b>Cash expected</b>} r={<b>{formatPKR(f.expected_cash)}</b>} /></div>
    </>
  );
}

/** A counted shift: until when, what was expected and counted, and the difference. */
function ShiftRow({ s }: { s: Shift }) {
  return (
    <div className="space-y-0.5 rounded-lg bg-muted/50 px-2.5 py-1.5">
      <R l={<b>Shift {s.shift} · {s.from ? `${formatTime(s.from)} – ` : 'until '}{formatTime(s.to)}</b>}
        r={<b className={cn(s.variance < 0 && 'text-destructive', s.variance > 0 && 'text-amber-600')}>{signed(s.variance)}</b>} />
      <R l="Expected / counted" r={`${formatPKR(s.expected_cash)} / ${formatPKR(s.counted_cash - s.opening_float)}`} muted />
      {s.opening_float > 0 && <R l="Opening float" r={formatPKR(s.opening_float)} muted />}
      <p className="text-xs text-muted-foreground">Closed by {s.closed_by} {formatDateTime(s.closed_at)}{s.note && ` · ${s.note}`}</p>
      {s.changed_since_close && <p className="text-xs text-amber-600">Changed after closing (now {formatPKR(s.live_expected_cash)}): a payment in this shift was voided.</p>}
    </div>
  );
}

function R({ l, r, muted }: { l: React.ReactNode; r: React.ReactNode; muted?: boolean }) {
  return <div className={cn('flex justify-between gap-2', muted && 'text-muted-foreground')}><span>{l}</span><span className="tabular-nums">{r}</span></div>;
}

function CloseDialog({ drawer, date, onClose, onDone }: { drawer: Drawer | null; date: string; onClose: () => void; onDone: () => void }) {
  const [counted, setCounted] = useState('');
  const [float, setFloat] = useState('');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (drawer) { setCounted(''); setFloat(''); setNote(''); } }, [drawer]);
  const variance = counted === '' || !drawer ? null : toPaisa(counted) - (float ? toPaisa(float) : 0) - (drawer.open?.expected_cash ?? 0);

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!drawer) return;
    setBusy(true);
    try {
      await api.post('/cash-closing', { date, user_id: drawer.user_id, counted_cash: toPaisa(counted), opening_float: float ? toPaisa(float) : 0, note: note.trim() || null });
      showToast(drawer.shifts.length ? `Shift ${drawer.shifts.length + 1} closed` : 'Drawer closed', 'success');
      onDone();
    } catch (err) {
      showErrorToast(err, 'Failed to close');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={drawer !== null} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader><DialogTitle>Close {drawer?.name}’s drawer{drawer?.shifts.length ? ` — shift ${drawer.shifts.length + 1}` : ''}</DialogTitle><DialogDescription>Cash expected{drawer?.open_from ? ` since ${formatTime(drawer.open_from)}` : ''}: {drawer && formatPKR(drawer.open?.expected_cash ?? 0)} (plus any opening float). Count what is in the drawer now. Final once saved.</DialogDescription></DialogHeader>
        <form onSubmit={save} className="space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Counted cash (Rs)" required><Input type="number" min={0} step="0.01" value={counted} onChange={(e) => setCounted(e.target.value)} required autoFocus /></FormField>
            <FormField label="Opening float (Rs)"><Input type="number" min={0} step="0.01" value={float} onChange={(e) => setFloat(e.target.value)} /></FormField>
          </div>
          <FormField label="Note"><Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} /></FormField>
          {variance !== null && <p className={cn('text-sm font-medium', variance < 0 && 'text-destructive', variance > 0 && 'text-amber-600')}>{signed(variance)}</p>}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={busy || counted === ''} className="bg-accent hover:bg-accent/90 text-accent-foreground">Close drawer</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
