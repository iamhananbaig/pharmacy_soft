import { Combobox, ComboboxCollection, ComboboxContent, ComboboxEmpty, ComboboxGroup, ComboboxInput, ComboboxItem, ComboboxLabel, ComboboxList } from '@/components/ui/combobox';
import { cn } from '@/lib/utils';

export interface PickerRate {
  id: number; tax: string; kind: 'income' | 'sales'; section: string | null; tax_code: string | null; description: string | null;
  entities: string[]; filer_rate: number; non_filer_rate: number;
}

/** A rate as listed under one entity branch (a rate for all entity types is under both). */
interface RateItem { key: string; rate: PickerRate }
interface RateGroup { value: string; kind: 'income' | 'sales'; entity: string; first: boolean; items: RateItem[] }

const KIND = { income: 'Income tax', sales: 'Sales tax' } as const;
const ENTITY_GROUPS = [
  { key: 'individual', label: 'AOP / Sole proprietor', match: (e: string[]) => !e.length || e.includes('aop') || e.includes('sole_proprietor') },
  { key: 'company', label: 'Company', match: (e: string[]) => !e.length || e.includes('company') },
];
// Income tax: filer % / non-filer %; sales tax: one rate.
const rateText = (r: PickerRate) => `${r.tax_code ?? r.section ?? r.description ?? r.tax} — ${r.kind === 'income' ? `${r.filer_rate}% / ${r.non_filer_rate}%` : `${r.filer_rate}%`}`;

/**
 * Searchable withholding rate picker, as a tree: Income tax / Sales tax → AOP / Sole proprietor, Company →
 * code — filer % / non-filer % (sales tax: its one %), with section and description to search by. Rates for every entity type show
 * under both branches.
 */
export function RatePicker({ rates, value, onChange, className }: { rates: PickerRate[]; value: number | null; onChange: (id: number | null) => void; className?: string }) {
  const groups: RateGroup[] = [];
  for (const kind of ['income', 'sales'] as const) {
    let first = true;
    for (const g of ENTITY_GROUPS) {
      const items = rates.filter((r) => r.kind === kind && g.match(r.entities)).map((r) => ({ key: `${g.key}-${r.id}`, rate: r }));
      if (items.length) {
        groups.push({ value: `${KIND[kind]} · ${g.label}`, kind, entity: g.label, first, items });
        first = false;
      }
    }
  }
  const selected = groups.flatMap((g) => g.items).find((i) => i.rate.id === value) ?? null;

  return (
    <Combobox<RateItem>
      items={groups}
      value={selected}
      onValueChange={(i) => onChange(i?.rate.id ?? null)}
      itemToStringLabel={(i) => `${KIND[i.rate.kind]} ${i.rate.section ?? ''} ${rateText(i.rate)} ${i.rate.description ?? ''}`.replace(/\s+/g, ' ').trim()}
      isItemEqualToValue={(a, b) => a.key === b.key}
      autoHighlight
    >
      <ComboboxInput className={className ?? 'w-full'} placeholder="Search rate: code, section, %…" aria-label="Rate" />
      <ComboboxContent>
        <ComboboxEmpty>No rate matches</ComboboxEmpty>
        <ComboboxList>
          {(group: RateGroup) => (
            <ComboboxGroup key={group.value} items={group.items}>
              {group.first && <div className="px-2 pt-2 pb-0.5 text-xs font-semibold uppercase tracking-wide text-foreground">{KIND[group.kind]}</div>}
              <ComboboxLabel className="pl-4">{group.entity}</ComboboxLabel>
              <ComboboxCollection>
                {(i: RateItem) => (
                  <ComboboxItem key={i.key} value={i} className="pl-7 text-sm">
                    <span className="flex min-w-0 flex-col">
                      <span className="tabular-nums">{rateText(i.rate)}</span>
                      {(i.rate.section || i.rate.description) && <span className="truncate text-xs text-muted-foreground">{[i.rate.section, i.rate.description].filter(Boolean).join(' · ')}</span>}
                    </span>
                  </ComboboxItem>
                )}
              </ComboboxCollection>
            </ComboboxGroup>
          )}
        </ComboboxList>
      </ComboboxContent>
    </Combobox>
  );
}

export interface PickerPayee { id: number; name: string; ntn?: string | null; cnic?: string | null }

/** Searchable payee picker (name, NTN, CNIC). */
export function PayeePicker({ payees, value, onChange, className }: { payees: PickerPayee[]; value: number | null; onChange: (id: number | null) => void; className?: string }) {
  const selected = payees.find((p) => p.id === value) ?? null;
  return (
    <Combobox<PickerPayee>
      items={payees}
      value={selected}
      onValueChange={(p) => onChange(p?.id ?? null)}
      itemToStringLabel={(p) => [p.name, p.ntn, p.cnic].filter(Boolean).join(' ')}
      isItemEqualToValue={(a, b) => a.id === b.id}
      autoHighlight
    >
      <ComboboxInput className={cn('w-full', className)} placeholder="Search payee…" aria-label="Payee" />
      <ComboboxContent>
        <ComboboxEmpty>No payee matches — add them in the Payees tab</ComboboxEmpty>
        <ComboboxList>
          {(p: PickerPayee) => (
            <ComboboxItem key={p.id} value={p} className="text-sm">
              <span className="truncate">{p.name}</span>
              {(p.ntn || p.cnic) && <span className="ml-auto text-xs text-muted-foreground">{p.ntn ?? p.cnic}</span>}
            </ComboboxItem>
          )}
        </ComboboxList>
      </ComboboxContent>
    </Combobox>
  );
}
