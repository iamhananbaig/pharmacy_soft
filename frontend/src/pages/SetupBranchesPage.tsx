import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import type { PriceList } from '@/types/catalog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { FormField } from '@/components/FormField';
import { PageSpinner } from '@/components/PageSpinner';
import { Tip, Wizard } from '@/components/setup/Wizard';
import { cn } from '@/lib/utils';
import { CheckCircle, Circle } from '@phosphor-icons/react';
import { confirmDialog } from '@/components/ConfirmHost';
import { DateInput } from '@/components/DateInput';

interface Branch {
  id: number; code: string; name: string; address: string | null; phone: string | null; licence_no: string | null;
  opening_date: string | null; price_list_id: number | null; has_back_store: boolean; is_active: boolean;
}
const STEPS = ['Pick a branch', 'Address and licence', 'Back store', 'Prices'];

/** Guide 2: each branch's details for its receipts, whether it keeps a back store, and its prices. */
export function SetupBranchesPage() {
  const navigate = useNavigate();
  const { hasPermission, reload } = useAuth();
  const canEdit = hasPermission('branches:manage');
  const [step, setStep] = useState(0);
  const [branches, setBranches] = useState<Branch[] | null>(null);
  const [lists, setLists] = useState<PriceList[]>([]);
  const [b, setB] = useState<Branch | null>(null);
  const [busy, setBusy] = useState(false);
  const [adding, setAdding] = useState({ code: '', name: '' });

  const load = useCallback(() => {
    api.get<Branch[] | { data: Branch[] }>('/branches').then((r) => setBranches((Array.isArray(r.data) ? r.data : r.data.data).filter((x) => x.is_active)))
      .catch((err) => showErrorToast(err, 'Failed to load branches'));
  }, []);
  useEffect(() => {
    load();
    api.get<PriceList[]>('/price-lists').then((r) => setLists(r.data)).catch(() => setLists([]));
  }, [load]);

  if (!branches) return <PageSpinner />;

  const addBranch = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const made = (await api.post<Branch>('/branches', { code: adding.code.trim().toUpperCase(), name: adding.name.trim() })).data;
      await reload();
      load();
      setAdding({ code: '', name: '' });
      setB({ ...made, address: made.address ?? null });
      showToast(`${made.name} added — now its details`, 'success');
      setStep(1);
    } catch (err) {
      showErrorToast(err, 'Could not add the branch');
    } finally {
      setBusy(false);
    }
  };

  const save = async (patch: Partial<Branch>) => {
    if (!b || !canEdit) return true;
    setBusy(true);
    try {
      await api.put(`/branches/${b.id}`, patch);
      await reload();
      load();
      return true;
    } catch (err) {
      showErrorToast(err, 'Could not save');
      return false;
    } finally {
      setBusy(false);
    }
  };

  const onNext = async () => {
    if (step === 0) { if (!b) { showToast('Pick a branch', 'error'); return false; } return true; }
    if (step === 1) return save({ name: b!.name, address: b!.address || null, phone: b!.phone || null, licence_no: b!.licence_no || null, opening_date: b!.opening_date || null });
    if (step === 2) return save({ has_back_store: b!.has_back_store });
    const ok = await save({ price_list_id: b!.price_list_id });
    if (ok) {
      showToast(`${b!.name} set up`, 'success');
      const next = branches.find((x) => x.id !== b!.id && (!x.address || !x.phone));
      if (next && await confirmDialog(`${next.name} still needs its details. Set it up now?`)) { setB(next); setStep(1); return false; }
      navigate('/setup');
    }
    return ok;
  };

  return (
    <Wizard title="Branches" intro="Each branch's details go on its receipts. Do this for every branch." steps={STEPS} step={step} onStep={setStep} onNext={onNext} busy={busy}>
      {!canEdit && <div className="mb-3"><Tip>Editing branches needs the “branches” permission (an admin). You can read along.</Tip></div>}

      {step === 0 && (
        <div className="space-y-2">
          {branches.map((x) => {
            const done = !!x.address && !!x.phone;
            return (
              <button key={x.id} type="button" onClick={() => setB(x)}
                className={cn('flex w-full items-center gap-3 rounded-xl border p-3 text-left', b?.id === x.id && 'border-accent bg-accent/10')}>
                {done ? <CheckCircle className="size-5 text-accent" weight="fill" /> : <Circle className="size-5 text-muted-foreground" />}
                <span className="flex-1 font-medium">{x.name} <span className="text-xs text-muted-foreground">{x.code}</span></span>
                <span className="text-sm text-muted-foreground">{done ? x.address : 'Needs address and phone'}</span>
              </button>
            );
          })}
          {branches.length === 0 && <p className="text-sm">No branches yet. Every sale, stock and cash count belongs to a branch — add the first one.</p>}
          {canEdit && (
            <form onSubmit={addBranch} className="flex flex-wrap items-end gap-2 rounded-xl border border-dashed p-3">
              <FormField label="Code (on bill numbers, e.g. GUL)"><Input value={adding.code} onChange={(e) => setAdding({ ...adding, code: e.target.value.toUpperCase().replace(/[^A-Z0-9-]/g, '') })} maxLength={10} required className="w-36 uppercase" /></FormField>
              <FormField label="Name"><Input value={adding.name} onChange={(e) => setAdding({ ...adding, name: e.target.value })} required minLength={2} className="w-56" /></FormField>
              <Button type="submit" disabled={busy} variant="outline">{branches.length ? 'Add another branch' : 'Add the branch'}</Button>
            </form>
          )}
        </div>
      )}

      {step === 1 && b && (
        <fieldset disabled={!canEdit} className="space-y-4">
          <FormField label="Branch name (on receipts)"><Input value={b.name} onChange={(e) => setB({ ...b, name: e.target.value })} /></FormField>
          <FormField label="Address"><Input value={b.address ?? ''} onChange={(e) => setB({ ...b, address: e.target.value })} placeholder="Shop 4, Main Boulevard, Lahore" /></FormField>
          <div className="grid gap-4 sm:grid-cols-3">
            <FormField label="Phone"><Input value={b.phone ?? ''} onChange={(e) => setB({ ...b, phone: e.target.value })} /></FormField>
            <FormField label="Drug sale licence no."><Input value={b.licence_no ?? ''} onChange={(e) => setB({ ...b, licence_no: e.target.value })} /></FormField>
            <FormField label="Opening date"><DateInput value={b.opening_date ?? ''} onChange={(e) => setB({ ...b, opening_date: e.target.value })} /></FormField>
          </div>
          <Tip>The licence number prints on receipts — inspectors look for it.</Tip>
        </fieldset>
      )}

      {step === 2 && b && (
        <fieldset disabled={!canEdit} className="space-y-3 text-sm">
          <p>Does <b>{b.name}</b> keep reserve stock in a store room, away from the counter?</p>
          <div className="grid gap-3 sm:grid-cols-2">
            <button type="button" onClick={() => setB({ ...b, has_back_store: true })} className={cn('rounded-xl border p-3 text-left', b.has_back_store && 'border-accent bg-accent/10')}>
              <div className="font-medium">Yes, it has a back store</div>
              <div className="text-muted-foreground">Goods received go to the store; the till sells from the shelf; a refill list says what to bring out.</div>
            </button>
            <button type="button" onClick={() => setB({ ...b, has_back_store: false })} className={cn('rounded-xl border p-3 text-left', !b.has_back_store && 'border-accent bg-accent/10')}>
              <div className="font-medium">No, everything is on the shelves</div>
              <div className="text-muted-foreground">Simpler: stock is just stock.</div>
            </button>
          </div>
          {b.has_back_store && <Tip>After this, run the <b>Back store</b> guide to move the store-room stock across.</Tip>}
        </fieldset>
      )}

      {step === 3 && b && (
        <fieldset disabled={!canEdit} className="space-y-3 text-sm">
          <p>Most shops use the same prices everywhere. A branch can have its <b>own price list</b> that overrides only the prices you set in it (say, a hospital-gate branch).</p>
          <FormField label="Prices at this branch">
            <NativeSelect className="w-full" value={b.price_list_id ? String(b.price_list_id) : ''} onChange={(e) => setB({ ...b, price_list_id: e.target.value ? Number(e.target.value) : null })}>
              <NativeSelectOption value="">Main price list (same as everywhere)</NativeSelectOption>
              {lists.filter((l) => !l.is_main).map((l) => <NativeSelectOption key={l.id} value={String(l.id)}>{l.name} — overrides some prices</NativeSelectOption>)}
            </NativeSelect>
          </FormField>
        </fieldset>
      )}
    </Wizard>
  );
}
