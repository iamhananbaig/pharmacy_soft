import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router';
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
import { printClosingSlip } from '@/lib/closingSlip';
import { Printer } from '@phosphor-icons/react';
import { DateInput } from '@/components/DateInput';

interface Figures {
  sales_count: number; gross_amount: number; voided_count: number; voided_amount: number;
  cash_sales: number; refunds: number; receipts: number; payouts: number; credit_amount: number; non_cash_amount: number;
  non_cash: { method: string; label: string; amount: number }[]; card_count: number; card_amount: number; expected_cash: number; pending_voids: number;
}
interface Shift {
  id: number; shift: number; from: string | null; to: string; expected_cash: number; opening_float: number; counted_cash: number; variance: number;
  note: string | null; closed_by: string | null; closed_at: string; live_expected_cash: number; changed_since_close: boolean;
  denominations: Record<string, number> | null; card_count: number; card_amount: number; card_slips: number | null; card_settled: number | null; card_variance: number | null;
}
/** Whole-day figures, the shifts counted so far and what is still open since the last one (null: all counted). */
interface Drawer extends Figures { user_id: number; name: string; shifts: Shift[]; open: Figures | null; open_from: string | null }
interface Day { date: string; cashiers: Drawer[]; totals: Record<string, number> }

const today = () => new Date().toLocaleDateString('en-CA');
/** Notes and coins a drawer is counted in (rupees), as the server takes them. */
const NOTES = [5000, 1000, 500, 100, 50, 20, 10, 5, 2, 1];
const PRINT_KEY = 'cashClosing.printSlip';
const signed = (n: number) => (n === 0 ? 'Balanced' : n < 0 ? `Short ${formatPKR(-n)}` : `Over ${formatPKR(n)}`);

/** Count each cashier's drawer per shift against cash sales − cash refunds + cash received on accounts − cash paid out. */
export function CashClosingPage() {
  const { branch } = useAuth();
  const [params, setParams] = useSearchParams();
  const date = /^\d{4}-\d{2}-\d{2}$/.test(params.get('date') ?? '') ? params.get('date')! : today();
  const setDate = (d: string) => setParams(d && d !== today() ? { date: d } : {}, { replace: true });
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
        <DateInput required value={date} max={today()} onChange={(e) => setDate(e.target.value)} className="w-44" />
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
      {s.card_settled !== null && (
        <>
          <R l={`Card: till / settled${s.card_slips !== null ? ` (${s.card_slips} slip${s.card_slips === 1 ? '' : 's'})` : ''}`} r={`${formatPKR(s.card_amount)} / ${formatPKR(s.card_settled)}`} muted />
          <R l="Card difference" r={<span className={cn((s.card_variance ?? 0) < 0 && 'text-destructive', (s.card_variance ?? 0) > 0 && 'text-amber-600')}>{signed(s.card_variance ?? 0)}</span>} muted />
        </>
      )}
      <div className="flex items-center justify-between gap-2">
        <p className="text-xs text-muted-foreground">Closed by {s.closed_by} {formatDateTime(s.closed_at)}{s.note && ` · ${s.note}`}</p>
        <Button size="sm" variant="ghost" className="h-7 shrink-0 px-2" onClick={() => print(s.id)}><Printer className="size-4" /> Slip</Button>
      </div>
      {s.changed_since_close && <p className="text-xs text-amber-600">Changed after closing (now {formatPKR(s.live_expected_cash)}): a payment in this shift was voided.</p>}
    </div>
  );
}

function R({ l, r, muted }: { l: React.ReactNode; r: React.ReactNode; muted?: boolean }) {
  return <div className={cn('flex justify-between gap-2', muted && 'text-muted-foreground')}><span>{l}</span><span className="tabular-nums">{r}</span></div>;
}

async function print(id: number) {
  try { await printClosingSlip(id); } catch (err) { showErrorToast(err, 'Slip not printed'); }
}

function CloseDialog({ drawer, date, onClose, onDone }: { drawer: Drawer | null; date: string; onClose: () => void; onDone: () => void }) {
  const [byNotes, setByNotes] = useState(true);
  const [notes, setNotes] = useState<Record<number, string>>({});
  const [counted, setCounted] = useState('');
  const [float, setFloat] = useState('');
  const [slips, setSlips] = useState('');
  const [settled, setSettled] = useState('');
  const [note, setNote] = useState('');
  const [printSlip, setPrintSlip] = useState(() => localStorage.getItem(PRINT_KEY) !== '0');
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (drawer) { setNotes({}); setCounted(''); setFloat(''); setSlips(''); setSettled(''); setNote(''); } }, [drawer]);

  const open = drawer?.open;
  const cards = open?.card_count ?? 0;
  const notesTotal = NOTES.reduce((t, n) => t + n * 100 * (Number(notes[n]) || 0), 0);
  const anyNotes = NOTES.some((n) => notes[n] !== undefined && notes[n] !== '');
  const countedPaisa = byNotes ? (anyNotes ? notesTotal : null) : counted === '' ? null : toPaisa(counted);
  const variance = countedPaisa === null || !open ? null : countedPaisa - (float ? toPaisa(float) : 0) - open.expected_cash;
  const cardVariance = settled === '' || !open ? null : toPaisa(settled) - open.card_amount;
  const shiftNo = (drawer?.shifts.length ?? 0) + 1;

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!drawer || countedPaisa === null) return;
    setBusy(true);
    try {
      const r = await api.post<{ id: number }>('/cash-closing', {
        date, user_id: drawer.user_id, opening_float: float ? toPaisa(float) : 0, note: note.trim() || null,
        ...(byNotes ? { denominations: Object.fromEntries(NOTES.filter((n) => Number(notes[n]) > 0).map((n) => [n, Number(notes[n])])) } : { counted_cash: countedPaisa }),
        card_slips: slips === '' ? null : Number(slips), card_settled: settled === '' ? null : toPaisa(settled),
      });
      localStorage.setItem(PRINT_KEY, printSlip ? '1' : '0');
      showToast(shiftNo > 1 ? `Shift ${shiftNo} closed` : 'Drawer closed', 'success');
      onDone();
      if (printSlip) print(r.data.id);
    } catch (err) {
      showErrorToast(err, 'Failed to close');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={drawer !== null} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[92dvh] overflow-y-auto sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>Close {drawer?.name}’s drawer{shiftNo > 1 ? ` — shift ${shiftNo}` : ''}</DialogTitle>
          <DialogDescription>Cash expected{drawer?.open_from ? ` since ${formatTime(drawer.open_from)}` : ''}: {formatPKR(open?.expected_cash ?? 0)} (plus any opening float). Count what is in the drawer now. Final once saved.</DialogDescription>
        </DialogHeader>
        <form onSubmit={save} className="space-y-4">
          <div className="flex items-center justify-between">
            <span className="text-sm font-medium">Cash in the drawer</span>
            <div className="flex rounded-lg border p-0.5 text-xs">
              {[true, false].map((v) => (
                <button key={String(v)} type="button" onClick={() => setByNotes(v)} className={cn('rounded-md px-2.5 py-1', byNotes === v ? 'bg-accent text-accent-foreground' : 'text-muted-foreground')}>
                  {v ? 'Count notes' : 'Total only'}
                </button>
              ))}
            </div>
          </div>
          {byNotes ? (
            <div className="grid grid-cols-2 gap-x-4 gap-y-1.5">
              {NOTES.map((n, i) => (
                <label key={n} className="flex items-center gap-2 text-sm">
                  <span className="w-14 text-right tabular-nums font-medium">{n.toLocaleString('en-US')}</span>
                  <span className="text-muted-foreground">×</span>
                  <Input type="number" inputMode="numeric" min={0} step={1} value={notes[n] ?? ''} autoFocus={i === 0} className="h-8 w-20"
                    onChange={(e) => setNotes((x) => ({ ...x, [n]: e.target.value }))} />
                  <span className="ml-auto tabular-nums text-muted-foreground">{Number(notes[n]) > 0 ? formatPKR(n * 100 * Number(notes[n])) : ''}</span>
                </label>
              ))}
              <div className="col-span-2 flex justify-between border-t pt-1.5 text-sm font-semibold"><span>Counted</span><span className="tabular-nums">{formatPKR(notesTotal)}</span></div>
            </div>
          ) : (
            <FormField label="Counted cash (Rs)" required><Input type="number" min={0} step="0.01" value={counted} onChange={(e) => setCounted(e.target.value)} required autoFocus /></FormField>
          )}
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Opening float in it (Rs)"><Input type="number" min={0} step="0.01" value={float} onChange={(e) => setFloat(e.target.value)} /></FormField>
            <div className="flex items-end pb-2">
              {variance !== null && <p className={cn('text-sm font-semibold', variance < 0 && 'text-destructive', variance > 0 && 'text-amber-600', variance === 0 && 'text-emerald-600')}>Cash: {signed(variance)}</p>}
            </div>
          </div>

          <div className="space-y-2 rounded-lg border p-3">
            <div className="flex items-center justify-between text-sm">
              <span className="font-medium">Card machine</span>
              <span className="text-muted-foreground">Till took {cards} card payment{cards === 1 ? '' : 's'} · {formatPKR(open?.card_amount ?? 0)}</span>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <FormField label="Card slips counted"><Input type="number" inputMode="numeric" min={0} step={1} value={slips} onChange={(e) => setSlips(e.target.value)} required={cards > 0} /></FormField>
              <FormField label="Settlement report total (Rs)"><Input type="number" min={0} step="0.01" value={settled} onChange={(e) => setSettled(e.target.value)} required={cards > 0} /></FormField>
            </div>
            {slips !== '' && Number(slips) !== cards && <p className="text-xs text-amber-600">{slips} slip{Number(slips) === 1 ? '' : 's'} counted, the till has {cards}.</p>}
            {cardVariance !== null && <p className={cn('text-sm font-semibold', cardVariance < 0 && 'text-destructive', cardVariance > 0 && 'text-amber-600', cardVariance === 0 && 'text-emerald-600')}>Card: {signed(cardVariance)}</p>}
            {cards === 0 && <p className="text-xs text-muted-foreground">Leave empty if the card machine wasn’t used.</p>}
          </div>

          <FormField label="Note"><Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} /></FormField>
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={printSlip} onChange={(e) => setPrintSlip(e.target.checked)} className="size-4" /> Print the closing slip</label>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={busy || countedPaisa === null} className="bg-accent hover:bg-accent/90 text-accent-foreground">Close drawer</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
