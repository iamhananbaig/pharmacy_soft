import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router';
import { buildSlides, COVER, END, FLOW, downloadSlidesPdf, type Slide } from '@/lib/guideSlides';
import { showErrorToast, showToast } from '@/lib/toast';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { ArrowLeft, ArrowRight, ArrowsIn, ArrowsOut, DownloadSimple, Printer, X } from '@phosphor-icons/react';

const W = 1600;
const H = 900;

/** Insights → User guide → Present as slides: a training deck of the app, made from the guide. */
export function GuideSlidesPage() {
  const navigate = useNavigate();
  const slides = useMemo(buildSlides, []);
  const [index, setIndex] = useState(() => Math.min(Math.max(Number(new URLSearchParams(location.hash.slice(1)).get('slide') ?? 1) - 1, 0), slides.length - 1));
  const [full, setFull] = useState(false);
  const [making, setMaking] = useState<number | null>(null);

  const download = async () => {
    setMaking(0);
    try {
      await downloadSlidesPdf(slides, setMaking);
      showToast('Slides downloaded as a PDF', 'success');
    } catch (err) {
      showErrorToast(err, 'Could not make the PDF');
    } finally {
      setMaking(null);
    }
  };
  const stage = useRef<HTMLDivElement>(null);
  const [scale, setScale] = useState(1);

  const go = useCallback((n: number) => setIndex(Math.min(Math.max(n, 0), slides.length - 1)), [slides.length]);
  const next = useCallback(() => setIndex((i) => Math.min(i + 1, slides.length - 1)), [slides.length]);
  const prev = useCallback(() => setIndex((i) => Math.max(i - 1, 0)), []);

  useEffect(() => { history.replaceState(null, '', `#slide=${index + 1}`); }, [index]);

  const toggleFull = useCallback(() => {
    if (document.fullscreenElement) document.exitFullscreen();
    else document.documentElement.requestFullscreen?.();
  }, []);
  useEffect(() => {
    const on = () => setFull(!!document.fullscreenElement);
    document.addEventListener('fullscreenchange', on);
    return () => document.removeEventListener('fullscreenchange', on);
  }, []);

  useEffect(() => {
    const key = (e: KeyboardEvent) => {
      if (['ArrowRight', 'PageDown', ' ', 'Enter'].includes(e.key)) { e.preventDefault(); next(); }
      else if (['ArrowLeft', 'PageUp', 'Backspace'].includes(e.key)) { e.preventDefault(); prev(); }
      else if (e.key === 'Home') go(0);
      else if (e.key === 'End') go(slides.length - 1);
      else if (e.key === 'f' || e.key === 'F') toggleFull();
      else if (e.key === 'Escape' && !document.fullscreenElement) navigate('/guide');
    };
    window.addEventListener('keydown', key);
    return () => window.removeEventListener('keydown', key);
  }, [next, prev, go, toggleFull, navigate, slides.length]);

  // Keep the 1600×900 slide fitted to the space it has.
  useLayoutEffect(() => {
    const el = stage.current;
    if (!el) return;
    const fit = () => setScale(Math.min(el.clientWidth / W, el.clientHeight / H));
    fit();
    const ro = new ResizeObserver(fit);
    ro.observe(el);
    return () => ro.disconnect();
  }, []);

  return (
    <div className={cn('flex flex-col bg-[#0d1a15] text-white print:block print:h-auto print:bg-white', full ? 'fixed inset-0 z-50 print:static' : 'h-[calc(100dvh-3.5rem)]')}>
      <div className="flex items-center gap-2 px-3 py-2 print:hidden">
        <Button variant="ghost" size="sm" className="text-white hover:bg-white/10 hover:text-white" onClick={() => navigate('/guide')}><X className="size-4 mr-1" />Close</Button>
        <span className="flex-1 text-center text-sm text-white/70">{index + 1} / {slides.length}</span>
        <Button variant="ghost" size="sm" className="text-white hover:bg-white/10 hover:text-white" onClick={download} disabled={making !== null}>
          <DownloadSimple className="size-4 sm:mr-1" /><span className="hidden sm:inline">{making !== null ? `Making PDF… ${making}/${slides.length}` : 'Download PDF'}</span>
        </Button>
        <Button variant="ghost" size="sm" className="text-white hover:bg-white/10 hover:text-white" onClick={() => window.print()}><Printer className="size-4 sm:mr-1" /><span className="hidden sm:inline">Print</span></Button>
        <Button variant="ghost" size="sm" className="text-white hover:bg-white/10 hover:text-white" onClick={toggleFull}>
          {full ? <ArrowsIn className="size-4 sm:mr-1" /> : <ArrowsOut className="size-4 sm:mr-1" />}<span className="hidden sm:inline">{full ? 'Exit full screen' : 'Full screen'}</span>
        </Button>
      </div>

      <div ref={stage} className="relative min-h-0 flex-1 print:hidden" onClick={(e) => (e.clientX > window.innerWidth / 3 ? next() : prev())}>
        <div className="absolute left-1/2 top-1/2 shadow-2xl" style={{ width: W, height: H, transform: `translate(-50%, -50%) scale(${scale})` }}>
          <SlideView slide={slides[index]} />
        </div>
      </div>

      <div className="flex items-center gap-3 px-3 py-2 print:hidden">
        <Button variant="ghost" size="icon" className="text-white hover:bg-white/10 hover:text-white" onClick={prev} disabled={index === 0} aria-label="Previous slide"><ArrowLeft className="size-5" /></Button>
        <div className="h-1.5 flex-1 overflow-hidden rounded-full bg-white/15"><div className="h-full bg-[#3fbf86] transition-all" style={{ width: `${((index + 1) / slides.length) * 100}%` }} /></div>
        <Button variant="ghost" size="icon" className="text-white hover:bg-white/10 hover:text-white" onClick={next} disabled={index === slides.length - 1} aria-label="Next slide"><ArrowRight className="size-5" /></Button>
        <span className="hidden text-xs text-white/50 md:inline">← → to move · F full screen · Esc to close</span>
      </div>

      {/* Print: every slide on its own landscape page. */}
      <div className="hidden print:block">
        {/* 0.65 × 1600×900 = 1040×585 px: fits a landscape A4 or Letter page. */}
        <style>{'@page { size: landscape; margin: 0 } @media print { .slide-page:not(:last-child) { break-after: page; } }'}</style>
        {slides.map((s, i) => (
          <div key={i} className="slide-page" style={{ width: '100vw', height: '100vh', overflow: 'hidden', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
            <div style={{ width: W * 0.65, height: H * 0.65, overflow: 'hidden' }}>
              <div style={{ width: W, height: H, transform: 'scale(0.65)', transformOrigin: 'top left' }}><SlideView slide={s} /></div>
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}

/** Headings: the app's own typeface, a little tighter. */
const HEAD = 'inherit';

function SlideView({ slide }: { slide: Slide }) {
  if (slide.kind === 'cover' || slide.kind === 'end') {
    const end = slide.kind === 'end';
    return (
      <div className="flex h-full w-full flex-col justify-center bg-[#12261E] px-[110px] text-[#F6F8F5]">
        <div className="text-[22px] font-semibold uppercase tracking-[0.08em] text-[#7FD3A8]">{(end ? END : COVER).eyebrow}</div>
        <h1 className="mt-4 max-w-[1200px] text-[84px] font-bold leading-[1.05]" style={{ fontFamily: HEAD }}>
          {(end ? END : COVER).title}
        </h1>
        <p className="mt-8 max-w-[1100px] text-[30px] leading-snug text-[#BFD8CC]">
          {(end ? END : COVER).text}
        </p>
      </div>
    );
  }
  if (slide.kind === 'flow') {
    return (
      <div className="flex h-full w-full flex-col bg-[#F6F8F5] px-[110px] py-[90px] text-[#12261E]">
        <div className="text-[22px] font-semibold uppercase tracking-[0.08em] text-[#0B7A4E]">Getting started</div>
        <h2 className="mt-2 text-[54px] font-bold leading-tight" style={{ fontFamily: HEAD }}>How the work flows</h2>
        <div className="mt-12 grid grid-cols-3 gap-6">
          {FLOW.map(([title, text], i) => (
            <div key={title} className="rounded-2xl border border-[#D5E0D9] bg-white p-8">
              <div className="text-[44px] font-bold leading-none text-[#0B7A4E]" style={{ fontFamily: HEAD }}>{i + 1}</div>
              <div className="mt-4 text-[30px] font-semibold" style={{ fontFamily: HEAD }}>{title}</div>
              <p className="mt-2 text-[24px] leading-snug text-[#3D4F47]">{text}</p>
            </div>
          ))}
        </div>
      </div>
    );
  }
  const List = slide.numbered ? 'ol' : 'ul';
  return (
    <div className="flex h-full w-full flex-col bg-[#F6F8F5] px-[90px] py-[70px] text-[#12261E]">
      <div className="text-[22px] font-semibold uppercase tracking-[0.08em] text-[#0B7A4E]">{slide.number}. {slide.section}</div>
      <h2 className="mt-2 text-[52px] font-bold leading-tight" style={{ fontFamily: HEAD }}>{slide.title}</h2>
      <div className="mt-8 grid min-h-0 flex-1 grid-cols-[520px_1fr] gap-12">
        <List className={cn('space-y-4 pl-9 text-[25px] leading-snug text-[#3D4F47] marker:font-semibold marker:text-[#0B7A4E]', slide.numbered ? 'list-decimal' : 'list-disc')}>
          {slide.points.map((p) => <li key={p} className="pl-2">{p}</li>)}
        </List>
        <figure className="flex min-h-0 flex-col">
          <img src={slide.img} alt={slide.caption} className="min-h-0 flex-1 rounded-2xl border border-[#CFD9D3] bg-[#E3EAE5] object-contain" />
          <figcaption className="mt-3 text-[20px] text-[#3D4F47]">{slide.caption}</figcaption>
        </figure>
      </div>
    </div>
  );
}
