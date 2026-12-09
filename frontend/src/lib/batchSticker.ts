/** Batch stickers (jsPDF): the batch's own EAN-13, so the till knows which box is sold. */
import type { jsPDF } from 'jspdf';
import { ean13Modules } from './ean13';
import { formatPKR } from './format';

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
