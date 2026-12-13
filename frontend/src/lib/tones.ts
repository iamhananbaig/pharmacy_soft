import type { NavGroup } from './navigation';

/**
 * One colour per menu section, so a page's icon in the menu and next to its title tells you
 * where you are. Status colours (green / amber / red) stay in StatusBadge and mean status only.
 * Class names are written out in full for Tailwind.
 */
export const GROUP_TONE: Record<NavGroup, { icon: string; chip: string }> = {
  Home: { icon: 'text-emerald-600 dark:text-emerald-400', chip: 'bg-emerald-500/12 text-emerald-700 dark:bg-emerald-400/15 dark:text-emerald-300' },
  Sell: { icon: 'text-sky-600 dark:text-sky-400', chip: 'bg-sky-500/12 text-sky-700 dark:bg-sky-400/15 dark:text-sky-300' },
  Catalogue: { icon: 'text-violet-600 dark:text-violet-400', chip: 'bg-violet-500/12 text-violet-700 dark:bg-violet-400/15 dark:text-violet-300' },
  Stock: { icon: 'text-teal-600 dark:text-teal-400', chip: 'bg-teal-500/12 text-teal-700 dark:bg-teal-400/15 dark:text-teal-300' },
  Purchasing: { icon: 'text-orange-600 dark:text-orange-400', chip: 'bg-orange-500/12 text-orange-700 dark:bg-orange-400/15 dark:text-orange-300' },
  Accounts: { icon: 'text-indigo-600 dark:text-indigo-400', chip: 'bg-indigo-500/12 text-indigo-700 dark:bg-indigo-400/15 dark:text-indigo-300' },
  Insights: { icon: 'text-fuchsia-600 dark:text-fuchsia-400', chip: 'bg-fuchsia-500/12 text-fuchsia-700 dark:bg-fuchsia-400/15 dark:text-fuchsia-300' },
  Admin: { icon: 'text-slate-500 dark:text-slate-400', chip: 'bg-slate-500/12 text-slate-700 dark:bg-slate-400/15 dark:text-slate-300' },
};

/** Fixed hues for figure tiles that aren't a status (Home figures, Stock value…). */
export const HUE_CHIP = {
  brand: 'bg-primary/12 text-primary dark:bg-primary/18',
  sky: GROUP_TONE.Sell.chip,
  violet: GROUP_TONE.Catalogue.chip,
  teal: GROUP_TONE.Stock.chip,
  orange: GROUP_TONE.Purchasing.chip,
  indigo: GROUP_TONE.Accounts.chip,
};
export type Hue = keyof typeof HUE_CHIP;
