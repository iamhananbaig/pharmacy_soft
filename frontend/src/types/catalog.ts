/** Generic, manufacturer or category. */
export interface Lookup { id: number; name: string; is_active: boolean; products_count?: number }
export interface Ref { id: number; name: string }

export interface ProductUnit {
  id: number;
  name: string;
  multiplier: number;
  is_purchase_unit: boolean;
  is_sale_unit: boolean;
  is_active: boolean;
  barcodes: { barcode: string; type: 'manufacturer' | 'gs1' | 'internal' }[];
  /** Main price list, paisa. */
  price: number | null;
}

export interface Product {
  id: number;
  code: string;
  name: string;
  strength: string | null;
  display_name: string;
  dosage_form: string | null;
  generic: Ref | null;
  manufacturer: Ref | null;
  category: Ref | null;
  allow_loose_sale: boolean;
  is_discountable: boolean;
  is_prescription: boolean;
  tax_rate: number;
  pct_code: string | null;
  notes: string | null;
  is_active: boolean;
  units: ProductUnit[];
}

export interface Supplier {
  id: number;
  name: string;
  contact_person: string | null;
  phone: string | null;
  email: string | null;
  address: string | null;
  ntn: string | null;
  strn?: string | null;
  /** AOP, sole proprietor or company — picks the withholding rate when rates differ by it. */
  entity_type?: 'aop' | 'sole_proprietor' | 'company' | null;
  /** Income tax active taxpayer (ATL) — the filer rate of income tax withheld applies. */
  income_tax_filer?: boolean;
  /** Sales tax active — the filer rate of sales tax withheld applies. */
  sales_tax_filer?: boolean;
  /** Withholding taxes not deducted from this supplier. */
  exempt_tax_ids?: number[];
  payment_terms_days: number;
  notes: string | null;
  is_active: boolean;
}

export interface PriceList {
  id: number;
  name: string;
  is_main: boolean;
  discount_percent: number | null;
  is_active: boolean;
  items_count: number;
  branches: { id: number; code: string; name: string }[];
}

export interface PriceListRow {
  product_unit_id: number;
  product_id: number;
  code: string;
  name: string;
  strength: string | null;
  unit_name: string;
  multiplier: number;
  price: number | null;
  main_price: number | null;
}

/** Mirror of Product::DOSAGE_FORMS in the API. */
export const DOSAGE_FORMS = [
  'tablet', 'capsule', 'syrup', 'suspension', 'drops', 'injection', 'infusion', 'cream',
  'ointment', 'gel', 'lotion', 'inhaler', 'spray', 'sachet', 'powder', 'suppository',
  'solution', 'device', 'other',
] as const;

export const capitalise = (s: string) => s.charAt(0).toUpperCase() + s.slice(1);

export interface StockRow {
  product_id: number;
  code: string;
  name: string;
  generic: string | null;
  manufacturer: string | null;
  units: { id: number; name: string; multiplier: number; is_purchase_unit: boolean }[];
  /** Base units in batches that haven't expired. */
  sellable: number;
  /** Of the sellable stock, base units in the back store (0 without one). */
  in_reserve: number;
  expired_qty: number;
  next_expiry: string | null;
  /** Paisa at cost; null without stock:view-cost. */
  value: number | null;
  min_stock: number;
  max_stock: number | null;
  rack: string | null;
  /** Base units the shelf should hold before the back store refills it (branches with a back store). */
  shelf_min: number | null;
  /** none = not carried here */
  status: 'ok' | 'low' | 'out' | 'none';
}

export interface BatchRow {
  id: number;
  product_id: number;
  batch_no: string;
  expiry_date: string | null;
  days_left: number | null;
  expired: boolean;
  qty_on_hand: number;
  /** Of it, in the back store. */
  reserve_qty: number;
  /** Paisa per base unit (may have decimals); null without stock:view-cost. */
  unit_cost: number | null;
  mrp: number | null;
  value: number | null;
}

export const STOCK_STATUS: Record<StockRow['status'], { label: string; variant: 'default' | 'secondary' | 'outline' | 'destructive' }> = {
  ok: { label: 'In stock', variant: 'secondary' },
  low: { label: 'Low', variant: 'outline' },
  out: { label: 'Out of stock', variant: 'destructive' },
  none: { label: 'Not stocked', variant: 'secondary' },
};
