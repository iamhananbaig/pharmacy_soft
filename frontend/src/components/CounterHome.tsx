import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { format } from 'date-fns';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { formatPKR } from '@/lib/format';
import { CashRegister, Receipt, Scan } from '@phosphor-icons/react';

interface MySale { total: number; voided_at: string | null }

/**
 * Home for counter staff (no reports): straight to the till, plus what they have billed
 * today — the figure they hand over at cash closing.
 */
export function CounterHome() {
  const { user, branch, hasPermission } = useAuth();
  const [today, setToday] = useState<{ bills: number; total: number } | null>(null);

  useEffect(() => {
    if (!branch || !user) return;
    api.get<{ data: MySale[] }>('/sales', { params: { date: format(new Date(), 'yyyy-MM-dd'), user_id: user.id, per_page: 200 } })
      .then((r) => {
        const live = r.data.data.filter((s) => !s.voided_at);
        setToday({ bills: live.length, total: live.reduce((t, s) => t + s.total, 0) });
      })
      .catch(() => setToday(null));
  }, [branch?.id, user?.id]); // eslint-disable-line react-hooks/exhaustive-deps

  const tile = 'flex flex-col items-center justify-center gap-2 rounded-2xl border bg-card p-6 text-center hover:bg-muted/50';
  return (
    <div className="grid gap-4 sm:grid-cols-3">
      {hasPermission('sales:create') && (
        <Link to="/pos" className={`${tile} border-accent/50 bg-accent/10 sm:col-span-2`}>
          <CashRegister className="size-12 text-accent" />
          <span className="text-xl font-semibold">Open the till</span>
          <span className="text-sm text-muted-foreground">Scan or search to start a bill</span>
        </Link>
      )}
      <div className="grid gap-4">
        <Link to="/stock-check" className={tile}>
          <Scan className="size-8 text-muted-foreground" />
          <span className="font-medium">Price & stock check</span>
        </Link>
        {today && (
          <Link to="/sales" className={tile}>
            <Receipt className="size-8 text-muted-foreground" />
            <span className="font-medium">My bills today: {today.bills}</span>
            <span className="text-lg font-semibold tabular-nums">{formatPKR(today.total)}</span>
          </Link>
        )}
      </div>
    </div>
  );
}
