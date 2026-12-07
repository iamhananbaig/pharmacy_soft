import { formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';

/** Expiry date in red once expired, amber within 90 days, with days left. */
export function ExpiryText({ date, days }: { date: string | null; days?: number | null }) {
  if (!date) return <span className="text-muted-foreground">No expiry</span>;
  const d = days ?? Math.round((new Date(`${date}T23:59:59`).getTime() - Date.now()) / 86_400_000);
  return (
    <span className={cn(d < 0 ? 'text-destructive font-medium' : d <= 90 ? 'text-amber-600 dark:text-amber-400' : '')}>
      {formatDate(date)}{d < 0 ? ' (expired)' : d <= 90 ? ` (${d}d)` : ''}
    </span>
  );
}
