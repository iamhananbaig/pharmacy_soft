import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatPKR } from '@/lib/format';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { SearchInput } from '@/components/SearchInput';
import { TableSkeleton } from '@/components/TableSkeleton';
import { ExportMenu } from '@/components/ExportMenu';
import { BranchSelect, useAccounts } from '@/components/accounts/AccountsBits';
import { cn } from '@/lib/utils';
import { TYPE_LABEL, type Account } from '@/types/accounts';
import { Bank, PencilSimple, Plus } from '@phosphor-icons/react';

const KIND_LABEL: Record<Account['kind'], string> = { general: '', cash: 'Cash', bank: 'Bank', wallet: 'Wallet' };

/** The chart of accounts as a tree with balances (one branch or all). */
export function ChartOfAccountsPage() {
  const { hasPermission } = useAuth();
  const canManage = hasPermission('accounts:manage');
  const [branchId, setBranchId] = useState<number | null>(null);
  const [search, setSearch] = useState('');
  const [showInactive, setShowInactive] = useState(false);
  const [editing, setEditing] = useState<Partial<Account> | null>(null);
  const { accounts, reload } = useAccounts(branchId);

  const depth = useMemo(() => {
    const byId = new Map((accounts ?? []).map((a) => [a.id, a]));
    const d = new Map<number, number>();
    for (const a of accounts ?? []) {
      let n = 0;
      for (let p = a.parent_id; p; p = byId.get(p)?.parent_id ?? null) n++;
      d.set(a.id, n);
    }
    return d;
  }, [accounts]);

  const q = search.trim().toLowerCase();
  const rows = (accounts ?? []).filter((a) => (showInactive || a.is_active) && (!q || `${a.code} ${a.name} ${a.bank_name ?? ''}`.toLowerCase().includes(q)));
  const group = (key: string) => accounts?.find((a) => a.system_key === key);

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Chart of accounts" description="Every account in the books with its balance. Groups add up the accounts inside them."
        action={canManage && (
          <div className="flex gap-2">
            <Button variant="outline" onClick={() => setEditing({ parent_id: group('bank_group')?.id, kind: 'bank' })}><Bank className="size-4 sm:mr-1" /><span className="hidden sm:inline">Bank account</span></Button>
            <Button onClick={() => setEditing({ parent_id: group('expense_group')?.id, kind: 'general' })} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">Account</span></Button>
          </div>
        )} />

      <div className="flex flex-wrap items-center gap-2">
        <div className="min-w-56 flex-1"><SearchInput value={search} onChange={setSearch} placeholder="Code or name…" /></div>
        <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={showInactive} onChange={(e) => setShowInactive(e.target.checked)} />Show inactive</label>
        <ExportMenu disabled={!accounts} build={() => ({
          filename: 'chart-of-accounts', heading: 'Chart of accounts',
          tables: [{ title: 'Accounts', columns: [
            { header: 'Code', value: (a: Account) => a.code, width: 10 },
            { header: 'Account', value: (a: Account) => `${'  '.repeat(depth.get(a.id) ?? 0)}${a.name}`, width: 40 },
            { header: 'Type', value: (a: Account) => TYPE_LABEL[a.type] },
            { header: 'Balance', value: (a: Account) => (a.balance ?? 0) / 100, type: 'money' },
          ], rows }],
        })} />
      </div>

      {!accounts ? <TableSkeleton columns={4} /> : (
        <div className="overflow-x-auto rounded-xl border">
          <Table>
            <TableHeader><TableRow><TableHead className="w-24">Code</TableHead><TableHead>Account</TableHead><TableHead className="text-right">Balance</TableHead>{canManage && <TableHead className="w-12" />}</TableRow></TableHeader>
            <TableBody>
              {rows.map((a) => (
                <TableRow key={a.id} className={cn(!a.is_active && 'opacity-50', a.is_group && 'bg-muted/40')}>
                  <TableCell className="font-mono text-xs">{a.code}</TableCell>
                  <TableCell style={{ paddingLeft: `${0.75 + (depth.get(a.id) ?? 0) * 1.25}rem` }}>
                    <div className="flex flex-wrap items-center gap-2">
                      {a.is_group ? <span className="font-semibold">{a.name}</span> : <Link to={`/accounts/${a.id}`} className="hover:underline">{a.name}</Link>}
                      {KIND_LABEL[a.kind] && <Badge variant="outline">{KIND_LABEL[a.kind]}</Badge>}
                      {a.system_key && !a.is_group && <span className="text-xs text-muted-foreground">auto</span>}
                      {!a.is_active && <Badge variant="outline">Inactive</Badge>}
                    </div>
                    {(a.bank_name || a.account_number || a.description) && (
                      <div className="text-xs text-muted-foreground">{[a.bank_name, a.account_number, a.description].filter(Boolean).join(' · ')}</div>
                    )}
                  </TableCell>
                  <TableCell className={cn('text-right tabular-nums', a.is_group && 'font-semibold', (a.balance ?? 0) < 0 && 'text-destructive')}>{a.balance ? formatPKR(a.balance) : '—'}</TableCell>
                  {canManage && <TableCell><Button variant="ghost" size="icon" onClick={() => setEditing(a)} aria-label={`Edit ${a.name}`}><PencilSimple className="size-4" /></Button></TableCell>}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}
      <p className="text-xs text-muted-foreground">Balances are on each account’s usual side: what you have (assets), owe (liabilities), own (equity), earned (income) or spent (expenses). “auto” accounts are posted to by the app itself.</p>

      {editing && accounts && <AccountDialog initial={editing} accounts={accounts} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); reload(); }} />}
    </div>
  );
}

function AccountDialog({ initial, accounts, onClose, onSaved }: { initial: Partial<Account>; accounts: Account[]; onClose: () => void; onSaved: () => void }) {
  const isNew = !initial.id;
  const [f, setF] = useState({
    code: initial.code ?? '', name: initial.name ?? '', parent_id: initial.parent_id ?? null as number | null,
    is_group: initial.is_group ?? false, kind: initial.kind ?? 'general', bank_name: initial.bank_name ?? '', account_number: initial.account_number ?? '',
    description: initial.description ?? '', is_active: initial.is_active ?? true,
  });
  const [busy, setBusy] = useState(false);
  const parent = accounts.find((a) => a.id === f.parent_id);
  const groups = accounts.filter((a) => a.is_group && a.is_active && a.id !== initial.id && (isNew || a.type === initial.type));
  const fixed = !!initial.system_key || initial.kind === 'cash';

  // Suggest the next free code under the chosen group.
  useEffect(() => {
    if (!isNew || !parent || f.code) return;
    const siblings = accounts.filter((a) => a.parent_id === parent.id).map((a) => Number(a.code)).filter(Number.isFinite);
    const base = Number(parent.code);
    if (Number.isFinite(base)) {
      let next = siblings.length ? Math.max(...siblings) + 1 : base + 1;
      while (accounts.some((a) => a.code === String(next))) next++;
      setF((x) => ({ ...x, code: String(next) }));
    }
  }, [parent?.id]); // eslint-disable-line react-hooks/exhaustive-deps

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const body = {
        code: f.code.trim(), name: f.name.trim(), parent_id: f.parent_id, description: f.description.trim() || null,
        bank_name: f.bank_name.trim() || null, account_number: f.account_number.trim() || null,
        ...(isNew ? { is_group: f.is_group, kind: f.kind } : { is_active: f.is_active }),
      };
      if (isNew) await api.post('/accounts', body); else await api.put(`/accounts/${initial.id}`, body);
      showToast(isNew ? 'Account added' : 'Saved', 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Could not save the account');
    } finally {
      setBusy(false);
    }
  };

  const moneyKind = f.kind === 'bank' || f.kind === 'wallet';
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>{isNew ? (f.kind === 'bank' ? 'Add bank account' : 'Add account') : `Edit ${initial.code} ${initial.name}`}</DialogTitle>
          <DialogDescription>{fixed ? 'The app posts to this account by itself: you can rename it, not move or deactivate it.' : 'Accounts with history are deactivated, never deleted.'}</DialogDescription>
        </DialogHeader>
        <form onSubmit={save} className="space-y-3">
          <FormField label="Inside group" required>
            <NativeSelect className="w-full" value={f.parent_id ?? ''} disabled={fixed || (!isNew && !initial.parent_id)} onChange={(e) => setF({ ...f, parent_id: Number(e.target.value) || null, code: isNew ? '' : f.code })} required>
              <NativeSelectOption value="">Pick a group…</NativeSelectOption>
              {groups.map((g) => <NativeSelectOption key={g.id} value={g.id}>{g.code} {g.name} ({TYPE_LABEL[g.type]})</NativeSelectOption>)}
            </NativeSelect>
          </FormField>
          <div className="grid grid-cols-[8rem_1fr] gap-3">
            <FormField label="Code" required><Input value={f.code} onChange={(e) => setF({ ...f, code: e.target.value })} maxLength={20} required /></FormField>
            <FormField label="Name" required><Input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} maxLength={120} required autoFocus /></FormField>
          </div>
          {isNew && (
            <div className="flex flex-wrap items-center gap-4 text-sm">
              <label className="flex items-center gap-2"><input type="checkbox" className="size-4" checked={f.is_group} onChange={(e) => setF({ ...f, is_group: e.target.checked, kind: 'general' })} />It’s a group (holds other accounts)</label>
              {parent?.type === 'asset' && !f.is_group && (
                <NativeSelect value={f.kind} onChange={(e) => setF({ ...f, kind: e.target.value as Account['kind'] })} aria-label="Kind">
                  <NativeSelectOption value="general">Ordinary account</NativeSelectOption>
                  <NativeSelectOption value="bank">Bank account</NativeSelectOption>
                  <NativeSelectOption value="wallet">Mobile wallet</NativeSelectOption>
                </NativeSelect>
              )}
            </div>
          )}
          {(moneyKind || initial.bank_name || initial.account_number) && (
            <div className="grid grid-cols-2 gap-3">
              <FormField label="Bank / provider"><Input value={f.bank_name} onChange={(e) => setF({ ...f, bank_name: e.target.value })} maxLength={80} placeholder="Meezan Bank" /></FormField>
              <FormField label="Account no."><Input value={f.account_number} onChange={(e) => setF({ ...f, account_number: e.target.value })} maxLength={40} /></FormField>
            </div>
          )}
          <FormField label="Description"><Input value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} maxLength={255} /></FormField>
          {!isNew && !fixed && <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={f.is_active} onChange={(e) => setF({ ...f, is_active: e.target.checked })} />Active</label>}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={busy} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
