export type AccountType = 'asset' | 'liability' | 'equity' | 'income' | 'expense';
export type AccountKind = 'general' | 'cash' | 'bank' | 'wallet';

export interface Account {
  id: number;
  code: string;
  name: string;
  type: AccountType;
  parent_id: number | null;
  is_group: boolean;
  system_key: string | null;
  kind: AccountKind;
  branch: { id: number; name: string; code: string } | null;
  bank_name: string | null;
  account_number: string | null;
  description: string | null;
  is_active: boolean;
  /** With balances (GET /accounts): totals in paisa, balance on the account's normal side. */
  debit?: number;
  credit?: number;
  balance?: number;
}

export interface JournalLineRow {
  id: number;
  account: { id: number; code: string; name: string };
  branch_id: number;
  debit: number;
  credit: number;
  memo: string | null;
}

export interface JournalEntry {
  id: number;
  number: string;
  entry_date: string;
  type: string;
  type_label: string;
  is_manual: boolean;
  branch?: { id: number; code: string; name: string };
  memo: string;
  payee: string | null;
  reference: string | null;
  source_type: string | null;
  source_id: number | null;
  total: number;
  reversal_of?: { id: number; number: string } | null;
  reversed_by?: { id: number; number: string } | null;
  drawer_user?: { id: number; name: string } | null;
  created_by?: string | null;
  created_at: string;
  lines?: JournalLineRow[];
}

export interface AccountsSettings {
  start_date: string;
  locked_through: string;
  method_accounts: Record<string, number>;
  method_fees: Record<string, number>;
  methods: { method: string; label: string }[];
  has_entries: boolean;
}

export const TYPE_LABEL: Record<AccountType, string> = {
  asset: 'Assets', liability: 'Liabilities', equity: 'Equity', income: 'Income', expense: 'Expenses',
};

/** Entries the accountant makes by hand, as offered on the Vouchers page. */
export type ManualType = 'expense' | 'transfer' | 'capital' | 'drawings' | 'journal' | 'opening';

export const MANUAL_LABEL: Record<ManualType, string> = {
  expense: 'Expense', transfer: 'Transfer', capital: 'Owner capital', drawings: 'Owner drawings', journal: 'Journal voucher', opening: 'Opening entry',
};

export const isMoney = (a: Account) => a.kind === 'cash' || a.kind === 'bank' || a.kind === 'wallet';

/** Accounts that can take entries (not groups), active. */
export const postable = (a: Account) => !a.is_group && a.is_active;

/** First day of the financial year (July–June) for a date. */
export function yearStart(d = new Date()): string {
  const y = d.getMonth() >= 6 ? d.getFullYear() : d.getFullYear() - 1;
  return `${y}-07-01`;
}

export const todayISO = () => new Date().toLocaleDateString('en-CA');
