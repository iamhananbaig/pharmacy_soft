import { useEffect, useState } from 'react';
import { useLocation, useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { formatDate, formatPKR } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Coins, X } from '@phosphor-icons/react';

interface Uncounted { days: { date: string; drawers: { user_id: number; name: string; expected_cash: number; shifts: number }[] }[] }

/**
 * For whoever closes drawers (`cash:close`): a strip on every page while a drawer of an earlier
 * day at this branch still has cash nobody counted (not on Home, whose checklist has it). Hidden for
 * the session once dismissed.
 */
export function UncountedDrawersAlert() {
  const { hasPermission, branch } = useAuth();
  const enabled = hasPermission('cash:close') && !!branch;
  const [data, setData] = useState<Uncounted | null>(null);
  const [hidden, setHidden] = useState(() => sessionStorage.getItem('uncountedDrawers.hidden'));
  const navigate = useNavigate();
  const { pathname } = useLocation();
  // Checked again on leaving Cash closing, where drawers get counted.
  const onClosingPage = pathname === '/cash-closing';

  useEffect(() => {
    if (!enabled) { setData(null); return; }
    let stop = false;
    const check = () => api.get<Uncounted>('/cash-closing/uncounted').then((r) => { if (!stop) setData(r.data); }).catch(() => {});
    check();
    const t = setInterval(check, 10 * 60 * 1000);
    return () => { stop = true; clearInterval(t); };
  }, [enabled, branch?.id, onClosingPage]);

  const days = data?.days ?? [];
  const drawers = days.flatMap((d) => d.drawers);
  const key = `${branch?.id}:${days.map((d) => d.date).join(',')}:${drawers.length}`;
  // Home lists them in its checklist.
  if (!drawers.length || hidden === key || pathname === '/') return null;
  const first = days[0];
  const names = [...new Set(drawers.map((d) => d.name))];
  return (
    <div className="flex flex-wrap items-center gap-2 border-b border-amber-500/40 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200 md:px-4 print:hidden">
      <Coins className="size-5 shrink-0" />
      <span className="min-w-0 flex-1">
        {drawers.length === 1 ? 'A drawer was' : `${drawers.length} drawers were`} not counted
        {days.length === 1 ? ` on ${formatDate(first.date)}` : ` on ${days.length} days`} — {names.slice(0, 3).join(', ')}{names.length > 3 ? '…' : ''}
        {' '}({formatPKR(drawers.reduce((t, d) => t + d.expected_cash, 0))} cash).
      </span>
      <Button size="sm" variant="outline" className="h-7" onClick={() => navigate(`/cash-closing?date=${first.date}`)}>Count now</Button>
      <button type="button" aria-label="Hide" className="rounded p-1 hover:bg-amber-100 dark:hover:bg-amber-900"
        onClick={() => { sessionStorage.setItem('uncountedDrawers.hidden', key); setHidden(key); }}><X className="size-4" /></button>
    </div>
  );
}
