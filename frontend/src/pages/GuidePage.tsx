import { useMemo, useState } from 'react';
import { useAuth } from '@/contexts/AuthContext';
import { GUIDE, GUIDE_VIDEOS, type GuideBlock, type GuideSection } from '@/lib/guide';
import { PageHeader } from '@/components/PageHeader';
import { SearchInput } from '@/components/SearchInput';
import { Button } from '@/components/ui/button';
import { Kbd } from '@/components/ui/kbd';
import { cn } from '@/lib/utils';
import { useNavigate } from 'react-router';
import { ArrowUp, DownloadSimple, Lightbulb, PresentationChart, Printer, WarningCircle } from '@phosphor-icons/react';
import { buildSlides, downloadSlidesPdf } from '@/lib/guideSlides';
import { showErrorToast, showToast } from '@/lib/toast';

const textOf = (b: GuideBlock): string =>
  'p' in b ? b.p : 'steps' in b ? b.steps.join(' ') : 'list' in b ? b.list.join(' ') : 'tip' in b ? b.tip : 'warn' in b ? b.warn
    : 'img' in b ? b.caption : 'video' in b ? b.caption : b.keys.flat().join(' ');

/**
 * Insights → User guide: how to do each everyday job, in short numbered steps with a picture of
 * the screen. Sections follow the work (products → orders → receiving → selling → closing the day
 * → accounts); it shows those the signed-in person's role allows (all on request), with search
 * and printing.
 */
export function GuidePage() {
  const { hasPermission } = useAuth();
  const navigate = useNavigate();
  const [making, setMaking] = useState(false);
  const downloadDeck = async () => {
    setMaking(true);
    try {
      await downloadSlidesPdf(buildSlides());
      showToast('Training slides downloaded as a PDF', 'success');
    } catch (err) {
      showErrorToast(err, 'Could not make the PDF');
    } finally {
      setMaking(false);
    }
  };
  const [search, setSearch] = useState('');
  const [all, setAll] = useState(false);
  const [zoom, setZoom] = useState<{ src: string; caption: string } | null>(null);

  const mine = (s: GuideSection) => s.permission.length === 0 || s.permission.some(hasPermission);
  const sections = useMemo(() => {
    const q = search.trim().toLowerCase();
    return GUIDE.filter((s) => all || mine(s))
      .map((s) => ({ ...s, topics: q ? s.topics.filter((t) => `${s.title} ${s.summary} ${t.title} ${t.blocks.map(textOf).join(' ')}`.toLowerCase().includes(q)) : s.topics }))
      .filter((s) => s.topics.length > 0);
  }, [search, all, hasPermission]); // eslint-disable-line react-hooks/exhaustive-deps
  const hidden = GUIDE.filter((s) => !mine(s)).length;

  return (
    <div className="flex flex-col gap-5 p-3 sm:p-6 print:p-0">
      <PageHeader title="User guide" description="How to do each job, step by step, with a picture of every screen — and short videos of the everyday jobs."
        action={(
          <div className="flex gap-2 print:hidden">
            <Button onClick={() => navigate('/guide/slides')} className="bg-accent hover:bg-accent/90 text-accent-foreground"><PresentationChart className="size-4 sm:mr-1" /><span className="hidden sm:inline">Present as slides</span></Button>
            <Button variant="outline" onClick={downloadDeck} disabled={making}><DownloadSimple className="size-4 sm:mr-1" /><span className="hidden sm:inline">{making ? 'Making PDF…' : 'Download slides'}</span></Button>
            <Button variant="outline" onClick={() => window.print()}><Printer className="size-4 sm:mr-1" /><span className="hidden sm:inline">Print</span></Button>
          </div>
        )} />
      <div className="flex flex-wrap items-center gap-3 print:hidden">
        <div className="min-w-56 flex-1"><SearchInput value={search} onChange={setSearch} placeholder="Search the guide, e.g. return, discount, GRN, expense…" /></div>
        {hidden > 0 && (
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4" checked={all} onChange={(e) => setAll(e.target.checked)} />
            Show every section ({hidden} more for other roles)</label>
        )}
      </div>

      {!search.trim() && (
        <section aria-label="Watch how it's done" className="space-y-2 print:hidden">
          <h2 className="text-base font-semibold">Watch how it’s done</h2>
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {GUIDE_VIDEOS.map((v) => (
              <figure key={v.video} className="space-y-1.5 rounded-xl border bg-card p-2">
                <video src={v.video} controls preload="metadata" playsInline className="block w-full rounded-lg bg-black" />
                <figcaption className="px-1 text-sm"><b>{v.title}</b><span className="block text-xs text-muted-foreground">{v.caption}</span></figcaption>
              </figure>
            ))}
          </div>
        </section>
      )}

      {!search.trim() && (
        <nav aria-label="Sections" className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3 print:hidden">
          {sections.map((s, i) => (
            <a key={s.id} href={`#${s.id}`} className="flex gap-3 rounded-xl border bg-card p-3 transition-colors hover:bg-muted">
              <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary/10 text-sm font-semibold text-primary">{i + 1}</span>
              <span>
                <span className="block font-medium">{s.title}</span>
                <span className="block text-xs text-muted-foreground">{s.summary}</span>
              </span>
            </a>
          ))}
        </nav>
      )}

      <div className="max-w-4xl space-y-10">
        {sections.length === 0 && <p className="text-muted-foreground">Nothing in the guide matches “{search}”.</p>}
        {sections.map((s, i) => (
          <section key={s.id} id={s.id} className="scroll-mt-4 space-y-5">
            <div className="flex items-start gap-3 border-b pb-2">
              <span className="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-full bg-primary text-sm font-semibold text-primary-foreground">{i + 1}</span>
              <div className="flex-1">
                <h2 className="text-xl font-semibold">{s.title}</h2>
                <div className="text-sm text-muted-foreground">{s.summary} <span className="text-xs">· For: {s.audience}{!mine(s) && ' (not part of your role)'}</span></div>
              </div>
              <a href="#top" onClick={(e) => { e.preventDefault(); window.scrollTo({ top: 0, behavior: 'smooth' }); }}
                className="text-xs text-muted-foreground hover:underline print:hidden" aria-label="Back to the sections"><ArrowUp className="inline size-3.5" /> Top</a>
            </div>
            {s.topics.map((t) => (
              <div key={t.title} className="space-y-3">
                <h3 className="text-base font-semibold">{t.title}</h3>
                {t.blocks.map((b, j) => <Block key={j} b={b} onZoom={setZoom} />)}
              </div>
            ))}
          </section>
        ))}
      </div>

      {zoom && (
        <div role="dialog" aria-label={zoom.caption} className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4 print:hidden" onClick={() => setZoom(null)}>
          <figure className="max-h-full max-w-6xl">
            <img src={zoom.src} alt={zoom.caption} className="max-h-[85dvh] w-auto rounded-lg shadow-2xl" />
            <figcaption className="mt-2 text-center text-sm text-white">{zoom.caption} — click anywhere to close</figcaption>
          </figure>
        </div>
      )}
    </div>
  );
}

function Block({ b, onZoom }: { b: GuideBlock; onZoom: (z: { src: string; caption: string }) => void }) {
  if ('p' in b) return <p className="text-sm leading-relaxed">{b.p}</p>;
  if ('img' in b) {
    return (
      <figure className="space-y-1.5 break-inside-avoid">
        <button type="button" onClick={() => onZoom({ src: b.img, caption: b.caption })} className="block w-full overflow-hidden rounded-lg border bg-muted/30 shadow-sm print:shadow-none" aria-label={`Enlarge: ${b.caption}`}>
          <img src={b.img} alt={b.caption} loading="lazy" className="block w-full print:mx-auto print:max-h-[85mm] print:w-auto" />
        </button>
        <figcaption className="text-xs text-muted-foreground">{b.caption}</figcaption>
      </figure>
    );
  }
  if ('video' in b) {
    return (
      <figure className="space-y-1.5 break-inside-avoid print:hidden">
        <video src={b.video} controls preload="metadata" playsInline className="block w-full rounded-lg border bg-black shadow-sm" />
        <figcaption className="text-xs text-muted-foreground">{b.caption}</figcaption>
      </figure>
    );
  }
  if ('steps' in b) {
    return (
      <ol className="space-y-2 text-sm leading-relaxed">
        {b.steps.map((x, i) => (
          <li key={x} className="flex gap-3">
            <span className="flex size-6 shrink-0 items-center justify-center rounded-full border text-xs font-semibold">{i + 1}</span>
            <span className="pt-0.5">{x}</span>
          </li>
        ))}
      </ol>
    );
  }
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
