import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import type { useBranchChoice } from '@/hooks/useBranchChoice';
import { CaretDown, ChartBar } from '@phosphor-icons/react';

/** Branch picker for reports (see useBranchChoice). Hidden when the user can only report on one branch. */
export function BranchFilter({ options, picked, setPicked, choice }: ReturnType<typeof useBranchChoice>) {
  if (options.length < 2) return null;
  const toggle = (id: number, on: boolean) => {
    const next = on ? [...picked, id] : picked.filter((p) => p !== id);
    if (next.length) setPicked(next);
  };
  const all = picked.length === options.length;

  return (
    <Popover>
      <PopoverTrigger render={<Button variant="outline" className="h-9 max-w-72 justify-between gap-2 font-normal" title="Which branches these figures cover (doesn't change the branch you work in)" />}>
        <ChartBar className="size-4 shrink-0" />
        <span className="text-muted-foreground">Figures for</span>
        <span className="truncate font-medium">{choice.several ? choice.label : choice.label.replace(/^.*\((.+)\)$/, '$1')}</span>
        <CaretDown className="size-3.5 shrink-0 opacity-60" />
      </PopoverTrigger>
      <PopoverContent align="end" className="w-64 p-2">
        <p className="px-2 pb-2 text-xs text-muted-foreground">Which branches these figures cover — tick several to combine them. The branch you work in (top right) stays as it is.</p>
        <label className="flex items-center gap-3 rounded-md px-2 py-2 text-sm font-medium hover:bg-muted">
          <Checkbox checked={all} onCheckedChange={(on) => setPicked(on ? options.map((o) => o.id) : [options[0].id])} />
          All branches
        </label>
        <div className="my-1 border-t" />
        {options.map((o) => (
          <label key={o.id} className="flex items-center gap-3 rounded-md px-2 py-2 text-sm hover:bg-muted">
            <Checkbox checked={picked.includes(o.id)} onCheckedChange={(on) => toggle(o.id, on)} />
            <span className="font-mono text-xs text-muted-foreground w-10">{o.code}</span>
            <span className="truncate">{o.name}</span>
          </label>
        ))}
        <div className="mt-1 flex gap-1 border-t pt-2">
          {options.map((o) => (
            <Button key={o.id} type="button" variant="ghost" size="sm" className="h-7 px-2 text-xs" onClick={() => setPicked([o.id])}>Only {o.code}</Button>
          )).slice(0, 4)}
        </div>
      </PopoverContent>
    </Popover>
  );
}
