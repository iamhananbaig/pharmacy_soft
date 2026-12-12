import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { cn } from '@/lib/utils';
import {
  CalendarX, CaretRight, CheckCircle, Coins, CreditCard, HandPalm, Package, Prohibit, Stack, Truck, Users, ClockCountdown, type Icon,
} from '@phosphor-icons/react';

interface Todo { key: string; title: string; detail: string; count: number; to: string; tone: 'bad' | 'warn' | 'info' }

const ICONS: Record<string, Icon> = {
  drawers: Coins, voids: Prohibit, discounts: HandPalm, grns: Truck, late_pos: ClockCountdown, expired: CalendarX,
  expiring: CalendarX, low: Package, refill: Stack, receivables: Users, payouts: CreditCard,
};
const TONE = {
  bad: 'bg-destructive/10 text-destructive',
  warn: 'bg-amber-500/15 text-amber-700 dark:text-amber-400',
  info: 'bg-muted text-muted-foreground',
};

/** Home: what needs someone at this branch today (GET /todo), most urgent first, each linking to its page. */
export function TodoCard({ showAllClear = false }: { showAllClear?: boolean }) {
  const { branch } = useAuth();
  const [items, setItems] = useState<Todo[] | null>(null);

  useEffect(() => {
    if (!branch) { setItems(null); return; }
    api.get<{ items: Todo[] }>('/todo').then((r) => setItems(r.data.items)).catch(() => setItems(null));
  }, [branch?.id]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!items) return null;
  if (items.length === 0) {
    return showAllClear ? (
      <div className="flex items-center gap-2 rounded-xl border bg-card px-4 py-3 text-sm text-muted-foreground">
        <CheckCircle className="size-5 text-emerald-600" weight="fill" /> Nothing waiting at {branch?.name} — all caught up.
      </div>
    ) : null;
  }
  return (
    <div className="rounded-xl border bg-card">
      <div className="flex items-center justify-between px-4 pt-3 pb-1">
        <span className="font-medium">Needs attention</span>
        <span className="text-xs text-muted-foreground">{items.length} thing{items.length === 1 ? '' : 's'} at {branch?.name}</span>
      </div>
      <ul className="grid divide-y md:grid-cols-2 md:divide-y-0">
        {items.map((t) => {
          const I = ICONS[t.key] ?? Package;
          return (
            <li key={t.key} className="md:border-t">
              <Link to={t.to} className="flex items-center gap-3 px-4 py-2.5 hover:bg-muted/40">
                <span className={cn('flex size-9 shrink-0 items-center justify-center rounded-lg', TONE[t.tone])}><I className="size-5" /></span>
                <span className="min-w-0 flex-1">
                  <span className="block text-sm font-medium">{t.title}</span>
                  <span className="block truncate text-xs text-muted-foreground">{t.detail}</span>
                </span>
                <CaretRight className="size-4 shrink-0 text-muted-foreground" />
              </Link>
            </li>
          );
        })}
      </ul>
    </div>
  );
}
