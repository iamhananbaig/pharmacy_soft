import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { getErrorMessage, showErrorToast, showToast } from '@/lib/toast';
import { formatDate, formatDateTime, formatPKR, toPaisa } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import type { Product } from '@/types/catalog';
import { GRN_STATUS_VARIANT, type Grn, type GrnLine } from '@/types/purchasing';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { FormField } from '@/components/FormField';
import { EmptyState } from '@/components/EmptyState';
import { StatusBadge } from '@/components/StatusBadge';
import { ExpiryText } from '@/components/ExpiryText';
import { PageSpinner } from '@/components/PageSpinner';
import { CameraScanButton } from '@/components/CameraScanButton';
import { ProductDialog } from '@/components/ProductDialog';
import { EditCell } from '@/components/purchasing/EditCell';
import { expiryInput, rupeeText } from '@/lib/purchasing';
import { cn } from '@/lib/utils';
import { ArrowLeft, Barcode, MapPin, CheckCircle, Plus, Stack, Tag, Trash, WarningCircle } from '@phosphor-icons/react';
import { confirmDialog, promptDialog } from '@/components/ConfirmHost';
import { DateInput } from '@/components/DateInput';

/** Barcode digits, a GS1 string or a product code — looked up exactly; anything else is a name search. */
const looksLikeCode = (q: string) => /^\d{6,}$/.test(q) || q.startsWith('(') || q.startsWith(']') || q.includes('\x1D') || /^P\d{3,}$/i.test(q);

/**
 * One GRN. While a draft every change is saved on the server at once (cells save when you
 * leave them), so a delivery can be entered over several sittings and on several devices.
 */
export function GrnPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { hasPermission, branch } = useAuth();
  const canReceive = hasPermission('purchases:receive');
  const canAddProduct = hasPermission('products:edit');
  const canLocate = hasPermission('stock:levels');
  const canPrice = hasPermission('prices:edit');
  const [grn, setGrn] = useState<Grn | null>(null);
  const [notFound, setNotFound] = useState(false);
  const [scan, setScan] = useState('');
  const [scanError, setScanError] = useState<{ message: string; barcode: string; code: string } | null>(null);
  const [lastLine, setLastLine] = useState<number | null>(null);
  const [quickAdd, setQuickAdd] = useState<{ barcode: string; code: string } | null>(null);
  const [busy, setBusy] = useState(false);
  /** Adding / correcting the supplier's invoice on a posted GRN. */
  const [inv, setInv] = useState<{ no: string; date: string } | null>(null);
  const scanInput = useRef<HTMLInputElement>(null);

  const load = useCallback(async () => {
    try {
      setGrn((await api.get<Grn>(`/grns/${id}`)).data);
    } catch {
      setNotFound(true);
    }
  }, [id]);
  useEffect(() => { load(); }, [load]);
  const firstBranch = useRef(branch?.id);
  useEffect(() => { if (branch?.id !== firstBranch.current) navigate('/grns'); }, [branch?.id, navigate]);

  if (notFound) return <div className="p-6"><EmptyState title="GRN not found" description="It may belong to another branch." /></div>;
  if (!grn) return <PageSpinner />;

  const draft = grn.status === 'draft' && canReceive;
  const errorCount = grn.errors.length + grn.lines.reduce((n, l) => n + l.errors.length, 0);

  /** Saves and takes the server's view of the whole GRN back. */
  const save = async (request: Promise<{ data: Grn }>) => {
    try {
      setGrn((await request).data);
    } catch (err) {
      showErrorToast(err, 'Failed to save');
      load();
    }
  };
  const updateHeader = (patch: Record<string, unknown>) => save(api.put<Grn>(`/grns/${grn.id}`, patch));
  const updateLine = (line: GrnLine, patch: Record<string, unknown>) => save(api.put<Grn>(`/grns/${grn.id}/items/${line.id}`, patch));
  /** Where this product is kept in the branch (shared with the stock pages). */
  const setLocation = async (productId: number, rack: string) => {
    try {
      await api.put('/stock/levels', { items: [{ product_id: productId, rack: rack || null }] });
      load();
    } catch (err) {
      showErrorToast(err, 'Could not save the location');
    }
  };
  const removeLine = (line: GrnLine) => save(api.delete<Grn>(`/grns/${grn.id}/items/${line.id}`));
  /** One delivery, several batches: move some packs of this line onto a new line for the other batch. */
  const splitLine = async (line: GrnLine) => {
    let qty = 0;
    if (line.quantity > 1) {
      const text = await promptDialog(`${line.product.name}: ${line.quantity} ${line.unit.name} on this line.\n\nHow many of them are from the other batch?`, { initial: String(Math.floor(line.quantity / 2)), minLength: 1, numeric: true });
      if (text === null) return;
      qty = parseInt(text, 10);
      if (Number.isNaN(qty) || qty < 1 || qty >= line.quantity) { showToast(`Enter a number from 1 to ${line.quantity - 1}`, 'error'); return; }
    }
    await save(api.post<Grn>(`/grns/${grn.id}/items/${line.id}/split`, { quantity: qty }));
    showToast('New batch line added: enter its batch no. and expiry', 'success');
  };
  /** Lines whose new MRP / cost don't match what the shop sells at. */
  const priceAlerts = grn.lines.filter((l) => l.selling?.status && l.selling.status !== null);
  const setPrice = async (lines: GrnLine[]) => {
    const byList = new Map<number, { product_unit_id: number; price: number }[]>();
    for (const l of lines) {
      if (!l.selling || !l.mrp) continue;
      const list = byList.get(l.selling.set_on_list_id) ?? [];
      if (!list.some((x) => x.product_unit_id === l.unit.id)) list.push({ product_unit_id: l.unit.id, price: l.mrp });
      byList.set(l.selling.set_on_list_id, list);
    }
    if (!byList.size) return;
    try {
      for (const [listId, items] of byList) await api.put(`/price-lists/${listId}/items`, { items });
      showToast(`Selling price set to the new MRP for ${lines.length === 1 ? lines[0].product.name : `${lines.length} products`}`, 'success');
      load();
    } catch (err) {
      showErrorToast(err, 'Could not change the price');
    }
  };

  const add = async (body: Record<string, unknown>) => {
    const r = await api.post<{ grn: Grn; item_id: number; merged: boolean }>(`/grns/${grn.id}/items`, body);
    setGrn(r.data.grn);
    setLastLine(r.data.item_id);
  };

  const submitScan = (e: React.FormEvent) => { e.preventDefault(); void addScan(scan.trim()); };

  const addScan = async (q: string) => {
    if (!q) return;
    setScanError(null);
    try {
      if (looksLikeCode(q)) {
        await add({ code: q });
      } else {
        const first = (await api.get<Paginated<Product>>('/products', { params: { search: q, per_page: 1 } })).data.data[0];
        if (!first) { setScanError({ message: `No product matches “${q}”.`, barcode: '', code: '' }); return; }
        await add({ product_id: first.id });
      }
      setScan('');
    } catch (err) {
      const data = (err as { response?: { status?: number; data?: { barcode?: string } } }).response;
      setScanError({ message: getErrorMessage(err, 'Could not add'), barcode: data?.status === 404 ? data.data?.barcode ?? '' : '', code: q });
    } finally {
      scanInput.current?.focus();
    }
  };

  const saveInvoice = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!inv || !inv.no.trim()) return;
    try {
      const r = await api.put<Grn & { notice: string | null }>(`/grns/${grn.id}/invoice`, { supplier_invoice_no: inv.no.trim(), invoice_date: inv.date || null });
      setGrn(r.data);
      setInv(null);
      showToast(r.data.notice ?? 'Invoice saved', r.data.notice ? 'info' : 'success');
    } catch (err) {
      showErrorToast(err, 'Could not save the invoice');
    }
  };

  const act = async (action: 'post' | 'delete' | 'reverse') => {
    let reason = '';
    if (action === 'reverse') {
      reason = (await promptDialog('Reverse this GRN? Its stock comes back out and the amount owed is cancelled.\n\nReason:'))?.trim() ?? '';
      if (reason.length < 3) return;
    } else if (!await confirmDialog(action === 'post'
      ? `Post ${grn.number} into stock? ${grn.lines.length} lines, ${formatPKR(grn.total)} owed to ${grn.supplier.name}.`
      : 'Delete this draft? Its lines are thrown away.')) return;
    setBusy(true);
    try {
      if (action === 'delete') {
        await api.delete(`/grns/${grn.id}`);
        navigate('/grns');
        return;
      }
      setGrn((await api.post<Grn>(`/grns/${grn.id}/${action}`, action === 'reverse' ? { reason } : {})).data);
      showToast(action === 'post' ? 'Received into stock — print the batch stickers next' : 'GRN reversed', 'success');
    } catch (err) {
      showErrorToast(err, 'Failed');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="flex flex-col gap-4 p-3 sm:p-6">
      <PageHeader
        title={`${grn.number} · ${grn.supplier.name}`}
        description={[
          grn.purchase_order && `Against ${grn.purchase_order.number}`,
          grn.status === 'draft' ? `Draft started ${formatDateTime(grn.created_at)}${grn.created_by ? ` by ${grn.created_by}` : ''}` : null,
          grn.posted_at && `Posted ${formatDateTime(grn.posted_at)}${grn.posted_by ? ` by ${grn.posted_by}` : ''}`,
          grn.reversed_at && `Reversed ${formatDateTime(grn.reversed_at)}`,
        ].filter(Boolean).join(' · ')}
        action={<Button variant="outline" onClick={() => navigate('/grns')}><ArrowLeft className="size-4 sm:mr-1" /><span className="hidden sm:inline">All GRNs</span></Button>}
      />

      <div className="flex flex-wrap items-end gap-3">
        <StatusBadge status={grn.status} variant={GRN_STATUS_VARIANT[grn.status]} />
        {grn.branch && <StatusBadge status={grn.branch.code} variant="outline" />}
        {draft ? (
          <>
            <FormField label="Supplier invoice no."><HeaderInput value={grn.supplier_invoice_no ?? ''} onSave={(v) => updateHeader({ supplier_invoice_no: v || null })} className="w-40" /></FormField>
            <FormField label="Invoice date"><DateInput value={grn.invoice_date ?? ''} max={new Date().toLocaleDateString('en-CA')} onChange={(e) => updateHeader({ invoice_date: e.target.value || null })} className="w-40" /></FormField>
            {branch?.has_back_store && (
              <label className="flex items-center gap-2 text-sm h-9" title="Unticked: the goods go to the back store">
                <input type="checkbox" className="size-4" checked={grn.to_shelf} onChange={(e) => updateHeader({ to_shelf: e.target.checked })} />
                Straight onto the shelf
              </label>
            )}
            <div className="min-w-48 flex-1"><FormField label="Notes"><HeaderInput value={grn.notes ?? ''} onSave={(v) => updateHeader({ notes: v || null })} /></FormField></div>
          </>
        ) : (
          <>
            {grn.invoice_pending && <StatusBadge status="Invoice pending" variant="outline" className="border-amber-500 text-amber-700 dark:text-amber-400" />}
            {inv ? (
              <form onSubmit={saveInvoice} className="flex flex-wrap items-end gap-2">
                <FormField label="Supplier invoice no." required><Input className="w-40" value={inv.no} onChange={(e) => setInv({ ...inv, no: e.target.value })} maxLength={50} required autoFocus /></FormField>
                <FormField label="Invoice date"><DateInput className="w-40" value={inv.date} max={new Date().toLocaleDateString('en-CA')} onChange={(e) => setInv({ ...inv, date: e.target.value })} /></FormField>
                <Button type="submit" className="bg-accent text-accent-foreground hover:bg-accent/90">Save invoice</Button>
                <Button type="button" variant="ghost" onClick={() => setInv(null)}>Cancel</Button>
              </form>
            ) : (
              <span className="text-sm text-muted-foreground">
                {grn.supplier_invoice_no ? `Invoice ${grn.supplier_invoice_no}` : 'Received without the invoice'}{grn.supplier_invoice_no && grn.invoice_date && `, dated ${formatDate(grn.invoice_date)}`}{grn.notes && ` · ${grn.notes}`}
                {grn.status === 'posted' && canReceive && (
                  <Button variant={grn.invoice_pending ? 'outline' : 'link'} size="sm" className="ml-2" onClick={() => setInv({ no: grn.supplier_invoice_no ?? '', date: grn.invoice_pending ? new Date().toLocaleDateString('en-CA') : grn.invoice_date ?? '' })}>
                    {grn.invoice_pending ? 'Add invoice' : 'Change'}
                  </Button>
                )}
              </span>
            )}
          </>
        )}
      </div>

      {draft && (
        <form onSubmit={submitScan} className="space-y-2 rounded-xl border bg-card p-3">
          <div className="relative">
            <Barcode className="absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted-foreground" />
            <Input ref={scanInput} value={scan} onChange={(e) => setScan(e.target.value)} autoFocus autoComplete="off" className="h-11 pl-10 pr-12 text-base md:text-base"
              placeholder="Scan each pack (2D codes fill batch & expiry), or type a name / code and press Enter" />
            <CameraScanButton continuous onScan={addScan} className="absolute right-1 top-1/2 -translate-y-1/2" />
          </div>
          {scanError && (
            <div className="flex flex-wrap items-center gap-2 text-sm text-destructive">
              <WarningCircle className="size-4" />{scanError.message}
              {scanError.barcode && canAddProduct && (
                <Button type="button" size="sm" variant="outline" onClick={() => setQuickAdd({ barcode: scanError.barcode, code: scanError.code })}>
                  <Plus className="size-3.5 mr-1" />Add as new product
                </Button>
              )}
            </div>
          )}
          <p className="text-xs text-muted-foreground">Scanning the same pack again adds one. Edit quantities, bonus, batch, expiry (e.g. 12/27) and prices in the table — they save as you go.</p>
        </form>
      )}

      {grn.lines.length === 0 ? <EmptyState title="No lines yet" description={draft ? 'Scan the first pack' : undefined} /> : (
        <div className="overflow-x-auto rounded-xl border">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead className="min-w-56">Product</TableHead>
                <TableHead>Unit</TableHead>
                <TableHead>Batch</TableHead>
                <TableHead>Expiry</TableHead>
                <TableHead className="text-right">Qty</TableHead>
                <TableHead className="text-right">Bonus</TableHead>
                <TableHead className="text-right">Rate Rs</TableHead>
                <TableHead className="text-right">Disc %</TableHead>
                <TableHead className="text-right">MRP Rs</TableHead>
                <TableHead className="text-right">Amount</TableHead>
                {grn.status !== 'draft' && <TableHead className="text-right">Net cost</TableHead>}
                {draft && <TableHead className="w-20" />}
              </TableRow>
            </TableHeader>
            <TableBody>
              {grn.lines.map((l) => (
                <TableRow key={l.id} className={cn(l.errors.length > 0 && 'bg-destructive/5', l.id === lastLine && 'outline outline-2 -outline-offset-2 outline-accent')}>
                  <TableCell className="text-sm align-top">
                    <div className="font-medium">{l.product.name}</div>
                    <div className="flex items-center gap-1 text-xs text-muted-foreground">{l.product.code} · <MapPin className="size-3" />
                      {draft && canLocate ? (
                        <EditCell value={l.rack ?? ''} onSave={(v) => setLocation(l.product.id, v)} className="h-6 w-24 text-xs" placeholder="Location" maxLength={30} />
                      ) : <span>{l.rack ?? 'no location'}</span>}
                    </div>
                    {l.errors.map((e) => <div key={e} className="flex items-start gap-1 text-xs text-destructive"><WarningCircle className="size-3.5 mt-0.5 shrink-0" />{e}</div>)}
                    {l.warnings.map((w) => <div key={w} className="text-xs text-amber-600 dark:text-amber-400">{w}</div>)}
                  </TableCell>
                  {draft ? (
                    <>
                      <TableCell className="align-top">
                        <NativeSelect className="h-8 w-24" value={String(l.unit.id)} onChange={(e) => updateLine(l, { product_unit_id: Number(e.target.value) })}>
                          {l.product.units.map((u) => <NativeSelectOption key={u.id} value={String(u.id)}>{u.name} ×{u.multiplier}</NativeSelectOption>)}
                        </NativeSelect>
                      </TableCell>
                      <TableCell className="align-top"><EditCell value={l.batch_no} onSave={(v) => updateLine(l, { batch_no: v })} className="w-24" maxLength={50} /></TableCell>
                      <TableCell className="align-top"><EditCell value={expiryInput(l.expiry_date)} onSave={(v) => updateLine(l, { expiry: v })} className="w-24" placeholder="MM/YY" /></TableCell>
                      <TableCell className="align-top text-right"><EditCell value={String(l.quantity)} onSave={(v) => updateLine(l, { quantity: Number(v) || 0 })} className="w-16 text-right" inputMode="numeric" /></TableCell>
                      <TableCell className="align-top text-right"><EditCell value={String(l.bonus_qty)} onSave={(v) => updateLine(l, { bonus_qty: Number(v) || 0 })} className="w-14 text-right" inputMode="numeric" /></TableCell>
                      <TableCell className="align-top text-right"><EditCell value={rupeeText(l.unit_cost)} onSave={(v) => updateLine(l, { unit_cost: v === '' ? null : toPaisa(v) })} className="w-24 text-right" inputMode="decimal" /></TableCell>
                      <TableCell className="align-top text-right"><EditCell value={String(l.discount_percent)} onSave={(v) => updateLine(l, { discount_percent: Number(v) || 0 })} className="w-14 text-right" inputMode="decimal" /></TableCell>
                      <TableCell className="align-top text-right"><EditCell value={rupeeText(l.mrp)} onSave={(v) => updateLine(l, { mrp: v === '' ? null : toPaisa(v) })} className="w-24 text-right" inputMode="decimal" /></TableCell>
                    </>
                  ) : (
                    <>
                      <TableCell className="text-sm">{l.unit.name} ×{l.unit.multiplier}</TableCell>
                      <TableCell className="text-sm">{l.batch_no || '—'}</TableCell>
                      <TableCell className="text-sm whitespace-nowrap">{l.expiry_date ? <ExpiryText date={l.expiry_date} /> : '—'}</TableCell>
                      <TableCell className="text-right text-sm">{l.quantity}</TableCell>
                      <TableCell className="text-right text-sm">{l.bonus_qty || '—'}</TableCell>
                      <TableCell className="text-right text-sm money">{l.unit_cost !== null ? formatPKR(l.unit_cost) : '—'}</TableCell>
                      <TableCell className="text-right text-sm">{l.discount_percent || '—'}</TableCell>
                      <TableCell className="text-right text-sm money">{l.mrp !== null ? formatPKR(l.mrp) : '—'}</TableCell>
                    </>
                  )}
                  <TableCell className="text-right text-sm tabular-nums align-top pt-3 money">{formatPKR(l.amount)}</TableCell>
                  {grn.status !== 'draft' && (
                    <TableCell className="text-right text-sm tabular-nums" title="What one unit really cost, after discounts and free units">
                      {l.base_cost !== null ? formatPKR(Math.round(l.base_cost * l.unit.multiplier)) : '—'}
                    </TableCell>
                  )}
                  {draft && (
                    <TableCell className="align-top whitespace-nowrap">
                      <Button variant="ghost" size="sm" onClick={() => void splitLine(l)} title="Another batch of this product (split the quantity)" aria-label="Add another batch"><Stack className="size-4" /></Button>
                      <Button variant="ghost" size="sm" onClick={() => removeLine(l)} aria-label="Remove line"><Trash className="size-4" /></Button>
                    </TableCell>
                  )}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}

      <div className="flex flex-col gap-4 lg:flex-row lg:items-start">
        <div className="flex-1 space-y-1 text-sm">
          {grn.errors.map((e) => <div key={e} className="flex items-center gap-1 text-destructive"><WarningCircle className="size-4" />{e}</div>)}
          {grn.warnings.map((w) => <div key={w} className="text-amber-600 dark:text-amber-400">{w}</div>)}
          {grn.purchase_order && <div><Link to={`/purchase-orders/${grn.purchase_order.id}`} className="underline">Open {grn.purchase_order.number}</Link></div>}
          {priceAlerts.length > 0 && grn.status !== 'reversed' && (
            <div className="mt-3 space-y-2 rounded-xl border border-amber-500/40 bg-amber-500/5 p-3">
              <div className="flex items-center justify-between gap-2">
                <div className="flex items-center gap-1 font-medium"><Tag className="size-4" />Selling prices to check ({priceAlerts.length})</div>
                {canPrice && priceAlerts.filter((l) => l.selling?.status === 'mrp_differs' || (l.selling?.status === 'no_price' && l.mrp)).length > 1 && (
                  <Button size="sm" variant="outline" onClick={() => void setPrice(priceAlerts.filter((l) => l.selling?.status === 'mrp_differs' || (l.selling?.status === 'no_price' && l.mrp)))}>Sell all at new MRP</Button>
                )}
              </div>
              <ul className="space-y-1.5">
                {priceAlerts.map((l) => {
                  const s = l.selling!;
                  return (
                    <li key={l.id} className="flex flex-wrap items-center justify-between gap-2 border-t pt-1.5 first:border-0 first:pt-0">
                      <span>
                        <b>{l.product.name}</b> <span className="text-muted-foreground">({l.unit.name})</span>
                        <span className="block text-xs text-muted-foreground">
                          {s.status === 'mrp_differs' && <>New MRP <b className="text-foreground">{formatPKR(s.mrp!)}</b> · you sell at {formatPKR(s.price!)}{s.derived && ' (worked out from another pack)'} — {s.mrp! > s.price! ? 'MRP went up' : 'MRP went down'}</>}
                          {s.status === 'below_cost' && <>Selling price {formatPKR(s.price!)} is not above the cost {formatPKR(s.cost!)}</>}
                          {s.status === 'no_price' && <>No selling price yet{l.mrp ? ` · MRP ${formatPKR(l.mrp)}` : ''}</>}
                        </span>
                      </span>
                      {canPrice && l.mrp !== null && l.mrp > 0 && s.status !== 'below_cost' && (
                        <Button size="sm" variant="outline" onClick={() => void setPrice([l])}>Sell at {formatPKR(l.mrp)}</Button>
                      )}
                      {canPrice && s.status === 'below_cost' && <Link to="/price-lists" className="text-xs underline">Open price list</Link>}
                    </li>
                  );
                })}
              </ul>
            </div>
          )}
        </div>
        <div className="w-full max-w-sm space-y-2 rounded-xl border bg-card p-3 text-sm">
          <Row label={`Items (${grn.lines.length})`} value={formatPKR(grn.subtotal)} />
          <Row label="Invoice discount" value={draft ? <MoneyInput value={grn.discount} onSave={(v) => updateHeader({ discount: v })} /> : `${formatPKR(-(grn.discount))}`} />
          <Row label="Advance tax / other" hint="Owed to the supplier, not part of stock cost" value={draft ? <MoneyInput value={grn.other_charges} onSave={(v) => updateHeader({ other_charges: v })} /> : formatPKR(grn.other_charges)} />
          <div className="border-t pt-2"><Row label={<b>Total payable</b>} value={<b className="text-base">{formatPKR(grn.total)}</b>} /></div>
          {draft && (
            <div className="flex gap-2 pt-2">
              <Button variant="outline" onClick={() => act('delete')} disabled={busy}><Trash className="size-4 mr-1" />Delete</Button>
              <Button className="flex-1 bg-accent hover:bg-accent/90 text-accent-foreground" onClick={() => act('post')} disabled={busy || errorCount > 0}>
                <CheckCircle className="size-4 mr-1" />Post to stock
              </Button>
            </div>
          )}
          {draft && errorCount > 0 && <p className="text-xs text-destructive">{errorCount} problem{errorCount === 1 ? '' : 's'} to fix before posting.</p>}
          {grn.status === 'posted' && (
            <Button className="w-full bg-accent hover:bg-accent/90 text-accent-foreground" onClick={() => navigate(`/labels?grn=${grn.id}`)}>
              <Barcode className="size-4 mr-1" />Print batch stickers
            </Button>
          )}
          {grn.status === 'posted' && canReceive && <Button variant="outline" className="w-full" onClick={() => act('reverse')} disabled={busy}>Reverse GRN</Button>}
        </div>
      </div>

      <ProductDialog editing={quickAdd ? 'new' : null} preset={{ barcode: quickAdd?.barcode }} onClose={() => setQuickAdd(null)}
        onSaved={async () => {
          const code = quickAdd!.code;
          setQuickAdd(null);
          setScanError(null);
          try { await add({ code }); setScan(''); } catch (err) { showErrorToast(err, 'Product added, but the line could not be added'); }
          scanInput.current?.focus();
        }} />
    </div>
  );
}

function Row({ label, value, hint }: { label: React.ReactNode; value: React.ReactNode; hint?: string }) {
  return (
    <div className="flex items-center justify-between gap-2">
      <span>{label}{hint && <span className="block text-xs text-muted-foreground">{hint}</span>}</span>
      <span className="tabular-nums">{value}</span>
    </div>
  );
}

function HeaderInput({ value, onSave, className }: { value: string; onSave: (v: string) => void; className?: string }) {
  return <EditCell value={value} onSave={onSave} className={cn('h-9', className)} maxLength={500} />;
}

function MoneyInput({ value, onSave }: { value: number; onSave: (paisa: number) => void }) {
  return <EditCell value={rupeeText(value)} onSave={(v) => onSave(v === '' ? 0 : toPaisa(v))} className="w-28 text-right" inputMode="decimal" />;
}
