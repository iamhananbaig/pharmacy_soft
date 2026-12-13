/** Purchasing (Phase 3). Money in paisa; quantities in the line's unit unless named `_base`. */

export interface UnitRef { id: number; name: string; multiplier: number }
export interface LineProduct { id: number; code: string; name: string; units: UnitRef[] }

export type PoStatus = 'draft' | 'sent' | 'partial' | 'received' | 'closed' | 'cancelled';
export const PO_STATUS: Record<PoStatus, { label: string; variant: 'default' | 'secondary' | 'outline' | 'destructive' }> = {
  draft: { label: 'Draft', variant: 'outline' },
  sent: { label: 'Sent', variant: 'default' },
  partial: { label: 'Part received', variant: 'default' },
  received: { label: 'Received', variant: 'secondary' },
  closed: { label: 'Closed', variant: 'secondary' },
  cancelled: { label: 'Cancelled', variant: 'secondary' },
};

export interface PurchaseOrderSummary {
  id: number; number: string; status: PoStatus;
  supplier: { id: number; name: string };
  expected_date: string | null; items: number; total: number; received_lines: number;
  created_by: string | null; created_at: string; sent_at: string | null;
}
export interface PurchaseOrderLine {
  id: number; product: LineProduct; unit: UnitRef;
  quantity: number; bonus_qty: number; unit_cost: number | null;
  received_base: number; outstanding_base: number;
}
export interface PurchaseOrder extends Omit<PurchaseOrderSummary, 'supplier'> {
  notes: string | null;
  supplier: { id: number; name: string; phone: string | null; address: string | null };
  lines: PurchaseOrderLine[];
  grns: { id: number; number: string; status: GrnStatus; total: number; created_at: string }[];
}

export type GrnStatus = 'draft' | 'posted' | 'reversed';
export const GRN_STATUS_VARIANT = { draft: 'outline', posted: 'default', reversed: 'secondary' } as const;

export interface GrnSummary {
  id: number; number: string; status: GrnStatus;
  /** stock = medicines into stock; asset = fixed assets into the register. */
  kind?: 'stock' | 'asset';
  /** GRN numbers don't carry the branch: it is shown as a tag beside them. */
  branch: { id: number; code: string; name: string } | null;
  supplier: { id: number; name: string };
  purchase_order: { id: number; number: string } | null;
  /** Typed on the GRN before invoices were posted separately (kept for reference). */
  supplier_invoice_no: string | null; invoice_date: string | null;
  /** The supplier's invoice the accountant posted against it. */
  invoice?: { id: number; invoice_no: string; invoice_date: string; amount: number } | null;
  /** Posted, no invoice posted against it yet. */
  invoice_pending?: boolean;
  items: number; total: number;
  created_by: string | null; created_at: string; posted_at: string | null; reversed_at: string | null;
}
export interface GrnLine {
  id: number; product: LineProduct; unit: UnitRef; purchase_order_item_id: number | null;
  batch_no: string; expiry_date: string | null;
  quantity: number; bonus_qty: number; unit_cost: number | null; discount_percent: number; mrp: number | null;
  amount: number; base_cost: number | null; batch_id: number | null; rack: string | null;
  /** Selling price of this pack here vs the new MRP and cost. */
  selling: GrnSelling | null;
  errors: string[]; warnings: string[];
}
export interface GrnSelling {
  price: number | null; price_list_id: number | null; source: 'branch' | 'main' | null; derived: boolean;
  set_on_list_id: number; mrp: number | null; cost: number | null;
  status: 'mrp_differs' | 'below_cost' | 'no_price' | null;
}
export interface Grn extends GrnSummary {
  notes: string | null; posted_by: string | null; to_shelf: boolean;
  subtotal: number; discount: number; other_charges: number; base_qty: number;
  errors: string[]; warnings: string[];
  lines: GrnLine[];
  /** Lines of a fixed-asset GRN (`kind` = asset). */
  asset_items?: { id: number; description: string; category: { id: number; name: string }; quantity: number; unit_cost: number; serial_no: string | null; location: string | null; amount: number }[];
}

export interface Suggestion {
  product_id: number; code: string; name: string;
  units: (UnitRef & { is_purchase_unit: boolean })[];
  sellable: number; on_order: number; min_stock: number; max_stock: number | null; need: number;
  /** min_level = at or below its minimum; selling = no level set, but stock runs out within two weeks. */
  reason?: 'min_level' | 'selling'; sold_30d?: number | null;
  product_unit_id: number; quantity: number;
  supplier: { id: number; name: string } | null;
  unit_cost: number | null;
}

export const RETURN_REASONS = {
  expired: 'Expired', 'near-expiry': 'Near expiry', damaged: 'Damaged', 'wrong-item': 'Wrong item', excess: 'Excess / not ordered', other: 'Other',
} as const;
export type ReturnReason = keyof typeof RETURN_REASONS;

export interface PurchaseReturnSummary {
  id: number; number: string; supplier: { id: number; name: string }; reason: ReturnReason;
  notes: string | null; items: number; total: number; created_by: string | null; created_at: string;
}
export interface PurchaseReturn extends PurchaseReturnSummary {
  lines: {
    id: number; product: { id: number; code: string; name: string };
    batch: { id: number; batch_no: string; expiry_date: string | null };
    unit: UnitRef; quantity: number; unit_price: number; amount: number;
  }[];
}

export interface SupplierBalance {
  id: number; name: string; phone: string | null; is_active: boolean; payment_terms_days: number;
  balance: number; overdue: number; last_grn_at: string | null; last_payment_at: string | null;
}

export type LedgerType = 'opening' | 'grn' | 'grn-reversal' | 'payment' | 'payment-void' | 'return' | 'adjustment' | 'invoice-difference' | 'invoice-difference-void' | 'invoice-advance-tax' | 'invoice-advance-tax-void';
export const LEDGER_TYPE: Record<LedgerType, string> = {
  opening: 'Opening balance', grn: 'Goods received', 'grn-reversal': 'GRN reversed', payment: 'Payment',
  'payment-void': 'Payment voided', return: 'Return', adjustment: 'Adjustment',
  'invoice-difference': 'Invoice difference', 'invoice-difference-void': 'Invoice difference voided',
  'invoice-advance-tax': 'Advance tax on invoice', 'invoice-advance-tax-void': 'Advance tax on invoice voided',
};
export interface LedgerEntry {
  id: number; entry_date: string; type: LedgerType; amount: number; balance_after: number;
  description: string; reference_type: string | null; reference_id: number | null; voided: boolean;
  created_by: string | null; created_at: string;
}

export const PAYMENT_METHODS = { cash: 'Cash', cheque: 'Cheque', bank: 'Bank transfer', other: 'Other' } as const;
