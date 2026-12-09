import type { ReactNode } from 'react';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { ArrowLeft, ArrowRight, Check } from '@phosphor-icons/react';

/**
 * A guided setup: numbered steps across the top, one step's content, Back / Next. Steps
 * save as they go (each `onNext` may save and return false to stay), so leaving halfway
 * keeps what was done.
 */
export function Wizard({ title, intro, steps, step, onStep, onNext, busy, finishLabel = 'Finish', children }: {
  title: string; intro: string; steps: string[]; step: number; onStep: (i: number) => void;
  /** Called before moving on; return false to stay on this step. */
  onNext?: () => Promise<boolean> | boolean;
  busy?: boolean; finishLabel?: string; children: ReactNode;
}) {
  const last = step === steps.length - 1;
  const next = async () => {
    if (onNext && !(await onNext())) return;
    if (!last) onStep(step + 1);
  };
  return (
    <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-3 sm:p-6">
      <div>
        <Link to="/setup" className="text-sm text-muted-foreground hover:underline"><ArrowLeft className="inline size-3.5" /> Getting started</Link>
        <h1 className="mt-1 text-2xl font-semibold">{title}</h1>
        <p className="text-sm text-muted-foreground">{intro}</p>
      </div>
      <ol className="flex flex-wrap gap-2">
        {steps.map((s, i) => (
          <li key={s}>
            <button type="button" onClick={() => i < step && onStep(i)} disabled={i > step}
              className={cn('flex items-center gap-2 rounded-full border px-3 py-1.5 text-sm',
                i === step && 'border-accent bg-accent/10 font-medium', i < step && 'text-muted-foreground hover:bg-muted', i > step && 'opacity-50')}>
              <span className={cn('flex size-5 items-center justify-center rounded-full text-xs', i < step ? 'bg-accent text-accent-foreground' : 'bg-muted')}>
                {i < step ? <Check className="size-3" weight="bold" /> : i + 1}
              </span>
              {s}
            </button>
          </li>
        ))}
      </ol>
      <section className="rounded-xl border bg-card p-4 sm:p-5">{children}</section>
      <div className="flex justify-between gap-2">
        <Button variant="outline" onClick={() => onStep(step - 1)} disabled={step === 0 || busy}><ArrowLeft className="size-4 mr-1" />Back</Button>
        <Button onClick={next} disabled={busy} className="bg-accent hover:bg-accent/90 text-accent-foreground">
          {last ? finishLabel : <>Next<ArrowRight className="size-4 ml-1" /></>}
        </Button>
      </div>
    </div>
  );
}

/** A hint box inside a step. */
export function Tip({ children }: { children: ReactNode }) {
  return <div className="rounded-lg bg-muted p-3 text-sm text-muted-foreground">{children}</div>;
}
