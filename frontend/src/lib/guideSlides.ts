import { GUIDE, type GuideBlock } from '@/lib/guide';

/**
 * The training slides, made from the user guide (lib/guide.ts) so the two never drift apart:
 * a cover, the work flow, every guide topic that has a screenshot, and a closing slide. Shown by
 * GuideSlidesPage and downloaded as a PDF by `downloadSlidesPdf`.
 */
export type Slide =
  | { kind: 'cover' }
  | { kind: 'flow' }
  | { kind: 'topic'; section: string; number: number; title: string; points: string[]; numbered: boolean; img: string; caption: string }
  | { kind: 'end' };

export const FLOW = [
  ['Products', 'Set up what you sell: packs, barcodes, prices.'],
  ['Purchase orders', 'Order what is running low from suppliers.'],
  ['Receiving goods', 'Check the delivery in; stock goes up.'],
  ['Selling', 'Bill customers at the till; stock goes down.'],
  ['Closing the day', 'Count each drawer and check the day.'],
  ['Accounts', 'The books keep themselves; add expenses.'],
] as const;

export const COVER = {
  eyebrow: 'Staff guide',
  title: 'How to use the pharmacy software',
  text: 'From adding a product to closing the day — step by step, with the real screens.',
};

export const END = {
  eyebrow: 'Need help?',
  title: 'The full guide is always in the app',
  text: 'Insights → User guide: every job step by step, with search. Still stuck? Note the time and what the screen said, and tell the manager.',
};

export function buildSlides(): Slide[] {
  const slides: Slide[] = [{ kind: 'cover' }, { kind: 'flow' }];
  GUIDE.forEach((s, i) => {
    for (const t of s.topics) {
      const img = t.blocks.find((b): b is Extract<GuideBlock, { img: string }> => 'img' in b);
      if (!img) continue;
      const text = t.blocks.find((b) => 'steps' in b || 'list' in b) as { steps?: string[]; list?: string[] } | undefined;
      const lone = t.blocks.find((b): b is { p: string } => 'p' in b);
      const points = text?.steps ?? text?.list ?? (lone ? [lone.p] : []);
      slides.push({ kind: 'topic', section: s.title, number: i + 1, title: t.title, points: points.slice(0, 6), numbered: !!text?.steps, img: img.img, caption: img.caption });
    }
  });
  slides.push({ kind: 'end' });
  return slides;
}

// ── PDF ──────────────────────────────────────────────────────────────────────────────

const INK = '#12261E';
const PAPER = '#F6F8F5';
const GREEN = '#0B7A4E';
const BODY = '#3D4F47';
const SOFT = '#BFD8CC';
const LIGHT_GREEN = '#7FD3A8';

/** The PDF's built-in font has no arrows, emoji or minus sign: plain stand-ins. */
const pdfText = (s: string) => s.replace(/→/g, '>').replace(/↔/g, '<>').replace(/−/g, '-').replace(/[\u{1F300}-\u{1FAFF}]/gu, '').replace(/\s+/g, ' ').trim();

/** A screenshot as a JPEG data URL with its size (jsPDF can't read WebP). */
async function loadImage(src: string): Promise<{ data: string; w: number; h: number }> {
  const img = new Image();
  img.src = src;
  await img.decode();
  const canvas = document.createElement('canvas');
  canvas.width = img.naturalWidth;
  canvas.height = img.naturalHeight;
  const ctx = canvas.getContext('2d')!;
  ctx.fillStyle = '#ffffff';
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  ctx.drawImage(img, 0, 0);
  return { data: canvas.toDataURL('image/jpeg', 0.85), w: img.naturalWidth, h: img.naturalHeight };
}

/**
 * Builds the slides as a 16:9 PDF (one slide per page, drawn at 1600 × 900 points) and saves it.
 * [onProgress] gets the slide number being drawn.
 */
export async function downloadSlidesPdf(slides: Slide[], onProgress?: (n: number) => void): Promise<void> {
  const { jsPDF } = await import('jspdf');
  const W = 1600;
  const H = 900;
  const doc = new jsPDF({ orientation: 'landscape', unit: 'pt', format: [W, H] });

  const text = (s: string, x: number, y: number, size: number, color: string, opts: { bold?: boolean; width?: number; lineHeight?: number } = {}) => {
    doc.setFont('helvetica', opts.bold ? 'bold' : 'normal');
    doc.setFontSize(size);
    doc.setTextColor(color);
    const lines = opts.width ? doc.splitTextToSize(pdfText(s), opts.width) as string[] : [pdfText(s)];
    const lh = size * (opts.lineHeight ?? 1.25);
    lines.forEach((line, i) => doc.text(line, x, y + i * lh, { baseline: 'top' }));
    return y + lines.length * lh;
  };
  const background = (color: string) => { doc.setFillColor(color); doc.rect(0, 0, W, H, 'F'); };

  for (let i = 0; i < slides.length; i++) {
    onProgress?.(i + 1);
    if (i > 0) doc.addPage([W, H], 'landscape');
    const s = slides[i];
    if (s.kind === 'cover' || s.kind === 'end') {
      const c = s.kind === 'cover' ? COVER : END;
      background(INK);
      text(c.eyebrow.toUpperCase(), 110, 300, 22, LIGHT_GREEN, { bold: true });
      const y = text(c.title, 110, 345, 80, PAPER, { bold: true, width: 1250, lineHeight: 1.08 });
      text(c.text, 110, y + 30, 30, SOFT, { width: 1150, lineHeight: 1.35 });
    } else if (s.kind === 'flow') {
      background(PAPER);
      text('GETTING STARTED', 110, 90, 22, GREEN, { bold: true });
      text('How the work flows', 110, 125, 54, INK, { bold: true });
      const cw = (1380 - 48) / 3;
      FLOW.forEach(([title, body], k) => {
        const x = 110 + (k % 3) * (cw + 24);
        const y = 250 + Math.floor(k / 3) * 270;
        doc.setFillColor('#FFFFFF');
        doc.setDrawColor('#D5E0D9');
        doc.roundedRect(x, y, cw, 246, 16, 16, 'FD');
        text(String(k + 1), x + 32, y + 30, 44, GREEN, { bold: true });
        text(title, x + 32, y + 92, 30, INK, { bold: true });
        text(body, x + 32, y + 138, 24, BODY, { width: cw - 64, lineHeight: 1.3 });
      });
    } else {
      background(PAPER);
      text(`${s.number}. ${s.section}`.toUpperCase(), 90, 70, 22, GREEN, { bold: true });
      text(s.title, 90, 102, 50, INK, { bold: true, width: 1420 });
      let y = 200;
      s.points.forEach((p, k) => {
        text(s.numbered ? `${k + 1}.` : '•', 90, y, 24, GREEN, { bold: true });
        y = text(p, 128, y, 24, BODY, { width: 480, lineHeight: 1.3 }) + 14;
      });
      // The screen, fitted into the right-hand box, with its caption.
      const box = { x: 660, y: 200, w: 850, h: 600 };
      try {
        const img = await loadImage(s.img);
        const scale = Math.min(box.w / img.w, box.h / img.h);
        const w = img.w * scale;
        const h = img.h * scale;
        doc.setFillColor('#E3EAE5');
        doc.roundedRect(box.x, box.y, box.w, h, 14, 14, 'F');
        doc.addImage(img.data, 'JPEG', box.x + (box.w - w) / 2, box.y, w, h);
        doc.setDrawColor('#CFD9D3');
        doc.roundedRect(box.x, box.y, box.w, h, 14, 14, 'S');
        text(s.caption, box.x, box.y + h + 14, 20, BODY, { width: box.w });
      } catch {
        text(`[Screenshot: ${s.caption}]`, box.x, box.y, 22, BODY, { width: box.w });
      }
    }
    // Page number, bottom right.
    doc.setFont('helvetica', 'normal');
    doc.setFontSize(16);
    doc.setTextColor(s.kind === 'cover' || s.kind === 'end' ? SOFT : '#7A8A83');
    doc.text(`${i + 1} / ${slides.length}`, W - 60, H - 40, { align: 'right' });
  }
  doc.save('pharmacy-software-training.pdf');
}
