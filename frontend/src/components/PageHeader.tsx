import type { ReactNode } from 'react';
import { useLocation } from 'react-router';
import { NAV_ITEMS } from '@/lib/navigation';
import { GROUP_TONE } from '@/lib/tones';
import { cn } from '@/lib/utils';

interface PageHeaderProps {
  title: string;
  description?: string;
  action?: ReactNode;
}

/** The page this address belongs to (longest matching menu path), for its icon and section colour. */
function pageFor(pathname: string) {
  return NAV_ITEMS
    .filter((i) => (i.path === '/' ? pathname === '/' : pathname === i.path || pathname.startsWith(i.path + '/')))
    .sort((a, b) => b.path.length - a.path.length)[0];
}

export function PageHeader({ title, description, action }: PageHeaderProps) {
  const page = pageFor(useLocation().pathname);
  const Icon = page?.icon;
  return (
    <div className="flex items-start justify-between gap-4">
      <div className="flex min-w-0 items-start gap-3">
        {Icon && (
          <span className={cn('mt-0.5 hidden size-10 shrink-0 items-center justify-center rounded-xl sm:flex', GROUP_TONE[page.group].chip)}>
            <Icon weight="duotone" className="size-5.5" />
          </span>
        )}
        <div className="min-w-0">
          <h1 className="text-2xl font-bold tracking-tight">{title}</h1>
          {description && <p className="text-muted-foreground mt-1">{description}</p>}
        </div>
      </div>
      {action && <div className="shrink-0">{action}</div>}
    </div>
  );
}
