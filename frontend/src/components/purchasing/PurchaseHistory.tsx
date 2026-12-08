import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { showErrorToast } from '@/lib/toast';
import { formatDate, formatPKR } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { Star } from '@phosphor-icons/react';

interface History {
  purchases: {
    grn_id: number; number: string; date: string | null; supplier: string; unit: string; multiplier: number;
    quantity: number; bonus_qty: number; unit_cost: number | null; discount_percent: number | null; base_cost: number | null;
    mrp: number | null; batch_no: string; expiry_date: string | null;
  }[];
  suppliers: {
    supplier: { id: number; name: string; is_active: boolean }; supplier_sku: string | null;
    last_cost: number | null; last_discount_percent: number | null; last_received_at: string | null; is_preferred: boolean;
  }[];
}

/** Item history (purchases) of a product in this branch, and who supplies it — the preferred supplier drives the short list. */
export function PurchaseHistory({ productId, purchaseMultiplier, purchaseUnit }: { productId: number; purchaseMultiplier: number; purchaseUnit: string }) {
  const { hasPermission } = useAuth();
  const canPrefer = hasPermission('purchases:order') || hasPermission('suppliers:manage');
  const [data, setData] = useState<History | null>(null);

  const load = useCallback(() => {
    api.get<History>(`/stock/products/${productId}/purchases`).then((r) => setData(r.data)).catch(() => setData(null));
  }, [productId]);
  useEffect(() => { load(); }, [load]);

  const prefer = async (supplierId: number) => {
    try {
      await api.put('/supplier-products', { supplier_id: supplierId, product_id: productId, is_preferred: true });
      load();
    } catch (err) {
      showErrorToast(err, 'Failed to set the preferred supplier');
    }
  };

  if (!data || (data.purchases.length === 0 && data.suppliers.length === 0)) return null;

  return (
    <div className="space-y-3">
      {data.suppliers.length > 0 && (
        <div className="space-y-1">
          <div className="font-medium">Suppliers</div>
          <ul className="divide-y rounded-lg border">
            {data.suppliers.map((s) => (
              <li key={s.supplier.id} className="flex items-center justify-between gap-2 px-3 py-1.5">
                <span>
                  {s.is_preferred && <Star weight="fill" className="mr-1 inline size-3.5 text-amber-500" aria-label="Preferred" />}
                  {s.supplier.name}
                  <span className="block text-xs text-muted-foreground">
                    {s.last_cost !== null && `Last ${formatPKR(Math.round(s.last_cost * purchaseMultiplier))} / ${purchaseUnit}${s.last_discount_percent ? ` less ${s.last_discount_percent}%` : ''}`}
                    {s.last_received_at && ` · ${formatDate(s.last_received_at)}`}
                  </span>
                </span>
                {canPrefer && !s.is_preferred && s.supplier.is_active && <Button variant="ghost" size="sm" onClick={() => prefer(s.supplier.id)}>Make preferred</Button>}
              </li>
            ))}
          </ul>
        </div>
      )}
      {data.purchases.length > 0 && (
        <div className="space-y-1">
          <div className="font-medium">Last purchases here</div>
          <ul className="divide-y rounded-lg border">
            {data.purchases.map((p) => (
              <li key={`${p.grn_id}-${p.batch_no}-${p.quantity}`} className="flex items-center justify-between gap-2 px-3 py-1.5">
                <span>
                  {p.supplier} <Link to={`/grns/${p.grn_id}`} className="text-xs underline">{p.number}</Link>
                  <span className="block text-xs text-muted-foreground">{p.date && formatDate(p.date)} · batch {p.batch_no || '—'}{p.expiry_date && ` · exp ${formatDate(p.expiry_date)}`}</span>
                </span>
                <span className="text-right tabular-nums">
                  {p.quantity}{p.bonus_qty > 0 && `+${p.bonus_qty}`} {p.unit}
                  {p.unit_cost !== null && <span className="block text-xs text-muted-foreground">@ {formatPKR(p.unit_cost)}{p.discount_percent ? ` −${p.discount_percent}%` : ''}{p.base_cost !== null && ` → ${formatPKR(Math.round(p.base_cost * p.multiplier))} net`}</span>}
                </span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  );
}
