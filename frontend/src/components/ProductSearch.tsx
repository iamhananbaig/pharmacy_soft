import { useEffect, useRef, useState } from 'react';
import api from '@/services/api';
import type { Paginated } from '@/types/auth';
import type { Product } from '@/types/catalog';
import { Input } from '@/components/ui/input';

/** Type-ahead product search (name, generic, code or barcode). Calls `onPick` and clears. */
export function ProductSearch({ onPick, placeholder = 'Search product…', autoFocus }: {
  onPick: (p: Product) => void; placeholder?: string; autoFocus?: boolean;
}) {
  const [text, setText] = useState('');
  const [results, setResults] = useState<Product[]>([]);
  const [open, setOpen] = useState(false);
  const box = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const q = text.trim();
    if (q.length < 2) { setResults([]); return; }
    const t = setTimeout(() => {
      api.get<Paginated<Product>>('/products', { params: { search: q, per_page: 10 } }).then((r) => { setResults(r.data.data); setOpen(true); }).catch(() => setResults([]));
    }, 200);
    return () => clearTimeout(t);
  }, [text]);

  const pick = (p: Product) => { onPick(p); setText(''); setResults([]); setOpen(false); };

  /** Enter: the first result — searching right away if the typed text hasn't been searched yet. */
  const pickFirst = async () => {
    const q = text.trim();
    if (!q) return;
    if (results[0]) { pick(results[0]); return; }
    const first = await api.get<Paginated<Product>>('/products', { params: { search: q, per_page: 1 } }).then((r) => r.data.data[0]).catch(() => undefined);
    if (first) pick(first);
  };

  useEffect(() => {
    const close = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setOpen(false); };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, []);

  return (
    <div ref={box} className="relative">
      <Input value={text} onChange={(e) => setText(e.target.value)} onFocus={() => results.length && setOpen(true)} placeholder={placeholder} autoFocus={autoFocus} autoComplete="off"
        onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); pickFirst(); } }} />
      {open && results.length > 0 && (
        <ul className="absolute z-50 mt-1 max-h-64 w-full overflow-y-auto rounded-md border bg-popover p-1 text-sm shadow-md">
          {results.map((p) => (
            <li key={p.id}>
              <button type="button" className="w-full rounded px-2 py-1.5 text-left hover:bg-muted" onClick={() => pick(p)}>
                {p.display_name} <span className="text-xs text-muted-foreground">{p.code} · {p.units.filter((u) => u.is_active).map((u) => `${u.name} ×${u.multiplier}`).join(', ')}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
