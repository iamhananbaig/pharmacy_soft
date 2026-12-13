/** Supplier invoices, advances, tax withheld (SupplierPayablesController). Money in paisa. */

export interface SupplierInvoice {
  id: number; invoice_no: string; invoice_date: string;
  supplier: { id: number; name: string };
  grn: { id: number; number: string; date: string | null };
  amount: number; advance_tax: number; grn_total: number; difference: number; difference_reason: string | null;
  sales_tax: number; paid: number; due: number; notes: string | null;
  voided_at: string | null; void_reason: string | null;
}

export interface UninvoicedGrn { id: number; number: string; supplier: { id: number; name: string }; total: number; advance_tax_on_grn: number; date: string | null; old_invoice_no: string | null }

export interface Payables {
  balance: number;
  invoices: { id: number; invoice_no: string; invoice_date: string; amount: number; sales_tax: number; paid: number; due: number; grn: { id: number; number: string; purchase_order_id: number | null } }[];
  advances: { id: number; number: string; advance_date: string; amount: number; left: number; purchase_order: { id: number; number: string } | null }[];
  not_invoiced: { id: number; number: string; total: number; date: string | null; purchase_order_id: number | null }[];
  /** Owed but on no open invoice: GRNs not invoiced yet, earlier balances, returns, adjustments. */
  other: number;
  supplier: { id: number; name: string; ntn: string | null; strn: string | null; entity_type: EntityType | null; income_tax_filer: boolean; sales_tax_filer: boolean; exempt_tax_ids: number[] };
}

export interface SupplierAdvance {
  id: number; number: string; advance_date: string; supplier: { id: number; name: string };
  purchase_order: { id: number; number: string } | null;
  amount: number; paid: number; tax_withheld: number; used: number; left: number;
  method: string; reference: string | null; voided_at: string | null; void_reason: string | null;
}

export interface TaxPreview { withholding_tax_id: number; name: string; kind: 'income' | 'sales'; filer: boolean; section: string | null; tax_code: string | null; description: string | null; rate: number; base: number; amount: number }
export interface TaxOverride { withholding_tax_id: number; amount: number; reason: string }

export interface WithholdingTax {
  id: number; name: string; kind: 'income' | 'sales'; is_active: boolean;
  account: { id: number; label: string };
  rates: { id: number; effective_from: string; section: string | null; tax_code: string | null; description: string | null; entities: EntityType[]; filer_rate: number; non_filer_rate: number }[];
}

export interface Deduction {
  id: number; date: string; branch: string | null;
  supplier: { id: number; name: string; ntn: string | null; strn: string | null; entity_type: EntityType | null };
  tax: { id: number; name: string; kind: string }; filer: boolean; rate: number; section: string | null; tax_code: string | null; base: number; amount: number; reason: string | null;
  source: { type: string; id: number; number: string | null };
  deposit: { id: number; number: string; cpr_no: string; date: string } | null;
}

export interface Deposit { id: number; number: string; tax: string; deposit_date: string; cpr_no: string; amount: number; account: string | null; count: number; voided_at: string | null; void_reason: string | null }

export const TAX_KIND: Record<string, string> = { income: 'Income tax', sales: 'Sales tax' };

/** Kinds of taxpayer a supplier can be (rates can differ by them). */
export type EntityType = 'aop' | 'sole_proprietor' | 'company';
export const ENTITY_LABEL: Record<EntityType, string> = { aop: 'AOP', sole_proprietor: 'Sole proprietor', company: 'Company' };

/** Advance income tax (236H) on supplier invoices, party-wise (GET /withholding/advance-tax). */
export interface AdvanceTaxReport {
  rows: { date: string; branch: string | null; supplier: { id: number; name: string; ntn: string | null; strn: string | null }; invoice_no: string | null; grn: { id: number; number: string }; amount: number; advance_tax: number; source: 'invoice' | 'grn' }[];
  suppliers: { id: number; name: string; ntn: string | null; strn: string | null; count: number; advance_tax: number }[];
  total: number;
}
