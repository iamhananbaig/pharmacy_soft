import { useCallback, useEffect, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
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

/** Pick an account, grouped by type. `filter` narrows the list (postable accounts only by default). */
export function AccountPicker({ accounts, value, onChange, filter, placeholder = 'Pick an account…', className, required, ariaLabel }: {
  accounts: Account[]; value: number | null; onChange: (id: number | null) => void;
  filter?: (a: Account) => boolean; placeholder?: string; className?: string; required?: boolean; ariaLabel?: string;
}) {
  const list = accounts.filter((a) => !a.is_group && a.is_active && (!filter || filter(a)));
  const types = (Object.keys(TYPE_LABEL) as AccountType[]).filter((t) => list.some((a) => a.type === t));
  return (
    <NativeSelect className={className ?? 'w-full'} value={value ?? ''} onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null)} required={required} aria-label={ariaLabel}>
      <NativeSelectOption value="">{placeholder}</NativeSelectOption>
      {types.map((t) => (
        <optgroup key={t} label={TYPE_LABEL[t]}>
          {list.filter((a) => a.type === t).map((a) => <NativeSelectOption key={a.id} value={a.id}>{a.code} {a.name}</NativeSelectOption>)}
        </optgroup>
      ))}
    </NativeSelect>
  );
}
