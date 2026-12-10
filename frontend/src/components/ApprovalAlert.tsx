import { useEffect, useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router';
import api from '@/services/api';
import { useAuth } from '@/contexts/AuthContext';
import { Button } from '@/components/ui/button';
import { HandPalm } from '@phosphor-icons/react';
import type { DiscountRequest } from '@/types/sales';

/**
 * For managers (`sales:discount-override`): a card in the corner, on every page, while a
 * cashier waits for a discount approval at this branch. Checks every 15 seconds.
 */
export function ApprovalAlert() {
  const { hasPermission, branch } = useAuth();
  const enabled = hasPermission('sales:discount-override') && !!branch;
  const [pending, setPending] = useState<DiscountRequest[]>([]);
  const seen = useRef(0);
  const navigate = useNavigate();
  const { pathname } = useLocation();

  useEffect(() => {
    if (!enabled) { setPending([]); return; }
    let stop = false;
    const check = () => api.get<DiscountRequest[]>('/discount-requests', { params: { status: 'pending' } })
      .then((r) => { if (!stop) setPending(r.data); }).catch(() => {});
    check();
    const t = setInterval(check, 15000);
    return () => { stop = true; clearInterval(t); };
  }, [enabled, branch?.id]);

  // A gentle beep when a new request comes in.
  useEffect(() => {
    if (pending.length > seen.current) {
      try {
        const ctx = new AudioContext();
        const o = ctx.createOscillator();
        o.frequency.value = 880;
        o.connect(ctx.destination);
        o.start();
        o.stop(ctx.currentTime + 0.15);
      } catch { /* no audio */ }
    }
    seen.current = pending.length;
  }, [pending.length]);

  if (!pending.length || pathname === '/approvals') return null;
  const first = pending[pending.length - 1];
  return (
    <div className="fixed bottom-20 right-4 z-50 w-80 rounded-xl border border-amber-500/50 bg-card p-3 shadow-lg md:bottom-4">
      <div className="flex items-center gap-2 text-sm font-medium"><HandPalm className="size-5 text-amber-600" />
        {pending.length === 1 ? 'A discount is waiting for you' : `${pending.length} discounts are waiting for you`}
      </div>
      <p className="mt-1 text-xs text-muted-foreground">{first.requested_by} asks {first.discount_percent}% off a bill{first.note ? ` — “${first.note}”` : ''}.</p>
      <Button size="sm" className="mt-2 w-full bg-accent text-accent-foreground hover:bg-accent/90" onClick={() => navigate('/approvals')}>Review</Button>
    </div>
  );
}
