/** Per-device till setup (printer, scanner, camera), kept in this browser: each tablet is set up once. */
export interface TillSetup {
  printer?: 'paired' | 'browser';
  printed?: boolean;
  scanner?: boolean;
  camera?: boolean;
  done_at?: string;
}

const KEY = 'till-setup';

export function getTillSetup(): TillSetup {
  try {
    return JSON.parse(localStorage.getItem(KEY) ?? '{}') as TillSetup;
  } catch {
    return {};
  }
}

export function saveTillSetup(patch: Partial<TillSetup>): TillSetup {
  const next = { ...getTillSetup(), ...patch };
  localStorage.setItem(KEY, JSON.stringify(next));
  return next;
}
