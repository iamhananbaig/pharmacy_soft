import { Outlet, useNavigate, useLocation } from 'react-router';
import { useAuth } from '@/contexts/AuthContext';
import { BranchSwitcher } from '@/components/BranchSwitcher';
import { ApprovalAlert } from '@/components/ApprovalAlert';
import { UncountedDrawersAlert } from '@/components/UncountedDrawersAlert';
import { QuickSearch } from '@/components/QuickSearch';
import { AttentionBell } from '@/components/AttentionBell';
import {
  SidebarProvider,
  Sidebar,
  SidebarContent,
  SidebarHeader,
  SidebarFooter,
  SidebarInset,
  SidebarRail,
  SidebarMenu,
  SidebarMenuItem,
  SidebarMenuButton,
  SidebarTrigger,
} from '@/components/ui/sidebar';
import {
  Breadcrumb,
  BreadcrumbList,
  BreadcrumbItem,
  BreadcrumbLink,
  BreadcrumbPage,
  BreadcrumbSeparator,
} from '@/components/ui/breadcrumb';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { FirstAidKit } from '@phosphor-icons/react';
import { NAV_ITEMS, canSee, navItemFor } from '@/lib/navigation';
import { MobileTabBar } from '@/components/MobileTabBar';

/**
 * The sidebar as the user last left it (the sidebar saves `sidebar_state` in a cookie);
 * the first time, open on wide screens and folded to icons on tablets (< 1280 px), where
 * the pages need the width.
 */
function sidebarStartsOpen(): boolean {
  const saved = document.cookie.match(/(?:^|;\s*)sidebar_state=(true|false)/);
  return saved ? saved[1] === 'true' : window.innerWidth >= 1280;
}

export function Layout() {
  const { user, logout, hasPermission } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();

  const filteredNav = NAV_ITEMS.filter((item) => canSee(item, hasPermission));

  const currentPage = navItemFor(location.pathname);
  const currentPageLabel = currentPage?.label ?? 'Page';

  const handleLogout = async () => {
    await logout();
    navigate('/login');
  };

  return (
    <SidebarProvider defaultOpen={sidebarStartsOpen()}>
      <Sidebar collapsible="icon">
        <SidebarHeader>
          <SidebarMenu>
            <SidebarMenuItem>
              <SidebarMenuButton size="lg" onClick={() => navigate('/')}>
                <div className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-sidebar-primary text-sidebar-primary-foreground">
                  <FirstAidKit weight="duotone" className="size-5" />
                </div>
                <div className="grid flex-1 text-left text-sm leading-tight">
                  <span className="truncate font-semibold" title={user?.shop_name}>{user?.shop_name?.trim() || 'Pharmacy'}</span>
                  <span className="truncate text-xs text-muted-foreground">Pharmacy management</span>
                </div>
              </SidebarMenuButton>
            </SidebarMenuItem>
          </SidebarMenu>
        </SidebarHeader>
        <SidebarContent>
          <NavMain items={filteredNav} />
        </SidebarContent>
        <SidebarFooter>
          <NavUser user={{ name: user?.name ?? '', email: user?.email ?? '' }} onLogout={handleLogout} />
        </SidebarFooter>
        <SidebarRail />
      </Sidebar>
      {/* Fixed to the viewport so the header stays put and the content area below
          is the one scroll container — lets pages (POS) pin panels like the cart. */}
      <SidebarInset className="h-dvh overflow-hidden print:h-auto print:overflow-visible">
        <header className="print:hidden sticky top-0 z-30 flex h-12 md:h-16 shrink-0 items-center gap-2 border-b md:border-b-0 bg-background transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:md:h-12">
          <div className="flex min-w-0 items-center gap-2 px-3 md:px-4">
            <SidebarTrigger size="icon" className="-ml-1.5 text-muted-foreground hover:text-foreground" />
            <span aria-hidden className="mr-1.5 h-5 w-px shrink-0 bg-border" />
            <Breadcrumb>
              <BreadcrumbList>
                {location.pathname !== '/' && (
                  <>
                    <BreadcrumbItem className="hidden md:block">
                      <BreadcrumbLink onClick={() => navigate('/')}>Home</BreadcrumbLink>
                    </BreadcrumbItem>
                    <BreadcrumbSeparator className="hidden md:block" />
                  </>
                )}
                <BreadcrumbItem>
                  <BreadcrumbPage className="block max-w-[38vw] truncate md:max-w-none">{currentPageLabel}</BreadcrumbPage>
                </BreadcrumbItem>
              </BreadcrumbList>
            </Breadcrumb>
          </div>
          <div className="ml-auto flex items-center gap-1 px-2 md:gap-2 md:px-4">
            <QuickSearch />
            <AttentionBell />
            <BranchSwitcher />
          </div>
        </header>
        <UncountedDrawersAlert />
        {/* Bottom padding on phones keeps content clear of the tab bar */}
        <div className="flex-1 min-h-0 overflow-auto pb-[calc(4rem+env(safe-area-inset-bottom))] md:pb-0 print:overflow-visible print:pb-0">
          <Outlet />
        </div>
        <MobileTabBar />
        <ApprovalAlert />
      </SidebarInset>
    </SidebarProvider>
  );
}
