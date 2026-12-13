/** Counting a drawer at the end of a shift: notes, card slips, the closing slip. */
const NOTES = [5000, 1000, 500, 100, 50, 20, 10, 5, 2, 1];

export default {
  id: 'closing',
  title: 'Closing a shift',
  async run(g) {
    // Another cash bill, and a card bill so the card machine check has something to match.
    await g.sell('cashier@pharmacy.local', [['Nexum', 'Box', 1]]);
    const card = await g.sell('cashier@pharmacy.local', [['Risek', 'Box', 1]], [{ method: 'card', amount: 42000, reference: '4417' }]);
    const day = await g.api('manager@pharmacy.local', 'GET', '/cash-closing');
    const sana = day.cashiers.find((c) => c.name.startsWith('Sana'));
    // Count = expected cash + a Rs 2,000 float, in notes.
    let left = Math.round((sana.open.expected_cash + 200000) / 100);
    const counts = NOTES.map((n) => { const k = Math.floor(left / n); left -= k * n; return k; });

    await g.signIn('manager@pharmacy.local', '/cash-closing');
    await g.record('Closing a shift');
    await g.caption('At the end of a shift open Cash closing. Each cashier’s card shows what went through their drawer.', 4600);
    await g.point({ text: 'Cash expected', tag: 'span, div', exact: false });
    await g.caption('Cash expected = cash sales − cash refunds + cash received on accounts − cash paid out.', 4400);
    await g.click({ text: 'Count & close', tag: 'button' }, { after: 1200 });
    await g.caption('Count the drawer note by note: type how many of each. The app adds them up.', 4000);
    const inputs = '[role=dialog] .grid input[type=number]';
    for (const [i, k] of counts.entries()) {
      if (k > 0) await g.type({ css: inputs, nth: i }, String(k), { after: 300 });
    }
    await g.type('[role=dialog] input[step="0.01"]', '2000', { after: 900 });
    await g.caption('Add the opening float you started with. Over / short shows straight away.', 3800);
    await g.caption(`Card machine: count the slips and print its settlement report. The till took ${card ? 1 : 0} card payment.`, 4400);
    await g.type({ css: '[role=dialog] input[inputmode=numeric]', nth: NOTES.length }, '1', { after: 400 });
    await g.type({ css: '[role=dialog] input[step="0.01"]', nth: 1 }, '420', { after: 900 });
    await g.caption('The settlement total matches — no card difference.', 2800);
    await g.click({ text: 'Close drawer', tag: 'button' }, { after: 2200 });
    await g.caption('Closed. The slip prints for the cashier to sign. Selling again later? The next shift closes the same way.', 5000);
  },
};
