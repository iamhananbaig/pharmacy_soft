import { useCallback, useEffect, useMemo, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatDateTime } from '@/lib/format';
import type { BranchRef, Paginated } from '@/types/auth';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { FormField } from '@/components/FormField';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { FilterSelect } from '@/components/ReportFilters';
import { DeviceMobile, Key, PencilSimple, Plus, SignOut, UserMinus, UserPlus } from '@phosphor-icons/react';

interface StaffMember {
  id: number;
  name: string;
  email: string;
  is_active: boolean;
  last_login_at: string | null;
  roles: string[];
  branches: BranchRef[];
}
interface Role { id: number; name: string }
interface Session { id: string; client: string; device_name: string | null; user_agent: string | null; ip: string | null; started_at: string; last_used_at: string | null }

/** Tick-box list for roles or branches. */
function CheckList<T extends string | number>({ options, value, onChange, empty }: {
  options: { value: T; label: string; hint?: string }[];
  value: T[];
  onChange: (v: T[]) => void;
  empty?: string;
}) {
  return (
    <div className="space-y-1.5">
      {options.map((o) => (
        <label key={String(o.value)} className="flex items-start gap-2 cursor-pointer">
          <input
            type="checkbox"
            className="mt-0.5 size-4 accent-current"
            checked={value.includes(o.value)}
            onChange={(e) => onChange(e.target.checked ? [...value, o.value] : value.filter((x) => x !== o.value))}
          />
          <span className="text-sm">
            <span className="font-medium">{o.label}</span>
            {o.hint && <span className="text-muted-foreground"> — {o.hint}</span>}
          </span>
        </label>
      ))}
      {empty && value.length === 0 && <p className="text-xs text-muted-foreground">{empty}</p>}
    </div>
  );
}

interface FormState { name: string; email: string; password: string; roles: string[]; branch_ids: number[] }
const EMPTY_FORM: FormState = { name: '', email: '', password: '', roles: ['cashier'], branch_ids: [] };

export function StaffPage() {
  const { user, hasPermission, reload } = useAuth();
  const canCreate = hasPermission('users:create');
  const canEdit = hasPermission('users:edit');
  const canSessions = hasPermission('sessions:manage');
  const isSuperAdmin = user?.roles.includes('super-admin') ?? false;

  const [staff, setStaff] = useState<StaffMember[]>([]);
  const [roles, setRoles] = useState<Role[]>([]);
  const [branches, setBranches] = useState<BranchRef[]>([]);
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [branchFilter, setBranchFilter] = useState('');
  const [status, setStatus] = useState('active');

  const [editing, setEditing] = useState<StaffMember | 'new' | null>(null);
  const [form, setForm] = useState<FormState>(EMPTY_FORM);
  const [saving, setSaving] = useState(false);
  const [resetFor, setResetFor] = useState<StaffMember | null>(null);
  const [newPassword, setNewPassword] = useState('');
  const [sessionsFor, setSessionsFor] = useState<StaffMember | null>(null);
  const [sessions, setSessions] = useState<Session[]>([]);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const r = await api.get<Paginated<StaffMember>>('/users', {
        params: { per_page: 200, status, ...(search.trim() && { search: search.trim() }), ...(branchFilter && { branch_id: branchFilter }) },
      });
      setStaff(r.data.data);
    } catch (err) {
      showErrorToast(err, 'Failed to load staff');
    } finally {
      setLoading(false);
    }
  }, [search, branchFilter, status]);

  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);
  useEffect(() => {
    if (canCreate || canEdit) api.get<Role[]>('/roles').then((r) => setRoles(r.data)).catch(() => {});
    api.get<BranchRef[]>('/branches').then((r) => setBranches(r.data)).catch(() => {});
  }, [canCreate, canEdit]);

  const roleOptions = useMemo(
    () => roles.filter((r) => isSuperAdmin || r.name !== 'super-admin').map((r) => ({ value: r.name, label: r.name })),
    [roles, isSuperAdmin],
  );
  const branchOptions = useMemo(() => branches.map((b) => ({ value: b.id, label: `${b.code} — ${b.name}` })), [branches]);

  const openNew = () => { setForm(EMPTY_FORM); setEditing('new'); };
  const openEdit = (s: StaffMember) => {
    setForm({ name: s.name, email: s.email, password: '', roles: s.roles, branch_ids: s.branches.map((b) => b.id) });
    setEditing(s);
  };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    try {
      if (editing === 'new') {
        await api.post('/users', form);
        showToast(`${form.name} added — they can sign in with ${form.email}`, 'success');
      } else if (editing) {
        const { password: _password, ...rest } = form;
        await api.put(`/users/${editing.id}`, rest);
        showToast('Saved', 'success');
        if (editing.id === user?.id) await reload();
      }
      setEditing(null);
      load();
    } catch (err) {
      showErrorToast(err, 'Failed to save');
    } finally {
      setSaving(false);
    }
  };

  const toggleActive = async (s: StaffMember) => {
    try {
      await api.put(`/users/${s.id}`, { is_active: !s.is_active });
      showToast(s.is_active ? `${s.name} deactivated and signed out` : `${s.name} reactivated`, 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Failed to update');
    }
  };

  const resetPassword = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!resetFor) return;
    setSaving(true);
    try {
      await api.put(`/users/${resetFor.id}/password`, { password: newPassword, password_confirmation: newPassword });
      showToast(`Password changed for ${resetFor.name}. They were signed out everywhere.`, 'success');
      setResetFor(null);
    } catch (err) {
      showErrorToast(err, 'Failed to change password');
    } finally {
      setSaving(false);
    }
  };

  const openSessions = async (s: StaffMember) => {
    setSessionsFor(s);
    setSessions([]);
    try {
      setSessions((await api.get<Session[]>(`/users/${s.id}/sessions`)).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load devices');
    }
  };

  const signOutEverywhere = async () => {
    if (!sessionsFor) return;
    try {
      await api.delete(`/users/${sessionsFor.id}/sessions`);
      showToast(`${sessionsFor.name} was signed out of every device`, 'success');
      setSessionsFor(null);
    } catch (err) {
      showErrorToast(err, 'Failed to sign out');
    }
  };

  const actions = (s: StaffMember) => [
    canEdit && { key: 'edit', label: 'Edit', icon: PencilSimple, onClick: () => openEdit(s) },
    canEdit && s.id !== user?.id && { key: 'active', label: s.is_active ? 'Deactivate' : 'Activate', icon: s.is_active ? UserMinus : UserPlus, onClick: () => toggleActive(s) },
    canEdit && s.id !== user?.id && { key: 'pw', label: 'Reset password', icon: Key, onClick: () => { setNewPassword(''); setResetFor(s); } },
    canSessions && { key: 'dev', label: 'Devices', icon: DeviceMobile, onClick: () => openSessions(s) },
  ].filter(Boolean) as { key: string; label: string; icon: typeof Key; onClick: () => void }[];

  return (
    <TooltipProvider>
      <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
        <PageHeader
          title="Staff"
          description="Accounts, roles and which branches each person works in"
          action={canCreate && (
            <Button onClick={openNew} className="bg-accent hover:bg-accent/90 text-accent-foreground">
              <Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">Add staff</span>
            </Button>
          )}
        />
        <div className="flex flex-wrap items-center gap-2">
          <div className="flex-1 min-w-48"><SearchInput value={search} onChange={setSearch} placeholder="Search name or email…" /></div>
          <FilterSelect label="Branches" value={branchFilter} onChange={setBranchFilter} options={branches.map((b) => ({ value: String(b.id), label: b.name }))} />
          <FilterSelect label="Statuses" value={status === 'all' ? '' : status} onChange={(v) => setStatus(v || 'all')} options={[{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }]} />
        </div>

        {loading && staff.length === 0 ? <TableSkeleton columns={5} /> : staff.length === 0 ? (
          <EmptyState title="No staff found" description={search ? 'Try a different search' : 'Add your first staff member'} />
        ) : (
          <>
            <ul className="md:hidden space-y-2">
              {staff.map((s) => (
                <li key={s.id} className={`rounded-xl border bg-card p-3 space-y-2 ${s.is_active ? '' : 'opacity-70'}`}>
                  <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0">
                      <div className="font-medium truncate">{s.name}</div>
                      <div className="text-xs text-muted-foreground truncate">{s.email}</div>
                    </div>
                    <StatusBadge status={s.is_active ? 'Active' : 'Inactive'} />
                  </div>
                  <div className="flex flex-wrap gap-1">
                    {s.roles.map((r) => <StatusBadge key={r} status={r} />)}
                    {s.branches.map((b) => <StatusBadge key={b.id} status={b.code} variant="outline" />)}
                  </div>
                  <div className="flex flex-wrap gap-2">
                    {actions(s).map((a) => (
                      <Button key={a.key} variant="outline" size="sm" className="h-9" onClick={a.onClick}><a.icon className="size-4 mr-1" />{a.label}</Button>
                    ))}
                  </div>
                </li>
              ))}
            </ul>
            <div className="hidden md:block">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Name</TableHead>
                    <TableHead>Roles</TableHead>
                    <TableHead>Branches</TableHead>
                    <TableHead>Last sign-in</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead className="w-36">Actions</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {staff.map((s) => (
                    <TableRow key={s.id}>
                      <TableCell>
                        <div className="font-medium">{s.name}</div>
                        <div className="text-xs text-muted-foreground">{s.email}</div>
                      </TableCell>
                      <TableCell><div className="flex flex-wrap gap-1">{s.roles.length ? s.roles.map((r) => <StatusBadge key={r} status={r} />) : <StatusBadge status="none" />}</div></TableCell>
                      <TableCell className="text-sm">{s.roles.includes('super-admin') || s.roles.includes('admin') ? <span className="text-muted-foreground">All</span> : s.branches.map((b) => b.code).join(', ') || <span className="text-muted-foreground">—</span>}</TableCell>
                      <TableCell className="text-sm text-muted-foreground">{s.last_login_at ? formatDateTime(s.last_login_at) : 'Never'}</TableCell>
                      <TableCell><StatusBadge status={s.is_active ? 'Active' : 'Inactive'} /></TableCell>
                      <TableCell>
                        <div className="flex gap-1">
                          {actions(s).map((a) => (
                            <Tooltip key={a.key}>
                              <TooltipTrigger render={<Button variant="ghost" size="sm" onClick={a.onClick} aria-label={a.label} />}>
                                <a.icon className="size-4" />
                              </TooltipTrigger>
                              <TooltipContent>{a.label}</TooltipContent>
                            </Tooltip>
                          ))}
                        </div>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          </>
        )}

        <Dialog open={editing !== null} onOpenChange={(o) => !o && setEditing(null)}>
          <DialogContent className="max-h-[90dvh] overflow-y-auto">
            <DialogHeader><DialogTitle>{editing === 'new' ? 'Add staff' : `Edit ${editing?.name ?? ''}`}</DialogTitle></DialogHeader>
            <form onSubmit={save} className="space-y-4">
              <FormField label="Name" required>
                <Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} minLength={2} required autoFocus />
              </FormField>
              <FormField label="Email (used to sign in)" required>
                <Input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} autoComplete="off" required />
              </FormField>
              {editing === 'new' && (
                <FormField label="Password (min 8 characters)" required>
                  <Input type="text" value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} minLength={8} autoComplete="new-password" required />
                </FormField>
              )}
              <FormField label="Roles">
                <CheckList options={roleOptions} value={form.roles} onChange={(r) => setForm({ ...form, roles: r })} empty="No role: this person can sign in but use nothing." />
              </FormField>
              <FormField label="Branches">
                <CheckList options={branchOptions} value={form.branch_ids} onChange={(b) => setForm({ ...form, branch_ids: b })} empty="No branch assigned (admins can still use every branch)." />
              </FormField>
              <DialogFooter>
                <Button type="button" variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
                <Button type="submit" className="bg-accent hover:bg-accent/90 text-accent-foreground" disabled={saving}>{editing === 'new' ? 'Add' : 'Save'}</Button>
              </DialogFooter>
            </form>
          </DialogContent>
        </Dialog>

        <Dialog open={!!resetFor} onOpenChange={(o) => !o && setResetFor(null)}>
          <DialogContent>
            <DialogHeader><DialogTitle>Reset password — {resetFor?.name}</DialogTitle></DialogHeader>
            <form onSubmit={resetPassword} className="space-y-4">
              <FormField label="New password (min 8 characters)" required>
                <Input type="text" value={newPassword} onChange={(e) => setNewPassword(e.target.value)} minLength={8} autoComplete="new-password" required autoFocus />
              </FormField>
              <p className="text-xs text-muted-foreground">They will be signed out on every device and must sign in with the new password.</p>
              <DialogFooter>
                <Button type="button" variant="outline" onClick={() => setResetFor(null)}>Cancel</Button>
                <Button type="submit" className="bg-accent hover:bg-accent/90 text-accent-foreground" disabled={saving || newPassword.length < 8}>Reset password</Button>
              </DialogFooter>
            </form>
          </DialogContent>
        </Dialog>

        <Dialog open={!!sessionsFor} onOpenChange={(o) => !o && setSessionsFor(null)}>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>Devices — {sessionsFor?.name}</DialogTitle>
              <DialogDescription>Where this person is signed in right now.</DialogDescription>
            </DialogHeader>
            {sessions.length === 0 ? <p className="text-sm text-muted-foreground">Not signed in anywhere.</p> : (
              <ul className="divide-y rounded-lg border text-sm">
                {sessions.map((d) => (
                  <li key={d.id} className="p-2.5">
                    <div className="font-medium">{d.device_name || (d.client === 'android' ? 'Android app' : 'Web browser')}</div>
                    <div className="text-xs text-muted-foreground">
                      Since {formatDateTime(d.started_at)}{d.last_used_at && ` · last active ${formatDateTime(d.last_used_at)}`}{d.ip && ` · ${d.ip}`}
                    </div>
                  </li>
                ))}
              </ul>
            )}
            <DialogFooter>
              <Button variant="outline" onClick={() => setSessionsFor(null)}>Close</Button>
              {canEdit && sessionsFor?.id !== user?.id && (
                <Button variant="destructive" onClick={signOutEverywhere}><SignOut className="size-4 mr-1" />Sign out everywhere</Button>
              )}
            </DialogFooter>
          </DialogContent>
        </Dialog>
      </div>
    </TooltipProvider>
  );
}
