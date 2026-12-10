/** GET /sales/{id}/receipt — everything a printed receipt needs (money in paisa). */
export interface ReceiptSettings {
  header_lines: string;
  footer_text: string;
  paper_width: '58' | '80';
  /** 80mm only: 'large' = Font A, 'compact' = Font B. */
  text_size: 'large' | 'compact';
  /** 80mm only: printable width in mm (8 dots/mm). */
  print_width_mm: number;
  tear_feed_lines: number;
  show_batch: boolean;
  /** Print as soon as a sale is saved. */
  auto_print: boolean;
}

export interface ReceiptData {
  pharmacy_name: string;
  branch: { name: string; address: string | null; phone: string | null; licence_no: string | null };
  number: string;
  date: string;
  time: string;
  cashier: string;
  customer: string | null;
  patient_name: string | null;
  doctor_name: string | null;
  items: { name: string; quantity: number; unit: string; rate: number; discount_percent: number; amount: number; batch: string | null }[];
  subtotal: number;
  discount_total: number;
  /** Deals included in discount_total. */
  deals?: { name: string; discount: number }[];
  /** Discount on the whole bill (inside discount_total). */
  bill_discount?: { label: string; amount: number } | null;
  tax_total: number;
  rounding: number;
  total: number;
  payments: { label: string; amount: number; reference: string | null }[];
  amount_received: number | null;
  change: number;
  voided: boolean;
  fiscal_invoice_no: string | null;
  settings: ReceiptSettings;
}
