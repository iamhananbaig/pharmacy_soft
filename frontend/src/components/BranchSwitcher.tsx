import { useAuth } from '@/contexts/AuthContext';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Storefront } from '@phosphor-icons/react';

/**
 * Active branch for everything branch-specific (stock, sales, cash). Sent to the API
 * as `X-Branch-Id`. Hidden when the user has only one branch.
 */
export function BranchSwitcher() {
  const { user, branch, setBranch } = useAuth();
  if (!user || !branch) return null;

  if (user.branches.length === 1) {
    return (
      <span className="flex items-center gap-1.5 text-sm text-muted-foreground">
        <Storefront className="size-4" />
        {branch.name}
      </span>
    );
  }

  return (
    <Select value={String(branch.id)} onValueChange={(v) => v && setBranch(Number(v))}>
      <SelectTrigger className="h-9 min-w-40" aria-label="Branch you work in" title="The branch you work in: sales, stock and receiving go here">
        <Storefront className="size-4" />
        <span className="hidden text-muted-foreground sm:inline">Working in</span>
        <SelectValue>{branch.name}</SelectValue>
      </SelectTrigger>
      <SelectContent>
        {user.branches.map((b) => (
          <SelectItem key={b.id} value={String(b.id)}>
            <span className="font-mono text-xs text-muted-foreground mr-1.5">{b.code}</span>
            {b.name}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  );
}
