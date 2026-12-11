import { useMemo, useState } from 'react';
import { useAuth } from '@/contexts/AuthContext';
import { GUIDE, type GuideBlock, type GuideSection } from '@/lib/guide';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { Button } from '@/components/ui/button';
import { Kbd } from '@/components/ui/kbd';
import { cn } from '@/lib/utils';
import { Lightbulb, Printer, WarningCircle } from '@phosphor-icons/react';

const textOf = (b: GuideBlock): string =>
  'p' in b ? b.p : 'steps' in b ? b.steps.join(' ') : 'list' in b ? b.list.join(' ') : 'tip' in b ? b.tip : 'warn' in b ? b.warn : b.keys.flat().join(' ');

/**
 * Help → User guide: how to do each everyday job, in plain steps. Shows the sections for what
 * the signed-in person's role allows (all of them on request), with search and printing.
 */
export function GuidePage() {
  const { hasPermission } = useAuth();
  const [search, setSearch] = useState('');
  const [all, setAll] = useState(false);

  const mine = (s: GuideSection) => s.permission.length === 0 || s.permission.some(hasPermission);
  const sections = useMemo(() => {
    const q = search.trim().toLowerCase();
    return GUIDE.filter((s) => all || mine(s))
      .map((s) => ({ ...s, topics: q ? s.topics.filter((t) => `${s.title} ${t.title} ${t.blocks.map(textOf).join(' ')}`.toLowerCase().includes(q)) : s.topics }))
      .filter((s) => s.topics.length > 0);
  }, [search, all, hasPermission]); // eslint-disable-line react-hooks/exhaustive-deps
  const hidden = GUIDE.filter((s) => !mine(s)).length;

  return (
    <div className="flex flex-col gap-4 p-3 sm:p-6 print:p-0">
      <PageHeader title="User guide" description="How to do each job in the app, step by step."
        action={<Button variant="outline" onClick={() => window.print()} className="print:hidden"><Printer className="size-4 sm:mr-1" /><span className="hidden sm:inline">Print</span></Button>} />
      <div className="flex flex-wrap items-center gap-3 print:hidden">
        <div className="min-w-56 flex-1"><SearchInput value={search} onChange={setSearch} placeholder="Search the guide, e.g. return, discount, printer…" /></div>
        {hidden > 0 && (
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={all} onChange={(e) => setAll(e.target.checked)} />
            Show every section ({hidden} more for other roles)</label>
        )}
      </div>

      <div className="flex gap-6">
        <nav className="sticky top-4 hidden max-h-[calc(100dvh-8rem)] w-56 shrink-0 self-start overflow-y-auto text-sm lg:block print:hidden" aria-label="Contents">
          <div className="mb-2 text-xs font-medium uppercase text-muted-foreground">Contents</div>
          <ul className="space-y-1">
            {sections.map((s) => <li key={s.id}><a href={`#${s.id}`} className="block rounded px-2 py-1 hover:bg-muted">{s.title}</a></li>)}
          </ul>
        </nav>

        <div className="min-w-0 max-w-3xl flex-1 space-y-8">
          {sections.length === 0 && <p className="text-muted-foreground">Nothing in the guide matches “{search}”.</p>}
          {sections.map((s) => (
            <section key={s.id} id={s.id} className="scroll-mt-4 space-y-4 break-inside-avoid-page">
              <div className="border-b pb-1">
                <h2 className="text-xl font-semibold">{s.title}</h2>
                <div className="text-xs text-muted-foreground">For: {s.audience}{!mine(s) && ' · not part of your role'}</div>
              </div>
              {s.topics.map((t) => (
                <div key={t.title} className="space-y-2">
                  <h3 className="font-semibold">{t.title}</h3>
                  {t.blocks.map((b, i) => <Block key={i} b={b} />)}
                </div>
              ))}
            </section>
          ))}
        </div>
      </div>
    </div>
  );
}

function Block({ b }: { b: GuideBlock }) {
  if ('p' in b) return <p className="text-sm leading-relaxed">{b.p}</p>;
  if ('steps' in b) return <ol className="list-decimal space-y-1 pl-5 text-sm leading-relaxed">{b.steps.map((x) => <li key={x}>{x}</li>)}</ol>;
  if ('list' in b) return <ul className="list-disc space-y-1 pl-5 text-sm leading-relaxed">{b.list.map((x) => <li key={x}>{x}</li>)}</ul>;
  if ('keys' in b) {
    return (
      <div className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
        {b.keys.map(([k, d]) => <div key={k} className="flex items-center gap-3"><Kbd className="min-w-14 justify-center">{k}</Kbd><span>{d}</span></div>)}
      </div>
    );
  }
  const warn = 'warn' in b;
  return (
    <div className={cn('flex gap-2 rounded-md p-3 text-sm', warn ? 'bg-amber-500/10 text-amber-800 dark:text-amber-300' : 'bg-emerald-500/10 text-emerald-800 dark:text-emerald-300')}>
      {warn ? <WarningCircle className="mt-0.5 size-4 shrink-0" /> : <Lightbulb className="mt-0.5 size-4 shrink-0" />}
      <span>{warn ? b.warn : b.tip}</span>
    </div>
  );
}
