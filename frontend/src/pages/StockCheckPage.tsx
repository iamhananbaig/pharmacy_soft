import { useEffect, useRef, useState } from 'react';
import { useSearchParams } from 'react-router';
import { CameraScanButton } from '@/components/CameraScanButton';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { getErrorMessage } from '@/lib/toast';
import { formatPKR } from '@/lib/format';
import { packBreakdown, qtyText } from '@/lib/qty';
import type { Paginated } from '@/types/auth';
import type { BatchRow, Product, StockRow } from '@/types/catalog';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/PageHeader';
import { StatusBadge } from '@/components/StatusBadge';
import { ExpiryText } from '@/components/ExpiryText';
import { cn } from '@/lib/utils';
import { Barcode } from '@phosphor-icons/react';

interface CheckResult extends StockRow {
  product: Product;
  product_unit_id: number | null;
  gs1: { batch_no: string | null; expiry_date: string | null } | null;
  prices: { product_unit_id: number; name: string; multiplier: number; price: number | null }[];
  batches: BatchRow[];
  other_branches: { id: number; code: string; name: string; sellable: number }[];
}

/**
 * Scan or type: price per pack at this branch, stock, batches with expiry, rack and the
 * other branches' stock. The input keeps focus so the next scan just works.
 */
export function StockCheckPage() {
  const { branch } = useAuth();
  const [code, setCode] = useState('');
  const [result, setResult] = useState<CheckResult | null>(null);
  const [error, setError] = useState('');
  const [matches, setMatches] = useState<Product[]>([]);
  const input = useRef<HTMLInputElement>(null);

  useEffect(() => { input.current?.focus(); }, []);
  useEffect(() => { setResult(null); }, [branch?.id]);

  // Typed text (not a scan): suggest products by name.
  useEffect(() => {
    const q = code.trim();
    if (q.length < 2 || looksLikeCode(q)) { setMatches([]); return; }
    const t = setTimeout(() => {
      api.get<Paginated<Product>>('/products', { params: { search: q, per_page: 8 } }).then((r) => setMatches(r.data.data)).catch(() => setMatches([]));
    }, 250);
    return () => clearTimeout(t);
  }, [code]);

  /**
   * Enter: a suggestion is showing → take the first one; typed text that isn't a barcode /
   * GS1 / product code → search by name and take the first hit; otherwise look the code up.
   */
  const submit = async () => {
    const q = code.trim();
    if (!q) return;
    if (matches[0]) { check({ product_id: matches[0].id }); return; }
    if (!looksLikeCode(q)) {
      const first = await api.get<Paginated<Product>>('/products', { params: { search: q, per_page: 1 } }).then((r) => r.data.data[0]).catch(() => undefined);
      if (first) { check({ product_id: first.id }); return; }
      setResult(null);
      setError(`No product matches “${q}”.`);
      input.current?.focus();
      return;
    }
    check({ code: q });
  };

  const check = async (params: { code?: string; product_id?: number }) => {
    setError('');
    setMatches([]);
    try {
      setResult((await api.get<CheckResult>('/stock/check', { params })).data);
      setCode('');
    } catch (err) {
      setResult(null);
      setError(getErrorMessage(err, 'Not found'));
    } finally {
      input.current?.focus();
    }
  };

  // ?product=<id> (from the quick search): show that product straight away.
  const [params, setParams] = useSearchParams();
  const wanted = Number(params.get('product'));
  useEffect(() => {
    if (!wanted) return;
    check({ product_id: wanted });
    setParams({}, { replace: true });
  }, [wanted]); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6 max-w-3xl">
      <PageHeader title="Price & stock check" description="Scan a pack or type a name" />
      <form onSubmit={(e) => { e.preventDefault(); submit(); }} className="relative">
        <Barcode className="absolute left-3 top-1/2 -translate-y-1/2 size-5 text-muted-foreground" />
        <Input ref={input} value={code} onChange={(e) => setCode(e.target.value)} placeholder="Scan barcode, or type a product name or code…" className="h-11 pl-10 pr-12 text-base md:text-base" autoComplete="off" />
        <CameraScanButton onScan={(c) => check({ code: c })} className="absolute right-1 top-1/2 -translate-y-1/2" />
        {matches.length > 0 && (
          <ul className="absolute z-20 mt-1 w-full rounded-md border bg-popover p-1 shadow-md">
            {matches.map((p) => (
              <li key={p.id}><button type="button" onClick={() => check({ product_id: p.id })} className="w-full rounded px-3 py-2 text-left text-sm hover:bg-muted">{p.display_name} <span className="text-xs text-muted-foreground">{p.code}</span></button></li>
            ))}
          </ul>
        )}
      </form>
      {error && <p className="text-sm text-destructive">{error}</p>}

      {result && (
        <div className="space-y-4">
          <div>
            <div className="text-xl font-semibold">{result.name} {result.product.is_prescription && <StatusBadge status="Rx" variant="outline" />}</div>
            <div className="text-sm text-muted-foreground">{[result.code, result.generic, result.manufacturer, result.rack && `Location ${result.rack}`].filter(Boolean).join(' · ')}</div>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-3 gap-2">
            {result.prices.map((p) => (
              <div key={p.product_unit_id} className={cn('rounded-xl border p-3', p.product_unit_id === result.product_unit_id && 'border-foreground bg-muted')}>
                <div className="text-xs text-muted-foreground">{p.name}{p.multiplier > 1 && ` ×${p.multiplier}`}</div>
                <div className="text-lg font-semibold">{p.price !== null ? formatPKR(p.price) : '—'}</div>
              </div>
            ))}
          </div>

          <div className="rounded-xl border p-3 space-y-1">
            <div className="text-xs text-muted-foreground">In stock at {branch?.code}</div>
            <div className={cn('text-lg font-semibold', result.sellable === 0 && 'text-destructive')}>{result.sellable ? qtyText(result.sellable, result.units) : 'Out of stock'}</div>
            {result.expired_qty > 0 && <div className="text-sm text-destructive">{packBreakdown(result.expired_qty, result.units)} expired — not for sale</div>}
            {result.other_branches.length > 0 && (
              <div className="text-sm text-muted-foreground">Elsewhere: {result.other_branches.map((b) => `${b.code} ${b.sellable ? packBreakdown(b.sellable, result.units) : 'none'}`).join(' · ')}</div>
            )}
          </div>

          {result.gs1 && (result.gs1.batch_no || result.gs1.expiry_date) && (
            <p className="text-sm">Scanned pack: batch <b>{result.gs1.batch_no ?? '—'}</b>, expiry <ExpiryText date={result.gs1.expiry_date} /></p>
          )}

          {result.batches.length > 0 && (
            <ul className="divide-y rounded-xl border text-sm">
              {result.batches.map((b) => (
                <li key={b.id} className="flex justify-between gap-2 px-3 py-2">
                  <span>{b.batch_no || 'No batch no.'} · <ExpiryText date={b.expiry_date} days={b.days_left} /></span>
                  <span className="tabular-nums">{packBreakdown(b.qty_on_hand, result.units)}{b.reserve_qty > 0 && <span className="text-xs text-muted-foreground"> ({packBreakdown(b.reserve_qty, result.units)} in back store)</span>}</span>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}

/** Barcode digits, a GS1 string or a product code (P00001) — looked up exactly, not searched by name. */
function looksLikeCode(q: string): boolean {
  return /^\d{6,}$/.test(q) || q.startsWith('(') || q.startsWith(']') || q.includes('\x1D') || /^P\d{3,}$/i.test(q);
}
