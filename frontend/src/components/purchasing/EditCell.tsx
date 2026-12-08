import { useEffect, useState } from 'react';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

/**
 * A table cell input that saves when it loses focus (or on Enter) and only if the value
 * changed. Follows the saved value when the server sends it back.
 */
export function EditCell({ value, onSave, className, ...props }: {
  value: string; onSave: (value: string) => void; className?: string;
} & Omit<React.ComponentProps<typeof Input>, 'value' | 'onChange' | 'onBlur'>) {
  const [v, setV] = useState(value);
  useEffect(() => { setV(value); }, [value]);
  return (
    <Input {...props} value={v} onChange={(e) => setV(e.target.value)}
      onBlur={() => { if (v.trim() !== value) onSave(v.trim()); }}
      onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); e.currentTarget.blur(); } }}
      className={cn('h-8 px-2', className)} />
  );
}
