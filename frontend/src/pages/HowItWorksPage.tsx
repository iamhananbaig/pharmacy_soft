import { ArrowSquareOut } from '@phosphor-icons/react';
import { PageHeader } from '@/components/PageHeader';
import { buttonVariants } from '@/components/ui/button';

/** Static interactive flowchart (public/how-it-works/index.html), shown in a frame. */
const SRC = '/how-it-works/index.html';

export function HowItWorksPage() {
  return (
    <div className="flex h-full min-h-[600px] flex-col gap-4 p-3 sm:p-6">
      <PageHeader
        title="How it works"
        description="A map of the whole app: click a stage to read about it, or its corner icon to open the steps inside."
        action={
          <a href={SRC} target="_blank" rel="noopener" className={buttonVariants({ variant: 'outline' })}>
            <ArrowSquareOut /> Open full screen
          </a>
        }
      />
      <iframe title="How the app works" src={SRC} className="min-h-0 w-full flex-1 rounded-lg border bg-background" />
    </div>
  );
}
