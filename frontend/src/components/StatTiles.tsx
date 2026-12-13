import { cn } from '@/lib/utils';
import { HUE_CHIP } from '@/lib/tones';
import type { Icon } from '@phosphor-icons/react';

export interface StatTile {
  key: string;
  label: string;
  value: string;
  sub?: string;
  icon: Icon;
  /** Colours the figure when it needs attention (only when it isn't zero). */
  tone?: 'good' | 'warn' | 'bad';
  /** Clicking the tile filters the list; clicking the active one clears the filter. */
  onClick?: () => void;
  active?: boolean;
  /** No action behind it: zero / nothing to look at. */
  quiet?: boolean;
}

const TONE = {
  good: 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-300',
  warn: 'bg-amber-500/15 text-amber-700 dark:text-amber-300',
  bad: 'bg-red-500/12 text-red-700 dark:text-red-300',
};

/** A row of figures above a list (Stock, Goods received, Customers): each can act as a filter. */
export function StatTiles({ tiles }: { tiles: StatTile[] }) {
  return (
    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
      {tiles.map((t) => {
        // Each tile keeps its colour; a quiet one (nothing to look at) is just paler.
        const tone = cn(t.tone ? TONE[t.tone] : HUE_CHIP.brand, t.quiet && 'opacity-55 saturate-50');
        const figure = !t.quiet && t.tone === 'bad' ? 'text-red-700 dark:text-red-300' : !t.quiet && t.tone === 'warn' ? 'text-amber-700 dark:text-amber-300' : /Rs\./.test(t.value) ? 'money' : '';
        const body = (
          <>
            <div className="flex items-center gap-2">
              <span className={cn('flex size-8 items-center justify-center rounded-lg', tone)}><t.icon weight="duotone" className="size-4.5" /></span>
              <span className="text-sm text-muted-foreground">{t.label}</span>
            </div>
            <div className={cn('mt-2 text-2xl font-semibold tabular-nums tracking-tight', figure)}>{t.value}</div>
            {t.sub && <div className="mt-0.5 truncate text-xs text-muted-foreground">{t.sub}</div>}
          </>
        );
        const base = 'rounded-xl border bg-card p-4 text-left shadow-xs';
        return t.onClick ? (
          <button key={t.key} type="button" onClick={t.onClick} aria-pressed={t.active}
            className={cn(base, 'transition-colors hover:border-primary/40 hover:bg-primary/[0.03]', t.active && 'border-primary ring-2 ring-primary/20')}>
            {body}
          </button>
        ) : <div key={t.key} className={base}>{body}</div>;
      })}
    </div>
  );
}
