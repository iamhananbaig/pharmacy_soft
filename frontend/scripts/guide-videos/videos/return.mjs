/** A customer brings items back: the cashier asks, a manager approves, then the refund. */
export default {
  id: 'return',
  title: 'Taking items back',
  async run(g) {
    const sale = await g.sell('cashier@pharmacy.local', [['Panadol', 'Strip', 3]]);

    await g.signIn('cashier@pharmacy.local', '/sales');
    await g.record('Taking items back');
    await g.caption('A customer brings back part of what they bought. Open Sales and find the bill — or scan the receipt.', 4400);
    await g.click({ text: sale.number, tag: 'td, button, div' }, { after: 1500 });
    await g.caption('The bill opens with every line. Press Return items.');
    await g.click({ text: 'Return items', tag: 'button' }, { after: 1200 });
    await g.caption('Type how many come back — part of a pack is fine. Here: 2 strips.', 3600);
    await g.type('[role=dialog] input[inputmode=numeric]', '2', { after: 900 });
    await g.type('[role=dialog] input[placeholder^="Reason"]', 'Doctor changed the medicine', { delay: 45 });
    await g.caption('Give the reason and press Ask for approval. Nothing is refunded yet.', 3600);
    await g.click({ text: 'Ask for approval', tag: 'button' }, { after: 1800 });
    await g.stop();

    await g.signIn('manager@pharmacy.local', '/voids?tab=returns');
    await g.record('Taking items back');
    await g.caption('The manager sees the request in Void & return requests → Returns — also listed on Home.', 4400);
    await g.point({ text: 'Approve return', tag: 'button' });
    await g.caption('Check the items, the reason and the refund, then approve — or reject it.', 3800);
    await g.click({ text: 'Approve return', tag: 'button' }, { after: 1200 });
    await g.caption('A note is optional. OK makes the return: the stock goes back on the shelf.', 3800);
    await g.click({ text: 'OK', tag: '[role=dialog] button' }, { after: 1800 });
    await g.stop();

    await g.signIn('cashier@pharmacy.local', '/voids?tab=returns');
    await g.record('Taking items back');
    await g.point({ text: 'Approved — give the customer', exact: false, tag: 'div' });
    await g.caption('The cashier sees it approved, with the cash to give back. Only now hand over the refund.', 4600);
  },
};
