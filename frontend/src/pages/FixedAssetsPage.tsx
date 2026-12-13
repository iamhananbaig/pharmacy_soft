import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatPKR, toPaisa } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { FormField } from '@/components/FormField';
import { DateInput } from '@/components/DateInput';
import { SearchInput } from '@/components/SearchInput';
import { StatusBadge } from '@/components/StatusBadge';
import { ExportMenu } from '@/components/ExportMenu';
import { AccountPicker, BranchSelect, useAccounts } from '@/components/accounts/AccountsBits';
import { PaymentAccountFields } from '@/components/accounts/PaymentAccountFields';
import { promptDialog, confirmDialog } from '@/components/ConfirmHost';
import { cn } from '@/lib/utils';
import { Plus, PencilSimple } from '@phosphor-icons/react';

const today = () => new Date().toLocaleDateString('en-CA');

interface Asset {
  id: number; tag: string; description: string; serial_no: string | null; location: string | null; branch: string | null; category: { id: number; name: string };
  acquired_on: string; cost: number; depreciated: number; book_value: number; grn: { id: number; number: string } | null; supplier: string | null;
  disposed_on: string | null; disposal_amount: number | null; disposal_reason: string | null; notes: string | null;
}
interface Category { id: number; name: string; rate: number; from_next_month: boolean; is_active: boolean; asset_account: { id: number; label: string }; accumulated_account: { id: number; label: string }; expense_account: { id: number; label: string } }

/** The asset register (cost, depreciation so far, book value), monthly depreciation and the categories with their rates. */
export function FixedAssetsPage() {
  const { hasPermission } = useAuth();
  const [categories, setCategories] = useState<Category[]>([]);
  const loadCategories = useCallback(() => { api.get<Category[]>('/asset-categories').then((r) => setCategories(r.data)).catch(() => {}); }, []);
  useEffect(loadCategories, [loadCategories]);
  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Fixed assets" description="Bought on a fixed-asset GRN (Goods received → Receive goods → Fixed assets), depreciated monthly into each category’s accumulated depreciation." />
      <Tabs defaultValue="register">
        <TabsList>
          <TabsTrigger value="register">Register</TabsTrigger>
          <TabsTrigger value="depreciation">Depreciation</TabsTrigger>
          <TabsTrigger value="categories">Categories</TabsTrigger>
        </TabsList>
        <TabsContent value="register" className="mt-4"><Register categories={categories} canPost={hasPermission('accounts:post')} /></TabsContent>
        <TabsContent value="depreciation" className="mt-4"><Depreciation canPost={hasPermission('accounts:post')} /></TabsContent>
        <TabsContent value="categories" className="mt-4"><Categories categories={categories} canManage={hasPermission('accounts:manage')} reload={loadCategories} /></TabsContent>
      </Tabs>
    </div>
  );
}

function Register({ categories, canPost }: { categories: Category[]; canPost: boolean }) {
  const [branchId, setBranchId] = useState<number | null>(null);
  const [category, setCategory] = useState('');
  const [status, setStatus] = useState('in_use');
  const [search, setSearch] = useState('');
  const [data, setData] = useState<{ rows: Asset[]; totals: { cost: number; depreciated: number; book_value: number } } | null>(null);
  const [adding, setAdding] = useState(false);
  const [disposing, setDisposing] = useState<Asset | null>(null);
  const load = useCallback(async () => {
    try {
      setData((await api.get('/fixed-assets', { params: { branch_id: branchId ?? undefined, category_id: category || undefined, status, search: search.trim() || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the register');
    }
  }, [branchId, category, status, search]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load]);

  const edit = async (a: Asset) => {
    const location = await promptDialog(`Where is ${a.tag} ${a.description}?`, { initial: a.location ?? '' });
    if (location === null) return;
    try { await api.put(`/fixed-assets/${a.id}`, { location: location.trim() || null }); void load(); } catch (err) { showErrorToast(err, 'Could not save'); }
  };

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <div className="min-w-56 flex-1"><SearchInput value={search} onChange={setSearch} placeholder="Tag, description, serial, location…" /></div>
        <NativeSelect className="w-52" value={category} onChange={(e) => setCategory(e.target.value)} aria-label="Category">
          <NativeSelectOption value="">All categories</NativeSelectOption>
          {categories.map((c) => <NativeSelectOption key={c.id} value={String(c.id)}>{c.name}</NativeSelectOption>)}
        </NativeSelect>
        <NativeSelect className="w-36" value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Status">
          <NativeSelectOption value="in_use">In use</NativeSelectOption>
          <NativeSelectOption value="disposed">Disposed of</NativeSelectOption>
          <NativeSelectOption value="all">All</NativeSelectOption>
        </NativeSelect>
        <BranchSelect value={branchId} onChange={setBranchId} className="w-44" />
        <ExportMenu disabled={!data?.rows.length} build={() => data && ({
          filename: 'fixed-assets', heading: 'Fixed asset register',
          tables: [{ title: 'Assets', columns: [
            { header: 'Tag', value: (a: Asset) => a.tag }, { header: 'Description', value: (a: Asset) => a.description, width: 30 },
            { header: 'Category', value: (a: Asset) => a.category.name, width: 20 }, { header: 'Branch', value: (a: Asset) => a.branch ?? '' },
            { header: 'Location', value: (a: Asset) => a.location ?? '' }, { header: 'Serial', value: (a: Asset) => a.serial_no ?? '' },
            { header: 'Bought', value: (a: Asset) => formatDate(a.acquired_on) }, { header: 'Cost', value: (a: Asset) => a.cost / 100, type: 'money' },
            { header: 'Depreciation', value: (a: Asset) => a.depreciated / 100, type: 'money' }, { header: 'Book value', value: (a: Asset) => a.book_value / 100, type: 'money' },
          ], rows: data.rows }],
        })} />
        {canPost && <Button variant="outline" onClick={() => setAdding(true)}><Plus className="mr-1 size-4" />Asset owned before</Button>}
      </div>
      {data === null ? <TableSkeleton columns={7} /> : data.rows.length === 0 ? <EmptyState title="No assets" description="Receive them on a fixed-asset GRN" /> : (
        <Table>
          <TableHeader><TableRow>
            <TableHead>Asset</TableHead><TableHead>Category</TableHead><TableHead>Bought</TableHead><TableHead className="text-right">Cost</TableHead>
            <TableHead className="text-right">Depreciation</TableHead><TableHead className="text-right">Book value</TableHead>{canPost && <TableHead className="w-28" />}
          </TableRow></TableHeader>
          <TableBody>
            {data.rows.map((a) => (
              <TableRow key={a.id} className={cn(a.disposed_on && 'opacity-60')}>
                <TableCell><span className="font-medium">{a.tag}</span> {a.description}{a.branch && <StatusBadge status={a.branch} variant="outline" className="ml-1.5" />}
                  <div className="text-xs text-muted-foreground">{[a.serial_no && `S/N ${a.serial_no}`, a.location, a.disposed_on && `disposed of ${formatDate(a.disposed_on)}: ${a.disposal_reason}`].filter(Boolean).join(' · ')}</div></TableCell>
                <TableCell>{a.category.name}</TableCell>
                <TableCell className="whitespace-nowrap">{formatDate(a.acquired_on)}{a.grn && <div className="text-xs"><Link to={`/grns/${a.grn.id}`} className="hover:underline">{a.grn.number}</Link></div>}</TableCell>
                <TableCell className="money text-right tabular-nums">{formatPKR(a.cost)}</TableCell>
                <TableCell className="text-right tabular-nums">{formatPKR(a.depreciated)}</TableCell>
                <TableCell className="money text-right font-medium tabular-nums">{formatPKR(a.book_value)}</TableCell>
                {canPost && <TableCell className="whitespace-nowrap">{!a.disposed_on && <>
                  <Button variant="ghost" size="icon-sm" aria-label="Location" onClick={() => void edit(a)}><PencilSimple className="size-4" /></Button>
                  <Button variant="ghost" size="sm" onClick={() => setDisposing(a)}>Dispose</Button>
                </>}</TableCell>}
              </TableRow>
            ))}
            <TableRow className="font-medium hover:bg-transparent"><TableCell colSpan={3}>Total</TableCell>
              <TableCell className="money text-right tabular-nums">{formatPKR(data.totals.cost)}</TableCell><TableCell className="text-right tabular-nums">{formatPKR(data.totals.depreciated)}</TableCell>
              <TableCell className="money text-right tabular-nums">{formatPKR(data.totals.book_value)}</TableCell>{canPost && <TableCell />}</TableRow>
          </TableBody>
        </Table>
      )}
      <ExistingDialog open={adding} categories={categories.filter((c) => c.is_active)} onClose={() => setAdding(false)} onSaved={() => { setAdding(false); void load(); }} />
      {disposing && <DisposeDialog asset={disposing} onClose={() => setDisposing(null)} onSaved={() => { setDisposing(null); void load(); }} />}
    </div>
  );
}

function ExistingDialog({ open, categories, onClose, onSaved }: { open: boolean; categories: Category[]; onClose: () => void; onSaved: () => void }) {
  const { branch } = useAuth();
  const [f, setF] = useState({ branch: null as number | null, category: '', description: '', date: today(), cost: '', done: '', serial: '', location: '' });
  useEffect(() => { if (open) setF({ branch: branch?.id ?? null, category: '', description: '', date: today(), cost: '', done: '', serial: '', location: '' }); }, [open, branch]);
  const save = async () => {
    try {
      await api.post('/fixed-assets', { branch_id: f.branch, asset_category_id: Number(f.category), description: f.description.trim(), acquired_on: f.date, cost: toPaisa(f.cost),
        opening_depreciation: Number(f.done) > 0 ? toPaisa(f.done) : 0, serial_no: f.serial.trim() || null, location: f.location.trim() || null });
      showToast('Asset added', 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Could not add the asset');
    }
  };
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader><DialogTitle>Asset owned before</DialogTitle><DialogDescription>Already in the opening entry — nothing is posted. Depreciation continues from the month the books start.</DialogDescription></DialogHeader>
        <div className="grid grid-cols-2 gap-3">
          <div className="col-span-2"><FormField label="Description" required><Input value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} maxLength={200} /></FormField></div>
          <FormField label="Category" required>
            <NativeSelect className="w-full" value={f.category} onChange={(e) => setF({ ...f, category: e.target.value })}>
              <NativeSelectOption value="">Pick…</NativeSelectOption>
              {categories.map((c) => <NativeSelectOption key={c.id} value={String(c.id)}>{c.name}</NativeSelectOption>)}
            </NativeSelect>
          </FormField>
          <FormField label="Branch" required><BranchSelect value={f.branch} onChange={(id) => setF({ ...f, branch: id })} allowAll={false} className="w-full" /></FormField>
          <FormField label="Bought on" required><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} required /></FormField>
          <FormField label="Cost (Rs)" required><Input inputMode="decimal" value={f.cost} onChange={(e) => setF({ ...f, cost: e.target.value })} /></FormField>
          <FormField label="Depreciated so far (Rs)"><Input inputMode="decimal" value={f.done} onChange={(e) => setF({ ...f, done: e.target.value })} placeholder="0" /></FormField>
          <FormField label="Serial / tag"><Input value={f.serial} onChange={(e) => setF({ ...f, serial: e.target.value })} maxLength={100} /></FormField>
          <div className="col-span-2"><FormField label="Where it is"><Input value={f.location} onChange={(e) => setF({ ...f, location: e.target.value })} maxLength={100} /></FormField></div>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button disabled={!f.description.trim() || !f.category || !f.branch || !(Number(f.cost) > 0)} onClick={() => void save()}>Add</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function DisposeDialog({ asset, onClose, onSaved }: { asset: Asset; onClose: () => void; onSaved: () => void }) {
  const [f, setF] = useState({ date: today(), amount: '', method: 'cash', account_id: null as number | null, reason: '' });
  const amount = Number(f.amount) > 0 ? toPaisa(f.amount) : 0;
  const gain = amount - asset.book_value;
  const save = async () => {
    try {
      await api.post(`/fixed-assets/${asset.id}/dispose`, { disposed_on: f.date, amount, account_id: amount && f.method !== 'cash' ? f.account_id : null, reason: f.reason.trim() });
      showToast(`${asset.tag} disposed of`, 'success');
      onSaved();
    } catch (err) {
      showErrorToast(err, 'Could not dispose of it');
    }
  };
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader><DialogTitle>Dispose of {asset.tag}</DialogTitle><DialogDescription>{asset.description} · cost {formatPKR(asset.cost)} · book value {formatPKR(asset.book_value)}</DialogDescription></DialogHeader>
        <div className="space-y-3">
          <div className="grid grid-cols-2 gap-3">
            <FormField label="Date" required><DateInput value={f.date} max={today()} onChange={(e) => setF({ ...f, date: e.target.value })} required /></FormField>
            <FormField label="Sold for (Rs)" hint="0 if scrapped or lost"><Input inputMode="decimal" value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} placeholder="0" /></FormField>
          </div>
          {amount > 0 && (
            <>
              <FormField label="Received">
                <NativeSelect className="w-full" value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })}>
                  <NativeSelectOption value="cash">In cash (the branch)</NativeSelectOption>
                  <NativeSelectOption value="bank">Into a bank account</NativeSelectOption>
                </NativeSelect>
              </FormField>
              <PaymentAccountFields method={f.method} branchId={null} direction="in" accountId={f.account_id} onAccount={(id) => setF({ ...f, account_id: id })} />
            </>
          )}
          <FormField label="Reason" required><Input value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })} maxLength={255} placeholder="Sold, scrapped, stolen…" /></FormField>
          <p className={cn('text-sm', gain >= 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-300')}>{gain >= 0 ? 'Gain' : 'Loss'} on disposal: {formatPKR(Math.abs(gain))}</p>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button disabled={f.reason.trim().length < 3 || (amount > 0 && f.method !== 'cash' && !f.account_id)} onClick={() => void save()}>Dispose</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function Depreciation({ canPost }: { canPost: boolean }) {
  const [info, setInfo] = useState<{ next_month: string | null; runs: { id: number; month: string; total: number; created_at: string }[] } | null>(null);
  const [month, setMonth] = useState('');
  const [preview, setPreview] = useState<{ lines: { tag: string; description: string; category: string; branch: string | null; cost: number; amount: number }[]; by_category: { category: string; amount: number }[]; total: number } | null>(null);
  const [busy, setBusy] = useState(false);
  const load = useCallback(() => {
    api.get('/depreciation').then((r) => {
      setInfo(r.data);
      const lastMonth = new Date(new Date().getFullYear(), new Date().getMonth() - 1, 1).toLocaleDateString('en-CA');
      setMonth((r.data.next_month ?? lastMonth).slice(0, 7));
    }).catch((e) => showErrorToast(e, 'Failed to load'));
  }, []);
  useEffect(load, [load]);
  useEffect(() => {
    if (!month) return;
    api.get('/depreciation/preview', { params: { month } }).then((r) => setPreview(r.data)).catch(() => setPreview(null));
  }, [month, info]);
  const run = async () => {
    setBusy(true);
    try { await api.post('/depreciation', { month }); showToast(`Depreciation for ${month} posted`, 'success'); load(); } catch (err) { showErrorToast(err, 'Could not post it'); } finally { setBusy(false); }
  };
  const undo = async () => {
    if (!(await confirmDialog('Undo the latest depreciation? Its vouchers are reversed.'))) return;
    try { await api.post('/depreciation/undo'); showToast('Undone', 'success'); load(); } catch (err) { showErrorToast(err, 'Could not undo it'); }
  };
  const label = (m: string) => new Date(`${m.slice(0, 7)}-01T00:00:00`).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });

  return (
    <div className="grid gap-4 lg:grid-cols-[1fr_20rem]">
      <section className="space-y-3 rounded-xl border bg-card p-4">
        <div className="flex flex-wrap items-end gap-2">
          <FormField label="Month"><Input type="month" value={month} onChange={(e) => setMonth(e.target.value)} disabled={!!info?.next_month} className="w-44" /></FormField>
          <span className="pb-2 text-sm text-muted-foreground">{info?.next_month ? `Next to run: ${label(info.next_month)}` : 'First run: pick the month to start from'}</span>
          <div className="flex-1" />
          {canPost && <Button disabled={busy || !preview?.total} onClick={() => void run()}>Post depreciation for {month && label(month)}</Button>}
        </div>
        {!preview ? <TableSkeleton columns={4} /> : preview.lines.length === 0 ? <EmptyState title="Nothing to depreciate" description="No assets in use for that month" /> : (
          <>
            <div className="flex flex-wrap gap-2 text-sm">{preview.by_category.map((c) => <span key={c.category} className="rounded-md bg-muted/50 px-2 py-1">{c.category}: <b className="money">{formatPKR(c.amount)}</b></span>)}</div>
            <Table>
              <TableHeader><TableRow><TableHead>Asset</TableHead><TableHead>Category</TableHead><TableHead className="text-right">Cost</TableHead><TableHead className="text-right">This month</TableHead></TableRow></TableHeader>
              <TableBody>
                {preview.lines.map((l) => (
                  <TableRow key={l.tag}><TableCell><b>{l.tag}</b> {l.description}{l.branch && <StatusBadge status={l.branch} variant="outline" className="ml-1.5" />}</TableCell><TableCell>{l.category}</TableCell>
                    <TableCell className="text-right tabular-nums">{formatPKR(l.cost)}</TableCell><TableCell className="money text-right tabular-nums">{formatPKR(l.amount)}</TableCell></TableRow>
                ))}
                <TableRow className="font-medium hover:bg-transparent"><TableCell colSpan={3}>Total — Dr Depreciation, Cr each category’s accumulated depreciation</TableCell><TableCell className="money text-right tabular-nums">{formatPKR(preview.total)}</TableCell></TableRow>
              </TableBody>
            </Table>
          </>
        )}
      </section>
      <section className="space-y-2 rounded-xl border bg-card p-4">
        <h3 className="font-semibold">Posted</h3>
        {!info?.runs.length ? <p className="text-sm text-muted-foreground">None yet.</p> : info.runs.map((r, i) => (
          <div key={r.id} className="flex items-center justify-between border-b py-1.5 text-sm last:border-0">
            <span>{label(r.month)}</span><span className="money tabular-nums">{formatPKR(r.total)}</span>
            {i === 0 && canPost && <Button variant="ghost" size="sm" onClick={() => void undo()}>Undo</Button>}
          </div>
        ))}
      </section>
    </div>
  );
}

function Categories({ categories, canManage, reload }: { categories: Category[]; canManage: boolean; reload: () => void }) {
  const { accounts } = useAccounts();
  const [editing, setEditing] = useState<Category | 'new' | null>(null);
  const [f, setF] = useState({ name: '', rate: '', next: false, active: true, asset: null as number | null, acc: null as number | null, exp: null as number | null });
  const open = (c: Category | 'new') => {
    setF(c === 'new' ? { name: '', rate: '', next: false, active: true, asset: null, acc: null, exp: null }
      : { name: c.name, rate: String(c.rate), next: c.from_next_month, active: c.is_active, asset: c.asset_account.id, acc: c.accumulated_account.id, exp: c.expense_account.id });
    setEditing(c);
  };
  const save = async () => {
    const body = { name: f.name.trim(), rate: Number(f.rate), from_next_month: f.next, is_active: f.active, asset_account_id: f.asset, accumulated_account_id: f.acc, expense_account_id: f.exp };
    try {
      if (editing === 'new') await api.post('/asset-categories', body); else if (editing) await api.put(`/asset-categories/${editing.id}`, body);
      showToast('Saved', 'success'); setEditing(null); reload();
    } catch (err) { showErrorToast(err, 'Could not save'); }
  };
  return (
    <div className="space-y-4">
      {canManage && <div className="flex justify-end"><Button onClick={() => open('new')}><Plus className="mr-1 size-4" />Add category</Button></div>}
      <Table>
        <TableHeader><TableRow><TableHead>Category</TableHead><TableHead className="text-right">Rate / year</TableHead><TableHead>Starts</TableHead><TableHead>Cost account</TableHead><TableHead>Accumulated depreciation</TableHead>{canManage && <TableHead className="w-10" />}</TableRow></TableHeader>
        <TableBody>
          {categories.map((c) => (
            <TableRow key={c.id} className={cn(!c.is_active && 'opacity-60')}>
              <TableCell>{c.name}{!c.is_active && ' (inactive)'}</TableCell>
              <TableCell className="text-right tabular-nums">{c.rate}%</TableCell>
              <TableCell>{c.from_next_month ? 'Month after bought' : 'Month bought'}</TableCell>
              <TableCell className="text-sm">{c.asset_account.label}</TableCell>
              <TableCell className="text-sm">{c.accumulated_account.label}</TableCell>
              {canManage && <TableCell><Button variant="ghost" size="icon-sm" aria-label="Edit" onClick={() => open(c)}><PencilSimple className="size-4" /></Button></TableCell>}
            </TableRow>
          ))}
        </TableBody>
      </Table>
      <Dialog open={editing !== null} onOpenChange={(o) => !o && setEditing(null)}>
        <DialogContent>
          <DialogHeader><DialogTitle>{editing === 'new' ? 'Add category' : 'Edit category'}</DialogTitle><DialogDescription>Straight line: the rate is a % of cost each year, charged monthly.</DialogDescription></DialogHeader>
          <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <FormField label="Name" required><Input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} maxLength={80} /></FormField>
              <FormField label="Rate % a year" required><Input inputMode="decimal" value={f.rate} onChange={(e) => setF({ ...f, rate: e.target.value })} /></FormField>
            </div>
            {accounts && <>
              <FormField label="Cost account" required><AccountPicker accounts={accounts} value={f.asset} onChange={(id) => setF({ ...f, asset: id })} filter={(a) => a.type === 'asset' && !a.is_group} /></FormField>
              <FormField label="Accumulated depreciation account" required><AccountPicker accounts={accounts} value={f.acc} onChange={(id) => setF({ ...f, acc: id })} filter={(a) => a.type === 'asset' && !a.is_group} /></FormField>
              <FormField label="Depreciation expense account" required><AccountPicker accounts={accounts} value={f.exp} onChange={(id) => setF({ ...f, exp: id })} filter={(a) => a.type === 'expense' && !a.is_group} /></FormField>
            </>}
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={f.next} onChange={(e) => setF({ ...f, next: e.target.checked })} />Start from the month after it is bought</label>
            {editing !== 'new' && <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={f.active} onChange={(e) => setF({ ...f, active: e.target.checked })} />Active</label>}
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
            <Button disabled={!f.name.trim() || f.rate === '' || !f.asset || !f.acc || !f.exp} onClick={() => void save()}>Save</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
