import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { formatDateTime } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { TableSkeleton } from '@/components/TableSkeleton';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { DeviceMobile, PencilSimple } from '@phosphor-icons/react';

interface Device {
  id: number;
  name: string;
  model: string | null;
  os_version: string | null;
  app_version: string | null;
  branch: { id: number; code: string; name: string } | null;
  last_user: { id: number; name: string } | null;
  last_seen_at: string | null;
  last_ip: string | null;
  is_active: boolean;
  sessions: number;
  created_at: string;
}

interface AndroidSettings { latest_version: string; download_url: string; sha256: string; notes: string; min_version: string }

/** Phones and handhelds running the Android POS app: rename, keep to one branch, block a lost one. */
export function DevicesPage() {
  const { hasPermission } = useAuth();
  const [devices, setDevices] = useState<Device[]>([]);
  const [loading, setLoading] = useState(true);
  const [branches, setBranches] = useState<{ id: number; code: string; name: string; is_active: boolean }[]>([]);
  const [editing, setEditing] = useState<Device | null>(null);
  const [form, setForm] = useState({ name: '', branch_id: '', is_active: true });
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    try {
      setDevices((await api.get<Device[]>('/devices')).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load devices');
    } finally {
      setLoading(false);
    }
  }, []);
  useEffect(() => { load(); }, [load]);
  useEffect(() => { api.get('/branches').then((r) => setBranches(r.data)).catch(() => {}); }, []);

  const open = (d: Device) => { setForm({ name: d.name, branch_id: d.branch ? String(d.branch.id) : '', is_active: d.is_active }); setEditing(d); };

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editing) return;
    setSaving(true);
    try {
      await api.put(`/devices/${editing.id}`, { name: form.name.trim(), branch_id: form.branch_id ? Number(form.branch_id) : null, is_active: form.is_active });
      showToast(editing.is_active && !form.is_active ? `${form.name} is blocked and signed out` : 'Saved', 'success');
      setEditing(null);
      await load();
    } catch (err) {
      showErrorToast(err, 'Failed to save');
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Devices" description="Phones and handhelds using the Android POS app. A device appears here after someone signs in on it. Block a lost or stolen one: it is signed out at once." />
      {loading ? <TableSkeleton columns={4} /> : devices.length === 0 ? <EmptyState title="No devices yet" description="Install the Android app and sign in on the phone" /> : (
        <ul className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
          {devices.map((d) => (
            <li key={d.id} className={`space-y-2 rounded-xl border bg-card p-4 ${d.is_active ? '' : 'opacity-60'}`}>
              <div className="flex items-start justify-between gap-2">
                <div className="flex min-w-0 items-start gap-2">
                  <DeviceMobile className="mt-0.5 size-5 shrink-0 text-muted-foreground" />
                  <div className="min-w-0">
                    <div className="truncate font-semibold">{d.name}</div>
                    <div className="text-xs text-muted-foreground">{[d.model, d.os_version && `Android ${d.os_version}`, d.app_version && `app ${d.app_version}`].filter(Boolean).join(' · ')}</div>
                  </div>
                </div>
                <div className="flex items-center gap-1">
                  <StatusBadge status={d.is_active ? 'Active' : 'Blocked'} variant={d.is_active ? undefined : 'destructive'} />
                  {hasPermission('devices:manage') && <Button variant="ghost" size="sm" onClick={() => open(d)} aria-label="Edit"><PencilSimple className="size-4" /></Button>}
                </div>
              </div>
              <div className="space-y-0.5 text-sm text-muted-foreground">
                <div>{d.branch ? `Only for ${d.branch.name}` : 'Any branch the user may use'}</div>
                {d.last_user && <div>Last used by {d.last_user.name}{d.sessions > 0 ? ` · signed in` : ''}</div>}
                {d.last_seen_at && <div>Last seen {formatDateTime(d.last_seen_at)}{d.last_ip && ` · ${d.last_ip}`}</div>}
              </div>
            </li>
          ))}
        </ul>
      )}

      {hasPermission('settings:view') && <AppUpdateCard canEdit={hasPermission('settings:edit')} />}

      <Dialog open={editing !== null} onOpenChange={(o) => !o && setEditing(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Edit device</DialogTitle>
            <DialogDescription>{editing?.model}</DialogDescription>
          </DialogHeader>
          <form onSubmit={save} className="space-y-4">
            <FormField label="Name" required>
              <Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} maxLength={100} placeholder="e.g. Counter 2 phone" required autoFocus />
            </FormField>
            <FormField label="Branch">
              <NativeSelect className="w-full" value={form.branch_id} onChange={(e) => setForm({ ...form, branch_id: e.target.value })}>
                <NativeSelectOption value="">Any branch the user may use</NativeSelectOption>
                {branches.filter((b) => b.is_active || String(b.id) === form.branch_id).map((b) => <NativeSelectOption key={b.id} value={String(b.id)}>Only {b.name} ({b.code})</NativeSelectOption>)}
              </NativeSelect>
            </FormField>
            <label className="flex items-start gap-2 text-sm">
              <input type="checkbox" className="mt-0.5 size-4" checked={!form.is_active} onChange={(e) => setForm({ ...form, is_active: !e.target.checked })} />
              <span>Blocked — signs the device out now; nobody can sign in on it until it is unblocked</span>
            </label>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
              <Button type="submit" variant={editing?.is_active && !form.is_active ? 'destructive' : 'default'} disabled={saving}>{editing?.is_active && !form.is_active ? 'Block device' : 'Save'}</Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}

/** The `android` setting: the update the app offers, and the oldest version still let in. */
function AppUpdateCard({ canEdit }: { canEdit: boolean }) {
  const [s, setS] = useState<AndroidSettings | null>(null);
  const [saving, setSaving] = useState(false);
  useEffect(() => { api.get<{ android: AndroidSettings }>('/settings').then((r) => setS(r.data.android)).catch(() => {}); }, []);
  if (!s) return null;

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    try {
      setS((await api.put<AndroidSettings>('/settings/android', { ...s, sha256: s.sha256.trim().toLowerCase() })).data);
      showToast('Saved', 'success');
    } catch (err) {
      showErrorToast(err, 'Failed to save');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Card className="max-w-2xl">
      <CardHeader>
        <CardTitle>App updates</CardTitle>
        <CardDescription>Phones check this when the app starts and offer the update. Apps older than the minimum version must update before they can be used.</CardDescription>
      </CardHeader>
      <CardContent>
        <form onSubmit={save} className="space-y-4">
          <fieldset disabled={!canEdit} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <FormField label="Latest version"><Input value={s.latest_version} onChange={(e) => setS({ ...s, latest_version: e.target.value })} placeholder="1.2" pattern="\d{1,2}\.\d{1,2}(\.\d{1,2})?" /></FormField>
              <FormField label="Minimum version"><Input value={s.min_version} onChange={(e) => setS({ ...s, min_version: e.target.value })} placeholder="none" pattern="\d{1,2}\.\d{1,2}(\.\d{1,2})?" /></FormField>
            </div>
            <FormField label="APK download link (https)"><Input type="url" value={s.download_url} onChange={(e) => setS({ ...s, download_url: e.target.value })} placeholder="https://…/pharmacy-pos-1.2.apk" /></FormField>
            <FormField label="SHA-256 of the APK"><Input value={s.sha256} onChange={(e) => setS({ ...s, sha256: e.target.value })} className="font-mono text-xs" pattern="[0-9a-fA-F]{64}" placeholder="sha256sum pharmacy-pos-1.2.apk" /></FormField>
            <FormField label="What's new"><Textarea value={s.notes} onChange={(e) => setS({ ...s, notes: e.target.value })} rows={3} /></FormField>
          </fieldset>
          {canEdit && <Button type="submit" className="bg-accent hover:bg-accent/90 text-accent-foreground" disabled={saving}>Save</Button>}
        </form>
      </CardContent>
    </Card>
  );
}
