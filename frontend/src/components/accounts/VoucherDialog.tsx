import { useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatPKR, toPaisa } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FormField } from '@/components/FormField';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { AccountPicker, BranchSelect } from '@/components/accounts/AccountsBits';
import { cn } from '@/lib/utils';
import { isMoney, MANUAL_LABEL, todayISO, type Account, type JournalEntry, type ManualType } from '@/types/accounts';
import { Plus, Trash } from '@phosphor-icons/react';
import { DateInput } from '@/components/DateInput';

interface Line { account_id: number | null; debit: string; credit: string; memo: string }
/** Expense accounts the app fills from stock and sales — not for expenses typed by hand. */
const COST_OF_SALES = ['cogs', 'stock_loss', 'expired_stock', 'purchase_return_diff'];

const blank = (): Line => ({ account_id: null, debit: '', credit: '', memo: '' });

interface OpeningRef {
  stock_value: number; receivables: number; payables: number;
  cash_account: Account;
  accounts: Record<'receivables' | 'payables' | 'inventory' | 'opening_balances', Account>;
}

const DESCRIPTION: Record<ManualType, string> = {
  expense: 'Money paid out: an expense (rent, salaries, bills…), or paying off an amount booked as owed (Salaries payable, Rent payable…).',
  transfer: 'Money moved between cash, bank and wallet accounts — e.g. the day’s cash deposited in the bank.',
  capital: 'Money the owner puts into the business.',
  drawings: 'Money the owner takes out of the business for personal use.',
  journal: 'Any other entry: debits must equal credits.',
  opening: 'What each account held on the day the books start. Type the figures from your last balance sheet or count.',
};

/** New expense / transfer / owner capital or drawings / journal voucher / opening entry. Amounts typed in rupees, sent in paisa. */
export function VoucherDialog({ type, accounts, startDate, onClose, onSaved }: {
  type: ManualType | null; accounts: Account[]; startDate?: string; onClose: () => void; onSaved: (e: JournalEntry) => void;
}) {
  const { branch: activeBranch } = useAuth();
  const [branchId, setBranchId] = useState<number | null>(null);
  const [date, setDate] = useState(todayISO());
  const [memo, setMemo] = useState('');
  const [payee, setPayee] = useState('');
  const [reference, setReference] = useState('');
  const [amount, setAmount] = useState('');
  const [accountId, setAccountId] = useState<number | null>(null);
  const [otherId, setOtherId] = useState<number | null>(null);
  const [lines, setLines] = useState<Line[]>([blank(), blank()]);
  const [ref, setRef] = useState<OpeningRef | null>(null);
  const [drawerId, setDrawerId] = useState<number | null>(null);
  const [drawers, setDrawers] = useState<{ id: number; name: string }[]>([]);
  const [busy, setBusy] = useState(false);

  const cashOf = (id: number | null) => accounts.find((a) => a.kind === 'cash' && a.branch?.id === id)?.id ?? null;

  useEffect(() => {
    if (!type) return;
    const b = activeBranch?.id ?? null;
    // The opening entry is dated the day the books start.
    setBranchId(b); setDate(type === 'opening' && startDate ? startDate : todayISO()); setMemo(''); setPayee(''); setReference(''); setAmount('');
    setAccountId(type === 'capital' || type === 'drawings' ? cashOf(b) : null);
    setOtherId(type === 'expense' ? cashOf(b) : null);
    setLines([blank(), blank()]);
    setRef(null);
    setDrawerId(null);
  }, [type]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    if (type !== 'opening' || !branchId) return;
    api.get<OpeningRef>('/accounts/opening-reference', { params: { branch_id: branchId } }).then((r) => setRef(r.data)).catch(() => setRef(null));
  }, [type, branchId]);

  // Cash leaving this branch's cash account can come out of a cashier's drawer (their cash closing counts it).
  const cashOut = type === 'expense' ? otherId : type === 'drawings' || type === 'transfer' ? accountId : null;
  const fromCash = !!cashOut && cashOut === cashOf(branchId);
  useEffect(() => {
    if (!fromCash || !branchId) { setDrawerId(null); return; }
    api.get<{ id: number; name: string }[]>('/accounts/drawers', { params: { branch_id: branchId } }).then((r) => setDrawers(r.data)).catch(() => setDrawers([]));
  }, [fromCash, branchId]);

  if (!type) return null;
  const isLines = type === 'journal' || type === 'opening';
  const dr = lines.reduce((s, l) => s + toPaisa(l.debit || 0), 0);
  const cr = lines.reduce((s, l) => s + toPaisa(l.credit || 0), 0);
  const setLine = (i: number, patch: Partial<Line>) => setLines(lines.map((l, j) => (j === i ? { ...l, ...patch } : l)));

  /** Opening entry: put the app's figure on a line for that account (adds the line if needed). */
  const applyFigure = (account: Account, paisa: number, side: 'debit' | 'credit') => {
    if (!paisa) return;
    const value = String(Math.abs(paisa) / 100);
    const realSide = paisa < 0 ? (side === 'debit' ? 'credit' : 'debit') : side;
    const patch = { account_id: account.id, debit: realSide === 'debit' ? value : '', credit: realSide === 'credit' ? value : '' };
    const i = lines.findIndex((l) => l.account_id === account.id);
    const empty = lines.findIndex((l) => !l.account_id);
    if (i >= 0) setLine(i, patch);
    else if (empty >= 0) setLine(empty, patch);
    else setLines([...lines, { ...blank(), ...patch }]);
  };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!branchId) { showToast('Pick the branch', 'error'); return; }
    setBusy(true);
    try {
      const body: Record<string, unknown> = {
        type, entry_date: date, branch_id: branchId, memo: memo.trim() || null, payee: payee.trim() || null, reference: reference.trim() || null,
      };
      if (isLines) {
        body.lines = lines.filter((l) => l.account_id && (Number(l.debit) || Number(l.credit)))
          .map((l) => ({ account_id: l.account_id, debit: toPaisa(l.debit || 0), credit: toPaisa(l.credit || 0), memo: l.memo.trim() || null }));
      } else {
        body.amount = toPaisa(amount);
        if (type === 'expense') { body.account_id = accountId; body.paid_from_id = otherId; }
        if (type === 'transfer') { body.from_id = accountId; body.to_id = otherId; }
        if (type === 'capital' || type === 'drawings') body.account_id = accountId;
        if (fromCash && drawerId) body.drawer_user_id = drawerId;
      }
      const r = await api.post<JournalEntry>('/journal', body);
      showToast(`${MANUAL_LABEL[type]} ${r.data.number} posted`, 'success');
      onSaved(r.data);
    } catch (err) {
      showErrorToast(err, 'Could not post the entry');
    } finally {
      setBusy(false);
    }
  };

  const money = (a: Account) => isMoney(a);
  const ready = isLines ? dr > 0 && dr === cr : Number(amount) > 0 && !!accountId && (type === 'capital' || type === 'drawings' || !!otherId);

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className={cn('max-h-[92dvh] overflow-y-auto', isLines ? 'sm:max-w-4xl' : 'sm:max-w-xl')}>
        <DialogHeader>
          <DialogTitle>{MANUAL_LABEL[type]}</DialogTitle>
          <DialogDescription>{DESCRIPTION[type]}</DialogDescription>
        </DialogHeader>
        <form onSubmit={save} className="space-y-4">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Date" required><DateInput value={date} max={todayISO()} onChange={(e) => setDate(e.target.value)} required /></FormField>
            <FormField label="Branch" required><BranchSelect className="w-full" value={branchId} allowAll={false} onChange={(id) => {
              setBranchId(id);
              // Follow the branch with its cash account where cash was picked.
              const oldCash = cashOf(branchId);
              if (otherId === oldCash) setOtherId(cashOf(id));
              if (accountId === oldCash) setAccountId(cashOf(id));
            }} /></FormField>
          </div>

          {type === 'expense' && (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <FormField label="Expense or amount owed" required><AccountPicker accounts={accounts} value={accountId} onChange={setAccountId}
                filter={(a) => (a.type === 'expense' && !COST_OF_SALES.includes(a.system_key ?? '')) || (a.type === 'liability' && !a.system_key)} required /></FormField>
              <FormField label="Amount (Rs)" required><Input type="number" min={0.01} step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} required /></FormField>
              <FormField label="Paid from" required><AccountPicker accounts={accounts} value={otherId} onChange={setOtherId} filter={money} required /></FormField>
              <FormField label="Paid to"><Input value={payee} onChange={(e) => setPayee(e.target.value)} maxLength={120} placeholder="e.g. K-Electric, landlord" /></FormField>
            </div>
          )}
          {type === 'transfer' && (
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <FormField label="From" required><AccountPicker accounts={accounts} value={accountId} onChange={setAccountId} filter={money} required /></FormField>
              <FormField label="To" required><AccountPicker accounts={accounts} value={otherId} onChange={setOtherId} filter={(a) => money(a) && a.id !== accountId} required /></FormField>
              <FormField label="Amount (Rs)" required><Input type="number" min={0.01} step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} required /></FormField>
            </div>
          )}
          {(type === 'capital' || type === 'drawings') && (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <FormField label={type === 'capital' ? 'Put into' : 'Taken from'} required><AccountPicker accounts={accounts} value={accountId} onChange={setAccountId} filter={money} required /></FormField>
              <FormField label="Amount (Rs)" required><Input type="number" min={0.01} step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} required /></FormField>
            </div>
          )}

          {fromCash && (
            <FormField label="Out of a cashier’s drawer?">
              <NativeSelect className="w-full" value={drawerId ?? ''} onChange={(e) => setDrawerId(e.target.value ? Number(e.target.value) : null)}>
                <NativeSelectOption value="">No — from the branch cash / safe</NativeSelectOption>
                {drawers.map((d) => <NativeSelectOption key={d.id} value={d.id}>{d.name}’s drawer (counts at their cash closing)</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
          )}

          {type === 'opening' && ref && (
            <div className="rounded-lg border bg-muted/40 p-3 text-sm">
              <div className="mb-1 font-medium">What the app knows for this branch today</div>
              <div className="flex flex-wrap gap-x-6 gap-y-1">
                {([
                  ['Stock at cost', ref.stock_value, ref.accounts.inventory, 'debit'],
                  ['Customers owe', ref.receivables, ref.accounts.receivables, 'debit'],
                  ['Owed to suppliers', ref.payables, ref.accounts.payables, 'credit'],
                ] as const).map(([label, v, acct, side]) => (
                  <span key={label}>{label}: <b>{formatPKR(v)}</b> {v !== 0 && <button type="button" className="text-xs text-primary underline" onClick={() => applyFigure(acct, v, side)}>use</button>}</span>
                ))}
              </div>
              <p className="mt-1 text-xs text-muted-foreground">Add cash, bank balances and anything else, then balance the entry with {ref.accounts.opening_balances.code} {ref.accounts.opening_balances.name}.</p>
            </div>
          )}

          {isLines && (
            <div className="space-y-2">
              <div className="overflow-x-auto">
                <div className="grid min-w-[44rem] grid-cols-[minmax(14rem,2fr)_8rem_8rem_minmax(8rem,1.2fr)_2rem] items-center gap-x-2 gap-y-1.5 text-xs">
                  <span className="text-muted-foreground">Account</span>
                  <span className="text-muted-foreground text-right">Debit (Rs)</span>
                  <span className="text-muted-foreground text-right">Credit (Rs)</span>
                  <span className="text-muted-foreground">Line note</span>
                  <span />
                  {lines.map((l, i) => (
                    <LineRow key={i} l={l} accounts={accounts} opening={type === 'opening'} onChange={(p) => setLine(i, p)}
                      onRemove={lines.length > 2 ? () => setLines(lines.filter((_, j) => j !== i)) : undefined} />
                  ))}
                  <Button type="button" variant="outline" size="sm" className="justify-self-start" onClick={() => setLines([...lines, blank()])}><Plus className="size-3.5 mr-1" />Line</Button>
                  <span className="text-right text-sm font-medium tabular-nums">{formatPKR(dr)}</span>
                  <span className="text-right text-sm font-medium tabular-nums">{formatPKR(cr)}</span>
                  <span className={cn('text-sm', dr === cr ? 'text-emerald-600' : 'text-destructive')}>
                    {dr === cr ? (dr ? 'Balanced' : '') : `Difference ${formatPKR(Math.abs(dr - cr))}`}
                  </span>
                  <span />
                </div>
              </div>
            </div>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-[2fr_1fr] gap-3">
            <FormField label="Narration" required={type === 'journal'}>
              <Input value={memo} onChange={(e) => setMemo(e.target.value)} maxLength={255} required={type === 'journal'}
                placeholder={type === 'journal' ? 'What is this entry for?' : type === 'opening' ? 'Optional — “Opening balances”' : 'Optional — the account name is used'} />
            </FormField>
            <FormField label="Reference"><Input value={reference} onChange={(e) => setReference(e.target.value)} maxLength={60} placeholder="Bill / cheque no." /></FormField>
          </div>

          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={busy || !ready} className="bg-accent hover:bg-accent/90 text-accent-foreground">Post</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

function LineRow({ l, accounts, opening, onChange, onRemove }: {
  l: Line; accounts: Account[]; opening: boolean; onChange: (p: Partial<Line>) => void; onRemove?: () => void;
}) {
  // Inventory, receivables and payables follow the stock and party records: only the opening entry may post to them.
  const control = ['receivables', 'payables', 'inventory'];
  return (
    <>
      <AccountPicker accounts={accounts} value={l.account_id} onChange={(id) => onChange({ account_id: id })} ariaLabel="Account"
        filter={(a) => opening || !control.includes(a.system_key ?? '')} />
      <Input type="number" min={0} step="0.01" value={l.debit} onChange={(e) => onChange({ debit: e.target.value, credit: e.target.value ? '' : l.credit })} className="text-right" aria-label="Debit" />
      <Input type="number" min={0} step="0.01" value={l.credit} onChange={(e) => onChange({ credit: e.target.value, debit: e.target.value ? '' : l.debit })} className="text-right" aria-label="Credit" />
      <Input value={l.memo} onChange={(e) => onChange({ memo: e.target.value })} maxLength={255} aria-label="Line note" />
      {onRemove ? <Button type="button" variant="ghost" size="icon" onClick={onRemove} aria-label="Remove line"><Trash className="size-3.5" /></Button> : <span />}
    </>
  );
}
