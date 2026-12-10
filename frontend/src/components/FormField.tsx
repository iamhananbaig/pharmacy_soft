import { useId, useRef, type ReactNode } from 'react';
import { FieldIdContext } from '@/components/fieldId';
import { Label } from '@/components/ui/label';

interface FormFieldProps {
  label: string;
  children: ReactNode;
  required?: boolean;
  /** Small help line under the field. */
  hint?: ReactNode;
}

export function FormField({ label, children, required, hint }: FormFieldProps) {
  const id = useId();
  const claimed = useRef(false);
  return (
    <div className="space-y-2">
      <Label htmlFor={id}>
        {label}
        {required && <span className="text-destructive ml-0.5">*</span>}
      </Label>
      <FieldIdContext.Provider value={{ id, claimed }}>{children}</FieldIdContext.Provider>
      {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
    </div>
  );
}
