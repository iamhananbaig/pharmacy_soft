/** Dashboard and reports (Phase 5). Money in paisa; qty in base units. `cost`, `profit`, `margin` are null without stock:view-cost. */

export interface SalesFigures {
  bills: number; qty: number; gross: number; discount: number; returns: number; net: number;
  cost: number | null; profit: number | null; margin: number | null;
}
export interface SalesSummary extends SalesFigures { rounding: number; voided_bills: number; voided_amount: number }
export interface SalesRow extends SalesFigures { key: string | number | null; label: string; code: string | null }
export interface PaymentRow { method: string; label: string; bills: number; amount: number; refunds: number; net: number }

export interface Dashboard {
  scope: 'branch' | 'all';
  today: SalesSummary; yesterday: SalesSummary; month: SalesSummary; last_month_to_date: SalesSummary;
  daily: SalesRow[];
  top_products: SalesRow[];
  payments_today: PaymentRow[];
  receipts_today?: { method: string; label: string; amount: number }[];
  branches: { id: number; code: string; name: string; today: number; month: SalesSummary }[];
  receivables: { customers: number; balance: number; overdue: number } | null;
  payables: number | null;
  stock: { value: number; expired: number; written_off_month: number } | null;
  pending_voids: number;
}

export interface ValuationRow {
  key: string | number; code: string | null; label: string; products: number;
  sellable: number | null; expired: number | null; cost_value: number; expired_value: number; mrp_value: number; retail_value: number | null;
}
export interface SlowRow {
  product_id: number; code: string; name: string; units: { name: string; multiplier: number }[];
  on_hand: number; value: number | null; sold: number; last_sold: string | null; next_expiry: string | null;
  days_in_stock: number; cover_days: number | null; status: 'dead' | 'slow' | 'moving' | 'new';
}
export interface PurchaseRow { key: number; label: string; code: string | null; grns: number; lines: number; qty: number; bonus_qty: number; amount: number; bonus_value: number }
export interface PriceCompareRow {
  product_unit_id: number; code: string; name: string; unit: string; multiplier: number;
  prices: Record<string, number | null>; cost: number | null; margin: number | null;
}
