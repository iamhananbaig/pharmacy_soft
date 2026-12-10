import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

/**
 * In-app replacements for window.confirm / window.prompt (those look foreign, are awkward on
 * tablets and block the page). Call `confirmDialog(text)` / `promptDialog(text)` anywhere;
 * `<ConfirmHost />` (mounted once in App) shows them. The text's first line is the title,
 * the rest the explanation; a prompt's last line ("Reason:", "Note (optional…):") labels the box.
 */
interface Request {
  kind: 'confirm' | 'prompt';
  text: string;
  resolve: (v: boolean | string | null) => void;
  /** Prompts: the box's starting text, and how many characters make it acceptable (default 3). */
  initial?: string;
  minLength?: number;
  numeric?: boolean;
}

let push: ((r: Request) => void) | null = null;

export function confirmDialog(text: string): Promise<boolean> {
  return new Promise((resolve) => (push ? push({ kind: 'confirm', text, resolve: (v) => resolve(v === true) }) : resolve(window.confirm(text))));
}

/** Resolves with the trimmed text, or null when cancelled. Required unless the label says "optional". */
export function promptDialog(text: string, opts: { initial?: string; minLength?: number; numeric?: boolean } = {}): Promise<string | null> {
  return new Promise((resolve) => (push ? push({ kind: 'prompt', text, ...opts, resolve: (v) => resolve(typeof v === 'string' ? v : null) }) : resolve(window.prompt(text, opts.initial))));
}

export function ConfirmHost() {
  const [queue, setQueue] = useState<Request[]>([]);
  const [value, setValue] = useState('');
  const input = useRef<HTMLInputElement>(null);
  const current = queue[0];

  useEffect(() => {
    push = (r) => setQueue((q) => [...q, r]);
    return () => { push = null; };
  }, []);
  useEffect(() => { setValue(current?.initial ?? ''); }, [current]);

  const close = (v: boolean | string | null) => {
    current?.resolve(v);
    setQueue((q) => q.slice(1));
  };

  if (!current) return null;
  const parts = current.text.split(/\n\n/);
  const label = current.kind === 'prompt' && parts.length > 1 ? parts.pop()! : null;
  const [title, ...rest] = parts.join('\n\n').split('\n');
  const required = current.kind === 'prompt' && !/optional/i.test(label ?? '');
  const ok = current.kind === 'confirm' || !required || value.trim().length >= (current.minLength ?? 3);

  return (
    <Dialog open onOpenChange={(o) => !o && close(current.kind === 'confirm' ? false : null)}>
      <DialogContent className="sm:max-w-md">
        <form onSubmit={(e) => { e.preventDefault(); if (ok) close(current.kind === 'confirm' ? true : value.trim()); }} className="space-y-4">
          <DialogHeader>
            <DialogTitle>{title}</DialogTitle>
            {rest.join('\n').trim() && <DialogDescription className="whitespace-pre-line">{rest.join('\n').trim()}</DialogDescription>}
          </DialogHeader>
          {current.kind === 'prompt' && (
            <label className="block space-y-1.5 text-sm">
              <span className="font-medium">{(label ?? 'Note').replace(/:$/, '')}</span>
              <Input ref={input} autoFocus onFocus={(e) => e.target.select()} inputMode={current.numeric ? 'numeric' : undefined} value={value} onChange={(e) => setValue(e.target.value)} maxLength={200} />
            </label>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => close(current.kind === 'confirm' ? false : null)}>Cancel</Button>
            <Button type="submit" autoFocus={current.kind === 'confirm'} disabled={!ok} className="bg-accent hover:bg-accent/90 text-accent-foreground">OK</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
