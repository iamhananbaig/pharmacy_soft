import { useEffect, useRef, useState } from 'react';
import api from '@/services/api';
import { formatPKR } from '@/lib/format';
import type { Paginated } from '@/types/auth';
import type { Customer } from '@/types/sales';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { StatusBadge } from '@/components/StatusBadge';
import { cn } from '@/lib/utils';

/** F12 at the till: find a credit / corporate customer by name, code (card scan), phone or CNIC. */
export function CustomerPicker({ open, onOpenChange, onPick }: { open: boolean; onOpenChange: (o: boolean) => void; onPick: (c: Customer) => void }) {
  const [q, setQ] = useState('');
  const [rows, setRows] = useState<Customer[]>([]);
  const [active, setActive] = useState(0);
  const input = useRef<HTMLInputElement>(null);

  useEffect(() => { if (open) { setQ(''); setActive(0); } }, [open]);
  useEffect(() => {
    if (!open) return;
    const t = setTimeout(() => {
      api.get<Paginated<Customer>>('/customers', { params: { search: q.trim() || undefined, per_page: 10 } })
        .then((r) => { setRows(r.data.data); setActive(0); }).catch(() => setRows([]));
    }, 150);
    return () => clearTimeout(t);
  }, [q, open]);

  const pick = (c: Customer | undefined) => { if (c) { onPick(c); onOpenChange(false); } };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader><DialogTitle>Customer</DialogTitle><DialogDescription>Name, account code (scan the card), phone or CNIC. Enter picks.</DialogDescription></DialogHeader>
        <Input ref={input} autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search customers…"
          onKeyDown={(e) => {
            if (e.key === 'ArrowDown') { e.preventDefault(); setActive((a) => Math.min(rows.length - 1, a + 1)); }
            if (e.key === 'ArrowUp') { e.preventDefault(); setActive((a) => Math.max(0, a - 1)); }
            if (e.key === 'Enter') { e.preventDefault(); pick(rows[active]); }
          }} />
        <ul className="max-h-80 divide-y overflow-y-auto rounded-md border">
          {rows.length === 0 && <li className="p-3 text-sm text-muted-foreground">No customers found. Add them on the Customers page.</li>}
          {rows.map((c, i) => (
            <li key={c.id}>
              <button type="button" onClick={() => pick(c)} onMouseEnter={() => setActive(i)} className={cn('flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-sm', i === active && 'bg-muted')}>
                <span>
                  <span className="font-medium">{c.name}</span> <span className="text-xs text-muted-foreground">{c.code}{c.phone && ` · ${c.phone}`}</span>
                  <span className="block text-xs text-muted-foreground">
                    {c.type === 'corporate' ? 'Corporate' : 'Credit'} · owes {formatPKR(c.balance ?? 0)}{c.credit_limit !== null && ` of ${formatPKR(c.credit_limit)}`}
                  </span>
                </span>
                <span className="flex gap-1">
                  {c.is_on_hold && <StatusBadge status="On hold" variant="destructive" />}
                  {(c.overdue ?? 0) > 0 && <StatusBadge status="Overdue" variant="outline" />}
                </span>
              </button>
            </li>
          ))}
        </ul>
      </DialogContent>
    </Dialog>
  );
}
