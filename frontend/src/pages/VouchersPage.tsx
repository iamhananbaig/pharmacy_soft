import { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import { Button } from '@/components/ui/button';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { Pager } from '@/components/Pager';
import { BranchSelect, useAccounts } from '@/components/accounts/AccountsBits';
import { VoucherDialog } from '@/components/accounts/VoucherDialog';
import { VoucherView } from '@/components/accounts/VoucherView';
import { cn } from '@/lib/utils';
import { AUTO_LABEL, MANUAL_LABEL, todayISO, type AccountsSettings, type JournalEntry, type ManualType } from '@/types/accounts';
import { ArrowsLeftRight, Notebook, Receipt, UserCircle, Scales } from '@phosphor-icons/react';
import { DateInput } from '@/components/DateInput';

const monthStart = () => { const d = new Date(); return new Date(d.getFullYear(), d.getMonth(), 1).toLocaleDateString('en-CA'); };

/** Day book: every voucher, and the entries the accountant makes by hand. */
export function VouchersPage() {
  const { hasPermission } = useAuth();
  const canPost = hasPermission('accounts:post');
  const [params, setParams] = useSearchParams();
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(todayISO());
  const [branchId, setBranchId] = useState<number | null>(null);
  const [type, setType] = useState('');
  const [search, setSearch] = useState(params.get('search') ?? '');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Paginated<JournalEntry> | null>(null);
  const [settings, setSettings] = useState<AccountsSettings | null>(null);
  const [creating, setCreating] = useState<ManualType | null>(null);
  const [viewing, setViewing] = useState<number | null>(params.get('entry') ? Number(params.get('entry')) : null);
  const { accounts } = useAccounts();

  const load = useCallback(async () => {
    try {
      setData((await api.get<Paginated<JournalEntry>>('/journal', { params: {
        from: search ? undefined : from, to: search ? undefined : to, branch_id: branchId ?? undefined, type: type || undefined, search: search.trim() || undefined, page,
      } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load vouchers');
    }
  }, [from, to, branchId, type, search, page]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load]);
  useEffect(() => { api.get<AccountsSettings>('/accounts/settings').then((r) => setSettings(r.data)).catch(() => {}); }, []);
  const [pending, setPending] = useState<{ branch_id: number; date: string; sales: number; voids: number; returns: number }[]>([]);
  const [posting, setPosting] = useState(false);
  const loadPending = useCallback(() => {
    api.get<typeof pending>('/accounts/pending-sales').then((r) => setPending(r.data)).catch(() => setPending([]));
  }, []);
  useEffect(() => { loadPending(); }, [loadPending]);
  const postSales = async () => {
    setPosting(true);
    try {
      const r = await api.post<{ vouchers: { number: string }[] }>('/accounts/post-sales', {});
      showToast(r.data.vouchers.length ? `Posted ${r.data.vouchers.length} voucher(s): ${r.data.vouchers.map((v) => v.number).join(', ')}` : 'Nothing to post', 'success');
      loadPending();
      load();
    } catch (err) {
      showErrorToast(err, 'Could not post the sales');
    } finally {
      setPosting(false);
    }
  };
  const waiting = pending.reduce((s, d) => ({ sales: s.sales + d.sales, voids: s.voids + d.voids, returns: s.returns + d.returns }), { sales: 0, voids: 0, returns: 0 });
  useEffect(() => { setPage(1); }, [from, to, branchId, type, search]);

  const open = (id: number | null) => {
    setViewing(id);
    const next = new URLSearchParams(params);
    if (id) next.set('entry', String(id)); else next.delete('entry');
    setParams(next, { replace: true });
  };

  const notStarted = settings && !settings.start_date;

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Vouchers" description="Every entry in the books — sales and purchases post here by themselves; expenses, transfers and the owner’s money are entered here." />

      {notStarted && (
        <div className="rounded-xl border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
          The books haven’t started yet. {hasPermission('accounts:manage')
            ? <>Set the start date in <Link to="/accounts-settings" className="underline">Accounts settings</Link>, then post the opening entry.</>
            : 'Ask someone who manages the accounts to set the start date.'}
        </div>
      )}

      {pending.length > 0 && (
        <div className="flex flex-wrap items-center gap-3 rounded-xl border bg-muted/40 p-3 text-sm">
          <span className="flex-1">
            Waiting for the books: {waiting.sales} bill{waiting.sales === 1 ? '' : 's'}{waiting.voids ? `, ${waiting.voids} void${waiting.voids === 1 ? '' : 's'}` : ''}{waiting.returns ? `, ${waiting.returns} return${waiting.returns === 1 ? '' : 's'}` : ''} on {pending.length} branch-day{pending.length === 1 ? '' : 's'}.
            {settings?.stock_vouchers === 'review'
              ? <>Each day is one Sales, one Voids and one Refunds voucher per branch — post them in <Link to="/vouchers-to-post" className="underline">Vouchers to post</Link>.</>
              : 'Each day posts as one Sales, one Voids and one Refunds voucher per branch — by itself after midnight.'}
          </span>
          {canPost && settings?.stock_vouchers !== 'review' && <Button variant="outline" onClick={postSales} disabled={posting}><Notebook className="size-4 mr-1" />Post sales now</Button>}
        </div>
      )}

      {canPost && (
        <div className="flex flex-wrap gap-2">
          <Button onClick={() => setCreating('expense')} disabled={!accounts || !!notStarted} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Receipt className="size-4 mr-1" />Expense</Button>
          <Button variant="outline" onClick={() => setCreating('transfer')} disabled={!accounts || !!notStarted}><ArrowsLeftRight className="size-4 mr-1" />Transfer</Button>
          <Button variant="outline" onClick={() => setCreating('capital')} disabled={!accounts || !!notStarted}><UserCircle className="size-4 mr-1" />Owner capital</Button>
          <Button variant="outline" onClick={() => setCreating('drawings')} disabled={!accounts || !!notStarted}><UserCircle className="size-4 mr-1" />Owner drawings</Button>
          <Button variant="outline" onClick={() => setCreating('journal')} disabled={!accounts || !!notStarted}><Notebook className="size-4 mr-1" />Journal voucher</Button>
          <Button variant="outline" onClick={() => setCreating('opening')} disabled={!accounts || !!notStarted}><Scales className="size-4 mr-1" />Opening entry</Button>
        </div>
      )}

      <div className="flex flex-wrap items-end gap-2">
        <div className="min-w-56 flex-1"><SearchInput value={search} onChange={setSearch} placeholder="Voucher no., narration, paid to, reference…" /></div>
        <DateInput required value={from} onChange={(e) => setFrom(e.target.value)} className="w-40" aria-label="From" disabled={!!search} />
        <DateInput required value={to} onChange={(e) => setTo(e.target.value)} className="w-40" aria-label="To" disabled={!!search} />
        <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
        <NativeSelect value={type} onChange={(e) => setType(e.target.value)} className="w-44" aria-label="Type">
          <NativeSelectOption value="">All types</NativeSelectOption>
          <optgroup label="Entered by hand">
            {Object.entries(MANUAL_LABEL).map(([k, v]) => <NativeSelectOption key={k} value={k}>{v}</NativeSelectOption>)}
            <NativeSelectOption value="reversal">Reversal</NativeSelectOption>
          </optgroup>
          <optgroup label="Posted by the app">
            {Object.entries(AUTO_LABEL).map(([k, v]) => <NativeSelectOption key={k} value={k}>{v}</NativeSelectOption>)}
          </optgroup>
        </NativeSelect>
      </div>

      {data === null ? <TableSkeleton columns={6} /> : data.data.length === 0 ? <EmptyState title="No vouchers" description="Nothing posted in this period" /> : (
        <>
          <div className="overflow-x-auto rounded-xl border">
            <Table>
              <TableHeader><TableRow>
                <TableHead>Date</TableHead><TableHead>Voucher</TableHead><TableHead>Narration</TableHead><TableHead>Accounts</TableHead><TableHead>Branch</TableHead><TableHead className="text-right">Amount</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                {data.data.map((e) => (
                  <TableRow key={e.id} className={cn('cursor-pointer', e.reversed_by && 'opacity-60')} onClick={() => open(e.id)}>
                    <TableCell className="whitespace-nowrap text-sm">{formatDate(e.entry_date)}</TableCell>
                    <TableCell className="whitespace-nowrap text-sm">
                      <div className="font-mono text-xs">{e.number}</div>
                      <div className="text-xs text-muted-foreground">{e.type_label}{e.reversed_by && ' · reversed'}</div>
                    </TableCell>
                    <TableCell className="text-sm">
                      <div>{e.memo}</div>
                      {(e.payee || e.reference) && <div className="text-xs text-muted-foreground">{[e.payee, e.reference].filter(Boolean).join(' · ')}</div>}
                    </TableCell>
                    <TableCell className="text-xs text-muted-foreground">
                      {e.lines?.slice(0, 3).map((l) => <div key={l.id}>{l.debit ? 'Dr' : 'Cr'} {l.account.name}</div>)}
                      {(e.lines?.length ?? 0) > 3 && <div>+{(e.lines?.length ?? 0) - 3} more</div>}
                    </TableCell>
                    <TableCell className="text-sm">{e.branch?.name}</TableCell>
                    <TableCell className="text-right tabular-nums text-sm font-medium money">{formatPKR(e.total)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
          <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </>
      )}

      {creating && accounts && (
        <VoucherDialog type={creating} accounts={accounts} startDate={settings?.start_date || undefined} onClose={() => setCreating(null)} onSaved={(e) => { setCreating(null); load(); open(e.id); }} />
      )}
      <VoucherView id={viewing} onClose={() => open(null)} onChanged={load} onOpen={open} />
    </div>
  );
}
