import { useEffect, useState } from 'react';
import { Link, useLocation } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { cn } from '@/lib/utils';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Bell, CaretRight, CheckCircle, Package } from '@phosphor-icons/react';
import { TODO_ICONS, TODO_TONE, type Todo } from '@/lib/todo';

/**
 * Top bar: what needs someone at this branch (the Home checklist, GET /todo) as a bell with a
 * count, red when something is urgent. Checks on every page change and once a minute.
 */
export function AttentionBell() {
  const { branch } = useAuth();
  const { pathname } = useLocation();
  const [items, setItems] = useState<Todo[]>([]);
  const [open, setOpen] = useState(false);

  useEffect(() => {
    if (!branch) { setItems([]); return; }
    let live = true;
    const load = () => api.get<{ items: Todo[] }>('/todo').then((r) => live && setItems(r.data.items)).catch(() => {});
    load();
    const t = setInterval(load, 60000);
    return () => { live = false; clearInterval(t); };
  }, [branch?.id, pathname]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!branch) return null;
  const urgent = items.some((t) => t.tone === 'bad');
  const count = items.length;

  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PopoverTrigger render={<button type="button" aria-label={count ? `${count} things need attention` : 'Nothing needs attention'}
        className="relative flex size-9 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground" />}>
        <Bell className="size-5" weight={count ? 'fill' : 'regular'} />
        {count > 0 && (
          <span className={cn('absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full px-1 text-[10px] font-semibold text-white',
            urgent ? 'bg-destructive' : 'bg-amber-500')}>{count}</span>
        )}
      </PopoverTrigger>
      <PopoverContent align="end" className="w-80 p-0">
        <div className="border-b px-4 py-3 text-sm font-medium">Needs attention · {branch.name}</div>
        {count === 0 ? (
          <div className="flex items-center gap-2 px-4 py-4 text-sm text-muted-foreground">
            <CheckCircle className="size-5 text-emerald-600" weight="fill" /> All caught up.
          </div>
        ) : (
          <ul className="max-h-96 divide-y overflow-y-auto">
            {items.map((t) => {
              const I = TODO_ICONS[t.key] ?? Package;
              return (
                <li key={t.key}>
                  <Link to={t.to} onClick={() => setOpen(false)} className="flex items-center gap-3 px-4 py-2.5 hover:bg-muted/60">
                    <span className={cn('flex size-8 shrink-0 items-center justify-center rounded-lg', TODO_TONE[t.tone])}><I className="size-4" /></span>
                    <span className="min-w-0 flex-1">
                      <span className="block text-sm font-medium">{t.title}</span>
                      <span className="block truncate text-xs text-muted-foreground">{t.detail}</span>
                    </span>
                    <CaretRight className="size-4 text-muted-foreground" />
                  </Link>
                </li>
              );
            })}
          </ul>
        )}
      </PopoverContent>
    </Popover>
  );
}
