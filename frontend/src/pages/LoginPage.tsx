import { useState } from 'react';
import { useNavigate } from 'react-router';
import { useAuth } from '@/contexts/AuthContext';
import { useTheme } from '@/contexts/ThemeContext';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Spinner } from '@/components/ui/spinner';
import {
  FirstAidKit, Envelope, LockKey, DeviceMobile, Eye, EyeSlash, ArrowRight, Barcode, Hourglass, Storefront, TrendUp, Warning, Sun, Moon,
} from '@phosphor-icons/react';
import { AppDownloadDialog } from '@/components/AppDownloadDialog';

const FEATURES = [
  { icon: Barcode, title: 'A till that keeps up', text: 'Scan, pick the pack, pay — receipts in seconds.' },
  { icon: Hourglass, title: 'Nothing expires unseen', text: 'Batches, expiry dates and shelf counts, branch by branch.' },
  { icon: Storefront, title: 'Every branch, one view', text: 'Sales, stock, cash and books together.' },
];

/** The sign-in screen: a brand panel with a glimpse of the app (wide screens) and the form. */
export function LoginPage() {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [capsLock, setCapsLock] = useState(false);
  const [error, setError] = useState('');
  const [appOpen, setAppOpen] = useState(false);
  const [loading, setLoading] = useState(false);
  const { login } = useAuth();
  const { theme, toggleTheme } = useTheme();
  const navigate = useNavigate();

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setLoading(true);

    try {
      await login(email, password);
      navigate('/');
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message || 'Login failed';
      setError(message);
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="flex min-h-dvh bg-background">
      {/* Brand panel (wide screens) */}
      <aside className="relative hidden w-[52%] overflow-hidden bg-gradient-to-br from-emerald-50 via-emerald-100 to-teal-100 text-emerald-950 dark:from-emerald-950 dark:via-emerald-900 dark:to-teal-800 dark:text-white lg:flex lg:flex-col">
        {/* Dotted texture and soft glows */}
        <div className="pointer-events-none absolute inset-0 opacity-[0.10] [background-image:radial-gradient(var(--color-emerald-900)_1px,transparent_1px)] [background-size:22px_22px] dark:opacity-[0.12] dark:[background-image:radial-gradient(white_1px,transparent_1px)]" />
        <div className="pointer-events-none absolute -left-24 -top-24 size-96 rounded-full bg-emerald-300/40 blur-3xl dark:bg-emerald-400/25" />
        <div className="pointer-events-none absolute -bottom-32 right-0 size-[28rem] rounded-full bg-teal-200/50 blur-3xl dark:bg-teal-300/20" />

        <div className="relative flex flex-1 flex-col justify-between gap-10 p-10 xl:p-14">
          <Brand subtitle="Management System" />

          <div className="grid items-center gap-10 2xl:grid-cols-[1fr_auto]">
            <div className="max-w-md">
              <h1 className="text-4xl font-semibold leading-tight tracking-tight xl:text-[2.6rem]">
                Every branch’s stock, expiry and sales — <span className="text-emerald-600 dark:text-emerald-300">in one place.</span>
              </h1>
              <ul className="mt-8 space-y-5">
                {FEATURES.map(({ icon: Icon, title, text }) => (
                  <li key={title} className="flex gap-4">
                    <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-white/70 ring-1 ring-emerald-900/10 dark:bg-white/10 dark:ring-white/15">
                      <Icon weight="duotone" className="size-5 text-emerald-700 dark:text-emerald-200" />
                    </div>
                    <div>
                      <div className="font-medium">{title}</div>
                      <div className="text-sm text-emerald-900/70 dark:text-emerald-100/70">{text}</div>
                    </div>
                  </li>
                ))}
              </ul>
            </div>
            <Glimpse />
          </div>

          <div className="text-xs text-emerald-900/50 dark:text-emerald-100/50">Prices in Rs. · times in PKT · works on tablets, PCs and Android phones</div>
        </div>
      </aside>

      {/* Form */}
      <main className="relative flex flex-1 flex-col">
        <button type="button" onClick={toggleTheme} aria-label={theme === 'light' ? 'Dark mode' : 'Light mode'} title={theme === 'light' ? 'Dark mode' : 'Light mode'}
          className="absolute right-4 top-4 z-10 flex size-10 items-center justify-center rounded-full bg-white/70 text-emerald-900 ring-1 ring-emerald-900/10 backdrop-blur transition-colors hover:bg-white dark:bg-white/10 dark:text-white dark:ring-white/20 dark:hover:bg-white/20 lg:bg-muted lg:text-foreground lg:ring-border lg:hover:bg-muted/70">
          {theme === 'light' ? <Moon className="size-5" /> : <Sun className="size-5" />}
        </button>
        {/* Brand band (phones and narrow tablets) */}
        <div className="relative overflow-hidden bg-gradient-to-br from-emerald-50 via-emerald-100 to-teal-100 text-emerald-950 dark:from-emerald-950 dark:via-emerald-900 dark:to-teal-800 dark:text-white px-6 pb-16 pt-10 lg:hidden">
          <div className="pointer-events-none absolute inset-0 opacity-[0.10] [background-image:radial-gradient(var(--color-emerald-900)_1px,transparent_1px)] [background-size:22px_22px] dark:opacity-[0.12] dark:[background-image:radial-gradient(white_1px,transparent_1px)]" />
          <div className="relative mx-auto max-w-sm"><Brand subtitle="Stock, expiry and sales in one place" /></div>
        </div>

        <div className="flex flex-1 items-start justify-center px-4 pb-8 sm:px-6 lg:items-center">
          <div className="relative z-10 -mt-10 w-full max-w-sm rounded-2xl bg-background p-6 shadow-xl ring-1 ring-border sm:p-8 lg:mt-0 lg:p-0 lg:shadow-none lg:ring-0">
            <h2 className="text-2xl font-semibold tracking-tight">Welcome back</h2>
            <p className="mt-1 text-sm text-muted-foreground">Sign in with the email and password your manager gave you.</p>

            <form onSubmit={handleSubmit} className="mt-7 space-y-5">
              {error && (
                <Alert variant="destructive">
                  <AlertDescription>{error}</AlertDescription>
                </Alert>
              )}
              <div className="space-y-2">
                <Label htmlFor="email">Email</Label>
                <div className="relative">
                  <Envelope className="absolute left-3.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                  <Input id="email" type="email" value={email} onChange={(e) => setEmail(e.target.value)}
                    placeholder="you@pharmacy.com" autoComplete="username" required className="h-11 pl-10 text-base md:text-sm" />
                </div>
              </div>
              <div className="space-y-2">
                <Label htmlFor="password">Password</Label>
                <div className="relative">
                  <LockKey className="absolute left-3.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                  <Input id="password" type={showPassword ? 'text' : 'password'} value={password} onChange={(e) => setPassword(e.target.value)}
                    onKeyUp={(e) => setCapsLock(e.getModifierState('CapsLock'))} onBlur={() => setCapsLock(false)}
                    placeholder="Your password" autoComplete="current-password" required className="h-11 px-10 text-base md:text-sm" />
                  <button type="button" onClick={() => setShowPassword((s) => !s)} aria-label={showPassword ? 'Hide password' : 'Show password'}
                    className="absolute right-1.5 top-1/2 flex size-8 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground">
                    {showPassword ? <EyeSlash className="size-4" /> : <Eye className="size-4" />}
                  </button>
                </div>
                {capsLock && <p className="flex items-center gap-1.5 text-xs text-amber-600 dark:text-amber-400"><Warning className="size-3.5" /> Caps Lock is on</p>}
              </div>
              <Button type="submit" size="lg" disabled={loading} className="group h-11 w-full bg-accent text-base text-accent-foreground hover:bg-accent/90">
                {loading ? <><Spinner className="size-4" /> Signing in…</> : <>Sign in <ArrowRight className="size-4 transition-transform group-hover:translate-x-0.5" /></>}
              </Button>
              <p className="text-center text-xs text-muted-foreground">Forgot your password? Ask your manager to set a new one.</p>
            </form>

            <div className="mt-8 border-t pt-6">
              <button type="button" onClick={() => setAppOpen(true)}
                className="flex w-full items-center gap-3 rounded-xl border bg-muted/40 p-3 text-left transition-colors hover:bg-muted">
                <div className="flex size-9 items-center justify-center rounded-lg bg-accent/10 text-accent"><DeviceMobile weight="duotone" className="size-5" /></div>
                <div className="flex-1">
                  <div className="text-sm font-medium">Get the Android app</div>
                  <div className="text-xs text-muted-foreground">Sell and check stock from a phone</div>
                </div>
                <ArrowRight className="size-4 text-muted-foreground" />
              </button>
            </div>
          </div>
        </div>
        <AppDownloadDialog open={appOpen} onOpenChange={setAppOpen} />
      </main>
    </div>
  );
}

function Brand({ subtitle }: { subtitle: string }) {
  return (
    <div className="flex items-center gap-3">
      <div className="flex size-11 items-center justify-center rounded-xl bg-white/70 ring-1 ring-emerald-900/10 backdrop-blur dark:bg-white/10 dark:ring-white/20">
        <FirstAidKit weight="duotone" className="size-6 text-emerald-700 dark:text-emerald-200" />
      </div>
      <div className="leading-tight">
        <div className="text-lg font-semibold">Pharmacy</div>
        <div className="text-xs text-emerald-900/70 dark:text-emerald-100/70">{subtitle}</div>
      </div>
    </div>
  );
}

/** A glimpse of the app on the brand panel: made-up figures drawn in the page (no screenshot to go stale). */
function Glimpse() {
  return (
    <div className="relative hidden h-[25rem] w-72 2xl:block" aria-hidden>
      <div className="absolute right-0 top-0 w-64 rotate-2 rounded-2xl bg-white p-5 text-slate-900 shadow-2xl shadow-emerald-900/15 ring-1 ring-emerald-900/5 dark:shadow-emerald-950/50">
        <div className="text-xs font-medium text-slate-500">Today’s sales · Main Branch</div>
        <div className="mt-1 flex items-baseline gap-2">
          <span className="text-3xl font-semibold tracking-tight">Rs.84,250</span>
          <span className="flex items-center gap-0.5 text-xs font-medium text-emerald-600"><TrendUp className="size-3.5" />12%</span>
        </div>
        <div className="mt-4 flex h-14 items-end gap-1.5">
          {[38, 52, 30, 64, 48, 72, 58, 86, 66, 94].map((h, i) => (
            <div key={i} className={i === 9 ? 'flex-1 rounded-sm bg-emerald-600' : 'flex-1 rounded-sm bg-emerald-100'} style={{ height: `${h}%` }} />
          ))}
        </div>
      </div>

      <div className="absolute left-0 top-44 w-56 -rotate-3 rounded-2xl bg-white p-4 text-slate-900 shadow-2xl shadow-emerald-900/15 ring-1 ring-emerald-900/5 dark:shadow-emerald-950/50">
        <div className="flex items-center justify-between text-xs">
          <span className="font-medium text-slate-500">Bill S-1042</span>
          <span className="rounded-full bg-emerald-50 px-2 py-0.5 font-medium text-emerald-700">Paid</span>
        </div>
        <div className="mt-3 space-y-1.5 text-sm">
          <div className="flex justify-between"><span>Panadol 500mg × 2</span><span className="tabular-nums">Rs.33</span></div>
          <div className="flex justify-between"><span>Augmentin 625mg</span><span className="tabular-nums">Rs.698</span></div>
          <div className="flex justify-between border-t border-dashed pt-1.5 font-semibold"><span>Total</span><span className="tabular-nums">Rs.731</span></div>
        </div>
      </div>

      <div className="absolute bottom-0 right-0 flex w-60 rotate-1 items-center gap-3 rounded-xl bg-amber-50 p-3 text-amber-900 shadow-xl shadow-emerald-900/15 ring-1 ring-amber-900/10 dark:shadow-emerald-950/40">
        <Hourglass weight="duotone" className="size-6 shrink-0 text-amber-600" />
        <div className="text-xs"><div className="font-semibold">6 batches expire in 30 days</div><div className="text-amber-800/70">Sell them first</div></div>
      </div>
    </div>
  );
}
