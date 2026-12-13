import type { Icon } from '@phosphor-icons/react';
import { SealCheck, Armchair, HandCoins, Invoice, Percent, Stamp, CreditCard, Bank, Money, TrendUp, Files, Scales, TreeStructure, BookOpen, Database, HandPalm, Gift, RocketLaunch, Warehouse, CheckSquareOffset, CalendarCheck, ChartLine, DeviceMobile, AddressBook, CashRegister, Coins, Prohibit, Receipt, Storefront, ArrowUUpLeft, ClipboardText, ListChecks, TrayArrowDown, Wallet, Barcode, Buildings, CalendarX, ChartBar, Notebook, Package, Scan, SlidersHorizontal, Stack, ClockCounterClockwise, FileArrowUp, FlowArrow, GearSix, House, ListBullets, Pill, Shield, Tag, Truck, Users } from '@phosphor-icons/react';

export interface NavItem {
  path: string;
  label: string;
  /** User needs ANY of these permissions; empty = every signed-in user. */
  permission: string[];
  icon: Icon;
  /** Shown in the phone bottom bar (most-used pages for counter staff). */
  mobileTab?: boolean;
  /** Shorter label for the phone bottom bar. */
  short?: string;
  /** Sidebar section. */
  group: NavGroup;
}

export type NavGroup = 'Home' | 'Sell' | 'Catalogue' | 'Stock' | 'Purchasing' | 'Accounts' | 'Insights' | 'Admin';
/** Sidebar section order. */
export const NAV_GROUPS: NavGroup[] = ['Home', 'Sell', 'Catalogue', 'Stock', 'Purchasing', 'Accounts', 'Insights', 'Admin'];

/** Single source of truth for pages: drives the sidebar, the phone tab bar and route guards. */
export const NAV_ITEMS: NavItem[] = [
  { path: '/', label: 'Home', permission: [], icon: House, mobileTab: true, group: 'Home' },
  { path: '/pos', label: 'POS', permission: ['sales:create'], icon: CashRegister, mobileTab: true, group: 'Sell' },
  { path: '/stock-check', label: 'Price & stock check', short: 'Price check', permission: ['products:view'], icon: Scan, mobileTab: true, group: 'Sell' },
  { path: '/sales', label: 'Sales', permission: ['sales:create', 'sales:view', 'sales:return'], icon: Receipt, group: 'Sell' },
  { path: '/approvals', label: 'Discount approvals', permission: ['sales:create', 'sales:discount-override'], icon: HandPalm, group: 'Sell' },
  { path: '/voids', label: 'Void & return requests', short: 'Requests', permission: ['sales:create', 'sales:void-approve', 'sales:return', 'sales:return-approve'], icon: Prohibit, group: 'Sell' },
  { path: '/cash-closing', label: 'Cash closing', permission: ['cash:close'], icon: Coins, group: 'Sell' },
  { path: '/day-end', label: 'Day end', permission: ['reports:view', 'cash:close'], icon: CalendarCheck, group: 'Sell' },
  { path: '/customers', label: 'Customers', permission: ['customers:view', 'customers:manage'], icon: AddressBook, group: 'Sell' },
  { path: '/receivables', label: 'Receivables', permission: ['customers:view'], icon: Storefront, group: 'Sell' },
  { path: '/products', label: 'Products', permission: ['products:view'], icon: Pill, group: 'Catalogue' },
  { path: '/price-lists', label: 'Price lists', permission: ['products:view'], icon: Tag, group: 'Catalogue' },
  { path: '/deals', label: 'Deals', permission: ['products:view', 'deals:manage'], icon: Gift, group: 'Catalogue' },
  { path: '/labels', label: 'Labels', permission: ['products:view'], icon: Barcode, group: 'Catalogue' },
  { path: '/import', label: 'Import product list', permission: ['catalog:import'], icon: FileArrowUp, group: 'Catalogue' },
  { path: '/suppliers', label: 'Suppliers', permission: ['suppliers:view', 'suppliers:manage'], icon: Truck, group: 'Catalogue' },
  { path: '/catalogue-setup', label: 'Generics & makers', permission: ['products:view'], icon: ListBullets, group: 'Catalogue' },
  { path: '/stock', label: 'Stock', permission: ['stock:view'], icon: Package, mobileTab: true, group: 'Stock' },
  { path: '/expiry', label: 'Expiry', permission: ['stock:view'], icon: CalendarX, group: 'Stock' },
  { path: '/shelf-count', label: 'Shelf count', permission: ['stock:adjust'], icon: CheckSquareOffset, group: 'Stock' },
  { path: '/back-store', label: 'Back store', permission: ['stock:adjust'], icon: Warehouse, group: 'Stock' },
  { path: '/stock-levels', label: 'Stock levels', permission: ['stock:levels'], icon: ChartBar, group: 'Stock' },
  { path: '/adjustments', label: 'Adjustments', permission: ['stock:view'], icon: SlidersHorizontal, group: 'Stock' },
  { path: '/opening-stock', label: 'Opening stock', permission: ['stock:opening-import'], icon: Stack, group: 'Stock' },
  { path: '/stock-ledger', label: 'Stock ledger', permission: ['stock:view'], icon: Notebook, group: 'Stock' },
  { path: '/grns', label: 'Goods received', permission: ['purchases:view'], icon: TrayArrowDown, group: 'Purchasing' },
  { path: '/reorder', label: 'Short list', permission: ['purchases:view'], icon: ListChecks, group: 'Purchasing' },
  { path: '/purchase-orders', label: 'Purchase orders', permission: ['purchases:view'], icon: ClipboardText, group: 'Purchasing' },
  { path: '/purchase-returns', label: 'Purchase returns', permission: ['purchases:view'], icon: ArrowUUpLeft, group: 'Purchasing' },
  { path: '/supplier-balances', label: 'Supplier balances', permission: ['suppliers:ledger'], icon: Wallet, group: 'Purchasing' },
  { path: '/vouchers-to-post', label: 'Vouchers to post', permission: ['accounts:view'], icon: Stamp, group: 'Accounts' },
  { path: '/vouchers', label: 'Vouchers', permission: ['accounts:view'], icon: Files, group: 'Accounts' },
  { path: '/expenses', label: 'Expenses', permission: ['accounts:view'], icon: HandCoins, group: 'Accounts' },
  { path: '/fixed-assets', label: 'Fixed assets', permission: ['accounts:view'], icon: Armchair, group: 'Accounts' },
  { path: '/supplier-invoices', label: 'Supplier invoices', permission: ['accounts:view', 'purchases:view'], icon: Invoice, group: 'Accounts' },
  { path: '/withholding', label: 'Withholding tax', permission: ['accounts:view'], icon: Percent, group: 'Accounts' },
  { path: '/accounts', label: 'Chart of accounts', permission: ['accounts:view'], icon: TreeStructure, group: 'Accounts' },
  { path: '/settlements', label: 'Card & wallet payouts', permission: ['accounts:view'], icon: CreditCard, group: 'Accounts' },
  { path: '/profit-loss', label: 'Profit & loss', permission: ['accounts:view'], icon: TrendUp, group: 'Accounts' },
  { path: '/balance-sheet', label: 'Balance sheet', permission: ['accounts:view'], icon: Bank, group: 'Accounts' },
  { path: '/cash-bank', label: 'Cash & bank', permission: ['accounts:view'], icon: Money, group: 'Accounts' },
  { path: '/bank-reconciliation', label: 'Bank reconciliation', permission: ['accounts:view'], icon: SealCheck, group: 'Accounts' },
  { path: '/trial-balance', label: 'Trial balance', permission: ['accounts:view'], icon: Scales, group: 'Accounts' },
  { path: '/accounts-settings', label: 'Accounts settings', permission: ['accounts:view'], icon: SlidersHorizontal, group: 'Accounts' },
  { path: '/reports', label: 'Reports', permission: ['reports:view'], icon: ChartLine, group: 'Insights' },
  { path: '/guide', label: 'User guide', permission: [], icon: BookOpen, group: 'Insights' },
  { path: '/how-it-works', label: 'How it works', permission: [], icon: FlowArrow, group: 'Insights' },
  { path: '/setup', label: 'Getting started', permission: ['settings:view', 'settings:edit'], icon: RocketLaunch, group: 'Admin' },
  { path: '/staff', label: 'Staff', permission: ['users:view'], icon: Users, group: 'Admin' },
  { path: '/roles', label: 'Roles & Permissions', permission: ['roles:manage'], icon: Shield, group: 'Admin' },
  { path: '/branches', label: 'Branches', permission: ['branches:manage'], icon: Buildings, group: 'Admin' },
  { path: '/devices', label: 'Devices', permission: ['devices:manage'], icon: DeviceMobile, group: 'Admin' },
  { path: '/till-settings', label: 'Till & receipt', permission: ['settings:view', 'settings:edit'], icon: Receipt, group: 'Admin' },
  { path: '/backups', label: 'Backup & restore', permission: ['backups:manage'], icon: Database, group: 'Admin' },
  { path: '/settings', label: 'Settings', permission: ['settings:view', 'settings:edit'], icon: GearSix, group: 'Admin' },
  { path: '/activity', label: 'Activity Log', permission: ['activity:view'], icon: ClockCounterClockwise, group: 'Admin' },
];

export function canSee(item: NavItem, hasPermission: (p: string) => boolean): boolean {
  return item.permission.length === 0 || item.permission.some(hasPermission);
}

/** The page for a path; a detail path (`/grns/12`) belongs to its list page (`/grns`). */
export function navItemFor(path: string): NavItem | undefined {
  return NAV_ITEMS.find((i) => i.path === path)
    ?? NAV_ITEMS.filter((i) => i.path !== '/' && path.startsWith(`${i.path}/`)).sort((a, b) => b.path.length - a.path.length)[0];
}
