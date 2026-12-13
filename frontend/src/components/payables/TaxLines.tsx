import { useEffect, useState } from 'react';
import api from '@/services/api';
import { formatPKR, toPaisa } from '@/lib/format';
import { Input } from '@/components/ui/input';
import type { TaxOverride, TaxPreview } from '@/types/payables';

/**
 * Tax to withhold from a supplier payment or advance, worked out by the server from the rate in force
 * on `date` (filer or non-filer). An amount can be changed; then a reason is needed. Reports the
 * total withheld and the changed lines (`overrides`) to the parent.
 */
export function TaxLines({ supplierId, date, incomeBase, salesBase, onChange }: {
  supplierId: number; date: string; incomeBase: number; salesBase: number;
  onChange: (total: number, overrides: TaxOverride[], error: string | null) => void;
}) {
  const [lines, setLines] = useState<TaxPreview[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [edits, setEdits] = useState<Record<number, { amount: string; reason: string }>>({});

  useEffect(() => {
    if (!date) return;
    const t = setTimeout(() => {
      api.post<TaxPreview[]>('/supplier-payments/preview-tax', { supplier_id: supplierId, date, income_base: Math.max(0, incomeBase), sales_base: Math.max(0, salesBase) })
        .then((r) => { setLines(r.data); setError(null); })
        .catch((e) => { setLines([]); setError(e?.response?.data?.message ?? 'Could not work out the tax'); });
    }, 250);
    return () => clearTimeout(t);
  }, [supplierId, date, incomeBase, salesBase]);

  useEffect(() => {
    let total = 0;
    const overrides: TaxOverride[] = [];
    let problem = error;
    for (const l of lines) {
      const e = edits[l.withholding_tax_id];
      const amount = e && e.amount !== '' ? toPaisa(e.amount) : l.amount;
      total += amount;
      if (amount !== l.amount) {
        overrides.push({ withholding_tax_id: l.withholding_tax_id, amount, reason: e?.reason.trim() ?? '' });
        if ((e?.reason.trim().length ?? 0) < 3) problem = problem ?? `${l.name}: give the reason for the changed amount`;
      }
    }
    onChange(total, overrides, problem);
  }, [lines, edits, error, onChange]);

  if (error) return <p className="rounded-md border border-destructive/40 bg-destructive/5 p-2 text-sm text-destructive">{error}</p>;
  if (!lines.length) return <p className="text-sm text-muted-foreground">No tax to withhold.</p>;
  return (
    <div className="space-y-2 rounded-lg border p-3">
      <div className="text-sm font-medium">Tax withheld</div>
      {lines.map((l) => {
        const e = edits[l.withholding_tax_id];
        const changed = e && e.amount !== '' && toPaisa(e.amount) !== l.amount;
        return (
          <div key={l.withholding_tax_id} className="space-y-1">
            <div className="flex flex-wrap items-center gap-2 text-sm">
              <span className="min-w-40 flex-1">{l.name}<span className="block text-xs text-muted-foreground">{l.section && `${l.section} · `}{l.tax_code && `code ${l.tax_code} · `}{l.rate}% ({l.filer ? 'filer' : 'non-filer'}) of {formatPKR(l.base)}</span></span>
              <Input className="h-8 w-32 text-right" inputMode="decimal" value={e?.amount ?? String(l.amount / 100)} aria-label={`${l.name} amount`}
                onChange={(ev) => setEdits({ ...edits, [l.withholding_tax_id]: { amount: ev.target.value, reason: e?.reason ?? '' } })} />
            </div>
            {changed && (
              <Input className="h-8" placeholder={`Why not ${formatPKR(l.amount)}? (exemption certificate, reduced rate…)`} value={e.reason} maxLength={255}
                onChange={(ev) => setEdits({ ...edits, [l.withholding_tax_id]: { ...e, reason: ev.target.value } })} />
            )}
          </div>
        );
      })}
    </div>
  );
}
