import type { Icon } from '@phosphor-icons/react';
import { Barcode, Buildings, ClockCounterClockwise, FileArrowUp, GearSix, House, ListBullets, Pill, Shield, Tag, Truck, Users } from '@phosphor-icons/react';

export interface NavItem {
  path: string;
  label: string;
  /** User needs ANY of these permissions; empty = every signed-in user. */
  permission: string[];
  icon: Icon;
  /** Shown in the phone bottom bar (most-used pages for counter staff). */
  mobileTab?: boolean;
  /** Sidebar section. */
  group: NavGroup;
}

export type NavGroup = 'Home' | 'Sell' | 'Catalogue' | 'Stock' | 'Insights' | 'Admin';
/** Sidebar section order. */
export const NAV_GROUPS: NavGroup[] = ['Home', 'Sell', 'Catalogue', 'Stock', 'Insights', 'Admin'];

/** Single source of truth for pages: drives the sidebar, the phone tab bar and route guards. */
export const NAV_ITEMS: NavItem[] = [
  { path: '/', label: 'Home', permission: [], icon: House, mobileTab: true, group: 'Home' },
  { path: '/products', label: 'Products', permission: ['products:view'], icon: Pill, mobileTab: true, group: 'Catalogue' },
  { path: '/price-lists', label: 'Price lists', permission: ['products:view'], icon: Tag, group: 'Catalogue' },
  { path: '/labels', label: 'Labels', permission: ['products:view'], icon: Barcode, group: 'Catalogue' },
  { path: '/import', label: 'Import product list', permission: ['catalog:import'], icon: FileArrowUp, group: 'Catalogue' },
  { path: '/suppliers', label: 'Suppliers', permission: ['suppliers:view', 'suppliers:manage'], icon: Truck, group: 'Catalogue' },
  { path: '/catalogue-setup', label: 'Generics & makers', permission: ['products:view'], icon: ListBullets, group: 'Catalogue' },
  { path: '/staff', label: 'Staff', permission: ['users:view'], icon: Users, group: 'Admin' },
  { path: '/roles', label: 'Roles & Permissions', permission: ['roles:manage'], icon: Shield, group: 'Admin' },
  { path: '/branches', label: 'Branches', permission: ['branches:manage'], icon: Buildings, group: 'Admin' },
  { path: '/settings', label: 'Settings', permission: ['settings:view', 'settings:edit'], icon: GearSix, group: 'Admin' },
  { path: '/activity', label: 'Activity Log', permission: ['activity:view'], icon: ClockCounterClockwise, group: 'Admin' },
];

export function canSee(item: NavItem, hasPermission: (p: string) => boolean): boolean {
  return item.permission.length === 0 || item.permission.some(hasPermission);
}

export function navItemFor(path: string): NavItem | undefined {
  return NAV_ITEMS.find((i) => i.path === path);
}
