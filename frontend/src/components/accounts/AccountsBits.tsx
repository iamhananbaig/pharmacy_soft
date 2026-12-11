import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Combobox, ComboboxCollection, ComboboxContent, ComboboxEmpty, ComboboxGroup, ComboboxInput, ComboboxItem, ComboboxLabel, ComboboxList } from '@/components/ui/combobox';
import { TYPE_LABEL, type Account, type AccountType } from '@/types/accounts';

/** The chart with balances (`branchId` null = every branch the user may see). */
export function useAccounts(branchId: number | null = null, to?: string) {
  const [accounts, setAccounts] = useState<Account[] | null>(null);
  const load = useCallback(async () => {
    try {
      setAccounts((await api.get<Account[]>('/accounts', { params: { branch_id: branchId ?? undefined, to: to || undefined } })).data);
    } catch (err) {
      showErrorToast(err, 'Failed to load the chart of accounts');
    }
  }, [branchId, to]);
  useEffect(() => { load(); }, [load]);
  return { accounts, reload: load };
}

/** "All branches" or one of the user's branches. */
export function BranchSelect({ value, onChange, allowAll = true, className }: {
  value: number | null; onChange: (id: number | null) => void; allowAll?: boolean; className?: string;
}) {
  const { user } = useAuth();
  return (
    <NativeSelect className={className} value={value ?? ''} onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null)} aria-label="Branch">
      {allowAll && <NativeSelectOption value="">All branches</NativeSelectOption>}
      {(user?.branches ?? []).map((b) => <NativeSelectOption key={b.id} value={b.id}>{b.name}</NativeSelectOption>)}
    </NativeSelect>
  );
}

/**
 * Pick an account, grouped by type, searchable: type part of the code or name. `filter` narrows the
 * list (active accounts that take entries only, always). The list opens over everything, so it
 * isn't clipped inside dialogs or scrolling tables.
 */
export function AccountPicker({ accounts, value, onChange, filter, placeholder = 'Pick an account…', className, ariaLabel }: {
  accounts: Account[]; value: number | null; onChange: (id: number | null) => void;
  filter?: (a: Account) => boolean; placeholder?: string; className?: string; required?: boolean; ariaLabel?: string;
}) {
  const list = accounts.filter((a) => !a.is_group && a.is_active && (!filter || filter(a)));
  const groups = (Object.keys(TYPE_LABEL) as AccountType[])
    .map((t) => ({ value: TYPE_LABEL[t], items: list.filter((a) => a.type === t) }))
    .filter((g) => g.items.length > 0);
  const selected = list.find((a) => a.id === value) ?? null;
  return (
    <Combobox<Account>
      items={groups}
      value={selected}
      onValueChange={(a) => onChange(a?.id ?? null)}
      itemToStringLabel={(a) => `${a.code} ${a.name}`}
      isItemEqualToValue={(a, b) => a.id === b.id}
      autoHighlight
    >
      <ComboboxInput className={className ?? 'w-full'} placeholder={placeholder} aria-label={ariaLabel} />
      <ComboboxContent>
        <ComboboxEmpty>No account matches</ComboboxEmpty>
        <ComboboxList>
          {(group: { value: string; items: Account[] }) => (
            <ComboboxGroup key={group.value} items={group.items}>
              <ComboboxLabel>{group.value}</ComboboxLabel>
              <ComboboxCollection>
                {(a: Account) => (
                  <ComboboxItem key={a.id} value={a} className="text-sm">
                    <span className="w-12 shrink-0 font-mono text-xs text-muted-foreground">{a.code}</span>
                    <span className="truncate">{a.name}</span>
                    {a.branch && a.kind !== 'cash' && <span className="text-xs text-muted-foreground">{a.branch.code}</span>}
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
