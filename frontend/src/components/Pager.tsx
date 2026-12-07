import { Button } from '@/components/ui/button';
import { CaretLeft, CaretRight } from '@phosphor-icons/react';

/** "Page 2 of 7 · 312 items" with previous / next. Hidden when everything fits on one page. */
export function Pager({ page, lastPage, total, onChange }: { page: number; lastPage: number; total: number; onChange: (page: number) => void }) {
  if (lastPage <= 1) return total > 0 ? <p className="text-xs text-muted-foreground">{total} item{total === 1 ? '' : 's'}</p> : null;
  return (
    <div className="flex items-center justify-between gap-2 text-sm">
      <span className="text-muted-foreground">Page {page} of {lastPage} · {total} items</span>
      <div className="flex gap-1">
        <Button variant="outline" size="sm" className="h-9" disabled={page <= 1} onClick={() => onChange(page - 1)} aria-label="Previous page"><CaretLeft className="size-4" /></Button>
        <Button variant="outline" size="sm" className="h-9" disabled={page >= lastPage} onClick={() => onChange(page + 1)} aria-label="Next page"><CaretRight className="size-4" /></Button>
      </div>
    </div>
  );
}
