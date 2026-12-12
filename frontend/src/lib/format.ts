import { format } from 'date-fns';

/**
 * Money is stored in **paisa** (integer). Shows whole rupees without decimals,
 * otherwise two decimals: 125000 → "Rs.1,250", 1250 → "Rs.12.50", -25 → "−Rs.0.25".
 */
export function formatPKR(paisa: number, { receipt = false } = {}): string {
  // One way to show a minus everywhere: "−Rs.143.75" (not "Rs.-143.75" or "– Rs.143.75").
  if (paisa < 0) return `−${formatPKR(-paisa, { receipt })}`;
  const rupees = paisa / 100;
  const text = rupees.toLocaleString('en-PK', {
    minimumFractionDigits: Number.isInteger(rupees) ? 0 : 2,
    maximumFractionDigits: 2,
  });
  return receipt ? `Rs. ${text}` : `Rs.${text}`;
}

/**
 * A bill as people read it: when the total is in whole rupees (bills are rounded), the items,
 * discount and line amounts are shown in whole rupees too and the rounding goes into the
 * discount — no separate "Rounding" line, and Items − Discount = Total on screen and paper.
 * The exact paisa stay in the database and the reports.
 */
export function billFigures(b: { subtotal: number; discount_total: number; total: number }) {
  const whole = b.total % 100 === 0;
  const round = (p: number) => (whole ? Math.round(p / 100) * 100 : p);
  const items = round(b.subtotal);
  return { items, discount: whole ? Math.max(0, items - b.total) : b.discount_total, round };
}

/** Rupees typed by a user → paisa. */
export const toPaisa = (rupees: number | string) => Math.round(Number(rupees) * 100);

export function parseLocal(date: Date | string): Date {
  if (date instanceof Date) return new Date(date);

  if (typeof date === 'string') {
    // ISO timestamps with explicit timezone (Z or ±HH:MM) — let JS handle conversion
    if (/[zZ]$|[+-]\d{2}:\d{2}$/.test(date)) {
      return new Date(date);
    }

    // Timezone-less strings (e.g. "2026-08-17 10:30:00") — interpret as local time
    const parts = date.split(/[- T:]/);
    if (parts.length >= 3) {
      return new Date(
        Number(parts[0]),
        Number(parts[1]) - 1,
        Number(parts[2]),
        Number(parts[3] || 0),
        Number(parts[4] || 0),
      );
    }
  }

  return new Date(date);
}

export function formatDate(date: Date | string): string {
  return format(parseLocal(date), 'dd-MMM-yy');
}

export function formatDateTime(date: Date | string): string {
  return format(parseLocal(date), 'dd-MMM-yy hh:mm a');
}

export function formatTime(date: Date | string): string {
  return format(parseLocal(date), 'h:mm a');
}
