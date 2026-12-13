import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { getErrorMessage, showErrorToast, showToast } from '@/lib/toast';
import { billFigures, formatPKR, toPaisa } from '@/lib/format';
import { packBreakdown } from '@/lib/qty';
import { fetchReceipt, noteReprint, printReceipt } from '@/lib/receiptPrint';
import { CameraScanButton } from '@/components/CameraScanButton';
import { useScanListener } from '@/hooks/useScanListener';
import { METHOD_LABELS, type Customer, type CustomerDetail, type DiscountRequest, type HeldBill, type PosDeal, type PosLookup, type PosProduct, type PosUnit, type Quote } from '@/types/sales';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { formatDateTime } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Kbd } from '@/components/ui/kbd';
import { StatusBadge } from '@/components/StatusBadge';
import { ExpiryText } from '@/components/ExpiryText';
import { ShortcutsDialog } from '@/components/ShortcutsDialog';
import { CustomerPicker } from '@/components/sales/CustomerPicker';
import { ItemHistorySheet } from '@/components/sales/ItemHistorySheet';
import { cn } from '@/lib/utils';
import { Barcode, Gift, HandPalm, Hourglass, Keyboard, Lightbulb, MapPin, Pause, Printer, Trash, User, WarningCircle, X } from '@phosphor-icons/react';
import { confirmDialog, promptDialog } from '@/components/ConfirmHost';

interface Line { key: string; product: PosProduct; unitId: number; quantity: number; discount: string; batch: { id: number; label: string } | null; scannedBatchId?: number | null }
/** `approvalId`: a manager's discount approval asked for this bill (DiscountRequest). */
interface BillDiscount { type: 'percent' | 'amount'; value: string }
/** `dealApply`: packages picked for this bill; `dealSkip`: automatic deals taken off it. */
interface Draft { ref: string; lines: Line[]; customerId: number | null; contactId: number | null; patient: string; doctor: string; approvalId?: number | null; billDiscount?: BillDiscount; dealApply?: number[]; dealSkip?: number[] }
interface SplitRow { method: string; amount: string; reference: string }

const newRef = () => crypto.randomUUID();
const emptyDraft = (): Draft => ({ ref: newRef(), lines: [], customerId: null, contactId: null, patient: '', doctor: '', approvalId: null, billDiscount: { type: 'percent', value: '' }, dealApply: [], dealSkip: [] });
const dealsBody = (d: Draft) => ({ apply: d.dealApply ?? [], skip: d.dealSkip ?? [] });
/** The bill discount as the API takes it (Rs → paisa), or null. */
const billDiscountBody = (b?: BillDiscount) => {
  const v = Number(b?.value);
  if (!b || !v || v <= 0) return null;
  return { type: b.type, value: b.type === 'amount' ? toPaisa(b.value) : v };
};
/** Barcode digits, a GS1 string or a product code: looked up exactly; anything else is a name search. */
const looksLikeCode = (q: string) => /^\d{6,}$/.test(q) || q.startsWith('(') || q.startsWith(']') || q.includes('\x1D') || /^P\d{3,}$/i.test(q);

/**
 * What a scan-less add sells by default: the smallest pack (a strip when there are strips),
 * the single unit for syrups and ampoules, and loose units only when the only pack is a big
 * bulk one (a jar of 100) that may be sold loose. Any other pack is one click / ← → away.
 */
function defaultUnit(product: PosProduct): PosUnit {
  const sorted = [...product.units].sort((a, b) => a.multiplier - b.multiplier);
  const packs = sorted.filter((u) => u.multiplier > 1);
  if (packs.length === 0) return sorted[0];
  if (packs.length === 1 && packs[0].multiplier > 30 && product.allow_loose_sale) return sorted[0];
  return packs[0];
}

/**
 * The till. Scanner-first: scan anywhere (2D codes pick their batch), or type a name and use
 * ↑ ↓ Enter. Everything is priced by the server (quote), so totals here are what is charged.
 * The bill is kept in this browser until it's saved, and saving twice can't sell twice.
 */
/** "Pack ×30" — tells apart two products of the same name sold in different pack sizes. */
const packsLabel = (units: { name: string; multiplier: number }[]) => {
  const big = [...units].sort((a, b) => b.multiplier - a.multiplier)[0];
  return big && big.multiplier > 1 ? `${big.name} ×${big.multiplier}` : '';
};

export function PosPage() {
  const { branch, hasPermission } = useAuth();
  // Anyone at the till may type a discount; over their limit it goes to a manager.
  const canDiscount = hasPermission('sales:create');
  const canOverride = hasPermission('customers:credit-override');
  const storageKey = `pos-draft-${branch?.id}`;

  const [draft, setDraft] = useState<Draft>(() => {
    try { return JSON.parse(localStorage.getItem(storageKey) ?? '') as Draft; } catch { return emptyDraft(); }
  });
  /** The bill came back from before a reload: say so, with a one-click clear. */
  const [restored, setRestored] = useState(() => draft.lines?.length > 0);
  const [customer, setCustomer] = useState<CustomerDetail | null>(null);
  const [quote, setQuote] = useState<Quote | null>(null);
  const [quoteError, setQuoteError] = useState('');
  const [selected, setSelected] = useState(0);
  const [q, setQ] = useState('');
  const [results, setResults] = useState<PosProduct[]>([]);
  const [dealResults, setDealResults] = useState<PosDeal[]>([]);
  const [activeResult, setActiveResult] = useState(0);
  /** Pack chosen for the highlighted result (← →); null = the default pack. */
  const [resultUnit, setResultUnit] = useState<number | null>(null);
  const [scanError, setScanError] = useState('');
  const [method, setMethod] = useState('cash');
  const [received, setReceived] = useState('');
  const [reference, setReference] = useState('');
  const [split, setSplit] = useState<SplitRow[] | null>(null);
  const [methods, setMethods] = useState<string[]>(['cash']);
  const [busy, setBusy] = useState(false);
  const [lastSale, setLastSale] = useState<{ id: number; number: string; total: number; change: number } | null>(null);
  const [picking, setPicking] = useState(false);
  const [history, setHistory] = useState<{ id: number; name: string } | null>(null);
  const [help, setHelp] = useState(false);
  const [held, setHeld] = useState<HeldBill[]>([]);
  const [heldOpen, setHeldOpen] = useState(false);
  const [approval, setApproval] = useState<DiscountRequest | null>(null);
  const [approvalMsg, setApprovalMsg] = useState('');
  const searchInput = useRef<HTMLInputElement>(null);
  const receivedInput = useRef<HTMLInputElement>(null);

  const lines = draft.lines;
  const update = useCallback((patch: Partial<Draft>) => setDraft((d) => ({ ...d, ...patch })), []);
  const setLines = useCallback((fn: (l: Line[]) => Line[]) => setDraft((d) => ({ ...d, lines: fn(d.lines) })), []);

  // Keep the bill across reloads; each branch has its own. Save only into the key that was loaded.
  const loadedKey = useRef(storageKey);
  useEffect(() => {
    if (loadedKey.current === storageKey) return;
    loadedKey.current = storageKey;
    try {
      const saved = JSON.parse(localStorage.getItem(storageKey) ?? '') as Draft;
      setDraft(saved); setRestored(saved.lines?.length > 0);
    } catch { setDraft(emptyDraft()); setRestored(false); }
  }, [storageKey]);
  useEffect(() => { if (!lines.length) setRestored(false); }, [lines.length]);
  useEffect(() => { if (loadedKey.current === storageKey) localStorage.setItem(storageKey, JSON.stringify(draft)); }, [draft, storageKey]);
  useEffect(() => {
    api.get<{ sales?: { payment_methods?: string[] } }>('/settings/till').then((r) => {
      if (r.data.sales?.payment_methods?.length) setMethods(r.data.sales.payment_methods);
    }).catch(() => {});
  }, []);
  useEffect(() => {
    if (!draft.customerId) { setCustomer(null); return; }
    api.get<CustomerDetail>(`/customers/${draft.customerId}`).then((r) => setCustomer(r.data)).catch(() => setCustomer(null));
  }, [draft.customerId]);

  // Server prices the bill whenever it changes.
  useEffect(() => {
    if (lines.length === 0) { setQuote(null); setQuoteError(''); return; }
    const t = setTimeout(() => {
      api.post<Quote>('/sales/quote', {
        customer_id: draft.customerId,
        discount_request_id: draft.approvalId ?? null,
        bill_discount: billDiscountBody(draft.billDiscount),
        deals: { apply: draft.dealApply ?? [], skip: draft.dealSkip ?? [] },
        items: lines.map((l) => ({ product_unit_id: l.unitId, quantity: l.quantity, discount_percent: Number(l.discount) || 0, batch_id: l.batch?.id ?? null, scanned_batch_id: l.scannedBatchId ?? null })),
      }).then((r) => { setQuote(r.data); setQuoteError(''); }).catch((err) => setQuoteError(getErrorMessage(err, 'Could not price the bill')));
    }, 180);
    return () => clearTimeout(t);
  }, [lines, draft.customerId, draft.approvalId, approval?.status, draft.billDiscount, draft.dealApply, draft.dealSkip]);

  // Bills on hold at this branch (any till): kept fresh so a parked customer isn't forgotten.
  const loadHeld = useCallback(() => {
    api.get<HeldBill[]>('/held-bills').then((r) => setHeld(r.data)).catch(() => {});
  }, []);
  useEffect(() => {
    loadHeld();
    const t = setInterval(loadHeld, 30000);
    return () => clearInterval(t);
  }, [loadHeld, branch?.id]);

  // A discount sent to a manager: check every few seconds until they answer.
  useEffect(() => {
    const id = draft.approvalId;
    if (!id) { setApproval(null); return; }
    let stop = false;
    let timer: ReturnType<typeof setTimeout>;
    const check = async () => {
      try {
        const r = (await api.get<DiscountRequest>(`/discount-requests/${id}`)).data;
        if (stop) return;
        setApproval((prev) => {
          if (prev?.status === 'pending' && r.status === 'approved') showToast(`Discount approved by ${r.reviewed_by}`, 'success');
          return r;
        });
        if (r.status === 'rejected') {
          setApprovalMsg(`${r.reviewed_by ?? 'The manager'} turned the discount down${r.review_note ? `: ${r.review_note}` : ''}. Change the discount to sell.`);
          setDraft((d) => (d.approvalId === id ? { ...d, approvalId: null } : d));
          return;
        }
        if (r.status === 'cancelled' || r.status === 'used') { setDraft((d) => (d.approvalId === id ? { ...d, approvalId: null } : d)); return; }
        if (r.status === 'pending') timer = setTimeout(check, 3000);
      } catch {
        if (!stop) timer = setTimeout(check, 6000);
      }
    };
    void check();
    return () => { stop = true; clearTimeout(timer); };
  }, [draft.approvalId]);

  // Name search as you type.
  useEffect(() => {
    const text = q.trim();
    if (text.length < 2 || looksLikeCode(text)) { setResults([]); setDealResults([]); return; }
    const t = setTimeout(() => {
      api.get<{ items: PosProduct[]; deals?: PosDeal[] }>('/pos/search', { params: { q: text, customer_id: draft.customerId ?? undefined } })
        .then((r) => { setResults(r.data.items); setDealResults(r.data.deals ?? []); setActiveResult(0); }).catch(() => { setResults([]); setDealResults([]); });
    }, 150);
    return () => clearTimeout(t);
  }, [q, draft.customerId]);

  const addLine = useCallback((product: PosProduct, unitId?: number | null, batch?: { id: number; label: string } | null, scannedBatchId?: number | null) => {
    const unit = product.units.find((u) => u.id === unitId) ?? defaultUnit(product);
    setLines((ls) => {
      const i = ls.findIndex((l) => l.unitId === unit.id && (l.batch?.id ?? null) === (batch?.id ?? null));
      if (i >= 0) {
        setSelected(i);
        return ls.map((l, j) => (j === i ? { ...l, quantity: l.quantity + 1, scannedBatchId: l.scannedBatchId ?? scannedBatchId ?? null } : l));
      }
      setSelected(ls.length);
      return [...ls, { key: newRef(), product, unitId: unit.id, quantity: 1, discount: '', batch: batch ?? null, scannedBatchId: scannedBatchId ?? null }];
    });
    setQ('');
    setResults([]);
    setDealResults([]);
    setScanError('');
  }, [setLines]);

  /** A deal picked from the search: its items go on the bill and it applies to this bill. */
  const addDeal = useCallback((d: PosDeal) => {
    setDraft((dr) => {
      let ls = dr.lines;
      for (const p of d.lines) {
        const i = ls.findIndex((l) => l.unitId === p.product_unit_id && !l.batch);
        ls = i >= 0
          ? ls.map((l, j) => (j === i ? { ...l, quantity: Math.max(l.quantity, p.quantity) } : l))
          : [...ls, { key: newRef(), product: p.product, unitId: p.product_unit_id, quantity: p.quantity, discount: '', batch: null, scannedBatchId: null }];
      }
      return { ...dr, lines: ls, dealApply: [...new Set([...(dr.dealApply ?? []), d.id])], dealSkip: (dr.dealSkip ?? []).filter((x) => x !== d.id) };
    });
    setQ(''); setResults([]); setDealResults([]); setScanError('');
    showToast(`${d.name} added`, 'success');
  }, []);
  /** Take a deal off this bill, or put it back. */
  const toggleDeal = (id: number, auto: boolean, on: boolean) => setDraft((dr) => ({
    ...dr,
    dealApply: auto ? dr.dealApply ?? [] : on ? [...new Set([...(dr.dealApply ?? []), id])] : (dr.dealApply ?? []).filter((x) => x !== id),
    dealSkip: !auto ? dr.dealSkip ?? [] : on ? (dr.dealSkip ?? []).filter((x) => x !== id) : [...new Set([...(dr.dealSkip ?? []), id])],
  }));

  const scan = useCallback(async (code: string) => {
    setScanError('');
    try {
      const r = (await api.get<PosLookup>('/pos/lookup', { params: { code, customer_id: draft.customerId ?? undefined } })).data;
      if (r.batch?.expired) { setScanError(`Batch ${r.batch.batch_no} of ${r.name} has EXPIRED — do not sell it.`); return; }
      if (r.gs1?.batch_no && !r.batch) showToast(`Batch ${r.gs1.batch_no} isn't in this branch's stock — selling the first-expiring batch instead`, 'info');
      if (r.sticker?.problem === 'other_branch') showToast(`This sticker is from another branch's batch ${r.sticker.batch_no} — selling the first-expiring batch instead`, 'info');
      // The system already sold this batch out: the box in hand went out as another batch earlier.
      // Sell from what the system has, and keep the sticker on the line for the shelf count.
      if (r.sticker?.problem === 'none_left') showToast(`System shows no stock left of batch ${r.sticker.batch_no} — selling it as the first-expiring batch. Tell the manager: a shelf count is due.`, 'error');
      addLine(r, r.product_unit_id, r.batch ? { id: r.batch.id, label: r.batch.batch_no } : null, r.sticker?.problem === 'none_left' ? r.sticker.batch_id : null);
    } catch (err) {
      setScanError(getErrorMessage(err, `Nothing found for “${code}”`));
    } finally {
      setQ('');
      searchInput.current?.focus();
    }
  }, [addLine, draft.customerId]);

  useScanListener(scan, searchInput);

  const submitSearch = async () => {
    const text = q.trim();
    if (!text) return;
    if (looksLikeCode(text)) { await scan(text); return; }
    if (results[activeResult]) { addLine(results[activeResult], resultUnit); return; }
    const first = (await api.get<{ items: PosProduct[] }>('/pos/search', { params: { q: text } }).catch(() => null))?.data.items[0];
    if (first) addLine(first); else setScanError(`No product matches “${text}”.`);
  };

  const total = quote?.total ?? 0;
  const fig = billFigures({ subtotal: quote?.subtotal ?? 0, discount_total: quote?.discount_total ?? 0, total });
  const lineQuote = (i: number) => quote?.lines[i];
  const blocking = quote?.lines.some((l) => l.available < l.quantity * l.multiplier) ?? false;

  const changeQty = (i: number, delta: number) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, quantity: Math.max(1, l.quantity + delta) } : l)));
  const removeLine = (i: number) => { setLines((ls) => ls.filter((_, j) => j !== i)); setSelected((s) => Math.max(0, Math.min(s, lines.length - 2))); };

  const clearBill = useCallback(() => {
    setDraft(emptyDraft()); setRestored(false);
    setApproval(null); setApprovalMsg('');
    setMethod('cash'); setReceived(''); setReference(''); setSplit(null); setScanError(''); setQuote(null);
    searchInput.current?.focus();
  }, []);

  const payments = (): { method: string; amount: number; reference?: string | null }[] | null => {
    if (split) {
      return split.filter((r) => Number(r.amount) > 0).map((r) => ({ method: r.method, amount: toPaisa(r.amount), reference: r.reference.trim() || null }));
    }
    if (method === 'cash') return null; // all cash (default)
    return [{ method, amount: total, reference: reference.trim() || null }];
  };

  const pay = async (override = false) => {
    if (!lines.length || busy) return;
    if (quoteError) { showToast(quoteError, 'error'); return; }
    if (blocking) { showToast('Some lines are short of stock — fix the quantities first', 'error'); return; }
    if (quote?.needs_approval) { showToast('The discount is over your limit — ask a manager to approve it first', 'error'); return; }
    if ((method === 'credit' || split?.some((r) => r.method === 'credit')) && !draft.customerId) { setPicking(true); return; }
    const cashDue = split ? toPaisa(split.find((r) => r.method === 'cash')?.amount || 0) : method === 'cash' ? total : 0;
    const got = received.trim() === '' ? null : toPaisa(received);
    if (got !== null && cashDue > 0 && got < cashDue) { showToast(`Cash received is less than ${formatPKR(cashDue)}`, 'error'); receivedInput.current?.focus(); return; }
    setBusy(true);
    try {
      const r = await api.post<{ id: number; number: string; total: number; change: number; replayed: boolean }>('/sales', {
        client_ref: draft.ref,
        items: lines.map((l) => ({ product_unit_id: l.unitId, quantity: l.quantity, discount_percent: Number(l.discount) || 0, batch_id: l.batch?.id ?? null, scanned_batch_id: l.scannedBatchId ?? null })),
        customer_id: draft.customerId, customer_contact_id: draft.contactId,
        patient_name: draft.patient.trim() || null, doctor_name: draft.doctor.trim() || null,
        payments: payments(), amount_received: cashDue > 0 ? got : null, credit_override: override,
        discount_request_id: draft.approvalId ?? null,
        bill_discount: billDiscountBody(draft.billDiscount),
        deals: dealsBody(draft),
      });
      const sale = r.data;
      setLastSale({ id: sale.id, number: sale.number, total: sale.total, change: sale.change });
      clearBill();
      showToast(`${sale.number} saved${sale.change ? ` — change ${formatPKR(sale.change)}` : ''}`, 'success');
      fetchReceipt(sale.id).then(async (rc) => { if (rc.settings.auto_print) await printReceipt(rc); }).catch((err) => showErrorToast(err, 'Saved, but the receipt did not print. Use Ctrl+P.'));
    } catch (err) {
      const status = (err as { response?: { status?: number } }).response?.status;
      const msg = getErrorMessage(err, 'The bill was not saved');
      if (!status) {
        showToast('No connection — the bill was NOT saved. Press Pay again when back online (it will not be charged twice).', 'error');
      } else if (status === 422 && canOverride && /limit|on hold|overdue/i.test(msg) && await confirmDialog(`${msg}\n\nAllow this credit sale anyway?`)) {
        setBusy(false);
        await pay(true);
        return;
      } else {
        showToast(msg, 'error');
      }
    } finally {
      setBusy(false);
    }
  };

  const reprint = useCallback(async () => {
    if (!lastSale) return;
    try { await printReceipt(await fetchReceipt(lastSale.id), { reprint: true }); noteReprint(lastSale.id); } catch (err) { showErrorToast(err, 'Printing failed'); }
  }, [lastSale]);

  /** Park this bill (the customer steps aside); any till of the branch can pick it up. */
  const holdBill = useCallback(async (ask = true) => {
    if (!lines.length) return false;
    const suggested = draft.patient.trim() || customer?.name || '';
    let label: string | null = suggested;
    if (ask) {
      label = await promptDialog(`Put this bill on hold?\n${lines.length} item${lines.length === 1 ? '' : 's'} · ${formatPKR(quote?.total ?? 0)}. Pick it up later from “Held bills” on any till.\n\nName or note (optional):`, { initial: suggested, minLength: 0 });
      if (label === null) return false;
    }
    try {
      await api.post('/held-bills', { label: label.trim() || null, payload: draft, item_count: lines.length, total: quote?.total ?? 0 });
      clearBill();
      loadHeld();
      showToast('Bill on hold', 'success');
      return true;
    } catch (err) {
      showErrorToast(err, 'Could not hold the bill');
      return false;
    }
  }, [lines.length, draft, customer?.name, quote?.total, clearBill, loadHeld]);

  const resumeBill = async (h: HeldBill) => {
    if (lines.length) {
      if (!await confirmDialog(`Put the current bill on hold and open ${h.label ?? 'the held bill'}?`)) return;
      if (!await holdBill(false)) return;
    }
    try {
      const r = await api.delete<HeldBill>(`/held-bills/${h.id}`);
      const payload = r.data.payload as Draft;
      setDraft({ ...emptyDraft(), ...payload });
      setSelected(0); setHeldOpen(false); setApprovalMsg('');
      loadHeld();
      searchInput.current?.focus();
    } catch (err) {
      showErrorToast(err, 'Someone else already picked up that bill');
      loadHeld();
    }
  };

  /** The discount is over the limit: send the bill to a manager and wait for the answer. */
  const askApproval = async () => {
    if (!quote) return;
    const note = await promptDialog(`Ask a manager to approve this discount?\nDiscount ${formatPKR(quote.discount_total)} on a ${formatPKR(quote.subtotal)} bill${quote.discount_limit !== null ? ` (your limit: ${quote.discount_limit}%)` : ''}. You can hold the bill and serve someone else while you wait.\n\nNote for the manager (optional):`, { minLength: 0 });
    if (note === null) return;
    try {
      const r = await api.post<DiscountRequest>('/discount-requests', {
        client_ref: draft.ref, customer_id: draft.customerId, note: note.trim() || null, bill_discount: billDiscountBody(draft.billDiscount), deals: dealsBody(draft),
        items: lines.map((l) => ({ product_unit_id: l.unitId, quantity: l.quantity, discount_percent: Number(l.discount) || 0 })),
      });
      setApprovalMsg('');
      setApproval(r.data);
      update({ approvalId: r.data.id });
    } catch (err) {
      showErrorToast(err, 'Could not send the request');
    }
  };
  const cancelApproval = async () => {
    if (draft.approvalId) await api.post(`/discount-requests/${draft.approvalId}/cancel`).catch(() => {});
    update({ approvalId: null });
    setApproval(null);
  };
  const waiting = approval?.status === 'pending';

  // Keyboard map.
  useEffect(() => {
    const onKey = async (e: KeyboardEvent) => {
      const k = e.key;
      const inField = e.target instanceof HTMLInputElement || e.target instanceof HTMLSelectElement || e.target instanceof HTMLTextAreaElement;
      if (k === 'F2') { e.preventDefault(); searchInput.current?.focus(); return; }
      if (k === 'F4') { e.preventDefault(); if (!lines.length || await confirmDialog('Clear this bill?')) clearBill(); return; }
      if (k === 'F8') { e.preventDefault(); setMethod('cash'); setSplit(null); receivedInput.current?.focus(); return; }
      if (k === 'F6') { e.preventDefault(); void holdBill(); return; }
      if (k === 'F7') { e.preventDefault(); loadHeld(); setHeldOpen(true); return; }
      if (k === 'F12') { e.preventDefault(); setPicking(true); return; }
      if (k === 'F3' && lines[selected]) {
        e.preventDefault();
        const l = lines[selected];
        const units = [...l.product.units].sort((a, b) => a.multiplier - b.multiplier);
        const next = units[(units.findIndex((u) => u.id === l.unitId) + 1) % units.length];
        setLines((ls) => ls.map((x, j) => (j === selected ? { ...x, unitId: next.id } : x)));
        return;
      }
      if ((e.ctrlKey || e.metaKey) && k.toLowerCase() === 's') { e.preventDefault(); void pay(); return; }
      if ((e.ctrlKey || e.metaKey) && k.toLowerCase() === 'p') { e.preventDefault(); void reprint(); return; }
      if ((e.ctrlKey || e.metaKey) && k.toLowerCase() === 'd') { e.preventDefault(); if (lines[selected]) removeLine(selected); return; }
      if ((e.ctrlKey || e.metaKey) && k.toLowerCase() === 'h') { e.preventDefault(); const l = lines[selected]; if (l) setHistory({ id: l.product.product_id, name: l.product.name }); return; }
      if (inField) return;
      if (k === '?') { e.preventDefault(); setHelp(true); return; }
      if (k === 'ArrowDown') { e.preventDefault(); setSelected((s) => Math.min(lines.length - 1, s + 1)); return; }
      if (k === 'ArrowUp') { e.preventDefault(); setSelected((s) => Math.max(0, s - 1)); return; }
      if ((k === '+' || k === '=') && lines[selected]) { e.preventDefault(); changeQty(selected, 1); return; }
      if (k === '-' && lines[selected]) { e.preventDefault(); changeQty(selected, -1); }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  });

  const pickCustomer = (c: Customer) => { update({ customerId: c.id, contactId: null }); if (method === 'cash') setMethod('credit'); };
  const change = method === 'cash' && !split && received ? toPaisa(received) - total : null;
  const splitLeft = split ? total - split.reduce((s, r) => s + (Number(r.amount) ? toPaisa(r.amount) : 0), 0) : 0;
  const allMethods = useMemo(() => [...methods, ...(draft.customerId ? ['credit'] : [])], [methods, draft.customerId]);

  return (
    <div className="flex flex-col gap-3 p-3 sm:p-4 lg:h-[calc(100dvh-4rem)] lg:flex-row">
      {/* Bill */}
      <div className="flex min-h-0 min-w-0 flex-1 flex-col gap-3">
        <form onSubmit={(e) => { e.preventDefault(); void submitSearch(); }} className="relative">
          <Barcode className="absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted-foreground" />
          <Input ref={searchInput} value={q} onChange={(e) => setQ(e.target.value)} autoFocus autoComplete="off" className="h-12 pl-10 pr-24 text-base md:text-base"
            placeholder="Scan, or type a product name…"
            onKeyDown={(e) => {
              if (e.key === 'ArrowDown' && results.length) { e.preventDefault(); setActiveResult((a) => Math.min(results.length - 1, a + 1)); setResultUnit(null); }
              if (e.key === 'ArrowUp' && results.length) { e.preventDefault(); setActiveResult((a) => Math.max(0, a - 1)); setResultUnit(null); }
              // ← → choose the pack (Box, Strip, Tablet…) of the highlighted result.
              if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight') && results[activeResult]) {
                e.preventDefault();
                const r = results[activeResult];
                const units = [...r.units].sort((a, b) => a.multiplier - b.multiplier);
                const at = units.findIndex((u) => u.id === (resultUnit ?? defaultUnit(r).id));
                const next = units[Math.max(0, Math.min(units.length - 1, at + (e.key === 'ArrowRight' ? 1 : -1)))];
                setResultUnit(next.id);
              }
              if (e.key === 'Escape') { setQ(''); setResults([]); setDealResults([]); }
            }} />
          <div className="absolute right-2 top-1/2 flex -translate-y-1/2 items-center gap-1">
            <CameraScanButton continuous onScan={scan} />
            <button type="button" onClick={() => setHelp(true)} className="hidden items-center gap-1 text-xs text-muted-foreground sm:flex"><Keyboard className="size-4" /><Kbd>?</Kbd></button>
          </div>
          {(results.length > 0 || dealResults.length > 0) && (
            <ul className="absolute z-30 mt-1 max-h-[60vh] w-full overflow-y-auto rounded-md border bg-popover p-1 shadow-lg">
              {dealResults.map((d) => (
                <li key={`deal-${d.id}`}>
                  <button type="button" onClick={() => addDeal(d)} className="flex w-full items-center justify-between gap-3 rounded px-3 py-2 text-left text-sm hover:bg-muted">
                    <span className="min-w-0">
                      <span className="font-medium"><Gift className="mr-1 inline size-4 text-emerald-600" />{d.name}</span> <span className="text-muted-foreground">· {d.summary}</span>
                      {d.lines.length > 0 && <span className="block truncate text-xs text-muted-foreground">Adds {d.lines.map((l) => `${l.quantity} ${l.product.units.find((u) => u.id === l.product_unit_id)?.name ?? ''} ${l.product.name}`).join(' + ')}</span>}
                    </span>
                    <span className="shrink-0 rounded-md border px-2 py-1 text-xs font-medium">Add deal</span>
                  </button>
                </li>
              ))}
              {results.map((r, i) => {
                const chosen = i === activeResult && resultUnit ? resultUnit : defaultUnit(r).id;
                return (
                  <li key={r.product_id} onMouseEnter={() => { if (i !== activeResult) { setActiveResult(i); setResultUnit(null); } }}
                    className={cn('flex items-center justify-between gap-3 rounded px-3 py-2 text-sm', i === activeResult && 'bg-muted', r.sellable === 0 && 'opacity-60')}>
                    <button type="button" className="min-w-0 flex-1 text-left" onClick={() => addLine(r, chosen)}>
                      <span className="font-medium">{r.name}</span> {r.is_prescription && <StatusBadge status="Rx" variant="outline" />}
                      <span className="block truncate text-xs text-muted-foreground">
                        {r.rack && <b className="mr-1 text-foreground"><MapPin className="inline size-3" /> {r.rack}</b>}
                        {[r.generic, r.manufacturer, packsLabel(r.units)].filter(Boolean).join(' · ')}
                      </span>
                      <span className={cn('block text-xs', r.sellable ? 'text-muted-foreground' : 'text-destructive')}>{r.sellable ? `In stock: ${packBreakdown(r.sellable, r.units)}${r.in_reserve ? ` (${packBreakdown(r.in_reserve, r.units)} in back store)` : ''}` : 'Out of stock'}</span>
                    </button>
                    {/* Every pack with its price: click one (or ← → then Enter) to sell a whole box, a strip or loose. */}
                    <span className="flex shrink-0 flex-wrap justify-end gap-1">
                      {[...r.units].sort((a, b) => b.multiplier - a.multiplier).map((u) => (
                        <button key={u.id} type="button" disabled={u.price === null || (u.multiplier === 1 && !r.allow_loose_sale && r.units.length > 1)}
                          onClick={() => addLine(r, u.id)}
                          className={cn('rounded-md border px-2 py-1 text-right text-xs leading-tight disabled:opacity-40', u.id === chosen ? 'border-foreground bg-background font-semibold' : 'hover:bg-background')}>
                          <span className="block">{u.name}{u.multiplier > 1 && <span className="text-muted-foreground"> ×{u.multiplier}</span>}</span>
                          <span className="block tabular-nums">{u.price !== null ? formatPKR(u.price) : '—'}</span>
                        </button>
                      ))}
                    </span>
                  </li>
                );
              })}
            </ul>
          )}
        </form>
        {restored && (
          <div className="flex flex-wrap items-center gap-2 rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm">
            <WarningCircle className="size-4 shrink-0 text-amber-600" />
            <span>This bill was kept from before the page reloaded ({lines.length} {lines.length === 1 ? 'item' : 'items'}).</span>
            <span className="ml-auto flex gap-2">
              <Button size="sm" variant="outline" onClick={() => { if (draft.approvalId) void cancelApproval(); clearBill(); }}>Clear it</Button>
              <Button size="sm" variant="ghost" onClick={() => setRestored(false)}>Keep it</Button>
            </span>
          </div>
        )}
        {scanError && <div className="flex items-center gap-2 rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive"><WarningCircle className="size-4 shrink-0" />{scanError}<button type="button" className="ml-auto" onClick={() => setScanError('')} aria-label="Dismiss"><X className="size-4" /></button></div>}

        <div className="min-h-48 flex-1 overflow-auto rounded-xl border">
          {lines.length === 0 ? (
            <div className="flex h-full min-h-48 flex-col items-center justify-center gap-1 p-6 text-center text-muted-foreground">
              <Barcode className="size-10" /><div>Scan a pack or search to start a bill</div>
              {lastSale && lastSale.change > 0 && (
                <div className="mt-3 rounded-xl bg-accent/10 px-6 py-3 text-center">
                  <div className="text-sm text-muted-foreground">Give change</div>
                  <div className="text-3xl font-semibold tabular-nums">{formatPKR(lastSale.change)}</div>
                </div>
              )}
              {lastSale && <div className="mt-2 text-sm">Last bill {lastSale.number} · {formatPKR(lastSale.total)} <Button variant="link" size="sm" onClick={reprint}><Printer className="size-4 mr-1" />Print again</Button></div>}
            </div>
          ) : (
            <table className="w-full min-w-[36rem] table-fixed text-sm">
              <colgroup>
                {/* Narrower figure columns below 2xl, so the medicine name keeps room on a tablet with the menu open. */}
                <col className="w-7 2xl:w-8" /><col /><col className="w-28 2xl:w-32" /><col className="w-16 2xl:w-20" /><col className="w-20 2xl:w-24" />
                {canDiscount && <col className="w-16 2xl:w-20" />}<col className="w-24 2xl:w-28" /><col className="w-10 2xl:w-11" />
              </colgroup>
              <thead className="sticky top-0 bg-muted/80 text-xs text-muted-foreground backdrop-blur">
                <tr><th className="p-2 text-left">#</th><th className="p-2 text-left">Medicine</th><th className="p-2 text-left">Unit</th><th className="p-2 text-right">Qty</th><th className="p-2 text-right">Rate</th>{canDiscount && <th className="p-2 text-right">Disc %</th>}<th className="p-2 text-right">Amount</th><th className="w-8" /></tr>
              </thead>
              <tbody>
                {lines.map((l, i) => {
                  const lq = lineQuote(i);
                  const short = lq ? lq.available < lq.quantity * lq.multiplier : false;
                  return (
                    <tr key={l.key} onClick={() => setSelected(i)} className={cn('border-t align-top', i === selected && 'bg-accent/10', short && 'bg-destructive/5')}>
                      <td className="p-2 text-muted-foreground">{i + 1}</td>
                      <td className="p-2">
                        <div className="font-medium break-words">{l.product.name} {l.product.is_prescription && <StatusBadge status="Rx" variant="outline" />}</div>
                        <div className="text-xs text-muted-foreground break-words">
                          {l.product.rack && <span className="mr-1 rounded bg-muted px-1 font-medium text-foreground"><MapPin className="inline size-3" /> {l.product.rack}</span>}{l.product.manufacturer}
                          {lq?.batch && <> · {l.batch ? 'scanned' : 'batch'} {lq.batch.batch_no || '—'} <ExpiryText date={lq.batch.expiry_date} /></>}
                        </div>
                        {lq && lq.deal_discount > 0 && (
                          <div className="mt-0.5 flex flex-wrap items-center gap-1 text-xs text-emerald-700 dark:text-emerald-400">
                            <Gift className="size-3.5" />{lq.deals.join(' + ')} · {formatPKR(-lq.deal_discount)}
                          </div>
                        )}
                        {lq && lq.bill_discount > 0 && <div className="text-xs text-muted-foreground">Bill discount {formatPKR(-lq.bill_discount)}</div>}
                        {lq?.needs_approval && <div className="text-xs text-amber-600 dark:text-amber-400">Discount {lq.effective_percent}% is over the {quote?.discount_limit ?? 0}% limit — a manager must approve it</div>}
                        {lq?.warnings.map((w) => <div key={w} className={cn('text-xs', short ? 'text-destructive' : 'text-amber-600 dark:text-amber-400')}>{w}</div>)}
                      </td>
                      <td className="p-2">
                        <NativeSelect className="h-8 w-full" value={String(l.unitId)} onChange={(e) => setLines((ls) => ls.map((x, j) => (j === i ? { ...x, unitId: Number(e.target.value) } : x)))}>
                          {l.product.units.map((u) => <NativeSelectOption key={u.id} value={String(u.id)}>{u.name}{u.multiplier > 1 ? ` ×${u.multiplier}` : ''}</NativeSelectOption>)}
                        </NativeSelect>
                      </td>
                      <td className="p-2 text-right"><Input className="h-8 w-12 text-right 2xl:w-16" inputMode="numeric" value={l.quantity} onFocus={(e) => e.target.select()}
                        onChange={(e) => { const n = parseInt(e.target.value, 10); setLines((ls) => ls.map((x, j) => (j === i ? { ...x, quantity: Number.isNaN(n) || n < 1 ? 1 : Math.min(n, 100000) } : x))); }} /></td>
                      <td className="p-2 pt-3.5 text-right tabular-nums money">{lq ? formatPKR(lq.unit_price) : '…'}</td>
                      {canDiscount && <td className="p-2 text-right">{l.product.is_discountable === false
                        ? <span className="block pt-1.5 text-xs text-muted-foreground" title="This product is never discounted">No disc.</span>
                        : <>
                          <Input className={cn('h-8 w-12 text-right 2xl:w-14', lq?.needs_approval && 'border-amber-500 ring-1 ring-amber-500/40')} inputMode="decimal" value={l.discount} placeholder="0" onChange={(e) => setLines((ls) => ls.map((x, j) => (j === i ? { ...x, discount: e.target.value } : x)))} />
                          {/* With a bill discount the line's real % is its own % plus its share of the bill discount. */}
                          {lq && lq.bill_discount > 0 && <span className="mt-0.5 block text-xs font-medium text-emerald-700 dark:text-emerald-400" title="This line's own % plus its share of the bill discount">= {lq.effective_percent}%</span>}
                        </>}</td>}
                      <td className="money p-2 pt-3.5 text-right font-medium tabular-nums">{lq ? formatPKR(fig.round(lq.total)) : '…'}</td>
                      <td className="p-2 pl-0"><Button variant="ghost" size="icon" className="size-8" onClick={(e) => { e.stopPropagation(); removeLine(i); }} aria-label="Remove line"><Trash className="size-4" /></Button></td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          )}
        </div>
      </div>

      {/* Customer, totals, payment */}
      <div className="flex w-full flex-col gap-3 lg:w-80 2xl:w-96">
        <div className="space-y-2 rounded-xl border bg-card p-3 text-sm">
          {customer ? (
            <div className="space-y-1">
              <div className="flex items-start justify-between gap-2">
                <div><div className="font-medium"><User className="mr-1 inline size-4" />{customer.name} <span className="text-xs text-muted-foreground">{customer.code}</span></div>
                  <div className="text-xs text-muted-foreground">Owes {formatPKR(customer.ageing.balance)}{customer.credit_limit !== null && ` · limit ${formatPKR(customer.credit_limit)}`}{customer.price_list && ` · ${customer.price_list.name}`}</div></div>
                <Button variant="ghost" size="sm" onClick={() => { update({ customerId: null, contactId: null }); if (method === 'credit') setMethod('cash'); }} aria-label="Remove customer"><X className="size-4" /></Button>
              </div>
              {customer.is_on_hold && <div className="text-xs text-destructive">Account on hold</div>}
              {customer.ageing.overdue > 0 && <div className="text-xs text-destructive">{formatPKR(customer.ageing.overdue)} overdue</div>}
              {customer.contacts.some((c) => c.is_active) && (
                <NativeSelect className="h-8 w-full" value={draft.contactId ? String(draft.contactId) : ''} onChange={(e) => update({ contactId: e.target.value ? Number(e.target.value) : null })}>
                  <NativeSelectOption value="">Authorised person…</NativeSelectOption>
                  {customer.contacts.filter((c) => c.is_active).map((c) => <NativeSelectOption key={c.id} value={String(c.id)}>{c.name}{c.employee_no ? ` (${c.employee_no})` : ''}</NativeSelectOption>)}
                </NativeSelect>
              )}
            </div>
          ) : (
            <Button variant="outline" size="sm" className="w-full justify-between" onClick={() => setPicking(true)}><span><User className="mr-1 inline size-4" />Walk-in · choose a customer</span><Kbd>F12</Kbd></Button>
          )}
          <div className="grid grid-cols-2 gap-2">
            <Input className="h-8" placeholder="Patient name" value={draft.patient} onChange={(e) => update({ patient: e.target.value })} maxLength={100} />
            <Input className="h-8" placeholder="Doctor" value={draft.doctor} onChange={(e) => update({ doctor: e.target.value })} maxLength={100} />
          </div>
        </div>

        <div className="space-y-1 rounded-xl border bg-card p-3 text-sm">
          <Row label={`Items (${lines.length})`} value={formatPKR(fig.items)} />
          {canDiscount && lines.length > 0 && (
            <div className="flex items-center justify-between gap-2 py-0.5">
              <span>Bill discount</span>
              <span className="flex items-center gap-1">
                <Input className={cn('h-8 w-20 text-right', quote?.needs_approval && Number(draft.billDiscount?.value) > 0 && 'border-amber-500 ring-1 ring-amber-500/40')} inputMode="decimal" placeholder="0"
                  value={draft.billDiscount?.value ?? ''} onChange={(e) => update({ billDiscount: { type: draft.billDiscount?.type ?? 'percent', value: e.target.value } })} aria-label="Bill discount" />
                <span className="flex overflow-hidden rounded-md border text-xs">
                  {(['percent', 'amount'] as const).map((t) => (
                    <button key={t} type="button" className={cn('px-2 py-1.5', (draft.billDiscount?.type ?? 'percent') === t ? 'bg-foreground text-background' : 'hover:bg-muted')}
                      onClick={() => update({ billDiscount: { type: t, value: draft.billDiscount?.value ?? '' } })}>{t === 'percent' ? '%' : 'Rs'}</button>
                  ))}
                </span>
              </span>
            </div>
          )}
          {fig.discount > 0 && <Row label="Discount" value={formatPKR(-fig.discount)} />}
          {(quote?.bill_discount ?? 0) > 0 && <Row label="  of which bill discount" value={formatPKR(-fig.round(quote!.bill_discount))} muted />}
          {quote?.deals.map((d) => (
            <div key={d.id} className="flex items-center justify-between text-xs text-muted-foreground">
              <span className="flex items-center gap-1 pl-2"><Gift className="size-3.5 text-emerald-600" />{d.name}
                <button type="button" className="ml-1 underline" title="Don't give this deal on this bill" onClick={() => toggleDeal(d.id, d.auto_apply ?? true, false)}>remove</button>
              </span>
              <span className="tabular-nums">{formatPKR(-fig.round(d.discount))}</span>
            </div>
          ))}
          {(quote?.available_deals?.length ?? 0) > 0 && (
            <div className="mt-1 space-y-1">
              {quote!.available_deals!.map((d) => (
                <div key={d.id} className="flex items-center justify-between gap-2 rounded-md border border-dashed border-emerald-500/50 px-2 py-1 text-xs">
                  <span><Gift className="mr-1 inline size-3.5 text-emerald-600" />Deal available: <b>{d.name}</b> · {d.summary}</span>
                  <Button size="sm" variant="outline" className="h-6 px-2 text-xs" onClick={() => toggleDeal(d.id, d.auto_apply, true)}>Apply</Button>
                </div>
              ))}
            </div>
          )}
          {(quote?.tax_total ?? 0) > 0 && <Row label="Incl. sales tax" value={formatPKR(quote!.tax_total)} muted />}
          <div className="flex items-baseline justify-between border-t pt-2"><span className="font-medium">Total</span><span className="money text-3xl font-bold tabular-nums">{formatPKR(total)}</span></div>
          {quoteError && <p className="text-xs text-destructive">{quoteError}</p>}
          {(quote?.deal_hints.length ?? 0) > 0 && (
            <div className="mt-2 space-y-1 rounded-md bg-emerald-500/10 p-2 text-xs text-emerald-800 dark:text-emerald-300">
              {quote!.deal_hints.map((h) => <div key={h} className="flex gap-1"><Lightbulb className="mt-0.5 size-3.5 shrink-0" />{h}</div>)}
            </div>
          )}
        </div>

        <div className="space-y-2 rounded-xl border bg-card p-3 text-sm">
          {!split ? (
            <>
              <div className="flex flex-wrap gap-1">
                {allMethods.map((m) => (
                  <Button key={m} type="button" size="sm" variant={method === m ? 'default' : 'outline'} onClick={() => setMethod(m)}>{METHOD_LABELS[m] ?? m}</Button>
                ))}
                {!draft.customerId && <Button type="button" size="sm" variant="ghost" onClick={() => setPicking(true)}>On account…</Button>}
              </div>
              {method === 'cash' ? (
                <div className="grid grid-cols-2 items-end gap-2">
                  <label className="text-xs text-muted-foreground">Cash received <Kbd>F8</Kbd>
                    <Input ref={receivedInput} className="mt-1 h-10 text-right text-lg" inputMode="decimal" value={received} onChange={(e) => setReceived(e.target.value)} placeholder={total ? String(total / 100) : ''}
                      onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); void pay(); } }} />
                  </label>
                  <div className="text-right"><div className="text-xs text-muted-foreground">Change</div><div className={cn('text-xl font-semibold tabular-nums', change !== null && change < 0 && 'text-destructive')}>{change !== null ? formatPKR(change) : '—'}</div></div>
                </div>
              ) : method !== 'credit' && (
                <Input className="h-8" placeholder="Reference (last 4 digits, transaction id…)" value={reference} onChange={(e) => setReference(e.target.value)} maxLength={100} />
              )}
              <button type="button" className="text-xs text-muted-foreground underline" onClick={() => setSplit([{ method: 'cash', amount: '', reference: '' }, { method: allMethods.find((m) => m !== 'cash') ?? 'card', amount: '', reference: '' }])}>Split between methods</button>
            </>
          ) : (
            <div className="space-y-2">
              {split.map((r, i) => (
                <div key={i} className="flex gap-1">
                  <NativeSelect className="h-8 w-32" value={r.method} onChange={(e) => setSplit(split.map((x, j) => (j === i ? { ...x, method: e.target.value } : x)))}>
                    {allMethods.map((m) => <NativeSelectOption key={m} value={m}>{METHOD_LABELS[m] ?? m}</NativeSelectOption>)}
                  </NativeSelect>
                  <Input className="h-8 w-24 text-right" inputMode="decimal" placeholder="Rs" value={r.amount} onChange={(e) => setSplit(split.map((x, j) => (j === i ? { ...x, amount: e.target.value } : x)))}
                    onFocus={() => { if (!r.amount && splitLeft > 0) setSplit(split.map((x, j) => (j === i ? { ...x, amount: String(splitLeft / 100) } : x))); }} />
                  {r.method !== 'cash' && r.method !== 'credit' && <Input className="h-8 flex-1" placeholder="Ref" value={r.reference} onChange={(e) => setSplit(split.map((x, j) => (j === i ? { ...x, reference: e.target.value } : x)))} />}
                </div>
              ))}
              <div className="flex items-center justify-between text-xs">
                <span className={cn(splitLeft !== 0 && 'text-destructive')}>{splitLeft === 0 ? 'Adds up' : `${formatPKR(Math.abs(splitLeft))} ${splitLeft > 0 ? 'still to pay' : 'too much'}`}</span>
                <span className="flex gap-2">
                  {split.length < 4 && <button type="button" className="underline" onClick={() => setSplit([...split, { method: 'card', amount: '', reference: '' }])}>Add</button>}
                  <button type="button" className="underline" onClick={() => setSplit(null)}>One method</button>
                </span>
              </div>
            </div>
          )}
          {approvalMsg && <div className="flex items-start gap-2 rounded-md border border-destructive/40 bg-destructive/5 p-2 text-xs text-destructive"><HandPalm className="mt-0.5 size-4 shrink-0" />{approvalMsg}</div>}
          {waiting ? (
            <div className="space-y-2 rounded-md border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
              <div className="flex items-center gap-2 font-medium"><Hourglass className="size-4 animate-pulse" />Waiting for a manager to approve the discount…</div>
              <div className="text-xs text-muted-foreground">Serve the next customer meanwhile: hold this bill (F6) and pick it up when it’s approved.</div>
              <div className="flex gap-2">
                <Button size="sm" variant="outline" onClick={() => void holdBill()}><Pause className="mr-1 size-4" />Hold bill</Button>
                <Button size="sm" variant="ghost" onClick={() => void cancelApproval()}>Cancel request</Button>
              </div>
            </div>
          ) : quote?.needs_approval ? (
            <Button className="h-12 w-full text-base" variant="outline" disabled={busy || !!quoteError} onClick={() => void askApproval()}>
              <HandPalm className="mr-2 size-5" />Ask a manager to approve the discount
            </Button>
          ) : (
            <Button className="h-12 w-full bg-accent text-lg text-accent-foreground hover:bg-accent/90" disabled={busy || !lines.length || blocking || !!quoteError || (split !== null && splitLeft !== 0)} onClick={() => void pay()}>
              {busy ? 'Saving…' : `Pay ${formatPKR(total)}`} <Kbd className="ml-2">Ctrl S</Kbd>
            </Button>
          )}
          {approval?.status === 'approved' && <div className="text-xs text-emerald-700 dark:text-emerald-400">Discount approved by {approval.reviewed_by}{approval.review_note ? ` — ${approval.review_note}` : ''}</div>}
          <div className="flex flex-wrap justify-between gap-x-3 gap-y-1 text-xs text-muted-foreground">
            <button type="button" className="underline" onClick={async () => { if (!lines.length || await confirmDialog('Clear this bill?')) { if (draft.approvalId) void cancelApproval(); clearBill(); } }}>New bill (F4)</button>
            {lines.length > 0 && <button type="button" className="underline" onClick={() => void holdBill()}>Hold (F6)</button>}
            <button type="button" className={cn('underline', held.length > 0 && 'font-semibold text-foreground')} onClick={() => { loadHeld(); setHeldOpen(true); }}>Held bills{held.length ? ` (${held.length})` : ''} (F7)</button>
            {lastSale && <button type="button" className="underline" onClick={reprint}>Reprint {lastSale.number} (Ctrl P)</button>}
          </div>
        </div>
      </div>

      <CustomerPicker open={picking} onOpenChange={(o) => { setPicking(o); if (!o) searchInput.current?.focus(); }} onPick={pickCustomer} />
      <ItemHistorySheet product={history} onClose={() => setHistory(null)} />
      <ShortcutsDialog open={help} onOpenChange={setHelp} />
      <Dialog open={heldOpen} onOpenChange={(o) => { setHeldOpen(o); if (!o) searchInput.current?.focus(); }}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Bills on hold</DialogTitle>
            <DialogDescription>Held on any till of this branch. Bills older than 3 days are cleared.</DialogDescription>
          </DialogHeader>
          {held.length === 0 ? <p className="py-6 text-center text-sm text-muted-foreground">No bills on hold.</p> : (
            <ul className="max-h-[60vh] divide-y overflow-y-auto">
              {held.map((h) => (
                <li key={h.id} className="flex items-center justify-between gap-3 py-2">
                  <div className="min-w-0 text-sm">
                    <div className="truncate font-medium">{h.label || 'No name'}</div>
                    <div className="text-xs text-muted-foreground">{h.item_count} item{h.item_count === 1 ? '' : 's'} · {formatPKR(h.total)} · {h.held_by} · {formatDateTime(h.created_at)}</div>
                  </div>
                  <div className="flex shrink-0 gap-1">
                    <Button size="sm" onClick={() => void resumeBill(h)}>Open</Button>
                    <Button size="sm" variant="ghost" aria-label="Throw away" onClick={async () => {
                      if (!await confirmDialog(`Throw away the held bill ${h.label ?? ''}?`)) return;
                      await api.delete(`/held-bills/${h.id}`, { params: { discard: 1 } }).catch(() => {});
                      loadHeld();
                    }}><Trash className="size-4" /></Button>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}

function Row({ label, value, muted }: { label: string; value: string; muted?: boolean }) {
  return <div className={cn('flex justify-between', muted && 'text-xs text-muted-foreground')}><span>{label}</span><span className="tabular-nums">{value}</span></div>;
}
