import { useState } from 'react';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Calendar } from '@/components/ui/calendar';
import { Button } from '@/components/ui/button';
import { useFieldId } from '@/components/fieldId';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';
import { CalendarBlank } from '@phosphor-icons/react';

/** `YYYY-MM-DD` ↔ a local Date (no time-zone shift). */
const toDate = (s?: string | null) => (s ? new Date(`${s}T00:00:00`) : undefined);
const toYmd = (d: Date) => d.toLocaleDateString('en-CA');

interface DateInputProps {
  /** `YYYY-MM-DD`, or '' / null for none. */
  value: string | null | undefined;
  /** Same shape as an input's change event, so it drops in where `<Input type="date">` was. */
  onChange: (e: { target: { value: string } }) => void;
  min?: string;
  max?: string;
  disabled?: boolean;
  required?: boolean;
  className?: string;
  id?: string;
  placeholder?: string;
  'aria-label'?: string;
}

/**
 * The app's date field: shows dates as 13-Dec-26 like the rest of the app and opens a calendar
 * (month / year lists for far-off dates, Today, Clear when the date is optional).
 */
export function DateInput({ value, onChange, min, max, disabled, required, className, id, placeholder = 'Pick a date', 'aria-label': ariaLabel }: DateInputProps) {
  const [open, setOpen] = useState(false);
  const fieldId = useFieldId(id);
  const selected = toDate(value);
  const lo = toDate(min);
  const hi = toDate(max);
  const set = (v: string) => { onChange({ target: { value: v } }); setOpen(false); };
  const today = toYmd(new Date());
  const todayAllowed = (!min || today >= min) && (!max || today <= max);
  const year = new Date().getFullYear();

  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PopoverTrigger disabled={disabled} render={
        <Button type="button" variant="outline" id={fieldId} aria-label={ariaLabel}
          className={cn('w-full justify-start gap-2 px-2.5 text-left font-normal', !selected && 'text-muted-foreground', className)} />
      }>
        <CalendarBlank className="size-4 shrink-0 text-muted-foreground" />
        {selected ? formatDate(selected) : placeholder}
      </PopoverTrigger>
      <PopoverContent className="w-auto p-0" align="start">
        <Calendar
          mode="single"
          selected={selected}
          defaultMonth={selected ?? hi ?? undefined}
          captionLayout="dropdown"
          startMonth={lo ?? new Date(year - 10, 0)}
          endMonth={hi ?? new Date(year + 10, 11)}
          disabled={[...(lo ? [{ before: lo }] : []), ...(hi ? [{ after: hi }] : [])]}
          onSelect={(d) => d && set(toYmd(d))}
        />
        <div className="flex items-center justify-between gap-2 border-t p-2">
          <Button type="button" size="sm" variant="ghost" disabled={!todayAllowed} onClick={() => set(today)}>Today</Button>
          {!required && value && <Button type="button" size="sm" variant="ghost" className="text-muted-foreground" onClick={() => set('')}>Clear</Button>}
        </div>
      </PopoverContent>
    </Popover>
  );
}
