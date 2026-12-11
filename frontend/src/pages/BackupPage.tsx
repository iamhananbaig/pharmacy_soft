import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { getErrorMessage, showErrorToast, showToast } from '@/lib/toast';
import { formatDateTime } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { DatabaseIcon, DownloadSimple, UploadSimple, WarningCircle } from '@phosphor-icons/react';

interface ServerBackup { name: string; size: number; created_at: string }

const mb = (bytes: number) => `${(bytes / 1048576).toFixed(bytes < 10485760 ? 1 : 0)} MB`;

/** Saves a file the API sends (blob) under the name in its Content-Disposition. */
async function saveDownload(url: string, fallback: string) {
  const r = await api.get<Blob>(url, { responseType: 'blob', timeout: 0 });
  const name = /filename="?([^";]+)"?/.exec(String(r.headers['content-disposition'] ?? ''))?.[1] ?? fallback;
  const link = document.createElement('a');
  link.href = URL.createObjectURL(r.data);
  link.download = name;
  link.click();
  setTimeout(() => URL.revokeObjectURL(link.href), 10000);
  return name;
}

/**
 * Admin → Backup & restore. Download the whole database as a file to keep somewhere safe
 * (USB, Google Drive); a super-admin can restore one — the current data is saved on the
 * server first.
 */
export function BackupPage() {
  const { user, logout } = useAuth();
  const superAdmin = !!user?.roles.includes('super-admin');
  const [busy, setBusy] = useState(false);
  const [file, setFile] = useState<File | null>(null);
  const [confirm, setConfirm] = useState('');
  const [restoring, setRestoring] = useState(false);
  const [server, setServer] = useState<ServerBackup[]>([]);

  const load = useCallback(() => { api.get<ServerBackup[]>('/backups').then((r) => setServer(r.data)).catch(() => {}); }, []);
  useEffect(() => { load(); }, [load]);

  const download = async () => {
    setBusy(true);
    try {
      const name = await saveDownload('/backups/download', 'pharmacy-backup.sql.gz');
      showToast(`Backup saved: ${name}`, 'success');
    } catch (err) {
      showErrorToast(err, 'The backup could not be made');
    } finally {
      setBusy(false);
    }
  };

  const restore = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!file || confirm !== 'RESTORE') return;
    setRestoring(true);
    try {
      const body = new FormData();
      body.append('file', file);
      body.append('confirm', confirm);
      const r = await api.post<{ safety_copy: string }>('/backups/restore', body, { timeout: 0 });
      showToast(`Restored. The data from before was kept as ${r.data.safety_copy}. Sign in again.`, 'success');
      // Staff accounts came back from the backup: everyone signs in again.
      setTimeout(() => { void logout(); }, 2500);
    } catch (err) {
      showToast(getErrorMessage(err, 'Restore failed'), 'error');
      load();
    } finally {
      setRestoring(false);
    }
  };

  return (
    <div className="flex max-w-3xl flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Backup & restore" description="A copy of everything — products, stock, sales, accounts, staff and settings — in one file." />

      <section className="space-y-3 rounded-xl border bg-card p-4">
        <div className="flex items-center gap-2 font-medium"><DatabaseIcon className="size-5" />Download a backup</div>
        <p className="text-sm text-muted-foreground">
          Keep it somewhere other than the server: a USB drive, Google Drive, your email. Do it at least once a week (the server also makes its own nightly copy if it was set up as in the deployment guide).
        </p>
        <Button onClick={download} disabled={busy} className="bg-accent text-accent-foreground hover:bg-accent/90">
          <DownloadSimple className="mr-1 size-4" />{busy ? 'Making the backup…' : 'Download backup now'}
        </Button>
      </section>

      <section className="space-y-3 rounded-xl border border-destructive/40 bg-card p-4">
        <div className="flex items-center gap-2 font-medium"><UploadSimple className="size-5" />Restore from a backup</div>
        <p className="text-sm text-muted-foreground">
          Replaces <b>all</b> data with the backup's: anything entered after it was made is gone. The current data is saved on the server first (listed below), and everyone has to sign in again.
        </p>
        {superAdmin ? (
          <form onSubmit={restore} className="space-y-3">
            <FormField label="Backup file (.sql.gz from this page)">
              <Input type="file" accept=".gz,application/gzip" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
            </FormField>
            <FormField label="Type RESTORE to confirm">
              <Input value={confirm} onChange={(e) => setConfirm(e.target.value.toUpperCase())} className="w-48" autoComplete="off" />
            </FormField>
            <Button type="submit" variant="destructive" disabled={!file || confirm !== 'RESTORE' || restoring}>
              {restoring ? 'Restoring — don’t close this page…' : 'Restore this backup'}
            </Button>
          </form>
        ) : (
          <p className="flex items-center gap-2 text-sm"><WarningCircle className="size-4" />Only the super-admin can restore a backup.</p>
        )}
      </section>

      {server.length > 0 && (
        <section className="space-y-2 rounded-xl border bg-card p-4 text-sm">
          <div className="font-medium">Kept on the server</div>
          <p className="text-xs text-muted-foreground">Safety copies made just before each restore. They are cleared when the server is rebuilt — download any you need.</p>
          <ul className="divide-y">
            {server.map((b) => (
              <li key={b.name} className="flex items-center justify-between gap-2 py-2">
                <span><span className="font-mono text-xs">{b.name}</span><span className="block text-xs text-muted-foreground">{formatDateTime(b.created_at)} · {mb(b.size)}</span></span>
                <Button size="sm" variant="outline" onClick={() => saveDownload(`/backups/${encodeURIComponent(b.name)}`, b.name).catch((err) => showErrorToast(err, 'Download failed'))}>
                  <DownloadSimple className="size-4" />
                </Button>
              </li>
            ))}
          </ul>
        </section>
      )}
    </div>
  );
}
