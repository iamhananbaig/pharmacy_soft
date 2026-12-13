import { useEffect, useState } from 'react';
import { useLocation, useNavigate } from 'react-router';
import { Bank, CaretRight, CashRegister, ChartLine, DotsThree, GearSix, House, Package, Pill, Truck, type Icon } from '@phosphor-icons/react';
import { cn } from '@/lib/utils';
import { GROUP_TONE } from '@/lib/tones';
import {
  SidebarGroup,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  SidebarMenuSub,
  SidebarMenuSubButton,
  SidebarMenuSubItem,
  useSidebar,
} from '@/components/ui/sidebar';
import { NAV_GROUPS, type NavGroup, type NavItem } from '@/lib/navigation';

const MORE_KEY = 'nav-more';

const GROUP_ICON: Record<NavGroup, Icon> = {
  Home: House, Sell: CashRegister, Catalogue: Pill, Stock: Package, Purchasing: Truck, Accounts: Bank, Insights: ChartLine, Admin: GearSix,
};

/** Sub-menu rows: a real button (keyboard), the size of a menu row on a tablet. */
const SUB_ROW = 'h-8 w-full cursor-pointer data-[size=md]:text-sm data-active:font-semibold';

/**
 * Sidebar: one row per section (Sell, Catalogue, Stock…), and only one section open at a time —
 * the one holding the page you are on, until you open another. A section with a single page is
 * just that page. Pages used now and then (`rare`) sit under the section's "More".
 * With the sidebar shrunk to icons there are no titles to open, so every page shows.
 */
export function NavMain({ items }: { items: NavItem[] }) {
  const location = useLocation();
  const navigate = useNavigate();
  const { setOpenMobile, state, isMobile } = useSidebar();
  const isActive = (item: NavItem) => location.pathname === item.path || (item.path !== '/' && location.pathname.startsWith(`${item.path}/`));
  const current = items.find(isActive)?.group ?? null;

  const [open, setOpen] = useState<NavGroup | null>(current);
  // Moving to a page opens its section (and closes the one opened by hand).
  useEffect(() => { if (current) setOpen(current); }, [current]);

  const [more, setMore] = useState<string[]>(() => {
    try { return JSON.parse(localStorage.getItem(MORE_KEY) ?? '[]') as string[]; } catch { return []; }
  });
  const toggleMore = (group: string) => setMore((m) => {
    const next = m.includes(group) ? m.filter((g) => g !== group) : [...m, group];
    localStorage.setItem(MORE_KEY, JSON.stringify(next));
    return next;
  });

  const go = (item: NavItem) => { navigate(item.path); setOpenMobile(false); };

  if (!isMobile && state === 'collapsed') {
    return (
      <SidebarGroup className="py-1">
        <SidebarMenu>
          {items.map((item) => {
            const ItemIcon = item.icon;
            const active = isActive(item);
            return (
              <SidebarMenuItem key={item.path}>
                <SidebarMenuButton isActive={active} tooltip={item.label} onClick={() => go(item)}>
                  <ItemIcon className={cn('size-4', GROUP_TONE[item.group].icon)} weight={active ? 'fill' : 'duotone'} />
                  <span>{item.label}</span>
                </SidebarMenuButton>
              </SidebarMenuItem>
            );
          })}
        </SidebarMenu>
      </SidebarGroup>
    );
  }

  return (
    <SidebarGroup className="py-2">
      <SidebarMenu className="gap-0.5">
        {NAV_GROUPS.map((group) => {
          const groupItems = items.filter((i) => i.group === group);
          if (groupItems.length === 0) return null;
          const tone = GROUP_TONE[group];

          // A one-page section is just that page.
          if (groupItems.length === 1) {
            const item = groupItems[0];
            const ItemIcon = item.icon;
            const active = isActive(item);
            return (
              <SidebarMenuItem key={group}>
                <SidebarMenuButton isActive={active} className="h-9 text-sm data-active:font-semibold" onClick={() => go(item)}>
                  <span className={cn('flex size-6 shrink-0 items-center justify-center rounded-md', tone.chip)}><ItemIcon className="size-4" weight={active ? 'fill' : 'duotone'} /></span>
                  <span>{item.label}</span>
                </SidebarMenuButton>
              </SidebarMenuItem>
            );
          }

          const isOpen = open === group;
          const GroupIcon = GROUP_ICON[group];
          const tucked = groupItems.filter((i) => i.rare && !isActive(i));
          const showMore = more.includes(group);
          const shown = showMore ? groupItems : groupItems.filter((i) => !tucked.includes(i));
          return (
            <SidebarMenuItem key={group}>
              <SidebarMenuButton aria-expanded={isOpen} className={cn('h-9 text-sm', current === group && 'font-semibold')}
                onClick={() => setOpen(isOpen ? null : group)}>
                <span className={cn('flex size-6 shrink-0 items-center justify-center rounded-md', tone.chip)}><GroupIcon className="size-4" weight="duotone" /></span>
                <span className="flex-1">{group}</span>
                <CaretRight className={cn('size-3.5 text-muted-foreground transition-transform', isOpen && 'rotate-90')} />
              </SidebarMenuButton>
              {isOpen && (
                <SidebarMenuSub className="mt-0.5 mb-1.5 ml-5.5 mr-0">
                  {shown.map((item) => {
                    const ItemIcon = item.icon;
                    const active = isActive(item);
                    return (
                      <SidebarMenuSubItem key={item.path}>
                        <SidebarMenuSubButton render={<button type="button" />} isActive={active} className={SUB_ROW} onClick={() => go(item)}>
                          <span className={cn('flex shrink-0', tone.icon)}><ItemIcon className="size-4" weight={active ? 'fill' : 'duotone'} /></span>
                          <span>{item.label}</span>
                        </SidebarMenuSubButton>
                      </SidebarMenuSubItem>
                    );
                  })}
                  {tucked.length > 0 && (
                    <SidebarMenuSubItem>
                      <SidebarMenuSubButton render={<button type="button" />} className={cn(SUB_ROW, 'text-muted-foreground data-[size=md]:text-xs')} onClick={() => toggleMore(group)} aria-expanded={showMore}>
                        <span className="flex shrink-0"><DotsThree className="size-4" weight="bold" /></span>
                        <span>{showMore ? 'Less' : `More (${tucked.length})`}</span>
                      </SidebarMenuSubButton>
                    </SidebarMenuSubItem>
                  )}
                </SidebarMenuSub>
              )}
            </SidebarMenuItem>
          );
        })}
      </SidebarMenu>
    </SidebarGroup>
  );
}
