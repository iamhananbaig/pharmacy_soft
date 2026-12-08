import { useEffect, useRef } from 'react';

/**
 * Catches barcode-scanner input wherever the focus is. A scanner types a whole code in a
 * few milliseconds and ends with Enter; a person doesn't. When that happens outside the
 * scan box (say, in a quantity field), the scanned characters are taken back out of that
 * field and handed to `onScan` instead.
 */
export function useScanListener(onScan: (code: string) => void, scanInput: React.RefObject<HTMLInputElement | null>, enabled = true) {
  const handler = useRef(onScan);
  handler.current = onScan;

  useEffect(() => {
    if (!enabled) return;
    let buffer = '';
    let last = 0;
    let fast = true;
    const onKey = (e: KeyboardEvent) => {
      if (e.target === scanInput.current) { buffer = ''; return; } // the scan box handles itself
      const now = performance.now();
      const gap = now - last;
      last = now;
      if (e.key === 'Enter') {
        const code = buffer;
        const wasScan = fast && code.length >= 6;
        buffer = '';
        fast = true;
        if (!wasScan) return;
        e.preventDefault();
        e.stopPropagation();
        const t = e.target;
        if (t instanceof HTMLInputElement && t.value.endsWith(code)) {
          const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!;
          setter.call(t, t.value.slice(0, -code.length));
          t.dispatchEvent(new Event('input', { bubbles: true }));
        }
        handler.current(code);
        return;
      }
      if (e.key.length !== 1 || e.ctrlKey || e.metaKey || e.altKey) return;
      if (buffer && gap > 40) { buffer = ''; fast = true; }
      buffer += e.key;
      if (buffer.length > 1 && gap > 40) fast = false;
    };
    window.addEventListener('keydown', onKey, true);
    return () => window.removeEventListener('keydown', onKey, true);
  }, [enabled, scanInput]);
}
