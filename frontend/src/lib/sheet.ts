/** Reading spreadsheets in the browser for the import pages (xlsx via read-excel-file, csv by hand). */
export type Cell = string | number | boolean | Date | null;
export interface SheetData { sheet: string; data: Cell[][] }

/** Minimal CSV reader (quoted fields, commas or semicolons). */
export function parseCsv(text: string): Cell[][] {
  const first = text.split('\n')[0];
  const sep = (first.match(/;/g)?.length ?? 0) > (first.match(/,/g)?.length ?? 0) ? ';' : ',';
  const rows: Cell[][] = [];
  let row: Cell[] = [], field = '', quoted = false;
  for (let i = 0; i < text.length; i++) {
    const c = text[i];
    if (quoted) {
      if (c === '"' && text[i + 1] === '"') { field += '"'; i++; } else if (c === '"') quoted = false; else field += c;
    } else if (c === '"') quoted = true;
    else if (c === sep) { row.push(field); field = ''; }
    else if (c === '\n' || c === '\r') {
      if (c === '\r' && text[i + 1] === '\n') i++;
      row.push(field); rows.push(row); row = []; field = '';
    } else field += c;
  }
  if (field || row.length) { row.push(field); rows.push(row); }
  return rows;
}

export async function readSheets(file: File): Promise<SheetData[]> {
  if (/\.csv$/i.test(file.name)) return [{ sheet: 'CSV', data: parseCsv(await file.text()) }];
  const { default: readXlsxFile } = await import('read-excel-file/browser');
  return (await readXlsxFile(file)) as SheetData[];
}

/** Cell → trimmed text; dates as YYYY-MM-DD (local). */
export function cellText(c: Cell | undefined): string {
  if (c === null || c === undefined) return '';
  if (c instanceof Date) return `${c.getFullYear()}-${String(c.getMonth() + 1).padStart(2, '0')}-${String(c.getDate()).padStart(2, '0')}`;
  return String(c).trim();
}

/** The header is the first of the top rows with the most text cells. */
export function findHeader(data: Cell[][]): number {
  let best = 0, bestCount = -1;
  data.slice(0, 15).forEach((r, i) => {
    const count = r.filter((c) => typeof c === 'string' && c.trim() && Number.isNaN(Number(c))).length;
    if (count > bestCount) { best = i; bestCount = count; }
  });
  return best;
}

/** Column index per field, guessed from header titles (each column used once). */
export function guessColumns<K extends string>(titles: string[], fields: readonly { key: K; guess: RegExp }[]): Partial<Record<K, number>> {
  const guessed: Partial<Record<K, number>> = {};
  const used = new Set<number>();
  for (const f of fields) {
    const i = titles.findIndex((t, idx) => !used.has(idx) && t && f.guess.test(t));
    if (i >= 0) { guessed[f.key] = i; used.add(i); }
  }
  return guessed;
}

/** "1,250.50" / "Rs. 1250" / "PKR 1,250" / "1,250/-" / "977,50" / 1250.5 → paisa; anything else is returned as text so the server reports it. */
export function moneyCell(c: Cell): number | string | null {
  let t = cellText(c).replace(/^(rs\.?|pkr)\s*/i, '').replace(/\s*\/[-=]$/, '').trim();
  // "1912,5" / "977,50": a decimal comma (Excel in some regions); "1,250" is a thousands comma.
  t = /^\d+,\d{1,2}$/.test(t) ? t.replace(',', '.') : t.replace(/,/g, '');
  if (t === '') return null;
  return Number.isFinite(Number(t)) ? Math.round(Number(t) * 100) : t;
}
