import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { setupItems, type SetupStatus } from '@/pages/SetupPage';
import { Button } from '@/components/ui/button';
import { ArrowRight, RocketLaunch, X } from '@phosphor-icons/react';

/** Getting started, on Home until everything is set up (or someone hides it). */
export function SetupCard() {
  const { hasPermission, branch } = useAuth();
  const navigate = useNavigate();
  const canSee = hasPermission('settings:view') || hasPermission('settings:edit');
  const [status, setStatus] = useState<SetupStatus | null>(null);

  useEffect(() => {
    if (canSee) api.get<SetupStatus>('/setup/status').then((r) => setStatus(r.data)).catch(() => setStatus(null));
  }, [canSee, branch?.id]);

  if (!status || status.dismissed) return null;
  const items = setupItems(status);
  const left = items.filter((i) => !i.done);
  if (left.length === 0) return null;

  const hide = async () => {
    try {
      await api.put('/settings/setup', { dismissed: true });
      setStatus({ ...status, dismissed: true });
    } catch (err) {
      showErrorToast(err, 'Could not hide it');
    }
  };

  return (
    <div className="flex flex-wrap items-center gap-3 rounded-xl border border-accent/40 bg-accent/5 p-4">
      <RocketLaunch className="size-7 text-accent" />
      <div className="min-w-48 flex-1">
        <div className="font-medium">Getting started — {items.length - left.length} of {items.length} done</div>
        <div className="text-sm text-muted-foreground">Next: {left[0].title.toLowerCase()}. {left[0].detail}</div>
        <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-muted"><div className="h-full bg-accent" style={{ width: `${((items.length - left.length) / items.length) * 100}%` }} /></div>
      </div>
      <Button onClick={() => navigate(left[0].to)} className="bg-accent hover:bg-accent/90 text-accent-foreground">Continue<ArrowRight className="size-4 ml-1" /></Button>
      <Button onClick={() => navigate('/setup')} variant="outline">All steps</Button>
      {hasPermission('settings:edit') && <Button variant="ghost" size="sm" onClick={hide} aria-label="Hide" title="Hide (Admin → Getting started keeps it)"><X className="size-4" /></Button>}
    </div>
  );
}
