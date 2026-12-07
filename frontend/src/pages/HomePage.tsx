import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { formatPKR } from '@/lib/format';
import { PageHeader } from '@/components/PageHeader';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { cn } from '@/lib/utils';
import { CalendarX, Package, Storefront, Warning } from '@phosphor-icons/react';

interface Alerts {
  out_of_stock: number;
  low_stock: number;
  expired: { batches: number; value?: number };
  near_expiry: { days: number; batches: number; value?: number }[];
}

/** Landing page: branch and stock alerts. Sales figures join in with the POS (Phase 4). */
export function HomePage() {
  const { user, branch, hasPermission } = useAuth();
  const canStock = hasPermission('stock:view');
  const [alerts, setAlerts] = useState<Alerts | null>(null);

  useEffect(() => {
    if (!canStock || !branch) { setAlerts(null); return; }
    api.get<Alerts>('/stock/alerts').then((r) => setAlerts(r.data)).catch(() => setAlerts(null));
  }, [canStock, branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title={`Welcome, ${user?.name.split(' ')[0] ?? ''}`} description={branch ? `${branch.name} (${branch.code})` : 'Pharmacy management'} />

      {!branch && (
        <Card className="max-w-md">
          <CardHeader>
            <CardTitle className="flex items-center gap-2"><Storefront className="size-5" /> No branch</CardTitle>
            <CardDescription>You are not assigned to any branch yet. Ask an admin to add you to one.</CardDescription>
          </CardHeader>
        </Card>
      )}

      {alerts && (
        <div className="grid gap-3 grid-cols-2 lg:grid-cols-4">
          <AlertCard to="/stock?status=out" icon={Package} title="Out of stock" value={alerts.out_of_stock} tone={alerts.out_of_stock ? 'bad' : 'ok'} hint="products this branch carries" />
          <AlertCard to="/stock?status=low" icon={Warning} title="Low stock" value={alerts.low_stock} tone={alerts.low_stock ? 'warn' : 'ok'} hint="at or below minimum" />
          <AlertCard to="/expiry" icon={CalendarX} title="Expired" value={alerts.expired.batches} tone={alerts.expired.batches ? 'bad' : 'ok'}
            hint={`batches${alerts.expired.value ? ` · ${formatPKR(alerts.expired.value)}` : ''} — write off or return`} />
          <AlertCard to="/expiry" icon={CalendarX} title="Expiring soon" value={alerts.near_expiry[0]?.batches ?? 0} tone={alerts.near_expiry[0]?.batches ? 'warn' : 'ok'}
            hint={alerts.near_expiry.map((n) => `${n.batches} in ${n.days}d`).join(' · ')} />
        </div>
      )}

      {branch && !canStock && (
        <Card className="max-w-md">
          <CardContent className="pt-6 text-sm text-muted-foreground">Working in {branch.code}. Roles: {user?.roles.join(', ') || 'none'}</CardContent>
        </Card>
      )}
    </div>
  );
}

function AlertCard({ to, icon: Icon, title, value, hint, tone }: {
  to: string; icon: typeof Package; title: string; value: number; hint: string; tone: 'ok' | 'warn' | 'bad';
}) {
  return (
    <Link to={to} className="rounded-xl border bg-card p-4 hover:bg-muted/40 transition-colors">
      <div className="flex items-center gap-2 text-sm text-muted-foreground"><Icon className="size-4" />{title}</div>
      <div className={cn('mt-1 text-2xl font-semibold', tone === 'bad' && 'text-destructive', tone === 'warn' && 'text-amber-600 dark:text-amber-400')}>{value}</div>
      <div className="text-xs text-muted-foreground">{hint}</div>
    </Link>
  );
}
