import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { getTillSetup } from '@/lib/tillSetup';
import { PageHeader } from '@/components/PageHeader';
import { PageSpinner } from '@/components/PageSpinner';
import { cn } from '@/lib/utils';
import { ArrowRight, Barcode, CheckCircle, Circle, Wallet, Warehouse } from '@phosphor-icons/react';

export interface SetupStatus {
  dismissed: boolean;
  shop: { done: boolean };
  branches: { done: boolean; count: number; missing_details: string[] };
  catalogue: { done: boolean; products: number; priced: number; no_barcode: number };
  opening_stock: { branch_id: number; code: string; name: string; posted: number; drafts: number; has_stock: boolean; locked: boolean; done: boolean }[];
  staff: { done: boolean; users: number };
}

export interface SetupItem { key: string; title: string; detail: string; done: boolean; to: string; guided: boolean }

/** The checklist, worked out from the status and this device's till setup. */
export function setupItems(s: SetupStatus): SetupItem[] {
  const till = getTillSetup();
  const openingLeft = s.opening_stock.filter((b) => !b.done);
  return [
    { key: 'shop', title: 'Shop details and till rules', guided: true, to: '/setup/shop', done: s.shop.done,
      detail: 'Name, phone and NTN on receipts; payment methods, invoice numbers, discounts.' },
    { key: 'branches', title: 'Branches', guided: true, to: '/setup/branches', done: s.branches.done,
      detail: s.branches.count === 0 ? 'No branches yet — add the first one.' : s.branches.missing_details.length ? `${s.branches.missing_details.join(', ')}: add the address and phone (printed on receipts).` : `${s.branches.count} branch${s.branches.count === 1 ? '' : 'es'} set up.` },
    { key: 'catalogue', title: 'Products and prices', guided: true, to: '/setup/catalogue', done: s.catalogue.done,
      detail: s.catalogue.products ? `${s.catalogue.products} products, ${s.catalogue.priced} priced.` : 'Import a distributor list or add products one by one.' },
    { key: 'opening', title: 'Opening stock', guided: true, to: '/setup/opening-stock', done: openingLeft.length === 0 && s.opening_stock.length > 0,
      detail: s.opening_stock.length === 0 ? 'Add a branch first.' : openingLeft.length ? `Still to do: ${openingLeft.map((b) => b.code).join(', ')} — load, post and lock each branch's stock.` : 'Loaded and locked in every branch.' },
    { key: 'till', title: 'This till (printer and scanner)', guided: true, to: '/setup/till', done: !!till.done_at,
      detail: till.done_at ? 'This device is set up. Do it once on every tablet.' : 'Pair the receipt printer and test the barcode scanner on this device.' },
    { key: 'staff', title: 'Staff accounts', guided: true, to: '/setup/staff', done: s.staff.done,
      detail: s.staff.done ? `${s.staff.users} people can sign in.` : 'Give each person their own sign-in with the right role.' },
  ];
}

/** Guides for things not every shop needs, or not on day one. */
const OPTIONAL = [
  { to: '/setup/back-store', icon: Warehouse, title: 'Back store', detail: 'A store room for reserve stock: turn it on, move the stock across, set shelf minimums.' },
  { to: '/setup/stickers', icon: Barcode, title: 'Batch stickers', detail: 'So the till knows which batch is sold: printer, test sticker, sticker the shelves rack by rack.' },
  { to: '/setup/balances', icon: Wallet, title: 'Opening balances', detail: 'What credit customers owe you and what you owe each supplier on day one.' },
];

/** Getting started: what is set up and what is left, each with its guide. */
export function SetupPage() {
  const { branch } = useAuth();
  const [status, setStatus] = useState<SetupStatus | null>(null);

  useEffect(() => {
    api.get<SetupStatus>('/setup/status').then((r) => setStatus(r.data)).catch((err) => showErrorToast(err, 'Failed to load setup'));
  }, [branch?.id]);

  if (!status) return <PageSpinner />;
  const items = setupItems(status);
  const done = items.filter((i) => i.done).length;

  return (
    <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-3 sm:p-6">
      <PageHeader title="Getting started" description={`${done} of ${items.length} done. Each step opens a short guide; you can stop and come back any time.`} />
      <div className="h-2 overflow-hidden rounded-full bg-muted"><div className="h-full bg-accent transition-all" style={{ width: `${(done / items.length) * 100}%` }} /></div>
      <ol className="space-y-2">
        {items.map((it, i) => (
          <li key={it.key}>
            <Link to={it.to} className={cn('flex items-center gap-3 rounded-xl border bg-card p-4 hover:bg-muted/50', it.done && 'opacity-70')}>
              {it.done ? <CheckCircle className="size-6 shrink-0 text-accent" weight="fill" /> : <Circle className="size-6 shrink-0 text-muted-foreground" />}
              <div className="flex-1">
                <div className="font-medium">{i + 1}. {it.title}</div>
                <div className="text-sm text-muted-foreground">{it.detail}</div>
              </div>
              <span className="text-sm text-accent">{it.done ? 'Review' : it.guided ? 'Start' : 'Open'}<ArrowRight className="inline size-4 ml-1" /></span>
            </Link>
          </li>
        ))}
      </ol>
      <div className="space-y-2">
        <div className="text-sm font-medium">When you need them</div>
        {OPTIONAL.map((o) => (
          <Link key={o.to} to={o.to} className="flex items-center gap-3 rounded-xl border bg-card p-3 hover:bg-muted/50">
            <o.icon className="size-6 shrink-0 text-muted-foreground" />
            <div className="flex-1"><div className="font-medium">{o.title}</div><div className="text-sm text-muted-foreground">{o.detail}</div></div>
            <span className="text-sm text-accent">Start<ArrowRight className="inline size-4 ml-1" /></span>
          </Link>
        ))}
      </div>
    </div>
  );
}
