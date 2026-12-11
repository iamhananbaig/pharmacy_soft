import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { Badge } from '@/components/ui/badge';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription, SheetFooter } from '@/components/ui/sheet';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { TableSkeleton } from '@/components/TableSkeleton';
import { LockSimple, PencilSimple, Plus, Trash } from '@phosphor-icons/react';
import { confirmDialog } from '@/components/ConfirmHost';

interface Role { id: number; name: string; is_system: boolean; all_permissions: boolean; permissions: string[]; users_count: number }
interface PermissionGroup { group: string; permissions: { name: string; description: string }[] }

const ROLE_DESCRIPTIONS: Record<string, string> = {
  'super-admin': 'Everything, always. Can’t be edited.',
  admin: 'Runs the business: staff, branches, settings, every branch',
  'branch-manager': 'Runs a branch',
  pharmacist: 'Dispenses and sells',
  cashier: 'Sells and takes payment',
  'store-keeper': 'Receives and counts stock',
  accountant: 'Keeps the books: expenses, vouchers, accounts reports',
};

export function RolesPage() {
  const { reload } = useAuth();
  const [roles, setRoles] = useState<Role[]>([]);
  const [groups, setGroups] = useState<PermissionGroup[]>([]);
  const [loading, setLoading] = useState(true);
  const [editing, setEditing] = useState<Role | null>(null);
  const [draft, setDraft] = useState<string[]>([]);
  const [saving, setSaving] = useState(false);
  const [creating, setCreating] = useState(false);
  const [newName, setNewName] = useState('');

  const total = groups.reduce((n, g) => n + g.permissions.length, 0);

  const load = useCallback(async () => {
    try {
      const [r, p] = await Promise.all([api.get<Role[]>('/roles'), api.get<PermissionGroup[]>('/permissions')]);
      setRoles(r.data);
      setGroups(p.data);
    } catch (err) {
      showErrorToast(err, 'Failed to load roles');
    } finally {
      setLoading(false);
    }
  }, []);
  useEffect(() => { load(); }, [load]);

  const has = (p: string) => draft.includes(p);
  const toggle = (p: string) => setDraft((d) => (d.includes(p) ? d.filter((x) => x !== p) : [...d, p]));
  const toggleGroup = (perms: string[]) =>
    setDraft((d) => (perms.every((p) => d.includes(p)) ? d.filter((p) => !perms.includes(p)) : [...new Set([...d, ...perms])]));

  const isDirty = !!editing && (editing.permissions.length !== draft.length || draft.some((p) => !editing.permissions.includes(p)));

  const close = async () => {
    if (isDirty && !await confirmDialog('Discard your unsaved changes?')) return;
    setEditing(null);
  };

  const save = async () => {
    if (!editing) return;
    setSaving(true);
    try {
      await api.put(`/roles/${editing.id}`, { permissions: draft });
      showToast(`Permissions updated for ${editing.name}`, 'success');
      setEditing(null);
      await Promise.all([load(), reload()]);
    } catch (err) {
      showErrorToast(err, 'Failed to update permissions');
    } finally {
      setSaving(false);
    }
  };

  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      const r = await api.post<Role>('/roles', { name: newName.trim().toLowerCase(), permissions: [] });
      setCreating(false);
      setNewName('');
      await load();
      setEditing({ ...r.data, users_count: 0 });
      setDraft([]);
    } catch (err) {
      showErrorToast(err, 'Failed to add role');
    }
  };

  const remove = async (role: Role) => {
    if (!await confirmDialog(`Delete the role "${role.name}"?`)) return;
    try {
      await api.delete(`/roles/${role.id}`);
      showToast(`Deleted ${role.name}`, 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Failed to delete role');
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader
        title="Roles & Permissions"
        description="What each role can do. A person with several roles gets all of their permissions."
        action={<Button onClick={() => setCreating(true)} className="bg-accent hover:bg-accent/90 text-accent-foreground"><Plus className="size-4 sm:mr-1" /><span className="hidden sm:inline">Add role</span></Button>}
      />

      {loading ? <TableSkeleton columns={3} /> : (
        <ul className="space-y-2">
          {roles.map((role) => (
            <li key={role.id} className="flex items-center gap-3 rounded-xl border bg-card p-3">
              <div className="flex-1 min-w-0">
                <div className="flex flex-wrap items-center gap-2">
                  <Badge variant="outline" className="font-medium">{role.name}</Badge>
                  <span className="text-xs text-muted-foreground tabular-nums">
                    {role.all_permissions ? 'all permissions' : `${role.permissions.length} / ${total}`} · {role.users_count} staff
                  </span>
                </div>
                <p className="mt-1 text-sm text-muted-foreground">{ROLE_DESCRIPTIONS[role.name] ?? 'Custom role'}</p>
              </div>
              {role.all_permissions ? (
                <span className="flex items-center gap-1 text-xs text-muted-foreground"><LockSimple className="size-4" /> Locked</span>
              ) : (
                <div className="flex gap-1">
                  <Button variant="outline" size="sm" onClick={() => { setEditing(role); setDraft(role.permissions); }}>
                    <PencilSimple className="size-4 mr-1" /> Edit
                  </Button>
                  {!role.is_system && (
                    <Button variant="ghost" size="sm" onClick={() => remove(role)} aria-label="Delete role"><Trash className="size-4" /></Button>
                  )}
                </div>
              )}
            </li>
          ))}
        </ul>
      )}

      <Dialog open={creating} onOpenChange={setCreating}>
        <DialogContent className="sm:max-w-sm">
          <DialogHeader><DialogTitle>Add role</DialogTitle></DialogHeader>
          <form onSubmit={create} className="space-y-4">
            <FormField label="Name (lowercase, e.g. night-cashier)" required>
              <Input value={newName} onChange={(e) => setNewName(e.target.value)} pattern="[a-z][a-z0-9-]*" required autoFocus />
            </FormField>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setCreating(false)}>Cancel</Button>
              <Button type="submit" className="bg-accent hover:bg-accent/90 text-accent-foreground">Add & choose permissions</Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Sheet open={!!editing} onOpenChange={(open) => { if (!open) close(); }}>
        <SheetContent side="right" showCloseButton={false} className="w-full sm:max-w-md flex flex-col">
          <SheetHeader>
            <SheetTitle>Edit role: {editing?.name}</SheetTitle>
            <SheetDescription>Tick what this role may do, then save. Changes apply on the staff’s next action.</SheetDescription>
          </SheetHeader>
          <div className="min-h-0 flex-1 overflow-y-auto px-4 pb-4 space-y-5">
            {groups.map((g) => {
              const perms = g.permissions.map((p) => p.name);
              return (
                <section key={g.group}>
                  <div className="flex items-center justify-between mb-2">
                    <h4 className="text-sm font-semibold">{g.group}</h4>
                    {perms.length > 1 && (
                      <button type="button" className="text-xs text-muted-foreground hover:text-foreground" onClick={() => toggleGroup(perms)}>
                        {perms.every(has) ? 'Clear all' : 'Select all'}
                      </button>
                    )}
                  </div>
                  <div className="space-y-1.5">
                    {g.permissions.map((p) => (
                      <label key={p.name} className="flex items-start gap-3 rounded-lg border px-3 py-2.5 cursor-pointer hover:bg-muted/50 has-[:checked]:bg-muted/70">
                        <Checkbox className="mt-0.5" checked={has(p.name)} onCheckedChange={() => toggle(p.name)} />
                        <span className="min-w-0">
                          <span className="block text-sm">{p.description}</span>
                          <span className="block text-[11px] text-muted-foreground font-mono">{p.name}</span>
                        </span>
                      </label>
                    ))}
                  </div>
                </section>
              );
            })}
          </div>
          <SheetFooter className="border-t">
            <div className="flex items-center justify-between w-full gap-2">
              <span className="text-xs text-muted-foreground">
                {draft.length} of {total} selected
                {isDirty && <span className="ml-2 text-amber-600 font-medium">Unsaved</span>}
              </span>
              <div className="flex gap-2">
                <Button variant="outline" size="sm" onClick={close}>Cancel</Button>
                <Button size="sm" className="bg-accent hover:bg-accent/90 text-accent-foreground" disabled={saving || !isDirty} onClick={save}>
                  {saving && <Spinner className="size-3 mr-1" />} Save
                </Button>
              </div>
            </div>
          </SheetFooter>
        </SheetContent>
      </Sheet>
    </div>
  );
}
