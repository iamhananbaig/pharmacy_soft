import api from '@/services/api';
import { printer } from '@/services/printer';
import { encodeSlip, type SlipData } from '@/lib/escpos';
import { browserPrint, esc } from '@/lib/receiptPrint';

/** Prints a cash closing slip: on the paired thermal printer if one is set up, else through the browser. */
export async function printClosingSlip(closingId: number): Promise<'thermal' | 'browser'> {
  const slip = (await api.get<SlipData>(`/cash-closings/${closingId}/slip`)).data;
  if (printer.isConfigured) {
    await printer.printDocument(encodeSlip(slip, { autoCut: printer.autoCut }));
    return 'thermal';
  }
  const rows = slip.rows.map((r) => {
    if (r.left === '-') return '<hr>';
    if (r.right == null) return `<div class="b" style="margin-top:6px">${esc(r.left)}</div>`;
    if (r.right === '') return `<div>${esc(r.left)}</div>`;
    return `<div class="row ${r.bold ? 'b' : ''}"><span>${esc(r.left)}</span><span>${esc(r.right)}</span></div>`;
  }).join('');
  browserPrint(`<div class="c"><div class="title">${esc(slip.heading)}</div>${slip.subheading.map((l) => `<div>${esc(l)}</div>`).join('')}</div><hr>${rows}`, slip.settings.paper_width);
  return 'browser';
}
