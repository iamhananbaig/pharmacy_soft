import { useAuth } from '@/contexts/AuthContext';
import { PageHeader } from '@/components/PageHeader';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Storefront } from '@phosphor-icons/react';

/** Landing page. Becomes the dashboard (sales, low stock, near-expiry) in later phases. */
export function HomePage() {
  const { user, branch } = useAuth();
  return (
    <div className="flex flex-col gap-4 md:gap-6 p-3 sm:p-6">
      <PageHeader title={`Welcome, ${user?.name.split(' ')[0] ?? ''}`} description="Pharmacy management" />
      <Card className="max-w-md">
        <CardHeader>
          <CardTitle className="flex items-center gap-2"><Storefront className="size-5" /> {branch?.name ?? 'No branch'}</CardTitle>
          <CardDescription>
            {branch
              ? `You are working in ${branch.code}. Switch branch from the top bar.`
              : 'You are not assigned to any branch yet. Ask an admin to add you to one.'}
          </CardDescription>
        </CardHeader>
        <CardContent className="text-sm text-muted-foreground">
          Roles: {user?.roles.join(', ') || 'none'}
        </CardContent>
      </Card>
    </div>
  );
}
