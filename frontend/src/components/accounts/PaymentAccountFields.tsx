import { useEffect, useState } from 'react';
import api from '@/services/api';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { FormField } from '@/components/FormField';

interface MoneyAccount { id: number; code: string; name: string; kind: string; branch_id: number | null }
interface Drawer { id: number; name: string }

/**
 * For a customer or supplier payment: the bank / wallet account it went through (not cash), or
 * the cashier's drawer cash came out of (supplier payments). The books post to what is picked.
 */
export function PaymentAccountFields({ method, branchId, direction, accountId, drawerId, onAccount, onDrawer }: {
  method: string; branchId: number | null; direction: 'in' | 'out';
  accountId: number | null; drawerId?: number | null;
  onAccount: (id: number | null) => void; onDrawer?: (id: number | null) => void;
}) {
  const [accounts, setAccounts] = useState<MoneyAccount[]>([]);
  const [drawers, setDrawers] = useState<Drawer[]>([]);
  useEffect(() => { api.get<MoneyAccount[]>('/accounts/money').then((r) => setAccounts(r.data)).catch(() => setAccounts([])); }, []);
  useEffect(() => {
    if (!onDrawer || !branchId) return;
    api.get<Drawer[]>('/accounts/drawers', { params: { branch_id: branchId } }).then((r) => setDrawers(r.data)).catch(() => setDrawers([]));
  }, [branchId, onDrawer]);

  if (method === 'cash') {
    return onDrawer ? (
      <FormField label="Paid out of a drawer?">
        <NativeSelect className="w-full" value={drawerId ?? ''} onChange={(e) => onDrawer(e.target.value ? Number(e.target.value) : null)}>
          <NativeSelectOption value="">No — from the branch cash / safe</NativeSelectOption>
          {drawers.map((d) => <NativeSelectOption key={d.id} value={d.id}>{d.name}’s drawer</NativeSelectOption>)}
        </NativeSelect>
      </FormField>
    ) : null;
  }
  const list = accounts.filter((a) => a.kind !== 'cash');
  if (!list.length) return null;
  return (
    <FormField label={direction === 'out' ? 'Paid from account' : 'Received into account'}>
      <NativeSelect className="w-full" value={accountId ?? ''} onChange={(e) => onAccount(e.target.value ? Number(e.target.value) : null)}>
        <NativeSelectOption value="">{direction === 'out' ? 'Pick the bank / wallet…' : 'The method’s usual account'}</NativeSelectOption>
        {list.map((a) => <NativeSelectOption key={a.id} value={a.id}>{a.code} {a.name}</NativeSelectOption>)}
      </NativeSelect>
    </FormField>
  );
}
