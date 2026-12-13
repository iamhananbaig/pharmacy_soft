import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';

interface StatusBadgeProps {
  status: string;
  variant?: 'default' | 'secondary' | 'outline' | 'destructive';
  className?: string;
}

const statusVariants: Record<string, 'default' | 'secondary' | 'outline' | 'destructive'> = {
  active: 'default',
  inactive: 'secondary',
  'super-admin': 'default',
  admin: 'default',
  'branch-manager': 'outline',
  pharmacist: 'outline',
  cashier: 'outline',
  'store-keeper': 'secondary',
  accountant: 'outline',
};

/** Statuses read the same everywhere: green = fine / done, amber = needs a look, red = a problem. */
const TONES = {
  good: 'border-transparent bg-emerald-500/12 text-emerald-700 dark:bg-emerald-400/15 dark:text-emerald-300',
  warn: 'border-transparent bg-amber-500/15 text-amber-800 dark:bg-amber-400/15 dark:text-amber-300',
  bad: 'border-transparent bg-red-500/12 text-red-700 dark:bg-red-400/15 dark:text-red-300',
};
const TONE_OF: Record<string, keyof typeof TONES> = Object.fromEntries([
  ...['active', 'in stock', 'posted', 'paid', 'approved', 'completed', 'received', 'found', 'open'].map((s) => [s, 'good']),
  ...['low', 'low stock', 'pending', 'draft', 'part received', 'partial', 'sent', 'slow', 'overdue', 'invoice pending', 'on hold', 'not open yet'].map((s) => [s, 'warn']),
  ...['out of stock', 'out', 'expired', 'rejected', 'voided', 'void', 'cancelled', 'blocked', 'dead'].map((s) => [s, 'bad']),
]);

export function StatusBadge({ status, variant, className }: StatusBadgeProps) {
  const tone = TONE_OF[status.toLowerCase()];
  const v = variant || statusVariants[status.toLowerCase()] || 'secondary';
  return (
    <Badge variant={v} className={cn('capitalize', tone && TONES[tone], className)}>
      {status}
    </Badge>
  );
}
