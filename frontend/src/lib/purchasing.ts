/** Paisa → the rupee text for an input ('' for none). */
export const rupeeText = (paisa: number | null | undefined) => (paisa === null || paisa === undefined ? '' : String(paisa / 100));

/** 2027-12-31 → "12/2027" when it is a month end (how packs print it), else "15/12/2027". */
export function expiryInput(date: string | null): string {
  if (!date) return '';
  const [y, m, d] = date.split('-').map(Number);
  const monthEnd = new Date(y, m, 0).getDate() === d;
  return monthEnd ? `${String(m).padStart(2, '0')}/${y}` : `${String(d).padStart(2, '0')}/${String(m).padStart(2, '0')}/${y}`;
}
