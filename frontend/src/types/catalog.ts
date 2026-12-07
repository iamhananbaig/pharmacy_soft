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
