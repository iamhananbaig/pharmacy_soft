import api from '@/services/api';
import { printer } from '@/services/printer';
import { encodeReceipt, rs } from '@/lib/escpos';
import { billFigures } from '@/lib/format';
import type { ReceiptData } from '@/types/receipt';

export const fetchReceipt = async (saleId: number) => (await api.get<ReceiptData>(`/sales/${saleId}/receipt`)).data;

/** A duplicate receipt was printed: the server notes it in the activity log (best effort). */
export const noteReprint = (saleId: number) => api.post(`/sales/${saleId}/reprint`).catch(() => {});

/**
 * Prints a sale receipt: on the paired thermal printer (USB serial / Bluetooth, ESC/POS)
 * if one is set up, otherwise through the browser's print dialog on a receipt-sized page —
 * which is how a USB receipt printer installed in Windows is reached.
 */
export async function printReceipt(data: ReceiptData, { reprint = false } = {}): Promise<'thermal' | 'browser'> {
  if (printer.isConfigured) {
    await printer.printDocument(encodeReceipt(data, { reprint, autoCut: printer.autoCut }));
    return 'thermal';
  }
  browserPrint(receiptHtml(data, reprint), data.settings.paper_width);
  return 'browser';
}

export const esc = (s: string) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]!));

function receiptHtml(d: ReceiptData, reprint: boolean): string {
  const fig = billFigures(d);
  const row = (l: string, r: string, cls = '') => `<div class="row ${cls}"><span>${l}</span><span>${r}</span></div>`;
  const branch = [d.branch.name, d.branch.address, d.branch.phone && `Ph: ${d.branch.phone}`, d.branch.licence_no && `Lic: ${d.branch.licence_no}`, ...d.settings.header_lines.split(/\r?\n/)]
    .filter((l) => l && l.trim()).map((l) => `<div>${esc(l!.trim())}</div>`).join('');
  return `<div class="c"><div class="title">${esc(d.pharmacy_name)}</div>${branch}</div><hr>
    ${d.voided ? '<div class="c big">** VOID **</div><div class="c">Not valid as a receipt</div><hr>' : ''}
    ${row(`Inv: ${esc(d.number)}`, `${d.date} ${d.time}`)}${row(`By: ${esc(d.cashier)}`, reprint ? 'DUPLICATE' : '')}
    ${d.customer ? `<div>Customer: ${esc(d.customer)}</div>` : ''}${d.patient_name ? `<div>Patient: ${esc(d.patient_name)}</div>` : ''}${d.doctor_name ? `<div>Doctor: ${esc(d.doctor_name)}</div>` : ''}<hr>
    ${d.items.map((i) => `<div class="b">${esc(i.name)}</div>${row(`&nbsp;&nbsp;${i.quantity} ${esc(i.unit)} × ${rs(i.rate).slice(3)}${i.discount_percent ? ` −${i.discount_percent}%` : ''}`, rs(fig.round(i.amount)).slice(3))}${d.settings.show_batch && i.batch ? `<div class="s">&nbsp;&nbsp;B: ${esc(i.batch)}</div>` : ''}`).join('')}<hr>
    ${fig.discount ? row('Gross', rs(fig.items)) + row('Discount', '−' + rs(fig.discount)) : ''}
    ${(d.deals ?? []).map((x) => row(`&nbsp;&nbsp;${esc(x.name)}`, '−' + rs(fig.round(x.discount)), 's')).join('')}${d.bill_discount ? row(`&nbsp;&nbsp;${esc(d.bill_discount.label)}`, '−' + rs(fig.round(d.bill_discount.amount)), 's') : ''}
    ${d.tax_total ? row('Incl. sales tax', rs(d.tax_total)) : ''}
    ${row('TOTAL', rs(d.total), 'total')}<hr>
    ${d.payments.map((p) => row(esc(p.label) + (p.reference ? ` (${esc(p.reference)})` : ''), rs(p.amount))).join('')}
    ${d.amount_received !== null ? row('Cash received', rs(d.amount_received)) + row('Change', rs(d.change)) : ''}
    ${d.fiscal_invoice_no ? `<div>FBR Inv: ${esc(d.fiscal_invoice_no)}</div>` : ''}
    <div class="c barcode">*${esc(d.number)}*</div>
    ${d.settings.footer_text.trim() ? `<div class="c s">${esc(d.settings.footer_text.trim())}</div>` : ''}`;
}

/** Prints HTML through a hidden iframe (no pop-up to block). */
export function browserPrint(body: string, paper: '58' | '80' | 'A4' = '80') {
  const frame = document.createElement('iframe');
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
  document.body.appendChild(frame);
  const width = paper === '58' ? '54mm' : paper === '80' ? '72mm' : 'auto';
  const doc = frame.contentDocument!;
  doc.open();
  doc.write(`<!doctype html><html><head><style>
    @page { size: ${paper === 'A4' ? 'A4' : `${paper}mm auto`}; margin: ${paper === 'A4' ? '12mm' : '2mm'}; }
    body { font: 12px/1.35 ui-monospace, Menlo, Consolas, monospace; width: ${width}; margin: 0; color: #000; }
    .c { text-align: center; } .title { font-size: 16px; font-weight: 700; } .big { font-size: 18px; font-weight: 700; }
    .row { display: flex; justify-content: space-between; gap: 8px; } .total { font-size: 16px; font-weight: 700; margin: 2px 0; }
    .b { font-weight: 700; } .s { font-size: 11px; } hr { border: 0; border-top: 1px dashed #000; margin: 4px 0; }
    .barcode { font-size: 14px; letter-spacing: 2px; margin-top: 6px; }
  </style></head><body>${body}</body></html>`);
  doc.close();
  const done = () => setTimeout(() => frame.remove(), 1000);
  frame.contentWindow!.addEventListener('afterprint', done);
  setTimeout(() => { frame.contentWindow!.focus(); frame.contentWindow!.print(); done(); }, 50);
}
