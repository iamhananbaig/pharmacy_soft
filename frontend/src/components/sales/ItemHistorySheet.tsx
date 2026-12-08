import { useEffect, useState } from 'react';
import api from '@/services/api';
import { formatDate, formatDateTime, formatPKR } from '@/lib/format';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';

interface History {
  sales: { sale_id: number; number: string; date: string; customer: string | null; quantity: number; unit: string; unit_price: number; discount_percent: number; returned_qty: number }[];
  purchases: { grn_id: number; number: string; date: string | null; supplier: string; unit: string; quantity: number; bonus_qty: number; unit_cost: number | null; batch_no: string; expiry_date: string | null }[];
}

/** Ctrl+H at the till: recent sales and purchases of a product in this branch. */
export function ItemHistorySheet({ product, onClose }: { product: { id: number; name: string } | null; onClose: () => void }) {
  const [data, setData] = useState<History | null>(null);
  useEffect(() => {
    if (!product) { setData(null); return; }
    api.get<History>(`/stock/products/${product.id}/purchases`).then((r) => setData(r.data)).catch(() => setData(null));
  }, [product]);

  return (
    <Sheet open={product !== null} onOpenChange={(o) => !o && onClose()}>
      <SheetContent className="w-full sm:max-w-lg overflow-y-auto">
        <SheetHeader><SheetTitle>{product?.name}</SheetTitle><SheetDescription>Item history at this branch</SheetDescription></SheetHeader>
        {data && (
          <div className="space-y-5 px-4 pb-6 text-sm">
            <section className="space-y-1">
              <div className="font-medium">Recent sales</div>
              {data.sales.length === 0 ? <p className="text-muted-foreground">None yet.</p> : (
                <ul className="divide-y rounded-lg border">
                  {data.sales.map((s) => (
                    <li key={`${s.sale_id}-${s.unit}-${s.quantity}`} className="flex justify-between gap-2 px-3 py-1.5">
                      <span>{s.number}<span className="block text-xs text-muted-foreground">{formatDateTime(s.date)}{s.customer && ` · ${s.customer}`}</span></span>
                      <span className="text-right tabular-nums">{s.quantity} {s.unit} @ {formatPKR(s.unit_price)}{s.discount_percent ? ` −${s.discount_percent}%` : ''}
                        {s.returned_qty > 0 && <span className="block text-xs text-muted-foreground">some returned</span>}</span>
                    </li>
                  ))}
                </ul>
              )}
            </section>
            <section className="space-y-1">
              <div className="font-medium">Recent purchases</div>
              {data.purchases.length === 0 ? <p className="text-muted-foreground">None yet.</p> : (
                <ul className="divide-y rounded-lg border">
                  {data.purchases.map((p) => (
                    <li key={`${p.grn_id}-${p.batch_no}-${p.quantity}`} className="flex justify-between gap-2 px-3 py-1.5">
                      <span>{p.supplier}<span className="block text-xs text-muted-foreground">{p.date && formatDate(p.date)} · batch {p.batch_no || '—'}{p.expiry_date && ` · exp ${formatDate(p.expiry_date)}`}</span></span>
                      <span className="text-right tabular-nums">{p.quantity}{p.bonus_qty ? `+${p.bonus_qty}` : ''} {p.unit}{p.unit_cost !== null && <span className="block text-xs text-muted-foreground">@ {formatPKR(p.unit_cost)}</span>}</span>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </div>
        )}
      </SheetContent>
    </Sheet>
  );
}
