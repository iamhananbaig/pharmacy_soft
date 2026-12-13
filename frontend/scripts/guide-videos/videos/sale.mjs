/** Making a sale at the till, as the cashier. */
export default {
  id: 'sale',
  title: 'Making a sale',
  async run(g) {
    await g.signIn('cashier@pharmacy.local', '/pos');
    await g.hideMenu();
    await g.record('Making a sale');
    await g.caption('This is the till. Scan the barcode on the pack — or type the medicine name.');
    await g.type('input[placeholder^="Scan, or type"]', 'panadol', { after: 1200 });
    await g.caption('Each pack shows its price and the stock. Click the pack the customer wants — one strip here.', 4200);
    await g.click({ text: 'Strip', tag: 'ul button' }, { after: 1200 });
    await g.caption('The line is on the bill. Add the next item the same way…');
    await g.type('input[placeholder^="Scan, or type"]', 'brufen', { after: 1200 });
    await g.caption('…or press Enter to take the highlighted pack.', 2600);
    await g.press('Enter', 1200);
    await g.caption('Change the quantity or give a discount on a line if needed. The total is on the right.', 4200);
    await g.type('input.text-lg', '100', { after: 900 });
    await g.caption('Type the cash the customer hands you — the change to give back is shown.', 3800);
    await g.click({ text: 'Pay', tag: 'button' }, { after: 1500 });
    await g.caption('Pay (or Ctrl+S) saves the bill and prints the receipt. Hand over the change — done!', 4200);
    await g.caption('Need another copy? “Print again” reprints the last bill.', 3200);
  },
};
