import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { getTillSetup } from '@/lib/tillSetup';
import { PageHeader } from '@/components/PageHeader';
import { PageSpinner } from '@/components/PageSpinner';
import { cn } from '@/lib/utils';
import { ArrowRight, CheckCircle, Circle } from '@phosphor-icons/react';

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
    { key: 'branches', title: 'Branches', guided: false, to: '/branches', done: s.branches.done,
      detail: s.branches.missing_details.length ? `${s.branches.missing_details.join(', ')}: add the address and phone (printed on receipts).` : `${s.branches.count} branch${s.branches.count === 1 ? '' : 'es'} set up.` },
    { key: 'catalogue', title: 'Products and prices', guided: true, to: '/setup/catalogue', done: s.catalogue.done,
      detail: s.catalogue.products ? `${s.catalogue.products} products, ${s.catalogue.priced} priced.` : 'Import a distributor list or add products one by one.' },
    { key: 'opening', title: 'Opening stock', guided: true, to: '/setup/opening-stock', done: openingLeft.length === 0 && s.opening_stock.length > 0,
      detail: openingLeft.length ? `Still to do: ${openingLeft.map((b) => b.code).join(', ')} — load, post and lock each branch's stock.` : 'Loaded and locked in every branch.' },
    { key: 'till', title: 'This till (printer and scanner)', guided: true, to: '/setup/till', done: !!till.done_at,
      detail: till.done_at ? 'This device is set up. Do it once on every tablet.' : 'Pair the receipt printer and test the barcode scanner on this device.' },
    { key: 'staff', title: 'Staff accounts', guided: false, to: '/staff', done: s.staff.done,
      detail: s.staff.done ? `${s.staff.users} people can sign in.` : 'Give each person their own sign-in with the right role.' },
  ];
}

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
      <div className="rounded-xl border p-4 text-sm">
        <div className="font-medium">When you need them</div>
        <ul className="mt-1 list-disc pl-5 text-muted-foreground">
          <li><Link to="/branches" className="underline">Back store</Link> — if a branch keeps reserve stock in a store room (then Stock → Back store).</li>
          <li><Link to="/labels" className="underline">Batch stickers</Link> — so the till knows which batch is sold.</li>
          <li><Link to="/customers" className="underline">Customers</Link> and <Link to="/supplier-balances" className="underline">supplier balances</Link> — opening balances owed.</li>
        </ul>
      </div>
    </div>
  );
}
