/** The day at a glance before going home. */
export default {
  id: 'dayend',
  title: 'Day end',
  async run(g) {
    await g.signIn('manager@pharmacy.local', '/day-end');
    await g.record('Day end');
    await g.caption('Before closing the shop, open Day end: the whole day on one page.', 3600);
    await g.point({ text: 'Still to do', exact: false, tag: 'h2, h3, div, span' }).catch(() => {});
    await g.caption('If anything is still open — a drawer not counted, a void waiting, goods not posted — it is listed at the top.', 4400);
    await g.point({ text: 'Takings', tag: 'h2, h3, div, span' }).catch(() => {});
    await g.caption('Sales, returns, and what was taken by cash, card and wallet.', 3400);
    await g.point({ text: 'Drawers', tag: 'h2, h3, div, span' }).catch(() => {});
    await g.caption('Each drawer: cash expected, counted, and any difference.', 3400);
    await g.caption('Print it or download it for the owner — that’s the day done.', 3200);
  },
};
