import { useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { Command, CommandDialog, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList, CommandShortcut } from '@/components/ui/command';
import { NAV_ITEMS, canSee } from '@/lib/navigation';
import { MagnifyingGlass, Pill, AddressBook, Truck, Receipt } from '@phosphor-icons/react';
import type { Paginated } from '@/types/auth';

interface Hit { id: number; name: string; detail?: string }
interface Found { products: Hit[]; customers: Hit[]; suppliers: Hit[] }
const NONE: Found = { products: [], customers: [], suppliers: [] };

/** Receipt numbers look like IW-BR1-2612-14: letters and digits with dashes, at least one digit. */
const looksLikeReceipt = (q: string) => /^[A-Za-z0-9]+(-[A-Za-z0-9]+){2,}$/.test(q) && /\d/.test(q);
const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform);

/**
 * Ctrl+K (⌘K) anywhere: jump to a page, a product (price & stock check), a customer's account,
 * a supplier's ledger, or a bill by its receipt number. Each group only shows what the user may open.
 */
export function QuickSearch() {
  const { hasPermission, branch } = useAuth();
  const navigate = useNavigate();
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState('');
  const [found, setFound] = useState<Found>(NONE);

  const pages = useMemo(() => NAV_ITEMS.filter((i) => canSee(i, hasPermission)), [hasPermission]);
  const can = (path: string) => pages.some((p) => p.path === path);
  const canProducts = can('/stock-check');
  const canCustomers = can('/customers');
  const canSuppliers = can('/supplier-balances');
  const canSales = can('/sales');

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); setOpen((o) => !o); }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);
  useEffect(() => { if (!open) { setQ(''); setFound(NONE); } }, [open]);

  const term = q.trim();
  useEffect(() => {
    if (term.length < 2) { setFound(NONE); return; }
    let live = true;
    const t = setTimeout(async () => {
      const get = <T,>(on: boolean, url: string, map: (row: T) => Hit) => on
        ? api.get<Paginated<T>>(url, { params: { search: term, per_page: 5 } }).then((r) => r.data.data.map(map)).catch(() => [])
        : Promise.resolve([] as Hit[]);
      const [products, customers, suppliers] = await Promise.all([
        get<{ id: number; display_name: string; generic: { name: string } | null; manufacturer: { name: string } | null }>(canProducts, '/products',
          (p) => ({ id: p.id, name: p.display_name, detail: [p.generic?.name, p.manufacturer?.name].filter(Boolean).join(' · ') })),
        get<{ id: number; name: string; phone?: string | null }>(canCustomers, '/customers', (c) => ({ id: c.id, name: c.name, detail: c.phone ?? undefined })),
        get<{ id: number; name: string; phone?: string | null }>(canSuppliers, '/suppliers', (s) => ({ id: s.id, name: s.name, detail: s.phone ?? undefined })),
      ]);
      if (live) setFound({ products, customers, suppliers });
    }, 200);
    return () => { live = false; clearTimeout(t); };
  }, [term, canProducts, canCustomers, canSuppliers, branch?.id]);

  const lower = term.toLowerCase();
  const pageHits = (term ? pages.filter((p) => `${p.label} ${p.group}`.toLowerCase().includes(lower)) : pages.slice(0, 8)).slice(0, 8);
  const go = (to: string) => { setOpen(false); navigate(to); };

  return (
    <>
      <button type="button" onClick={() => setOpen(true)}
        className="flex h-9 items-center gap-2 rounded-lg border bg-muted/40 px-2.5 text-sm text-muted-foreground transition-colors hover:bg-muted md:w-64 lg:w-80">
        <MagnifyingGlass className="size-4" />
        <span className="hidden md:inline">Search pages, products, bills…</span>
        <kbd className="ml-auto hidden rounded border bg-background px-1.5 font-sans text-[11px] md:inline">{isMac ? '⌘' : 'Ctrl'} K</kbd>
      </button>
      <CommandDialog open={open} onOpenChange={setOpen} title="Search" description="Pages, products, customers, suppliers and receipt numbers">
        {/* Results come from the server, so cmdk's own filtering is off. */}
        <Command shouldFilter={false}>
        <CommandInput value={q} onValueChange={setQ} placeholder="Search pages, products, customers, receipt no.…" />
        <CommandList className="max-h-[60vh]">
          <CommandEmpty>{term.length < 2 ? 'Type a page, product, customer or receipt number.' : `Nothing matches “${term}”.`}</CommandEmpty>
          {canSales && looksLikeReceipt(term) && (
            <CommandGroup heading="Receipt">
              <CommandItem value={`receipt ${term}`} onSelect={() => go(`/sales?receipt=${encodeURIComponent(term.toUpperCase())}`)}>
                <Receipt className="size-4" /> Open bill {term.toUpperCase()}
              </CommandItem>
            </CommandGroup>
          )}
          {pageHits.length > 0 && (
            <CommandGroup heading={term ? 'Pages' : 'Go to'}>
              {pageHits.map((p) => (
                <CommandItem key={p.path} value={`page ${p.path}`} onSelect={() => go(p.path)}>
                  <p.icon className="size-4" /> {p.label}
                  <CommandShortcut>{p.group}</CommandShortcut>
                </CommandItem>
              ))}
            </CommandGroup>
          )}
          <Hits heading="Products · price & stock" icon={Pill} hits={found.products} kind="product" onPick={(h) => go(`/stock-check?product=${h.id}`)} />
          <Hits heading="Customers" icon={AddressBook} hits={found.customers} kind="customer" onPick={(h) => go(`/customers/${h.id}`)} />
          <Hits heading="Suppliers · ledger" icon={Truck} hits={found.suppliers} kind="supplier" onPick={(h) => go(`/supplier-balances/${h.id}`)} />
        </CommandList>
        </Command>
      </CommandDialog>
    </>
  );
}

function Hits({ heading, icon: Icon, hits, kind, onPick }: { heading: string; icon: typeof Pill; hits: Hit[]; kind: string; onPick: (h: Hit) => void }) {
  if (!hits.length) return null;
  return (
    <CommandGroup heading={heading}>
      {hits.map((h) => (
        <CommandItem key={h.id} value={`${kind} ${h.id}`} onSelect={() => onPick(h)}>
          <Icon className="size-4" />
          <span className="truncate">{h.name}</span>
          {h.detail && <span className="ml-1 truncate text-xs text-muted-foreground">{h.detail}</span>}
        </CommandItem>
      ))}
    </CommandGroup>
  );
}

