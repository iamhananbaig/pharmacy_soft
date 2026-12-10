import { useCallback, useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { Button } from '@/components/ui/button';
import { PageSpinner } from '@/components/PageSpinner';
import { Tip, Wizard } from '@/components/setup/Wizard';
import type { SetupStatus } from '@/pages/SetupPage';
import { cn } from '@/lib/utils';
import { CheckCircle, Circle, DownloadSimple, LockSimple, Stack } from '@phosphor-icons/react';
import { confirmDialog } from '@/components/ConfirmHost';

const STEPS = ['Pick the branch', 'Count the stock', 'Load and fix', 'Post', 'Lock'];

/**
 * Guide 4: opening stock, one branch at a time — count, load, fix, post, then lock so stock
 * can only come in through goods received or adjustments afterwards.
 */
export function SetupOpeningStockPage() {
  const navigate = useNavigate();
  const { branch, setBranch, user, hasPermission } = useAuth();
  const [step, setStep] = useState(0);
  const [rows, setRows] = useState<SetupStatus['opening_stock'] | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    api.get<SetupStatus>('/setup/status').then((r) => setRows(r.data.opening_stock)).catch((err) => showErrorToast(err, 'Failed to load'));
  }, []);
  useEffect(load, [load, branch?.id]);

  if (!rows) return <PageSpinner />;
  const mine = rows.filter((r) => user?.branches.some((b) => b.id === r.branch_id));
  const here = rows.find((r) => r.branch_id === branch?.id);

  const lock = async () => {
    if (!await confirmDialog(`Lock opening stock for ${branch?.name}? After this, stock comes in only through goods received and adjustments.`)) return false;
    setBusy(true);
    try {
      await api.put('/stock-imports/lock', { locked: true });
      showToast(`Opening stock locked for ${branch?.name}`, 'success');
      load();
      return true;
    } catch (err) {
      showErrorToast(err, 'Could not lock');
      return false;
    } finally {
      setBusy(false);
    }
  };

  const onNext = async () => {
    if (step === 0 && !here) { showToast('Pick a branch', 'error'); return false; }
    if (step === STEPS.length - 1) {
      if (!here?.locked && hasPermission('settings:edit') && !(await lock())) return false;
      navigate('/setup');
    }
    return true;
  };

  return (
    <Wizard title="Opening stock" intro="Do this for each branch before it opens: what is on its shelves on day one, by batch and expiry."
      steps={STEPS} step={step} onStep={setStep} onNext={onNext} busy={busy} finishLabel={here?.locked ? 'Done' : 'Lock and finish'}>
      {step === 0 && (
        <div className="space-y-2">
          <p className="text-sm">Which branch are you loading now? The rest of the guide works on that branch.</p>
          {mine.map((r) => (
            <button key={r.branch_id} type="button" onClick={() => setBranch(r.branch_id)}
              className={cn('flex w-full items-center gap-3 rounded-xl border p-3 text-left', r.branch_id === branch?.id && 'border-accent bg-accent/10')}>
              {r.done ? <CheckCircle className="size-5 text-accent" weight="fill" /> : <Circle className="size-5 text-muted-foreground" />}
              <span className="flex-1 font-medium">{r.name} <span className="text-xs text-muted-foreground">{r.code}</span></span>
              <span className="text-sm text-muted-foreground">
                {r.locked ? 'Loaded and locked' : r.posted ? `${r.posted} posted, not locked` : r.drafts ? `${r.drafts} draft(s)` : 'Not started'}
              </span>
            </button>
          ))}
        </div>
      )}

      {step === 1 && (
        <div className="space-y-3 text-sm">
          <p>Count what is on the shelves of <b>{branch?.name}</b>, by <b>batch and expiry</b> — each batch is its own row. Two ways:</p>
          <ul className="list-disc space-y-1 pl-5">
            <li><b>On a sheet</b> (Excel or paper typed up later): one row per batch with product, pack, quantity, batch, expiry, cost and MRP. The rack and “store” (for the back store) are optional.</li>
            <li><b>By scanning</b>: on the Opening stock page (or the phone app) scan each pack and type the quantity — fastest with a helper.</li>
          </ul>
          <a href="/samples/opening-stock-sample.csv" download className="inline-flex items-center gap-1 text-primary underline"><DownloadSimple className="size-4" />Download a sample sheet</a>
          <Tip>Loose strips and tablets of an opened box are a separate row in the smaller unit (e.g. 12 Box + a row of 4 Strip) — the same batch on two rows is added up.</Tip>
        </div>
      )}

      {step === 2 && (
        <div className="space-y-3 text-sm">
          <p>On the Opening stock page, <b>upload the sheet</b> (or start an empty import and scan). The app checks every row and marks problems:</p>
          <ul className="list-disc space-y-1 pl-5">
            <li><b>Unknown product</b> or several that match — pick the right one.</li>
            <li><b>Expired</b> — leave it out; expired stock isn't opening stock.</li>
            <li><b>Unreadable expiry, missing quantity, wrong unit</b> — fix in place.</li>
          </ul>
          <p>Warnings (no batch number, no cost) don't block, but costs make your profit reports right.</p>
          <Button size="sm" variant="outline" onClick={() => navigate('/opening-stock')}><Stack className="size-4 mr-1" />Open Opening stock{here?.drafts ? ` (${here.drafts} draft)` : ''}</Button>
        </div>
      )}

      {step === 3 && (
        <div className="space-y-3 text-sm">
          {here?.posted
            ? <p className="flex items-center gap-2"><CheckCircle className="size-5 text-accent" weight="fill" /><span><b>{here.posted}</b> import{here.posted === 1 ? '' : 's'} posted in {branch?.name}.</span></p>
            : <p>Nothing posted in {branch?.name} yet.</p>}
          <p>When every row is clean, press <b>Post</b> on the import. The stock appears straight away. A posted import can still be <b>reversed</b> while nothing has been sold from it — handy if a whole sheet was wrong.</p>
          <Button size="sm" variant="outline" onClick={() => navigate('/opening-stock')}><Stack className="size-4 mr-1" />Open Opening stock</Button>
        </div>
      )}

      {step === 4 && (
        <div className="space-y-3 text-sm">
          {here?.locked
            ? <p className="flex items-center gap-2"><LockSimple className="size-5 text-accent" /><span>Opening stock is <b>locked</b> for {branch?.name}.</span></p>
            : <p>Once the branch is open, <b>lock</b> its opening stock. From then on stock only comes in through <b>goods received</b> (with the supplier's invoice) and <b>adjustments</b> (with a reason) — so nobody can slip stock in by the back door.</p>}
          {!hasPermission('settings:edit') && !here?.locked && <Tip>Locking needs an admin (the settings permission). Ask them to finish this step.</Tip>}
          <Tip>Another branch to load? Come back to this guide and pick it in step 1.</Tip>
        </div>
      )}
    </Wizard>
  );
}
