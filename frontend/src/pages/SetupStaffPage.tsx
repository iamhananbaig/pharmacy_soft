import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { FormField } from '@/components/FormField';
import { Tip, Wizard } from '@/components/setup/Wizard';
import { CheckCircle } from '@phosphor-icons/react';

interface Role { id: number; name: string; permissions: string[]; all_permissions: boolean }
interface Branch { id: number; code: string; name: string; is_active: boolean }

/** What each built-in role is for, in a shop's words. */
const ROLE_TEXT: Record<string, string> = {
  'super-admin': 'The owner. Can do everything, including giving others admin rights.',
  admin: 'Runs the business: settings, staff, prices, all reports.',
  'branch-manager': 'Runs a branch: approves voids and big discounts, closes cash, orders and receives stock.',
  pharmacist: 'Sells, gives discounts within the limit, handles returns and prescriptions, checks stock.',
  cashier: 'Bills customers and takes payment. Nothing else.',
  'store-keeper': 'Receives goods, keeps stock: counts, adjustments, back store, opening stock.',
  accountant: 'Keeps the books for every branch: expenses, transfers, the owner’s money, journal vouchers and accounts reports. Can’t sell.',
};
const STEPS = ['Roles', 'Add people', 'Their first sign-in'];

const newPassword = () => {
  const words = ['Rose', 'Mint', 'Lime', 'Sky', 'Pine', 'Moon', 'Star', 'Wave'];
  return `${words[Math.floor(Math.random() * words.length)]}${words[Math.floor(Math.random() * words.length)]}${Math.floor(1000 + Math.random() * 9000)}`;
};

/** Guide 8: one sign-in per person, with the role that fits the job and the branches they work at. */
export function SetupStaffPage() {
  const navigate = useNavigate();
  const { hasPermission } = useAuth();
  const canCreate = hasPermission('users:create');
  const [step, setStep] = useState(0);
  const [roles, setRoles] = useState<Role[]>([]);
  const [branches, setBranches] = useState<Branch[]>([]);
  const [form, setForm] = useState({ name: '', email: '', password: newPassword(), roles: [] as string[], branch_ids: [] as number[] });
  const [added, setAdded] = useState<{ name: string; email: string; password: string; roles: string[] }[]>([]);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api.get<Role[]>('/roles').then((r) => setRoles(r.data)).catch(() => setRoles([]));
    api.get<Branch[]>('/branches').then((r) => setBranches(r.data.filter((b) => b.is_active))).catch(() => setBranches([]));
  }, []);

  const add = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!form.roles.length) { showToast('Pick a role', 'error'); return; }
    setBusy(true);
    try {
      await api.post('/users', form);
      setAdded([...added, { name: form.name, email: form.email, password: form.password, roles: form.roles }]);
      showToast(`${form.name} added`, 'success');
      setForm({ name: '', email: '', password: newPassword(), roles: form.roles, branch_ids: form.branch_ids });
    } catch (err) {
      showErrorToast(err, 'Could not add');
    } finally {
      setBusy(false);
    }
  };
  const toggle = <T,>(list: T[], v: T) => (list.includes(v) ? list.filter((x) => x !== v) : [...list, v]);

  return (
    <Wizard title="Staff accounts" intro="Everyone gets their own sign-in: the log then shows who sold, discounted or voided what."
      steps={STEPS} step={step} onStep={setStep} busy={busy} finishLabel="Done"
      onNext={() => { if (step === STEPS.length - 1) navigate('/setup'); return true; }}>
      {step === 0 && (
        <div className="space-y-2 text-sm">
          <p>Pick the role that matches the job. Someone can hold two (a pharmacist who also receives goods).</p>
          <ul className="divide-y rounded-lg border">
            {roles.map((r) => (
              <li key={r.id} className="px-3 py-2">
                <b className="capitalize">{r.name.replace('-', ' ')}</b>
                <div className="text-muted-foreground">{ROLE_TEXT[r.name] ?? `Your own role: ${r.all_permissions ? 'everything' : `${r.permissions.length} permissions`}.`}</div>
              </li>
            ))}
          </ul>
          <Tip>What each role may do can be changed in Roles & Permissions.</Tip>
        </div>
      )}

      {step === 1 && (
        <div className="space-y-4">
          {!canCreate ? <Tip>Adding people needs the “create users” permission (an admin).</Tip> : (
            <form onSubmit={add} className="space-y-3">
              <div className="grid gap-3 sm:grid-cols-2">
                <FormField label="Name" required><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required minLength={2} /></FormField>
                <FormField label="Email (their sign-in)" required><Input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} required /></FormField>
              </div>
              <FormField label="First password (they change it after signing in)">
                <div className="flex gap-2"><Input value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} minLength={8} required />
                  <Button type="button" variant="outline" onClick={() => setForm({ ...form, password: newPassword() })}>New</Button></div>
              </FormField>
              <FormField label="Role">
                <div className="flex flex-wrap gap-3 text-sm">
                  {roles.filter((r) => r.name !== 'super-admin').map((r) => (
                    <label key={r.id} className="flex items-center gap-2 capitalize"><input type="checkbox" className="size-4" checked={form.roles.includes(r.name)} onChange={() => setForm({ ...form, roles: toggle(form.roles, r.name) })} />{r.name.replace('-', ' ')}</label>
                  ))}
                </div>
              </FormField>
              <FormField label="Works at">
                <div className="flex flex-wrap gap-3 text-sm">
                  {branches.map((b) => (
                    <label key={b.id} className="flex items-center gap-2"><input type="checkbox" className="size-4" checked={form.branch_ids.includes(b.id)} onChange={() => setForm({ ...form, branch_ids: toggle(form.branch_ids, b.id) })} />{b.name}</label>
                  ))}
                </div>
              </FormField>
              <Button type="submit" disabled={busy}>Add this person</Button>
            </form>
          )}
          {added.length > 0 && (
            <div className="space-y-1 text-sm">
              <div className="font-medium">Added now — give each their sign-in in person:</div>
              {added.map((a) => (
                <div key={a.email} className="flex items-center gap-2"><CheckCircle className="size-4 text-accent" weight="fill" />{a.name} · {a.email} · password <span className="font-mono">{a.password}</span> · {a.roles.join(', ')}</div>
              ))}
            </div>
          )}
        </div>
      )}

      {step === 2 && (
        <ul className="list-disc space-y-2 pl-5 text-sm">
          <li>Give each person their email and first password <b>in person</b>, not in a group chat.</li>
          <li>After signing in they change it: their name at the bottom left → <b>Change password</b>.</li>
          <li><b>Never share accounts</b> — a shared sign-in makes the activity log useless.</li>
          <li>When someone leaves, open Staff and <b>deactivate</b> them: they are signed out at once, and their history stays.</li>
        </ul>
      )}
    </Wizard>
  );
}
