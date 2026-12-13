import { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast, showToast } from '@/lib/toast';
import { formatPKR } from '@/lib/format';
import { packBreakdown } from '@/lib/qty';
import type { Suggestion } from '@/types/purchasing';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageHeader } from '@/components/PageHeader';
import { EmptyState } from '@/components/EmptyState';
import { TableSkeleton } from '@/components/TableSkeleton';
import { useSuppliers } from '@/lib/suppliers';
import { cn } from '@/lib/utils';
import { ShoppingCart } from '@phosphor-icons/react';

interface Pick { checked: boolean; supplierId: string; unitId: number; quantity: string }

/**
 * Short list: products at or below their minimum here, with how much to order to get back to
 * the maximum (or twice the minimum) after what's already on order. Ticked lines become one
 * draft purchase order per supplier.
 */
export function ReorderPage() {
  const { hasPermission, branch } = useAuth();
  const canOrder = hasPermission('purchases:order');
  const navigate = useNavigate();
  const suppliers = useSuppliers();
  const [items, setItems] = useState<Suggestion[] | null>(null);
  const [picks, setPicks] = useState<Record<number, Pick>>({});
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    try {
      const list = (await api.get<{ items: Suggestion[] }>('/purchasing/suggestions')).data.items;
      setItems(list);
      setPicks(Object.fromEntries(list.map((s) => [s.product_id, { checked: !!s.supplier, supplierId: s.supplier ? String(s.supplier.id) : '', unitId: s.product_unit_id, quantity: String(s.quantity) }])));
    } catch (err) {
      showErrorToast(err, 'Failed to load the short list');
    }
  }, []);
  useEffect(() => { load(); }, [load, branch?.id]);

  const set = (productId: number, patch: Partial<Pick>) => setPicks((p) => ({ ...p, [productId]: { ...p[productId], ...patch } }));

  const chosen = useMemo(() => (items ?? []).filter((s) => picks[s.product_id]?.checked && picks[s.product_id].supplierId && Number(picks[s.product_id].quantity) > 0), [items, picks]);
  const bySupplier = useMemo(() => {
    const groups = new Map<string, number>();
    chosen.forEach((s) => groups.set(picks[s.product_id].supplierId, (groups.get(picks[s.product_id].supplierId) ?? 0) + 1));
    return groups;
  }, [chosen, picks]);

  const createOrders = async () => {
    setBusy(true);
    try {
      const r = await api.post<{ orders: { id: number }[] }>('/purchasing/suggestions/orders', {
        lines: chosen.map((s) => ({ product_id: s.product_id, supplier_id: Number(picks[s.product_id].supplierId), product_unit_id: picks[s.product_id].unitId, quantity: Number(picks[s.product_id].quantity) })),
      });
      showToast(`Created ${r.data.orders.length} draft order${r.data.orders.length === 1 ? '' : 's'}`, 'success');
      navigate(r.data.orders.length === 1 ? `/purchase-orders/${r.data.orders[0].id}` : '/purchase-orders');
    } catch (err) {
      showErrorToast(err, 'Failed to create the orders');
      setBusy(false);
    }
  };

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title="Short list" description="Products at or below their minimum level, or (with no level set) selling faster than their stock lasts — and how much to order. Stock already on order is taken off." />

      {!items ? <TableSkeleton columns={6} /> : items.length === 0 ? (
        <EmptyState title="Nothing to order" description="Nothing is below its minimum level or selling faster than the stock lasts." />
      ) : (
        <>
          <div className="overflow-x-auto rounded-xl border">
            <Table>
              <TableHeader>
                <TableRow>
                  {canOrder && <TableHead className="w-8" />}
                  <TableHead className="min-w-48">Product</TableHead>
                  <TableHead>In stock</TableHead>
                  <TableHead>Why</TableHead>
                  <TableHead>On order</TableHead>
                  <TableHead>Order</TableHead>
                  <TableHead>Supplier</TableHead>
                  <TableHead className="text-right">Est. value</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {items.map((s) => {
                  const p = picks[s.product_id];
                  if (!p) return null;
                  const unit = s.units.find((u) => u.id === p.unitId);
                  const rate = s.unit_cost !== null && unit ? Math.round(s.unit_cost / (s.units.find((u) => u.id === s.product_unit_id)?.multiplier ?? 1) * unit.multiplier) : null;
                  return (
                    <TableRow key={s.product_id} className={cn(!p.checked && 'opacity-60')}>
                      {canOrder && <TableCell><input type="checkbox" className="size-4" checked={p.checked} onChange={(e) => set(s.product_id, { checked: e.target.checked })} aria-label="Order this" /></TableCell>}
                      <TableCell><div className="font-medium">{s.name}</div><div className="text-xs text-muted-foreground">{s.code}</div></TableCell>
                      <TableCell className={cn('text-sm', s.sellable === 0 && 'text-destructive')}>{s.sellable ? packBreakdown(s.sellable, s.units) : 'Out'}</TableCell>
                      <TableCell className="text-sm">{s.reason === 'selling'
                        ? <span className="text-muted-foreground">sold {packBreakdown(s.sold_30d ?? 0, s.units)} in 30 days</span>
                        : <>min {packBreakdown(s.min_stock, s.units)}{s.max_stock ? ` / max ${packBreakdown(s.max_stock, s.units)}` : ''}</>}</TableCell>
                      <TableCell className="text-sm">{s.on_order ? packBreakdown(s.on_order, s.units) : '—'}</TableCell>
                      <TableCell>
                        <div className="flex gap-1">
                          <Input className="h-8 w-16 text-right" inputMode="numeric" value={p.quantity} disabled={!canOrder} onChange={(e) => set(s.product_id, { quantity: e.target.value })} />
                          <NativeSelect className="h-8 w-24" value={String(p.unitId)} disabled={!canOrder} onChange={(e) => set(s.product_id, { unitId: Number(e.target.value) })}>
                            {s.units.map((u) => <NativeSelectOption key={u.id} value={String(u.id)}>{u.name}</NativeSelectOption>)}
                          </NativeSelect>
                        </div>
                      </TableCell>
                      <TableCell>
                        <NativeSelect className={cn('h-8 w-44', !p.supplierId && 'text-muted-foreground')} value={p.supplierId} disabled={!canOrder} onChange={(e) => set(s.product_id, { supplierId: e.target.value, checked: !!e.target.value })}>
                          <NativeSelectOption value="">Choose…</NativeSelectOption>
                          {suppliers.map((x) => <NativeSelectOption key={x.id} value={String(x.id)}>{x.name}{s.supplier?.id === x.id ? ' ★' : ''}</NativeSelectOption>)}
                        </NativeSelect>
                      </TableCell>
                      <TableCell className="text-right text-sm tabular-nums money">{rate !== null ? formatPKR(rate * (Number(p.quantity) || 0)) : '—'}</TableCell>
                    </TableRow>
                  );
                })}
              </TableBody>
            </Table>
          </div>
          <p className="text-xs text-muted-foreground -mt-2">★ = preferred supplier (set automatically from the first delivery, or on the product’s stock page). Products without one need a supplier picked.</p>
          {canOrder && (
            <div className="flex flex-wrap items-center gap-3">
              <span className="text-sm text-muted-foreground">{chosen.length} product{chosen.length === 1 ? '' : 's'} → {bySupplier.size} order{bySupplier.size === 1 ? '' : 's'}</span>
              <Button onClick={createOrders} disabled={busy || chosen.length === 0} className="bg-accent hover:bg-accent/90 text-accent-foreground"><ShoppingCart className="size-4 mr-1" />Create draft orders</Button>
            </div>
          )}
        </>
      )}
    </div>
  );
}
