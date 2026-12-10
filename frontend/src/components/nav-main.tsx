import { useState } from 'react';
import { useLocation, useNavigate } from 'react-router';
import { CaretDown } from '@phosphor-icons/react';
import { cn } from '@/lib/utils';
import {
  SidebarGroup,
  SidebarGroupLabel,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  useSidebar,
} from '@/components/ui/sidebar';
import { NAV_GROUPS, type NavItem } from '@/lib/navigation';

const FOLDED_KEY = 'nav-folded';

/**
 * Sidebar pages in sections (Sell · Insights · Stock · Admin); empty sections are hidden.
 * A section's title folds it away (remembered on this device); the section holding the
 * page you are on stays open.
 */
export function NavMain({ items }: { items: NavItem[] }) {
  const location = useLocation();
  const navigate = useNavigate();
  const { setOpenMobile, state, isMobile } = useSidebar();
  const [folded, setFolded] = useState<string[]>(() => {
    try { return JSON.parse(localStorage.getItem(FOLDED_KEY) ?? '[]') as string[]; } catch { return []; }
  });
  const toggle = (group: string) => setFolded((f) => {
    const next = f.includes(group) ? f.filter((g) => g !== group) : [...f, group];
    localStorage.setItem(FOLDED_KEY, JSON.stringify(next));
    return next;
  });
  const isActive = (item: NavItem) => location.pathname === item.path || (item.path !== '/' && location.pathname.startsWith(`${item.path}/`));

  return (
    <>
      {NAV_GROUPS.map((group) => {
        const groupItems = items.filter((i) => i.group === group);
        if (groupItems.length === 0) return null;
        // Icon-only sidebar has no titles to unfold with: show everything then.
        const canFold = isMobile || state === 'expanded';
        const shut = canFold && folded.includes(group) && !groupItems.some(isActive);
        return (
          <SidebarGroup key={group} className="py-1">
            <SidebarGroupLabel className="cursor-pointer select-none hover:text-sidebar-foreground" onClick={() => toggle(group)}
              role="button" aria-expanded={!shut} tabIndex={0} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(group); } }}>
              <span className="flex-1">{group}</span>
              {canFold && <CaretDown className={cn('size-3 transition-transform', shut && '-rotate-90')} />}
            </SidebarGroupLabel>
            {!shut && <SidebarMenu>
              {groupItems.map((item) => {
                const Icon = item.icon;
                const active = isActive(item);
                return (
                  <SidebarMenuItem key={item.path}>
                    <SidebarMenuButton
                      isActive={active}
                      tooltip={item.label}
                      className="text-sm data-active:font-semibold"
                      onClick={() => { navigate(item.path); setOpenMobile(false); }}
                    >
                      <Icon className="size-4" weight={active ? 'fill' : 'regular'} />
                      <span>{item.label}</span>
                    </SidebarMenuButton>
                  </SidebarMenuItem>
                );
              })}
            </SidebarMenu>}
          </SidebarGroup>
        );
      })}
    </>
  );
}
