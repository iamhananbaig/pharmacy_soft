import { useSuppliers } from '@/lib/suppliers';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';

/** Plain select of active suppliers; value is the id as a string ('' = none). */
export function SupplierSelect({ value, onChange, placeholder = 'Choose supplier…', className, required }: {
  value: string; onChange: (id: string) => void; placeholder?: string; className?: string; required?: boolean;
}) {
  const suppliers = useSuppliers();
  return (
    <NativeSelect className={className ?? 'w-full'} value={value} onChange={(e) => onChange(e.target.value)} required={required}>
      <NativeSelectOption value="">{placeholder}</NativeSelectOption>
      {suppliers.map((s) => <NativeSelectOption key={s.id} value={String(s.id)}>{s.name}</NativeSelectOption>)}
    </NativeSelect>
  );
}
