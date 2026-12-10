/** Sales, customers and the till (Phase 4). Money in paisa; `base_*` quantities are base units. */

export interface PosUnit { id: number; name: string; multiplier: number; is_sale_unit: boolean; price: number | null }
export interface PosProduct {
  product_id: number; code: string; name: string; generic: string | null; manufacturer: string | null;
  is_prescription: boolean; allow_loose_sale: boolean; rack: string | null;
  sellable: number; in_reserve?: number; next_expiry: string | null; cost: number | null; units: PosUnit[];
}
export interface PosLookup extends PosProduct {
  product_unit_id: number | null;
  gs1: { batch_no: string | null; expiry_date: string | null } | null;
  batch: { id: number; batch_no: string; expiry_date: string | null; qty_on_hand: number; expired: boolean } | null;
  /** One of our batch stickers was scanned; `problem` when the till can't sell from that batch. */
  sticker: { batch_id: number; batch_no: string; expiry_date: string | null; problem: 'other_branch' | 'none_left' | null } | null;
}

export interface QuoteLine {
  product_unit_id: number; product_id: number; name: string; unit: string; multiplier: number; quantity: number; batch_id: number | null;
  unit_price: number; price_source: string; discount_percent: number; discount_amount: number; tax_amount: number; total: number;
  available: number; batch: { id: number; batch_no: string; expiry_date: string | null } | null; warnings: string[];
}
export interface Quote { lines: QuoteLine[]; subtotal: number; discount_total: number; tax_total: number; rounding: number; total: number }

export interface SaleSummary {
  id: number; number: string; created_at: string; cashier: string | null;
  customer: { id: number; code: string; name: string } | null; patient_name: string | null;
  items: number; total: number; credit_amount: number; payment: string; voided_at: string | null; has_returns: boolean;
}
export interface SaleLine {
  id: number; product: { id: number; code: string; name: string }; unit: { id: number; name: string; multiplier: number }; base_unit?: string;
  quantity: number; base_qty: number; returned_qty: number; unit_price: number; price_source: string;
  discount_percent: number; discount_amount: number; tax_amount: number; total: number; cost: number | null; above_mrp: boolean;
  batches: { batch_no: string; expiry_date: string | null; qty: number; returned_qty: number }[];
}
export interface Sale extends SaleSummary {
  contact: { id: number; name: string } | null; doctor_name: string | null; reference: string | null; notes: string | null;
  subtotal: number; discount_total: number; tax_total: number; rounding: number; amount_received: number | null; change: number;
  payments: { method: string; label: string; amount: number; reference: string | null }[];
  fiscal_status: string; fiscal_invoice_no: string | null;
  lines: SaleLine[];
  returns: { id: number; number: string; total: number; refund_method: string; reason: string | null; user: string; created_at: string }[];
  void_request: { id: number; reason: string; requested_by: string; created_at: string } | null;
  voided_by: string | null;
  replayed?: boolean;
}

export interface Customer {
  id: number; code: string; type: 'credit' | 'corporate'; name: string; phone: string | null; cnic: string | null; ntn: string | null;
  address: string | null; credit_limit: number | null; payment_terms_days: number; price_list_id: number | null;
  is_on_hold: boolean; notes: string | null; is_active: boolean;
  balance?: number; overdue?: number;
}
export interface Ageing { balance: number; current: number; d31_60: number; d61_90: number; d90_plus: number; overdue: number }
export interface CustomerDetail extends Customer {
  price_list: { id: number; name: string; discount_percent: number | null } | null;
  contacts: { id: number; name: string; employee_no: string | null; phone: string | null; monthly_limit: number | null; is_active: boolean }[];
  ageing: Ageing;
}

export const METHOD_LABELS: Record<string, string> = {
  cash: 'Cash', card: 'Card', jazzcash: 'JazzCash', easypaisa: 'Easypaisa', bank_transfer: 'Bank transfer', cheque: 'Cheque', credit: 'On account',
};

export interface VoidRequestRow {
  id: number; status: 'pending' | 'approved' | 'rejected'; reason: string;
  sale: { id: number; number: string; total: number; cashier: string | null; created_at: string };
  requested_by: string; reviewed_by: string | null; review_note: string | null; created_at: string; reviewed_at: string | null;
}
