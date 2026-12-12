/** Sales, customers and the till (Phase 4). Money in paisa; `base_*` quantities are base units. */

export interface PosUnit { id: number; name: string; multiplier: number; is_sale_unit: boolean; price: number | null }
export interface PosProduct {
  product_id: number; code: string; name: string; generic: string | null; manufacturer: string | null;
  is_prescription: boolean; allow_loose_sale: boolean; is_discountable?: boolean; rack: string | null;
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
  /** Part of discount_amount that deals gave, and their names. */
  deal_discount: number; deals: string[];
  /** This line's share of the bill discount; own % + share as a % of what deals left. */
  bill_discount: number; effective_percent: number; discountable: boolean;
  /** Discount % over the branch limit: a manager must approve it. */
  needs_approval: boolean;
}
export interface Quote {
  lines: QuoteLine[]; subtotal: number; discount_total: number; tax_total: number; rounding: number; total: number;
  deals: { id: number; name: string; discount: number; auto_apply?: boolean }[];
  /** Deals this bill would get but doesn't: packages not picked yet, or automatic ones taken off. */
  available_deals?: { id: number; name: string; summary: string; auto_apply: boolean }[];
  /** "Add 1 more … — free", "Rs 300 more for …". */
  deal_hints: string[];
  needs_approval: boolean;
  /** null = no limit for this user. */
  discount_limit: number | null;
  /** Total of the discount on the whole bill. */
  bill_discount: number;
}

/** A deal found by the till search: picking it puts its lines on the bill and applies it. */
export interface PosDeal {
  id: number; name: string; summary: string; type: string; auto_apply: boolean;
  lines: { product: PosProduct; product_unit_id: number; quantity: number }[];
}

export interface HeldBill { id: number; label: string | null; item_count: number; total: number; held_by: string | null; created_at: string; payload: unknown }

export interface DiscountRequest {
  id: number; status: 'pending' | 'approved' | 'rejected' | 'used' | 'cancelled'; client_ref: string;
  requested_by: string | null; customer: string | null;
  lines: { name: string; unit: string; quantity: number; unit_price: number; discount_percent: number; bill_discount?: number; effective_percent?: number; discount_amount: number; total: number; over_limit: boolean }[];
  bill_discount: { type: 'percent' | 'amount'; value: number } | null;
  gross: number; discount: number; discount_percent: number; limit_percent: number; note: string | null;
  reviewed_by: string | null; review_note: string | null; reviewed_at: string | null;
  sale: { id: number; number: string } | null; created_at: string;
}

export interface SaleSummary {
  id: number; number: string; created_at: string; cashier: string | null;
  customer: { id: number; code: string; name: string } | null; patient_name: string | null;
  items: number; total: number; credit_amount: number; payment: string; voided_at: string | null; has_returns: boolean;
}
export interface SaleLine {
  id: number; product: { id: number; code: string; name: string }; unit: { id: number; name: string; multiplier: number }; base_unit?: string;
  quantity: number; base_qty: number; returned_qty: number; unit_price: number; price_source: string;
  discount_percent: number; discount_amount: number; deal_discount?: number; tax_amount: number; total: number; cost: number | null; above_mrp: boolean;
  batches: { batch_no: string; expiry_date: string | null; qty: number; returned_qty: number }[];
}
export interface Sale extends SaleSummary {
  contact: { id: number; name: string } | null; doctor_name: string | null; reference: string | null; notes: string | null;
  subtotal: number; discount_total: number; tax_total: number; rounding: number; amount_received: number | null; change: number;
  deals?: { id: number; name: string; discount: number }[];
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

export interface ReturnRequestRow {
  id: number; status: 'pending' | 'approved' | 'rejected' | 'cancelled'; reason: string; amount: number; refund_method: string; refund_label: string;
  items: { sale_item_id: number; base_qty: number; product: string | null; unit: string | null; quantity: number }[];
  sale: { id: number; number: string; total: number; cashier: string | null; created_at: string };
  return: { id: number; number: string; total: number } | null;
  requested_by: string; reviewed_by: string | null; review_note: string | null; created_at: string; reviewed_at: string | null;
}
export interface VoidRequestRow {
  id: number; status: 'pending' | 'approved' | 'rejected'; reason: string;
  sale: { id: number; number: string; total: number; cashier: string | null; created_at: string };
  requested_by: string; reviewed_by: string | null; review_note: string | null; created_at: string; reviewed_at: string | null;
}
