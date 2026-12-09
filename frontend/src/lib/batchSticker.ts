/** Batch stickers (jsPDF): the batch's own EAN-13, so the till knows which box is sold. */
import type { jsPDF } from 'jspdf';
import { ean13Modules } from './ean13';
import { formatPKR } from './format';

/** Label stock: one label per page on a roll printer, or a grid on A4 sheets. Sizes in mm. */
export const LAYOUTS = {
  'roll-38x25': { label: 'Label roll 38 × 25 mm', w: 38, h: 25, cols: 1, rows: 1, page: [38, 25] },
  'roll-50x25': { label: 'Label roll 50 × 25 mm', w: 50, h: 25, cols: 1, rows: 1, page: [50, 25] },
  'a4-24': { label: 'A4 sheet, 24 labels (70 × 37 mm)', w: 70, h: 37, cols: 3, rows: 8, page: [210, 297] },
} as const;
export type LayoutKey = keyof typeof LAYOUTS;

/** Opens a PDF of these stickers (each `count` times) on the chosen label stock. */
export async function stickerPdf(stickers: Sticker[], layout: LayoutKey, showPrice: boolean): Promise<void> {
  const L = LAYOUTS[layout];
  const { jsPDF } = await import('jspdf');
  const orientation = L.page[0] > L.page[1] ? 'landscape' : 'portrait';
  const doc = new jsPDF({ unit: 'mm', format: [...L.page], orientation });
  const perPage = L.cols * L.rows;
  const offsetX = (L.page[0] - L.cols * L.w) / 2;
  const offsetY = (L.page[1] - L.rows * L.h) / 2;
  let n = 0;
  for (const st of stickers) {
    for (let k = 0; k < st.count; k++) {
      if (n > 0 && n % perPage === 0) doc.addPage([...L.page], orientation);
      const slot = n % perPage;
      drawSticker(doc, st, offsetX + (slot % L.cols) * L.w, offsetY + Math.floor(slot / L.cols) * L.h, L.w, L.h, showPrice);
      n++;
    }
  }
  window.open(doc.output('bloburl'), '_blank');
}

export interface Sticker { batch_id: number; code: string; name: string; unit_name: string | null; barcode: string; batch_no: string; expiry_date: string | null; price: number | null; count: number }

/** "2027-03-31" → "03/2027", as printed on packs. */
export function expiryLabel(date: string | null): string {
  return date ? `${date.slice(5, 7)}/${date.slice(0, 4)}` : '—';
}

/** Name, pack and price, then batch and expiry in bold, then the batch's barcode. */
export function drawSticker(doc: jsPDF, st: Sticker, x: number, y: number, w: number, h: number, showPrice: boolean) {
  const pad = 1.5;
  const inner = w - pad * 2;
  const small = h < 30;
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(small ? 7 : 9);
  doc.text(doc.splitTextToSize(st.name, inner)[0], x + pad, y + pad + 2.5);
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(small ? 6.5 : 8);
  const line2 = y + pad + (small ? 5.3 : 6.5);
  doc.text(st.unit_name ?? '', x + pad, line2);
  if (showPrice && st.price !== null) {
    doc.setFont('helvetica', 'bold');
    doc.text(formatPKR(st.price), x + w - pad, line2, { align: 'right' });
  }
  const line3 = line2 + (small ? 2.8 : 3.5);
  doc.setFont('helvetica', 'bold');
  doc.text(`B: ${st.batch_no || '—'}`, x + pad, line3);
  doc.text(`EXP ${expiryLabel(st.expiry_date)}`, x + w - pad, line3, { align: 'right' });

  const top = line3 + 1;
  const digitsSpace = 2.5;
  const barHeight = Math.max(4, Math.min(12, y + h - pad - digitsSpace - top));
  const module = Math.min(0.33, inner / 95);
  const left = x + (w - module * 95) / 2;
  const bits = ean13Modules(st.barcode);
  doc.setFillColor(0, 0, 0);
  for (let i = 0; i < bits.length; i++) {
    if (bits[i] === '1') doc.rect(left + i * module, top, module, barHeight, 'F');
  }
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(small ? 5.5 : 7);
  doc.text(st.barcode, x + w / 2, top + barHeight + digitsSpace - 0.4, { align: 'center' });
}
