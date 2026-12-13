import { useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showToast, showErrorToast } from '@/lib/toast';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { PageSpinner } from '@/components/PageSpinner';

interface General { pharmacy_name: string; address: string; phone: string; near_expiry_days: number[] }

export function SettingsPage() {
  const { hasPermission, reload } = useAuth();
  const canEdit = hasPermission('settings:edit');
  const [general, setGeneral] = useState<General | null>(null);
  const [expiryText, setExpiryText] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    api.get<{ general: General }>('/settings')
      .then((r) => { setGeneral(r.data.general); setExpiryText(r.data.general.near_expiry_days.join(', ')); })
      .catch((err) => showErrorToast(err, 'Failed to load settings'));
  }, []);

  if (!general) return <PageSpinner />;

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    const days = expiryText.split(',').map((d) => Number(d.trim())).filter((d) => Number.isInteger(d) && d > 0).sort((a, b) => a - b);
    setSaving(true);
    try {
      const r = await api.put<General>('/settings/general', { ...general, near_expiry_days: days });
      setGeneral(r.data);
      setExpiryText(r.data.near_expiry_days.join(', '));
      void reload().catch(() => {}); // the menu shows the pharmacy name
      showToast('Settings saved', 'success');
    } catch (err) {
      showErrorToast(err, 'Failed to save settings');
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Settings" description="Applies to every branch" />
      <Card className="max-w-xl">
        <CardHeader>
          <CardTitle>General</CardTitle>
          <CardDescription>Shown on receipts and documents</CardDescription>
        </CardHeader>
        <CardContent>
          <form onSubmit={save} className="space-y-4">
            <fieldset disabled={!canEdit} className="space-y-4">
              <FormField label="Pharmacy name" required>
                <Input value={general.pharmacy_name} onChange={(e) => setGeneral({ ...general, pharmacy_name: e.target.value })} required />
              </FormField>
              <FormField label="Head office address">
                <Input value={general.address} onChange={(e) => setGeneral({ ...general, address: e.target.value })} />
              </FormField>
              <FormField label="Phone">
                <Input value={general.phone} onChange={(e) => setGeneral({ ...general, phone: e.target.value })} />
              </FormField>
              <FormField label="Near-expiry warnings (days, comma separated)">
                <Input value={expiryText} onChange={(e) => setExpiryText(e.target.value)} placeholder="30, 60, 90" />
              </FormField>
            </fieldset>
            {canEdit && <Button type="submit" className="bg-accent hover:bg-accent/90 text-accent-foreground" disabled={saving}>Save</Button>}
          </form>
        </CardContent>
      </Card>
    </div>
  );
}
