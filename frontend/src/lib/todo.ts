import {
  CalendarX, Coins, CreditCard, HandPalm, Package, Prohibit, Stack, Truck, Users, ClockCountdown, ArrowUUpLeft, type Icon,
} from '@phosphor-icons/react';

/** One line of the branch checklist (GET /todo): Home's card and the bell in the top bar. */
export interface Todo { key: string; title: string; detail: string; count: number; to: string; tone: 'bad' | 'warn' | 'info' }

export const TODO_ICONS: Record<string, Icon> = {
  drawers: Coins, voids: Prohibit, returns: ArrowUUpLeft, discounts: HandPalm, grns: Truck, late_pos: ClockCountdown, expired: CalendarX,
  expiring: CalendarX, low: Package, refill: Stack, receivables: Users, payouts: CreditCard,
};

export const TODO_TONE = {
  bad: 'bg-destructive/10 text-destructive',
  warn: 'bg-amber-500/15 text-amber-700 dark:text-amber-400',
  info: 'bg-muted text-muted-foreground',
};
