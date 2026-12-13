import { useEffect, useState } from 'react';
import api from '@/services/api';
import type { Paginated } from '@/types/auth';
import type { Supplier } from '@/types/catalog';

let cache: Promise<Supplier[]> | null = null;
/** Active suppliers of goods (not expense-only parties), loaded once per page load (the list is short). */
export function loadSuppliers(): Promise<Supplier[]> {
  cache ??= api.get<Paginated<Supplier>>('/suppliers', { params: { per_page: 200, goods: 1 } }).then((r) => r.data.data).catch((e) => { cache = null; throw e; });
  return cache;
}

export function useSuppliers(): Supplier[] {
  const [list, setList] = useState<Supplier[]>([]);
  useEffect(() => { loadSuppliers().then(setList).catch(() => setList([])); }, []);
  return list;
}
