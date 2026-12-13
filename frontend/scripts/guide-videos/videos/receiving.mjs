/** A supplier delivery: a goods-received note (GRN), line by line, then posted into stock. */
export default {
  id: 'receiving',
  title: 'Receiving goods',
  async run(g) {
    await g.signIn('manager@pharmacy.local', '/grns');
    await g.record('Receiving goods');
    await g.caption('A delivery arrives with the supplier’s invoice. Open Goods received and press Receive goods.', 4400);
    await g.click({ text: 'Receive goods', tag: 'button' }, { after: 1200 });
    await g.caption('Choose the supplier (or the purchase order, if you made one) and type the invoice number.', 4200);
    await g.choose('[role=dialog] select', 'Muller');
    await g.type({ css: '[role=dialog] input:not([type=date])', nth: 0 }, 'MP-55821', { after: 600 });
    await g.click({ text: 'Start', tag: 'button' }, { after: 2000 });
    await g.caption('Scan each pack, or type the name and press Enter.', 3000);
    await g.type('input[placeholder^="Scan each pack"]', 'augmentin', { after: 400 });
    await g.press('Enter', 2000);
    await g.caption('Fill in the batch, expiry, quantity and price from the invoice. Bonus packs go in Bonus.', 4400);
    const row = 'tbody tr:first-child input';
    // Inputs in a line: shelf location, batch, expiry, qty, bonus, rate, discount, MRP.
    await g.type({ css: row, nth: 1 }, 'AUG-7781', { after: 300 });
    await g.type({ css: row, nth: 2 }, '09/28', { after: 300 });
    await g.type({ css: row, nth: 3 }, '12', { after: 300 });
    await g.type({ css: row, nth: 4 }, '1', { after: 300 });
    await g.type({ css: row, nth: 5 }, '560', { after: 300 });
    await g.press('Tab', 1500);
    await g.caption('The total and what you owe the supplier update as you go. Check them against the invoice.', 4200);
    await g.click({ text: 'Post to stock', tag: 'button' }, { after: 1200 });
    await g.click({ text: 'OK', tag: '[role=dialog] button' }, { after: 2200 });
    await g.caption('Posted: the stock is in, and the supplier’s balance goes up. Print batch stickers if you use them.', 4600);
  },
};
