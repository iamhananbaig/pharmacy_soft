import { format } from 'date-fns';
import type { ReceiptData, ReceiptSettings } from '@/types/receipt';

const yymm = () => format(new Date(), 'yyMM');

/** A made-up bill for previews and test prints (Till & receipt settings, till setup). */
export const sampleReceipt = (s: ReceiptSettings, name: string, prefix = 'IW'): ReceiptData => ({
  pharmacy_name: name || 'Pharmacy', branch: { name: 'Main Branch', address: 'Shop 4, Main Boulevard', phone: '042-1234567', licence_no: 'DSL-0001' },
  number: `${prefix || 'IW'}-BR1-${yymm()}-42`, date: format(new Date(), 'dd-MMM-yyyy'), time: '10:15 AM', cashier: 'Ali', customer: null, patient_name: 'Ayesha', doctor_name: null,
  items: [
    { name: 'Panadol 500mg', quantity: 2, unit: 'Strip', rate: 3300, discount_percent: 0, amount: 6600, batch: 'A12 exp 06/27' },
    { name: 'Augmentin 625mg', quantity: 1, unit: 'Box', rate: 64500, discount_percent: 5, amount: 61275, batch: 'K88 exp 01/28' },
  ],
  subtotal: 71100, discount_total: 3225, tax_total: 0, rounding: 25, total: 67900,
  payments: [{ label: 'Cash', amount: 67900, reference: null }], amount_received: 70000, change: 2100, voided: false, fiscal_invoice_no: null, settings: s,
});
