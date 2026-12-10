import { createContext, useContext, useRef } from 'react';

/**
 * Links a FormField's label to the control inside it: FormField provides an id, and the
 * first Input / NativeSelect / Textarea that mounts in it claims it (later ones don't, so
 * ids stay unique). A control given its own `id` keeps that.
 */
export const FieldIdContext = createContext<{ id: string; claimed: { current: boolean } } | null>(null);

export function useFieldId(own?: string): string | undefined {
  const ctx = useContext(FieldIdContext);
  const mine = useRef<string | null>(null);
  if (own) return own;
  if (mine.current === null) {
    mine.current = ctx && !ctx.claimed.current ? ((ctx.claimed.current = true), ctx.id) : '';
  }
  return mine.current || undefined;
}
