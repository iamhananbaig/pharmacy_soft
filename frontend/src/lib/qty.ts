export interface UnitLike { name: string; multiplier: number }

/**
 * Base units → packs, largest first: 1234 tablets with Box ×100, Strip ×10 → "12 Box 3 Strip 4 Tablet".
 * Without units (or 0) it is just the number.
 */
export function packBreakdown(base: number, units: UnitLike[]): string {
  if (!units.length || base === 0) return String(base);
  const sorted = [...units].sort((a, b) => b.multiplier - a.multiplier);
  const parts: string[] = [];
  let left = Math.abs(base);
  for (const u of sorted) {
    const n = Math.floor(left / u.multiplier);
    if (n > 0) { parts.push(`${n} ${u.name}`); left -= n * u.multiplier; }
  }
  if (left > 0) parts.push(String(left));
  return (base < 0 ? '−' : '') + parts.join(' ');
}

/** "1,234 Tablet (12 Box 3 Strip 4 Tablet)" — the breakdown only when there is at least one whole pack. */
export function qtyText(base: number, units: UnitLike[]): string {
  const smallest = [...units].sort((a, b) => a.multiplier - b.multiplier)[0];
  const plain = `${base.toLocaleString('en-PK')}${smallest ? ` ${smallest.name}` : ''}`;
  const hasPack = units.some((u) => u.multiplier > 1 && Math.abs(base) >= u.multiplier);
  return hasPack ? `${plain} (${packBreakdown(base, units)})` : plain;
}
