import { useEffect, useRef, useState } from 'react';
import api from '@/services/api';
import { showErrorToast } from '@/lib/toast';
import { Input } from '@/components/ui/input';
import type { Paginated } from '@/types/auth';
import type { Lookup, Ref } from '@/types/catalog';
import { X } from '@phosphor-icons/react';

/**
 * Type-ahead picker for a generic, manufacturer or category. Can add a new one on the
 * spot (`canCreate`) so entering a product never needs a trip to another page.
 */
export function LookupPicker({ endpoint, value, onChange, placeholder, canCreate }: {
  endpoint: 'generics' | 'manufacturers' | 'categories';
  value: Ref | null;
  onChange: (v: Ref | null) => void;
  placeholder?: string;
  canCreate?: boolean;
}) {
  const [text, setText] = useState('');
  const [open, setOpen] = useState(false);
  const [options, setOptions] = useState<Lookup[]>([]);
  const box = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const t = setTimeout(() => {
      api.get<Paginated<Lookup>>(`/${endpoint}`, { params: { search: text.trim() || undefined, per_page: 20 } })
        .then((r) => setOptions(r.data.data))
        .catch(() => setOptions([]));
    }, 200);
    return () => clearTimeout(t);
  }, [open, text, endpoint]);

  useEffect(() => {
    const close = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setOpen(false); };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, []);

  const pick = (v: Ref | null) => { onChange(v); setText(''); setOpen(false); };

  const create = async () => {
    try {
      const r = await api.post<Lookup>(`/${endpoint}`, { name: text.trim() });
      pick({ id: r.data.id, name: r.data.name });
    } catch (err) {
      showErrorToast(err, 'Could not add it');
    }
  };

  const exact = options.some((o) => o.name.toLowerCase() === text.trim().toLowerCase());

  return (
    <div ref={box} className="relative">
      {value && !open ? (
        <div className="flex h-7 items-center justify-between rounded-md border border-input bg-input/20 px-2 text-sm md:text-xs/relaxed dark:bg-input/30">
          <button type="button" className="truncate text-left flex-1" onClick={() => setOpen(true)}>{value.name}</button>
          <button type="button" onClick={() => pick(null)} aria-label="Clear" className="text-muted-foreground hover:text-foreground"><X className="size-3.5" /></button>
        </div>
      ) : (
        <Input value={text} placeholder={placeholder} autoFocus={open && !!value}
          onFocus={() => setOpen(true)} onChange={(e) => { setText(e.target.value); setOpen(true); }}
          onKeyDown={(e) => { if (e.key === 'Escape') setOpen(false); }} />
      )}
      {open && (
        <ul className="absolute z-50 mt-1 max-h-56 w-full overflow-y-auto rounded-md border bg-popover p-1 text-sm shadow-md">
          {options.map((o) => (
            <li key={o.id}>
              <button type="button" className="w-full rounded px-2 py-1.5 text-left hover:bg-muted" onClick={() => pick({ id: o.id, name: o.name })}>{o.name}</button>
            </li>
          ))}
          {canCreate && text.trim().length >= 2 && !exact && (
            <li><button type="button" className="w-full rounded px-2 py-1.5 text-left text-accent-foreground hover:bg-muted" onClick={create}>+ Add “{text.trim()}”</button></li>
          )}
          {options.length === 0 && !(canCreate && text.trim().length >= 2) && <li className="px-2 py-1.5 text-muted-foreground">Nothing found</li>}
        </ul>
      )}
    </div>
  );
}
