import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatDateTime, formatPKR, toPaisa } from '@/lib/format';
import { packBreakdown } from '@/lib/qty';
import type { Product } from '@/types/catalog';
import type { PurchaseOrder, UnitRef } from '@/types/purchasing';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { PageSpinner } from '@/components/PageSpinner';
import { ProductSearch } from '@/components/ProductSearch';
import { PoBadge } from '@/components/purchasing/PoBadge';
import { rupeeText } from '@/lib/purchasing';
import { ArrowLeft, Copy, Printer, Trash, TrayArrowDown } from '@phosphor-icons/react';
import { confirmDialog } from '@/components/ConfirmHost';
import { DateInput } from '@/components/DateInput';

interface DraftLine { key: string; product: { id: number; code: string; name: string; units: UnitRef[] }; unitId: number; quantity: string; bonus: string; cost: string }

/** One purchase order: edit while nothing has arrived, send, print / copy for WhatsApp, receive against it. */
export function PurchaseOrderPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { hasPermission, branch } = useAuth();
  const canOrder = hasPermission('purchases:order');
  const canReceive = hasPermission('purchases:receive');
  const [po, setPo] = useState<PurchaseOrder | null>(null);
  const [notFound, setNotFound] = useState(false);
  const [lines, setLines] = useState<DraftLine[]>([]);
  const [expected, setExpected] = useState('');
  const [notes, setNotes] = useState('');
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState(false);

  const take = useCallback((o: PurchaseOrder) => {
    setPo(o);
    setLines(o.lines.map((l) => ({ key: String(l.id), product: l.product, unitId: l.unit.id, quantity: String(l.quantity), bonus: l.bonus_qty ? String(l.bonus_qty) : '', cost: rupeeText(l.unit_cost) })));
    setExpected(o.expected_date ?? '');
    setNotes(o.notes ?? '');
    setDirty(false);
  }, []);
  const load = useCallback(async () => {
    try { take((await api.get<PurchaseOrder>(`/purchase-orders/${id}`)).data); } catch { setNotFound(true); }
  }, [id, take]);
  useEffect(() => { load(); }, [load]);
  const firstBranch = useRef(branch?.id);
  useEffect(() => { if (branch?.id !== firstBranch.current) navigate('/purchase-orders'); }, [branch?.id, navigate]);

  if (notFound) return <div className="p-6"><EmptyState title="Order not found" description="It may belong to another branch." /></div>;
  if (!po) return <PageSpinner />;

  const editable = canOrder && ['draft', 'sent'].includes(po.status) && po.lines.every((l) => l.received_base === 0);
  const open = ['draft', 'sent', 'partial'].includes(po.status);
  const edit = (key: string, patch: Partial<DraftLine>) => { setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l))); setDirty(true); };
  const total = lines.reduce((s, l) => s + (Number(l.quantity) || 0) * (l.cost === '' ? 0 : toPaisa(l.cost)), 0);

  const addProduct = (p: Product) => {
    const units = p.units.filter((u) => u.is_active);
    const unit = units.find((u) => u.is_purchase_unit) ?? [...units].sort((a, b) => b.multiplier - a.multiplier)[0];
    if (lines.some((l) => l.unitId === unit.id)) { showToast(`${p.display_name} is already on the order`, 'info'); return; }
    setLines((ls) => [...ls, { key: `new-${Date.now()}`, product: { id: p.id, code: p.code, name: p.display_name, units }, unitId: unit.id, quantity: '1', bonus: '', cost: '' }]);
    setDirty(true);
  };

  const saveOrder = async () => {
    setBusy(true);
    try {
      take((await api.put<PurchaseOrder>(`/purchase-orders/${po.id}`, {
        expected_date: expected || null, notes: notes.trim() || null,
        items: lines.map((l) => ({
          product_id: l.product.id, product_unit_id: l.unitId, quantity: Number(l.quantity), bonus_qty: Number(l.bonus) || 0,
          ...(l.cost !== '' && { unit_cost: toPaisa(l.cost) }),
        })),
      })).data);
      showToast('Order saved', 'success');
      return true;
    } catch (err) {
      showErrorToast(err, 'Failed to save the order');
      return false;
    } finally {
      setBusy(false);
    }
  };

  const action = async (what: 'send' | 'close') => {
    if (what === 'close' && !await confirmDialog(po.lines.some((l) => l.received_base > 0)
      ? 'Close this order? What has not arrived yet is no longer expected.' : 'Cancel this order?')) return;
    if (dirty && !(await saveOrder())) return;
    setBusy(true);
    try {
      take((await api.post<PurchaseOrder>(`/purchase-orders/${po.id}/${what}`)).data);
      showToast(what === 'send' ? 'Marked as sent' : 'Done', 'success');
    } catch (err) {
      showErrorToast(err, 'Failed');
    } finally {
      setBusy(false);
    }
  };

  const receive = async () => {
    setBusy(true);
    try {
      const r = await api.post<{ id: number }>('/grns', { purchase_order_id: po.id });
      navigate(`/grns/${r.data.id}`);
    } catch (err) {
      showErrorToast(err, 'Failed to start receiving');
      setBusy(false);
    }
  };

  const orderText = () => [
    `*Purchase order ${po.number}*`, `${branch?.name ?? ''}`, `To: ${po.supplier.name}`, po.expected_date ? `Needed by: ${formatDate(po.expected_date)}` : '', '',
    ...po.lines.map((l, i) => `${i + 1}. ${l.product.name} — ${l.quantity} ${l.unit.name}${l.bonus_qty ? ` + ${l.bonus_qty} bonus` : ''}`),
    po.notes ? `\nNote: ${po.notes}` : '',
  ].filter((s) => s !== '').join('\n');

  const copy = async () => {
    try { await navigator.clipboard.writeText(orderText()); showToast('Copied — paste it into WhatsApp or an email', 'success'); } catch { showToast('Copy failed', 'error'); }
  };

  const print = () => {
    const w = window.open('', '_blank', 'width=800,height=900');
    if (!w) return;
    const esc = (s: string) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]!));
    w.document.write(`<!doctype html><title>${esc(po.number)}</title><style>body{font:13px system-ui,sans-serif;margin:24px}table{width:100%;border-collapse:collapse;margin-top:16px}th,td{border:1px solid #999;padding:6px;text-align:left}td.n{text-align:right}h1{font-size:18px;margin:0}</style>
      <h1>Purchase order ${esc(po.number)}</h1><p>${esc(branch?.name ?? '')}<br>Date: ${formatDate(po.created_at)}${po.expected_date ? `<br>Needed by: ${formatDate(po.expected_date)}` : ''}</p>
      <p><b>To:</b> ${esc(po.supplier.name)}${po.supplier.phone ? `<br>${esc(po.supplier.phone)}` : ''}${po.supplier.address ? `<br>${esc(po.supplier.address)}` : ''}</p>
      <table><tr><th>#</th><th>Product</th><th>Code</th><th>Qty</th><th>Bonus</th><th>Rate</th></tr>
      ${po.lines.map((l, i) => `<tr><td>${i + 1}</td><td>${esc(l.product.name)}</td><td>${esc(l.product.code)}</td><td class="n">${l.quantity} ${esc(l.unit.name)}</td><td class="n">${l.bonus_qty || ''}</td><td class="n">${l.unit_cost !== null ? formatPKR(l.unit_cost) : ''}</td></tr>`).join('')}
      </table>${po.notes ? `<p>Note: ${esc(po.notes)}</p>` : ''}<script>window.print()</script>`);
    w.document.close();
  };

  return (
    <div className="flex flex-col gap-4 p-3 sm:p-6">
      <PageHeader title={`${po.number} · ${po.supplier.name}`}
        description={[`Created ${formatDateTime(po.created_at)}${po.created_by ? ` by ${po.created_by}` : ''}`, po.sent_at && `sent ${formatDateTime(po.sent_at)}`].filter(Boolean).join(' · ')}
        action={<Button variant="outline" onClick={() => navigate('/purchase-orders')}><ArrowLeft className="size-4 sm:mr-1" /><span className="hidden sm:inline">All orders</span></Button>} />

      <div className="flex flex-wrap items-center gap-2">
        <PoBadge status={po.status} />
        <div className="flex-1" />
        {po.lines.length > 0 && <Button variant="outline" size="sm" onClick={copy}><Copy className="size-4 mr-1" />Copy for WhatsApp</Button>}
        {po.lines.length > 0 && <Button variant="outline" size="sm" onClick={print}><Printer className="size-4 mr-1" />Print</Button>}
        {canOrder && po.status === 'draft' && <Button size="sm" onClick={() => action('send')} disabled={busy || lines.length === 0}>Mark as sent</Button>}
        {canReceive && open && po.lines.length > 0 && <Button size="sm" onClick={receive} disabled={busy || dirty} className="bg-accent hover:bg-accent/90 text-accent-foreground"><TrayArrowDown className="size-4 mr-1" />Receive goods</Button>}
        {canOrder && open && <Button variant="outline" size="sm" onClick={() => action('close')} disabled={busy}>{po.lines.some((l) => l.received_base > 0) ? 'Close order' : 'Cancel order'}</Button>}
      </div>

      {editable ? (
        <div className="flex flex-wrap gap-3">
          <FormField label="Needed by"><DateInput value={expected} onChange={(e) => { setExpected(e.target.value); setDirty(true); }} className="w-44" /></FormField>
          <div className="min-w-56 flex-1"><FormField label="Notes for the supplier"><Input value={notes} onChange={(e) => { setNotes(e.target.value); setDirty(true); }} maxLength={500} /></FormField></div>
        </div>
      ) : (po.expected_date || po.notes) && <p className="text-sm text-muted-foreground">{po.expected_date && `Needed by ${formatDate(po.expected_date)}. `}{po.notes}</p>}

      <div className="overflow-x-auto rounded-xl border">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead className="min-w-56">Product</TableHead><TableHead>Unit</TableHead><TableHead className="text-right">Qty</TableHead><TableHead className="text-right">Bonus</TableHead>
              <TableHead className="text-right">Rate Rs</TableHead><TableHead className="text-right">Amount</TableHead>
              {!editable && <TableHead>Received</TableHead>}
              {editable && <TableHead className="w-10" />}
            </TableRow>
          </TableHeader>
          <TableBody>
            {lines.length === 0 && <TableRow><TableCell colSpan={7} className="text-center text-sm text-muted-foreground">No items yet</TableCell></TableRow>}
            {lines.map((l) => {
              const saved = po.lines.find((x) => String(x.id) === l.key);
              return (
                <TableRow key={l.key}>
                  <TableCell><div className="font-medium">{l.product.name}</div><div className="text-xs text-muted-foreground">{l.product.code}</div></TableCell>
                  {editable ? (
                    <>
                      <TableCell>
                        <NativeSelect className="h-8 w-28" value={String(l.unitId)} onChange={(e) => edit(l.key, { unitId: Number(e.target.value) })}>
                          {l.product.units.map((u) => <NativeSelectOption key={u.id} value={String(u.id)}>{u.name} ×{u.multiplier}</NativeSelectOption>)}
                        </NativeSelect>
                      </TableCell>
                      <TableCell className="text-right"><Input className="h-8 w-20 text-right" inputMode="numeric" value={l.quantity} onChange={(e) => edit(l.key, { quantity: e.target.value })} /></TableCell>
                      <TableCell className="text-right"><Input className="h-8 w-16 text-right" inputMode="numeric" value={l.bonus} onChange={(e) => edit(l.key, { bonus: e.target.value })} /></TableCell>
                      <TableCell className="text-right"><Input className="h-8 w-24 text-right" inputMode="decimal" value={l.cost} placeholder="Last price" onChange={(e) => edit(l.key, { cost: e.target.value })} /></TableCell>
                    </>
                  ) : (
                    <>
                      <TableCell className="text-sm">{saved?.unit.name}</TableCell>
                      <TableCell className="text-right text-sm">{saved?.quantity}</TableCell>
                      <TableCell className="text-right text-sm">{saved?.bonus_qty || '—'}</TableCell>
                      <TableCell className="text-right text-sm money">{saved?.unit_cost != null ? formatPKR(saved.unit_cost) : '—'}</TableCell>
                    </>
                  )}
                  <TableCell className="text-right text-sm tabular-nums money">{l.cost !== '' ? formatPKR((Number(l.quantity) || 0) * toPaisa(l.cost)) : '—'}</TableCell>
                  {!editable && saved && (
                    <TableCell className="text-sm">
                      {saved.outstanding_base === 0 ? <span className="text-muted-foreground">All</span>
                        : saved.received_base > 0 ? <>{packBreakdown(saved.received_base, l.product.units)} <span className="text-muted-foreground">· {packBreakdown(saved.outstanding_base, l.product.units)} due</span></> : '—'}
                    </TableCell>
                  )}
                  {editable && <TableCell><Button variant="ghost" size="sm" onClick={() => { setLines((ls) => ls.filter((x) => x.key !== l.key)); setDirty(true); }} aria-label="Remove"><Trash className="size-4" /></Button></TableCell>}
                </TableRow>
              );
            })}
          </TableBody>
        </Table>
      </div>

      {editable && (
        <div className="flex flex-wrap items-end gap-3">
          <div className="min-w-64 flex-1"><FormField label="Add a product"><ProductSearch onPick={addProduct} /></FormField></div>
          <span className="text-sm">Total <b>{formatPKR(total)}</b></span>
          <Button onClick={saveOrder} disabled={busy || !dirty} className="bg-accent hover:bg-accent/90 text-accent-foreground">Save order</Button>
        </div>
      )}
      {editable && <p className="text-xs text-muted-foreground -mt-2">A blank rate is filled with this supplier’s last price.</p>}

      {po.grns.length > 0 && (
        <div className="text-sm">
          <div className="font-medium mb-1">Received on</div>
          <ul className="space-y-1">
            {po.grns.map((g) => <li key={g.id}><Link className="underline" to={`/grns/${g.id}`}>{g.number}</Link> · {g.status} · {formatPKR(g.total)} · {formatDate(g.created_at)}</li>)}
          </ul>
        </div>
      )}
    </div>
  );
}
