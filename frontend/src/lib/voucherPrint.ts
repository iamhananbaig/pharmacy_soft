import { formatDate, formatDateTime } from '@/lib/format';
import type { JournalEntry } from '@/types/accounts';

const esc = (s: string) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]!));
const money = (paisa: number) => (paisa / 100).toLocaleString('en-PK', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const ONES = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen',
  'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
const TENS = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
const upTo99 = (n: number) => (n < 20 ? ONES[n] : `${TENS[Math.floor(n / 10)]}${n % 10 ? `-${ONES[n % 10]}` : ''}`);
const upTo999 = (n: number) => [n >= 100 ? `${ONES[Math.floor(n / 100)]} hundred` : '', n % 100 ? upTo99(n % 100) : ''].filter(Boolean).join(' ');

/** Whole number in words the Pakistani way (crore, lakh, thousand). */
function words(n: number): string {
  if (n === 0) return 'zero';
  const parts: string[] = [];
  const crore = Math.floor(n / 10_000_000);
  if (crore) parts.push(`${words(crore)} crore`);
  n %= 10_000_000;
  for (const [size, name] of [[100_000, 'lakh'], [1000, 'thousand']] as const) {
    if (n >= size) parts.push(`${upTo99(Math.floor(n / size))} ${name}`);
    n %= size;
  }
  if (n) parts.push(upTo999(n));
  return parts.join(' ');
}

/** "Rupees one lakh twenty thousand and fifty paisa only". */
export function amountInWords(paisa: number): string {
  const rs = Math.floor(Math.abs(paisa) / 100);
  const ps = Math.abs(paisa) % 100;
  const text = `Rupees ${words(rs)}${ps ? ` and ${upTo99(ps)} paisa` : ''} only`;
  return text.charAt(0).toUpperCase() + text.slice(1);
}

const isMoney = (kind?: string) => kind === 'cash' || kind === 'bank' || kind === 'wallet';

/** Payment voucher (money out), receipt voucher (money in) or journal voucher — and cash or bank. */
export function voucherTitle(e: JournalEntry): string {
  const lines = e.lines ?? [];
  const outOf = lines.filter((l) => isMoney(l.account.kind) && l.credit > 0);
  const into = lines.filter((l) => isMoney(l.account.kind) && l.debit > 0);
  const via = (ls: typeof lines) => (ls.every((l) => l.account.kind === 'cash') ? 'Cash' : ls.every((l) => l.account.kind !== 'cash') ? 'Bank' : '');
  if (outOf.length && !into.length) return `${via(outOf)} payment voucher`.trim().replace(/^p/, 'P');
  if (into.length && !outOf.length) return `${via(into)} receipt voucher`.trim().replace(/^r/, 'R');
  if (into.length && outOf.length) return 'Transfer voucher';
  return 'Journal voucher';
}

/**
 * A voucher on A4 for the file: shop and branch, voucher no. and date, paid to / received from, narration,
 * account lines with debit / credit, amount in words, and signature boxes. Opens the browser's print dialog.
 */
export function printVoucher(e: JournalEntry, opts: { shop: string; branchName: (id: number) => string; printedBy?: string }) {
  const w = window.open('', '_blank', 'width=900,height=1000');
  if (!w) return false;
  const title = voucherTitle(e);
  const kind = title.split(' ').slice(-2, -1)[0];
  const party = kind === 'payment' ? 'Paid to' : kind === 'receipt' ? 'Received from' : 'Party';
  const lines = e.lines ?? [];
  const showBranch = new Set(lines.map((l) => l.branch_id)).size > 1;
  const signs = kind === 'payment' ? ['Prepared by', 'Checked by', 'Approved by', 'Received by'] : ['Prepared by', 'Checked by', 'Approved by'];
  w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>${esc(e.number)}</title><style>
    @page { size: A4; margin: 14mm; }
    * { box-sizing: border-box; }
    body { font: 12px/1.45 system-ui, -apple-system, 'Segoe UI', sans-serif; color: #111; margin: 0; }
    .head { display: flex; justify-content: space-between; align-items: flex-end; border-bottom: 2px solid #111; padding-bottom: 8px; }
    .shop { font-size: 20px; font-weight: 700; } .sub { color: #444; }
    h1 { font-size: 16px; margin: 0; text-transform: uppercase; letter-spacing: .06em; text-align: right; }
    .meta { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 24px; margin: 12px 0; }
    .meta div span { color: #555; display: inline-block; min-width: 135px; }
    .narr { border: 1px solid #bbb; padding: 6px 8px; margin-bottom: 12px; min-height: 32px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #999; padding: 5px 7px; vertical-align: top; text-align: left; }
    th { background: #f0f0f0; font-weight: 600; }
    td.n, th.n { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; width: 110px; }
    td.code { white-space: nowrap; width: 70px; }
    .memo { color: #555; font-size: 11px; }
    tfoot td { font-weight: 700; background: #fafafa; }
    .words { margin-top: 10px; } .words b { font-weight: 600; }
    .signs { display: grid; grid-template-columns: repeat(${signs.length}, 1fr); gap: 24px; margin-top: 56px; }
    .signs div { border-top: 1px solid #111; padding-top: 4px; text-align: center; }
    .signs small { display: block; color: #555; min-height: 15px; }
    .foot { margin-top: 18px; color: #666; font-size: 10px; display: flex; justify-content: space-between; }
    .rev { color: #b00; font-weight: 700; border: 2px solid #b00; padding: 2px 8px; display: inline-block; margin-top: 4px; }
  </style></head><body>
    <div class="head">
      <div><div class="shop">${esc(opts.shop)}</div><div class="sub">${esc(e.branch?.name ?? '')}</div></div>
      <div><h1>${esc(title)}</h1><div class="sub" style="text-align:right">${esc(e.type_label)}</div>${e.reversed_by ? `<div class="rev">REVERSED by ${esc(e.reversed_by.number)}</div>` : ''}</div>
    </div>
    <div class="meta">
      <div><span>Voucher no.</span><b>${esc(e.number)}</b></div>
      <div><span>Date</span><b>${formatDate(e.entry_date)}</b></div>
      ${e.payee ? `<div><span>${party}</span><b>${esc(e.payee)}</b></div>` : ''}
      ${e.reference ? `<div><span>Reference / cheque</span>${esc(e.reference)}</div>` : ''}
      ${e.drawer_user ? `<div><span>Cash drawer</span>${esc(e.drawer_user.name)}</div>` : ''}
      ${e.reversal_of ? `<div><span>Reverses</span>${esc(e.reversal_of.number)}</div>` : ''}
    </div>
    <div class="narr"><span class="sub">Narration:</span> ${esc(e.memo)}</div>
    <table>
      <thead><tr><th>Code</th><th>Account</th>${showBranch ? '<th>Branch</th>' : ''}<th class="n">Debit (Rs)</th><th class="n">Credit (Rs)</th></tr></thead>
      <tbody>${lines.map((l) => `<tr><td class="code">${esc(l.account.code)}</td><td>${esc(l.account.name)}${l.memo ? `<div class="memo">${esc(l.memo)}</div>` : ''}</td>${showBranch ? `<td>${esc(opts.branchName(l.branch_id))}</td>` : ''}<td class="n">${l.debit ? money(l.debit) : ''}</td><td class="n">${l.credit ? money(l.credit) : ''}</td></tr>`).join('')}</tbody>
      <tfoot><tr><td colspan="${showBranch ? 3 : 2}">Total</td><td class="n">${money(e.total)}</td><td class="n">${money(e.total)}</td></tr></tfoot>
    </table>
    <div class="words"><b>Amount in words:</b> ${esc(amountInWords(e.total))}</div>
    <div class="signs">${signs.map((s, i) => `<div>${s}<small>${i === 0 && e.created_by ? esc(e.created_by) : ''}</small></div>`).join('')}</div>
    <div class="foot"><span>Posted ${esc(formatDateTime(e.created_at))}${e.created_by ? ` by ${esc(e.created_by)}` : ''}</span><span>Printed ${esc(formatDateTime(new Date().toISOString()))}${opts.printedBy ? ` by ${esc(opts.printedBy)}` : ''}</span></div>
    <script>window.onload = () => { window.print(); };</script>
  </body></html>`);
  w.document.close();
  return true;
}
