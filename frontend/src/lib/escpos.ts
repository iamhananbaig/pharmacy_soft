import { billFigures } from '@/lib/format';
// ESC/POS encoder for thermal receipt printers. The low-level commands and the
// printer-safety rules (ASCII only, bold lines kept short of the right edge,
// tear-off feed) come from mess_soft's escpos.ts, which was tuned on real printers.
// The Android app will port this layout — change both together (CONVENTIONS.md).

import type { ReceiptData, ReceiptSettings } from '@/types/receipt';

const TEXT_ENCODER = new TextEncoder();

export interface EscPosProfile {
  printWidthDots: number;
  columns: number;
  font: 'A' | 'B';
}

export const PRINT_WIDTHS_80MM = [64, 66, 68, 70, 72] as const;

/** Characters that fit in a print area, always leaving one dot spare. */
export function columnsFor(widthDots: number, font: 'A' | 'B'): number {
  return Math.floor((widthDots - 1) / (font === 'A' ? 12 : 9));
}

export function profileFor(s: Pick<ReceiptSettings, 'paper_width' | 'text_size' | 'print_width_mm'>): EscPosProfile {
  if (s.paper_width === '80') {
    const mm = (PRINT_WIDTHS_80MM as readonly number[]).includes(s.print_width_mm) ? s.print_width_mm : 64;
    const dots = mm * 8;
    const font = s.text_size === 'compact' ? 'B' : 'A';
    return { printWidthDots: dots, columns: columnsFor(dots, font), font };
  }
  return { printWidthDots: 384, columns: 42, font: 'B' }; // 58mm stays on Font B
}

function concat(...arrays: Uint8Array[]): Uint8Array {
  const out = new Uint8Array(arrays.reduce((n, a) => n + a.length, 0));
  let o = 0;
  for (const a of arrays) { out.set(a, o); o += a.length; }
  return out;
}

const ASCII_REPLACEMENTS: Record<string, string> = {
  '‘': "'", '’': "'", '“': '"', '”': '"', '–': '-', '—': '-', '•': '*',
  '·': '.', '×': 'x', '…': '...', ' ': ' ', '₨': 'Rs',
};

/** Printable ASCII only: a byte >= 0x80 can swallow the next command on these printers. */
function text(str: string): Uint8Array {
  const ascii = str.normalize('NFKD').replace(/[\u0080-\u{10FFFF}]/gu, (ch) => ASCII_REPLACEMENTS[ch] ?? (/\p{M}/u.test(ch) ? '' : '?'));
  return TEXT_ENCODER.encode(ascii);
}
const bytes = (...v: number[]) => new Uint8Array(v);

export const initialize = () => bytes(0x1b, 0x40, 0x1c, 0x2e); // ESC @, FS . (leave Chinese mode)
const selectFont = (f: 'A' | 'B') => bytes(0x1b, 0x4d, f === 'A' ? 0 : 1);
const setPrintWidth = (dots: number) => bytes(0x1d, 0x57, dots & 0xff, (dots >> 8) & 0xff);
const align = (m: 'left' | 'center' | 'right') => bytes(0x1b, 0x61, m === 'left' ? 0 : m === 'center' ? 1 : 2);
const bold = (on: boolean) => bytes(0x1b, 0x45, on ? 1 : 0);
const doubleWidth = (on: boolean) => bytes(0x1d, 0x21, on ? 0x10 : 0);
const doubleHeight = (on: boolean) => bytes(0x1d, 0x21, on ? 0x01 : 0);
const doubleSize = (on: boolean) => bytes(0x1d, 0x21, on ? 0x11 : 0);
const feedLines = (n: number) => bytes(0x1b, 0x64, n);
const cut = () => bytes(0x1d, 0x56, 1);

/** CODE128 (subset B) with the text under it — a return starts by scanning the receipt. */
function barcode128(data: string): Uint8Array {
  const payload = text(`{B${data}`);
  return concat(
    bytes(0x1d, 0x68, 60), // GS h: height in dots
    bytes(0x1d, 0x77, 2), // GS w: module width
    bytes(0x1d, 0x48, 2), // GS H: text below
    bytes(0x1d, 0x6b, 73, payload.length), payload, // GS k 73 n data
  );
}

const padRight = (s: string, w: number) => (s.length >= w ? s.slice(0, w) : s + ' '.repeat(w - s.length));
const padLeft = (s: string, w: number) => (s.length >= w ? s : ' '.repeat(w - s.length) + s);

/** Left and right on one line; if they don't fit, the right part goes on its own line — never truncated. */
function twoColumns(left: string, right: string, width: number): string {
  if (left.length + right.length + 1 <= width) return left + ' '.repeat(width - left.length - right.length) + right + '\n';
  return left + '\n' + padLeft(right, width) + '\n';
}

/** Word-wrap to `width`; never drops text. */
function wrap(str: string, width: number): string[] {
  const lines: string[] = [];
  let current = '';
  for (let word of str.trim().split(/\s+/)) {
    while (word.length > width) {
      if (current) { lines.push(current); current = ''; }
      lines.push(word.slice(0, width));
      word = word.slice(width);
    }
    if (!word) continue;
    if (!current) current = word;
    else if (current.length + 1 + word.length <= width) current += ' ' + word;
    else { lines.push(current); current = word; }
  }
  if (current || lines.length === 0) lines.push(current);
  return lines;
}

/** Rs.1,234.50 — whole rupees without decimals, like on screen. */
export function rs(paisa: number): string {
  const r = paisa / 100;
  return 'Rs.' + r.toLocaleString('en-US', { minimumFractionDigits: Number.isInteger(r) ? 0 : 2, maximumFractionDigits: 2 });
}
const num = (paisa: number) => rs(paisa).slice(3);

/** Big centred bold heading (Font A, double width when it fits), else wrapped body text. */
function heading(str: string, p: EscPosProfile): Uint8Array {
  const safeA = columnsFor(p.printWidthDots, 'A') - 3;
  const parts: Uint8Array[] = [align('center'), bold(true)];
  if (str.length * 2 <= safeA) parts.push(selectFont('A'), doubleWidth(true), text(str + '\n'), doubleWidth(false));
  else if (str.length <= safeA) parts.push(selectFont('A'), text(str + '\n'));
  else parts.push(selectFont(p.font), text(wrap(str, p.columns - 3).join('\n') + '\n'));
  parts.push(bold(false), selectFont(p.font));
  return concat(...parts);
}

export interface EncodeOptions {
  /** Reprint of an earlier sale: marked DUPLICATE. */
  reprint?: boolean;
  /** The printer has a cutter (else a tear line and feed). */
  autoCut?: boolean;
}

/** A sale receipt. Settings come with the receipt data (Settings → Receipt). */
export function encodeReceipt(data: ReceiptData, { reprint = false, autoCut = false }: EncodeOptions = {}): Uint8Array {
  const s = data.settings;
  const p = profileFor(s);
  const W = p.columns - 3; // keep 3 characters off the right edge
  const rule = (ch: string) => concat(bold(true), text(ch.repeat(W) + '\n'), bold(false));
  const parts: Uint8Array[] = [initialize(), selectFont(p.font), setPrintWidth(p.printWidthDots)];

  parts.push(heading(data.pharmacy_name, p));
  parts.push(align('center'));
  for (const l of [data.branch.name, data.branch.address, data.branch.phone && `Ph: ${data.branch.phone}`, data.branch.licence_no && `Lic: ${data.branch.licence_no}`, ...s.header_lines.split(/\r?\n/)]) {
    if (l && l.trim()) parts.push(text(wrap(l.trim(), W).join('\n') + '\n'));
  }
  parts.push(rule('='));
  if (data.voided) {
    parts.push(bold(true), doubleSize(true), text('** VOID **\n'), doubleSize(false), text('Not valid as a receipt\n'), bold(false), rule('='));
  }

  parts.push(align('left'));
  parts.push(text(twoColumns(`Inv: ${data.number}`, `${data.date} ${data.time}`, W)));
  parts.push(text(twoColumns(`By: ${data.cashier}`, reprint ? 'DUPLICATE' : '', W)));
  if (data.customer) parts.push(text(wrap(`Customer: ${data.customer}`, W).join('\n') + '\n'));
  if (data.patient_name) parts.push(text(`Patient: ${data.patient_name}\n`));
  if (data.doctor_name) parts.push(text(`Doctor: ${data.doctor_name}\n`));
  parts.push(rule('-'));

  // Whole rupees when the bill is rounded; the rounding sits in the discount (see billFigures).
  const fig = billFigures(data);
  // Item, then "qty unit x rate ... amount" on the next line: long medicine names stay whole.
  for (const item of data.items) {
    parts.push(bold(true), text(wrap(item.name, W).join('\n') + '\n'), bold(false));
    const left = `  ${item.quantity} ${item.unit} x ${num(item.rate)}${item.discount_percent ? ` -${item.discount_percent}%` : ''}`;
    parts.push(text(twoColumns(left, num(fig.round(item.amount)), W)));
    if (s.show_batch && item.batch) parts.push(text(`  B: ${item.batch}\n`));
  }
  parts.push(rule('-'));

  const pair = (l: string, r: string) => text(twoColumns(l, r, W));
  if (fig.discount > 0) {
    parts.push(pair('Gross', rs(fig.items)), pair('Discount', `-${rs(fig.discount)}`));
    for (const d of data.deals ?? []) parts.push(pair(`  ${d.name}`.slice(0, W - 12), `-${rs(fig.round(d.discount))}`));
    if (data.bill_discount) parts.push(pair(`  ${data.bill_discount.label}`, `-${rs(fig.round(data.bill_discount.amount))}`));
  }
  if (data.tax_total > 0) parts.push(pair('Incl. sales tax', rs(data.tax_total)));

  const totalW = columnsFor(p.printWidthDots, 'A') - 3;
  const totalText = rs(data.total);
  parts.push(selectFont('A'), bold(true), doubleHeight(true), text('TOTAL' + ' '.repeat(Math.max(1, totalW - 5 - totalText.length)) + totalText + '\n'), doubleHeight(false), bold(false), selectFont(p.font));
  parts.push(rule('='));

  for (const pay of data.payments) {
    parts.push(pair(pay.label + (pay.reference ? ` (${pay.reference})` : ''), rs(pay.amount)));
  }
  if (data.amount_received !== null) {
    parts.push(pair('Cash received', rs(data.amount_received)), pair('Change', rs(data.change)));
  }
  if (data.fiscal_invoice_no) parts.push(text(`FBR Inv: ${data.fiscal_invoice_no}\n`));

  parts.push(feedLines(1), align('center'), barcode128(data.number), text('\n'));
  if (s.footer_text.trim()) parts.push(text(wrap(s.footer_text.trim(), W).join('\n') + '\n'));
  parts.push(align('left'));

  if (autoCut) {
    parts.push(feedLines(3), cut());
  } else {
    parts.push(feedLines(1), align('center'), text('- - - - - -  TEAR HERE  - - - - - -\n'), feedLines(Math.max(0, Math.min(10, s.tear_feed_lines))));
  }
  return concat(...parts);
}

export { padRight };

/** A row of a printed summary: a section heading (right = null), a label + amount, or a rule (left "-"). */
export interface SlipRow { left: string; right?: string | null; bold?: boolean }
export interface SlipData { heading: string; subheading: string[]; rows: SlipRow[]; settings: ReceiptSettings }

/** A plain slip of label / amount rows (cash closing) — the same layout as Android's `EscPos.slip`. */
export function encodeSlip(data: SlipData, { autoCut = false }: Pick<EncodeOptions, 'autoCut'> = {}): Uint8Array {
  const p = profileFor(data.settings);
  const W = p.columns - 3;
  const rule = () => text('-'.repeat(W) + '\n');
  const parts: Uint8Array[] = [initialize(), selectFont(p.font), setPrintWidth(p.printWidthDots), heading(data.heading, p), align('center')];
  for (const l of data.subheading) parts.push(text(wrap(l, W).join('\n') + '\n'));
  parts.push(rule(), align('left'));
  for (const r of data.rows) {
    if (r.left === '-') parts.push(rule());
    else if (r.right == null) parts.push(feedLines(1), bold(true), text(r.left + '\n'), bold(false));
    else parts.push(bold(!!r.bold), text(r.right === '' ? wrap(r.left, W).join('\n') + '\n' : twoColumns(r.left, r.right, W)), bold(false));
  }
  if (autoCut) parts.push(feedLines(3), cut());
  else parts.push(feedLines(1), align('center'), text('- - - - - -  TEAR HERE  - - - - - -\n'), feedLines(3));
  return concat(...parts);
}
