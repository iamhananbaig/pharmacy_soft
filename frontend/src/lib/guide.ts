/**
 * The staff user guide (Insights → User guide). Plain, task-by-task instructions with a
 * screenshot of each screen (`public/guide/*.webp`); sections follow the work: products →
 * purchase orders → receiving → selling → closing the day → accounts. Each section says who
 * it is for (`permission`: any of them; empty = everyone). Keep the wording in step with the
 * screens' own labels when they change, and retake a screenshot when its screen changes.
 */
export type GuideBlock =
  | { p: string }
  | { steps: string[] }
  | { list: string[] }
  | { tip: string }
  | { warn: string }
  | { img: string; caption: string }
  | { video: string; caption: string }
  | { keys: [string, string][] };

export interface GuideTopic { title: string; blocks: GuideBlock[] }

export interface GuideSection {
  id: string;
  title: string;
  /** One line under the title: what the section is for. */
  summary: string;
  /** Who it is for, in a few words. */
  audience: string;
  /** Shown to users with ANY of these; empty = everyone. */
  permission: string[];
  topics: GuideTopic[];
}

/**
 * A short video of the job being done (`public/guide/videos/`, recorded from the real app by
 * frontend/scripts/guide-videos — record again when its screens change).
 */
const clip = (name: string, caption: string): GuideBlock => ({ video: `/guide/videos/${name}.mp4`, caption });

/** The videos, in the order to watch them: shown together at the top of the guide. */
export const GUIDE_VIDEOS: { video: string; title: string; caption: string }[] = [
  { video: '/guide/videos/sale.mp4', title: 'Making a sale', caption: 'Scan or search, choose the pack, take the cash, pay.' },
  { video: '/guide/videos/return.mp4', title: 'Taking items back', caption: 'The cashier asks, a manager approves, then the refund.' },
  { video: '/guide/videos/closing.mp4', title: 'Closing a shift', caption: 'Count the drawer note by note and check the card machine.' },
  { video: '/guide/videos/receiving.mp4', title: 'Receiving goods', caption: 'Enter the supplier’s delivery and post it into stock.' },
  { video: '/guide/videos/dayend.mp4', title: 'Day end', caption: 'The whole day on one page before closing the shop.' },
];

/** A screenshot from `public/guide/`. */
const shot = (name: string, caption: string): GuideBlock => ({ img: `/guide/${name}.webp`, caption });

export const GUIDE: GuideSection[] = [
  {
    id: 'start',
    title: 'Getting started',
    summary: 'Sign in, pick your branch and find your way around.',
    audience: 'Everyone',
    permission: [],
    topics: [
      {
        title: 'How the work flows',
        blocks: [
          { p: 'Most days follow the same path. Each step has its own section below:' },
          { steps: [
            'Products — set up what you sell: packs, barcodes and prices.',
            'Purchase orders — order from suppliers what is running low.',
            'Receiving goods (GRN) — check the delivery in; the stock goes up.',
            'Selling — bill customers at the till; the stock goes down.',
            'Closing the day — count each drawer and check the day.',
            'Accounts — the books keep themselves up to date; the accountant adds expenses.',
          ] },
        ],
      },
      {
        title: 'Sign in and out',
        blocks: [
          shot('sign-in', 'The sign-in screen'),
          { steps: [
            'Open the pharmacy web address in Chrome (on a phone, open the Pharmacy POS app).',
            'Type your email and password and press Sign in. The eye button shows the password as you type; the moon / sun button at the top switches dark mode.',
            'When you leave the counter, sign out: click your name at the bottom of the menu → Sign out.',
          ] },
          { warn: 'Never use someone else’s account. Every bill, return and change is saved under the name that made it.' },
          { tip: 'Forgot your password? Ask the manager or admin to reset it in Admin → Staff.' },
        ],
      },
      {
        title: 'Home, the menu and your branch',
        blocks: [
          shot('home', 'Home: today’s figures, what needs attention, and the menu on the left'),
          { list: [
            'Home shows today and this month at a glance, plus a Needs attention list — drawers not counted, waiting void and discount requests, goods received not posted, expired and expiring stock, items to reorder — showing only what you can act on. Tap a line to go there.',
            'The menu on the left shows only the screens your role can use. Click a heading (Sell, Stock…) to open or close it.',
            'Top right, “Working in …” is your branch. Sales, stock and receiving all go to that branch — check it before you start.',
            'On a phone, the bar at the bottom has the everyday screens: Home, POS, Price check, Stock.',
          ] },
        ],
      },
    ],
  },
  {
    id: 'products',
    title: 'Products and prices',
    summary: 'Add medicines with their packs, barcodes and selling prices; set up deals.',
    audience: 'Managers, pharmacists',
    permission: ['products:view', 'products:edit', 'prices:edit', 'deals:manage'],
    topics: [
      {
        title: 'Find a product',
        blocks: [
          shot('products', 'Products: every product with its packs and selling prices'),
          { p: 'Open Catalogue → Products. Search by name, generic, code or scan a barcode. Click the pencil to change a product.' },
        ],
      },
      {
        title: 'Add a product',
        blocks: [
          shot('product-add', 'Add product: what it is, its packs and prices'),
          { steps: [
            'Products → Add product.',
            'Product: type the brand name, strength and dosage form. Pick the generic (salt), manufacturer and category — type a new one to add it.',
            'Packs & prices: press a Start from button (Tablets, Bottle…) to fill the usual packs, then fix the numbers — e.g. a Strip contains 10 Tablets, a Box contains 100.',
            'Scan or type each pack’s barcode and its selling price. Leave a smaller pack’s price empty: it is worked out from the bigger one.',
            'Press Buy in on the pack you order from suppliers (usually the Box).',
            'At the till: tick Prescription only (Rx) if needed; untick Can be discounted for items that must never get a discount.',
            'Save.',
          ] },
          { tip: 'Many products at once? Import product list loads an Excel / CSV file — download the sample file there to see the columns.' },
        ],
      },
      {
        title: 'Change prices',
        blocks: [
          { steps: [
            'Open Catalogue → Price lists and pick the list (Main list for normal customers).',
            'Type the new price on one pack, usually the Box; the other packs follow it (shown greyed).',
            'Save changes.',
          ] },
        ],
      },
      {
        title: 'Deals (buy X get Y, % off, bundles)',
        blocks: [
          shot('deals', 'Deals: offers the till applies by itself'),
          { steps: [
            'Catalogue → Deals → New deal and choose the kind: Buy X get Y free, % or Rs off, Bundle price, or Bill offer.',
            'Give it the name customers will see on the bill, then the products, dates and branches.',
            'Apply by itself on: the till gives it whenever a bill qualifies. Off: it is a package the cashier adds by searching its name.',
            'Switch a deal off when it ends.',
          ] },
        ],
      },
      {
        title: 'Labels and stickers',
        blocks: [
          { p: 'Catalogue → Labels prints barcode labels for products without a printed barcode. After receiving goods, print batch stickers from the GRN.' },
        ],
      },
    ],
  },
  {
    id: 'po',
    title: 'Purchase orders (PO)',
    summary: 'See what is running low and order it from suppliers.',
    audience: 'Managers, store keepers',
    permission: ['purchases:view', 'purchases:order'],
    topics: [
      {
        title: 'See what to order — the Short list',
        blocks: [
          shot('short-list', 'Short list: what is low, how fast it sells, and how much to order'),
          { steps: [
            'Open Purchasing → Short list. It lists products below their minimum, or selling faster than the stock will last, with a suggested quantity.',
            'Change a quantity if you want, and check the supplier.',
            'Tick what to order and press Create draft orders — one order per supplier.',
          ] },
          { tip: 'The minimum for each product is set in Stock → Stock levels.' },
        ],
      },
      {
        title: 'Send an order',
        blocks: [
          shot('purchase-orders', 'Purchase orders: drafts, sent and part-received orders'),
          shot('purchase-order', 'One order: its items, and what has been received so far'),
          { steps: [
            'Open Purchasing → Purchase orders (or New order to start one by hand).',
            'Open a draft, check the items and quantities.',
            'Send it: Copy for WhatsApp, or Print.',
            'When the goods arrive, receive them against this order (next section). The order shows what has come and what is still due.',
          ] },
        ],
      },
    ],
  },
  {
    id: 'grn',
    title: 'Receiving goods (GRN)',
    summary: 'Check a delivery in: batches, expiry, quantities and rates. Stock goes up.',
    audience: 'Store keepers, pharmacists',
    permission: ['purchases:receive', 'purchases:view'],
    topics: [
      {
        title: 'Enter a delivery',
        blocks: [
          clip('receiving', 'Video: receiving goods'),
          shot('goods-received', 'Goods received: every delivery, its invoice and status'),
          shot('grn', 'A GRN: each line’s batch, expiry, quantity, free quantity, rate and MRP'),
          { steps: [
            'Purchasing → Goods received → Receive goods.',
            'Choose the purchase order (its items come in by themselves) or just the supplier. Start.',
            'Type the supplier’s invoice number and date. No invoice yet? Leave it empty and add it later.',
            'Scan each pack. Check every line: batch number, expiry (e.g. 06/27), quantity, free (bonus) quantity, rate and MRP.',
            'Fix anything in red. Read the amber warnings (short expiry, rate changed, more than ordered).',
            'Post to stock.',
            'Print batch stickers and put one on every pack.',
          ] },
          { tip: '“Selling prices to check” lists items whose new MRP differs from your selling price. Press “Sell at Rs …” to update it.' },
          { tip: 'Two batches of one product in the same delivery? Press the batches icon on the line to split it.' },
          { p: 'A product not in the system yet: scanning it offers Add as new product right there.' },
        ],
      },
      {
        title: 'The invoice came later',
        blocks: [
          { p: 'Posted receipts without an invoice show Invoice pending. When it arrives: open the receipt → Add invoice → its number and date → Save invoice. Stock and amounts don’t change.' },
        ],
      },
      {
        title: 'A mistake in a posted GRN',
        blocks: [
          { p: 'A draft can be changed or deleted freely. A posted GRN can be reversed (Reverse GRN) only while none of its stock has been sold, returned or adjusted — then enter it again correctly.' },
        ],
      },
    ],
  },
  {
    id: 'suppliers',
    title: 'Paying and returning to suppliers',
    summary: 'What each supplier is owed, paying them, and sending stock back.',
    audience: 'Managers',
    permission: ['suppliers:ledger', 'suppliers:payments', 'purchases:return'],
    topics: [
      {
        title: 'What you owe and paying',
        blocks: [
          shot('supplier-balances', 'Supplier balances: what this branch owes each supplier'),
          { steps: [
            'Purchasing → Supplier balances. Click a supplier to see every bill, return and payment.',
            'Only the accountant pays suppliers: on the supplier’s page, Pay invoices (see “Invoices, advances and tax withheld” below).',
            'Cash: if it came out of a cashier’s drawer, pick the drawer — that cashier’s cash closing counts it.',
            'Bank, cheque or other: pick the bank account it was paid from.',
          ] },
          { tip: 'A payment entered by mistake: the accountant presses Void next to it (with a reason). It stays on record, the invoices are due again and any advance comes back.' },
        ],
      },
      {
        title: 'Invoices, advances and tax withheld (the accountant)',
        blocks: [
          { steps: [
            'The store posts the GRN without the invoice. Then Accounts → Supplier invoices → Post an invoice: pick the GRN, type the invoice number, date, amount, the sales tax on it and the advance tax (236H) from the paper. The invoice must equal the GRN’s goods plus the advance tax — if it doesn’t, check the GRN, or give the reason and the difference goes to the supplier’s balance. The advance tax is added to what you owe and booked to Advance income tax; Withholding tax → Advance tax (236H) shows it supplier by supplier.',
            'Advance before the goods: on the supplier’s page press Advance — general, or against one of their purchase orders. It is paid in full; no tax comes off it.',
            'Paying: on the supplier’s page press Pay invoices. Tick the invoices (or type part of one). Advances issued to the supplier are listed with what is left — adjust all or part of one. Tax is worked out on the whole invoice, advance part included. Under Adjustments, add Tax withheld and pick the rate (section and code — the supplier’s usual ones are at the top of the list), then — once for the payment — whether the supplier is a filer or non-filer (income tax only) and what tax is worked out on (the amount paid, after the discount, or after all adjustments); a sales tax row says whether it is on the sales tax charged or on the amount (e.g. 5% when paying an unregistered supplier), the invoices it applies to, and % or a typed amount. Several rates can go on the same or different invoices. Add Discount received, Advance tax or Other (any account, with a reason) as needed. The voucher shows below as you go and posts exactly as shown.',
            'Accounts → Withholding tax: what was withheld, by supplier with NTN / STRN (export for the challan). Tick what one challan pays and Record deposit with the CPR number. Rates live under Taxes & rates; payments keep the rate they used.',
          ] },
          { tip: 'On the supplier’s form under Tax: entity type (AOP, sole proprietor or company), STRN and any exemption. Filer or non-filer is chosen once for each payment. Each rate has its section, tax code and description and says which entity types it applies to. When a rate changes, add the new one and switch the old one off (Taxes & rates → In use) so it is no longer offered; sales tax rates need no section or code.' },
        ],
      },
      {
        title: 'Return stock to a supplier',
        blocks: [
          { steps: [
            'Purchasing → Purchase returns → New return.',
            'Choose the supplier and the batches going back (expired, short-dated, damaged) with their quantities.',
            'Save return. The stock goes out and the credit comes off what you owe.',
          ] },
        ],
      },
    ],
  },
  {
    id: 'sale',
    title: 'Selling at the till (POS)',
    summary: 'Bill a customer: scan, take payment, print the receipt.',
    audience: 'Cashiers, pharmacists, managers',
    permission: ['sales:create'],
    topics: [
      {
        title: 'Ring up a bill',
        blocks: [
          clip('sale', 'Video: making a sale'),
          shot('pos', 'The till: items on the left, total and payment on the right'),
          { steps: [
            'Open Sell → POS. The cursor is already in the search box.',
            'Scan each pack. Scanning the same pack again adds one more.',
            'No barcode? Type part of the name and click the pack to sell (Box, Strip, Tablet…).',
            'Change a quantity with + / −, or the pack in the Unit column.',
            'Check the total, take the money and press Pay (Ctrl+S). The receipt prints by itself.',
          ] },
          { warn: 'A red “Only … in stock” means you can’t sell that many. The till refuses expired batches — put the pack aside and tell the pharmacist.' },
        ],
      },
      {
        title: 'Taking payment',
        blocks: [
          { list: [
            'Cash: type what the customer gave in Cash received (F8). The change shows next to it.',
            'Card, JazzCash, Easypaisa, bank transfer: pick the method and type the reference (last 4 digits / transaction id).',
            'Part cash, part card: Split between methods, and enter each amount.',
            'Customer on account: press F12, find the customer, then pick On account.',
          ] },
          { warn: '“No connection — the bill was NOT saved”: the bill stays on screen. Press Pay again when the internet is back — it is never charged twice.' },
        ],
      },
      {
        title: 'Discounts',
        blocks: [
          { list: [
            'One item: type the % in that line’s Disc % box.',
            'Whole bill: type it in Bill discount and choose % or Rs.',
            'Above your branch’s limit, Pay becomes “Ask a manager to approve the discount”. Press it, add a note and wait — the screen updates by itself once a manager answers. Press F6 to hold the bill meanwhile.',
          ] },
        ],
      },
      {
        title: 'Deals, holding a bill, shortcuts',
        blocks: [
          { list: [
            'Deals apply by themselves; the line shows 🎁 and what it took off. A tip like “Add 1 more … — free” means the customer is one item away from a deal.',
            'Packages: type the deal’s name in the search and click it.',
            'Customer stepped aside? F6 holds the bill (with their name); F7 opens it again, on any till of the branch.',
          ] },
          { keys: [
            ['F2', 'Search / scan box'], ['F3', 'Change the pack'], ['+ / −', 'Quantity'], ['Ctrl+D', 'Delete the line'],
            ['F12', 'Choose a customer'], ['F8', 'Cash received'], ['Ctrl+S', 'Pay'], ['Ctrl+P', 'Print the last bill again'],
            ['F4', 'New bill'], ['F6', 'Hold the bill'], ['F7', 'Bills on hold'], ['?', 'All shortcuts'],
          ] },
        ],
      },
    ],
  },
  {
    id: 'returns',
    title: 'Returns, reprints and voids',
    summary: 'Find a past bill, take items back, or cancel a mistake.',
    audience: 'Counter staff',
    permission: ['sales:create', 'sales:return', 'sales:view'],
    topics: [
      {
        title: 'Find a bill',
        blocks: [
          shot('sales', 'Sales: the branch’s bills for a day'),
          { p: 'Open Sell → Sales. Scan the barcode at the bottom of the receipt, or type the bill number or patient name. Click a bill to open it.' },
        ],
      },
      {
        title: 'Take items back',
        blocks: [
          clip('return', 'Video: taking items back — ask, approve, refund'),
          shot('sale-detail', 'An open bill, with Reprint and Return items'),
          { steps: [
            'Open the bill and press Return items.',
            'Type how many of each item come back (part of a pack is fine, e.g. 4 tablets).',
            'Choose the refund (cash, or back to the customer’s account), give the reason and press Ask for approval.',
            'A manager approves it in Sell → Void & return requests → Returns (or rejects it). Only then give the customer the refund — your request shows “Approved — give the customer Rs … cash”.',
          ] },
          { p: 'Nothing moves until a manager approves: then the items go back into stock in the same batches and the refund comes out of your drawer. Managers return straight away without asking. Cash refunds are rounded to the rupee.' },
        ],
      },
      {
        title: 'Cancel (void) a bill',
        blocks: [
          { p: 'Only for a mistake on today’s bill, before your drawer is closed. Open the bill → Request void → the reason. A manager approves it in Void & return requests. For anything else, use Return.' },
        ],
      },
    ],
  },
  {
    id: 'check',
    title: 'Price & stock check',
    summary: 'A pack’s price, stock, batches, rack — and stock at other branches.',
    audience: 'Everyone at the counter',
    permission: ['products:view'],
    topics: [
      {
        title: 'Check a price or stock',
        blocks: [
          shot('price-check', 'Price & stock check: prices per pack, stock by batch and expiry, rack and other branches'),
          { p: 'Open Sell → Price & stock check and scan the pack or type its name.' },
        ],
      },
    ],
  },
  {
    id: 'stock',
    title: 'Looking after stock',
    summary: 'Expiry, shelf counts, the back store and corrections.',
    audience: 'Pharmacists, store keepers',
    permission: ['stock:view', 'stock:adjust', 'stock:levels'],
    topics: [
      {
        title: 'Stock on hand',
        blocks: [
          shot('stock', 'Stock: what is sellable, minimums, next expiry, rack and value'),
          { p: 'Stock → Stock lists every product with what can be sold, its minimum, next expiry and rack. Filter Low stock or Out of stock.' },
        ],
      },
      {
        title: 'Expiry',
        blocks: [
          shot('expiry', 'Expiry: stock expiring soon, ready to return or write off'),
          { p: 'Stock → Expiry lists what expires soon and what has expired. Return near-expiry stock to the supplier while you can; tick expired batches and Write off — they are never sold.' },
        ],
      },
      {
        title: 'Back store ↔ shelf',
        blocks: [
          shot('back-store', 'Back store: one move list, one direction, then Move all'),
          { steps: [
            'Stock → Back store. Pick the direction at the top: Back store → Shelf, or Shelf → Back store.',
            'Add products by name or scan. Scanning a product again adds another pack.',
            'Or on “To bring to the shelf”, tick products and press Add selected to list — the amounts are filled in.',
            'Check each batch’s quantity and pack. A red line asks for more than there is.',
            'Move all.',
          ] },
        ],
      },
      {
        title: 'Shelf count',
        blocks: [
          { steps: [
            'Stock → Shelf count lists every batch of products expiring soon.',
            'Count what is on the shelf and type it — the system’s figure stays hidden so the count is honest.',
            'Post count. Differences become a stock correction by themselves.',
          ] },
        ],
      },
      {
        title: 'Damaged, lost or found stock',
        blocks: [
          { p: 'Stock → Adjustments → New adjustment: the product, batch, quantity and reason. Save adjustment. Every change is kept in the stock ledger with your name.' },
        ],
      },
    ],
  },
  {
    id: 'customers',
    title: 'Customer accounts (credit)',
    summary: 'Customers who buy on account: limits, balances and payments.',
    audience: 'Managers and accounts staff',
    permission: ['customers:view', 'customers:manage', 'customers:payments'],
    topics: [
      {
        title: 'Add a customer',
        blocks: [
          shot('customers', 'Customers: credit and corporate accounts with their balance'),
          { p: 'Sell → Customers → Add customer: name, phone, credit limit and payment terms. For a company, add the people allowed to buy and its price list.' },
        ],
      },
      {
        title: 'Receive a payment',
        blocks: [
          shot('customer-account', 'A customer’s account: what they owe, ageing and every bill and payment'),
          { steps: [
            'Open the customer and press Receive payment.',
            'Amount, date and method. For bank, card or wallet, pick the account it went into (or leave it).',
            'Save. Print statement gives the customer a copy.',
          ] },
          { tip: 'Sell → Receivables shows who owes what and what is overdue.' },
        ],
      },
    ],
  },
  {
    id: 'dayclose',
    title: 'Closing the day',
    summary: 'Count each drawer, then check the whole day.',
    audience: 'Cashiers and managers',
    permission: ['cash:close', 'reports:view'],
    topics: [
      {
        title: 'Count and close a drawer',
        blocks: [
          clip('closing', 'Video: closing a shift'),
          shot('cash-closing', 'Cash closing: each cashier’s takings and the cash expected'),
          { steps: [
            'At the end of each shift open Sell → Cash closing.',
            'Press Count & close for the cashier. Type how many of each note and coin are in the drawer — the app adds them up (or switch to Total only) — and the opening float, if any.',
            'Card machine: count the card slips and print the settlement report on the machine; type the number of slips and the report total. The screen shows any card difference.',
            'Close drawer. Any difference (over / short) is saved with the note, and the closing slip prints — sign it and keep it with the cash. Reprint it any time with Slip on the closed shift.',
          ] },
          { p: 'Shifts: a drawer can be closed more than once a day. If the cashier keeps selling after a closing (or hands over to the next shift), the card shows "Shift 2 open" with only what came in since the last closing — count and close it the same way. Bills of a closed shift can’t be voided any more; take the items back as a return.' },
          { p: 'Cash expected = cash sales − cash refunds + cash received on accounts − cash paid out of the drawer (a supplier, or an expense marked as from this drawer).' },
          { warn: 'Settle every void request of the day first — the screen tells you if any are waiting.' },
          { p: 'A drawer from an earlier day that nobody counted shows as a yellow strip at the top of every page until it is counted — press Count now.' },
        ],
      },
      {
        title: 'Day end',
        blocks: [
          clip('dayend', 'Video: day end'),
          shot('day-end', 'Day end: the whole day on one page — sales, takings, drawers, purchasing'),
          { p: 'Sell → Day end shows the day: sales, takings by method, each drawer, purchasing and stock corrections, and anything still open. Use the arrows for an earlier day. Export to print or share.' },
        ],
      },
    ],
  },
  {
    id: 'approvals',
    title: 'Approving discounts and voids',
    summary: 'For managers: answer cashiers’ requests.',
    audience: 'Managers',
    permission: ['sales:discount-override', 'sales:void-approve'],
    topics: [
      {
        title: 'Discount approvals',
        blocks: [
          { p: 'When a cashier asks for more discount than the branch allows, a card appears in the corner of your screen (with a beep). Review → Approve or Turn down. The cashier’s till updates by itself.' },
        ],
      },
      {
        title: 'Void requests',
        blocks: [
          { p: 'Sell → Void requests: read the reason, then Approve void (stock goes back, the bill stops counting) or Reject.' },
        ],
      },
    ],
  },
  {
    id: 'reports',
    title: 'Reports',
    summary: 'Sales, profit, stock and purchases — export to Excel or PDF.',
    audience: 'Managers',
    permission: ['reports:view'],
    topics: [
      {
        title: 'Which report for what',
        blocks: [
          shot('reports', 'Reports: sales and profit by day, with the totals'),
          { list: [
            'Sales & profit: by day, product, cashier, customer, payment method…',
            'Sales register: every item sold with bill, rate, discount and payment.',
            'Stock movement: opening + purchased + returns − sold − expired ± adjusted = closing.',
            'Stock value, Dead & slow stock, Purchases, Price lists.',
          ] },
          { tip: 'Pick the dates and branches at the top. Every report has Export → Excel or PDF.' },
        ],
      },
    ],
  },
  {
    id: 'accounts',
    title: 'Accounts (the books)',
    summary: 'Vouchers, expenses, card payouts, profit & loss and the balance sheet.',
    audience: 'The accountant and the owner',
    permission: ['accounts:view'],
    topics: [
      {
        title: 'How the books keep themselves',
        blocks: [
          shot('vouchers', 'Vouchers: every entry in the books'),
          { list: [
            'Customer and supplier payments and cash-closing differences post the moment they are saved.',
            'Each day makes one Day’s sales, one Day’s voids and one Day’s refunds voucher for the whole business, every line marked with its branch. Goods received, purchase returns, stock adjustments and opening stock change the stock at once. All these vouchers wait in Accounts → Vouchers to post. Open one with ▸ to see its debits and credits, tick the ones that are right and press Post — each is dated the document’s own date. A reversed GRN brings two vouchers, the GRN and its reversal; the reversal can only go in with or after the GRN — and a day’s voids or refunds only with or after the day the bills were sold. (Accounts settings can make them post by themselves instead.)',
            'The accountant only enters what the app can’t know: expenses, transfers, the owner’s money and corrections.',
            'Entries are never edited or deleted — Reverse posts the opposite. The financial year runs July to June.',
          ] },
          shot('voucher-day-sales', 'A day’s sales voucher lists every bill in it, adding up to the voucher'),
        ],
      },
      {
        title: 'Record an expense or a payment',
        blocks: [
          shot('expense', 'Vouchers → Payment'),
          { steps: [
            'Accounts → Vouchers → Payment.',
            'Date, branch, the expense (Rent, Electricity… — type to search), amount.',
            'Paid from: the branch cash or a bank account. Paid to: e.g. K-Electric.',
            'Cash from a cashier’s drawer? Pick the drawer — their cash closing counts it.',
            'Post.',
          ] },
          { list: [
            'Transfer: money between cash, bank and wallets, e.g. the day’s cash banked.',
            'Owner capital / drawings: money the owner puts in or takes out.',
            'Journal voucher: anything else. Debits must equal credits.',
          ] },
          { tip: 'Fixed assets (AC, computers, furniture): Goods received → Receive goods → Fixed assets. Type each item with its category, quantity, cost, serial and location, then post — it goes into Accounts → Fixed assets, not stock; the supplier invoice and payment work as for medicines. Each month, Fixed assets → Depreciation → Post depreciation (it shows every asset’s charge first). Sold or scrapped: Dispose, and the gain or loss is posted. The balance sheet shows each category’s cost and its accumulated depreciation.' },
          { tip: 'Bills to pay later (rent, utilities, salaries): Accounts → Expenses → New expense records each when it is owed. An expense can carry advance tax (236H), and can be for capital work (civil work, fit-out) by picking an asset account. To pay, tick them in To pay (type part of one to pay it in part) and press Pay — add tax withheld at a picked rate, a discount or other adjustments; the voucher builds itself as you go and posts exactly as shown. Payees are the same list as suppliers — add the landlord, utilities or staff in the Payees tab (NTN, entity type), and pick a payable ledger (or press New ledger) to keep everything owed to that party in its own account. After posting, the voucher opens — press Print for an A4 voucher with the amount in words and signature boxes; any voucher prints from Vouchers too. Bank reconciliation (Accounts menu): pick the bank and statement date, tick the entries on the statement, set the date they cleared and press Mark cleared; type the statement balance to see the difference.' },
          { tip: 'Salaries owed at month end, paid later: make a liability account once (Chart of accounts → e.g. 2400 Salaries payable). At month end, a Journal voucher: debit Salaries & wages, credit Salaries payable. When paid, a Payment from that account: pick Salaries payable as the amount owed, paid from the bank — in parts if need be.' },
        ],
      },
      {
        title: 'Card and wallet payouts',
        blocks: [
          shot('card-payouts', 'Card & wallet payouts: what the bank still owes, day by day'),
          { steps: [
            'When money arrives from the bank: Accounts → Card & wallet payouts → pick the method.',
            'Tick the days it covers (one, or several after a holiday).',
            'Date, amount received, the bank account and the bank’s reference.',
            'Short? Write part off as bank charges; the rest stays open, still to come.',
            'Record payout.',
          ] },
          { tip: 'The bank’s fee % per method is set in Accounts settings → Till payments.' },
        ],
      },
      {
        title: 'Profit, balance sheet and checks',
        blocks: [
          shot('profit-loss', 'Profit & loss: income − cost of sales − expenses = net profit'),
          shot('balance-sheet', 'Balance sheet: what the business has, owes and owns'),
          shot('trial-balance', 'Trial balance with the Books check'),
          { list: [
            'Profit & loss: any dates, any branch, month by month.',
            'Balance sheet: on any date; this year’s profit shows under equity.',
            'Cash & bank: each cash, bank and wallet account’s opening, in, out and closing.',
            'Trial balance → Books check: should say “agrees” for customers, suppliers and stock.',
          ] },
        ],
      },
      {
        title: 'Setting up and closing months',
        blocks: [
          shot('accounts-settings', 'Accounts settings: start date, closed months, till payment accounts'),
          shot('chart-of-accounts', 'Chart of accounts: every account and its balance'),
          { steps: [
            'Accounts settings → Books start date (e.g. the 1st of next month).',
            'Chart of accounts → Bank account: add each bank account.',
            'Accounts settings → Till payments: each method’s account and bank fee %.',
            'Vouchers → Opening entry for each branch, dated the start date: cash, banks, stock, customers, suppliers. Press use to copy the app’s own figures.',
            'Each month, once checked: Accounts settings → Closed months → its last day.',
          ] },
        ],
      },
    ],
  },
  {
    id: 'admin',
    title: 'Admin',
    summary: 'Staff, settings and backups.',
    audience: 'Owner and admins',
    permission: ['settings:edit', 'users:create', 'branches:manage', 'backups:manage'],
    topics: [
      {
        title: 'Staff and roles',
        blocks: [
          shot('staff', 'Staff: each person, their role and branches'),
          { p: 'Admin → Staff → Add staff: their own account, a role (cashier, pharmacist, branch manager, store keeper, accountant…) and the branches they work at. Deactivate people who leave — their history stays.' },
        ],
      },
      {
        title: 'Settings and backups',
        blocks: [
          { list: [
            'Till & receipt: payment methods, invoice prefix, discount limit, receipt text and printer.',
            'Branches: each branch’s details, discount limit and back store.',
            'Backup & restore → Download backup now, at least weekly. Keep the file off the computer (USB, Google Drive).',
          ] },
        ],
      },
    ],
  },
  {
    id: 'phone',
    title: 'The phone app',
    summary: 'The Pharmacy POS app for phones and handheld terminals.',
    audience: 'Staff using phones or handhelds',
    permission: [],
    topics: [
      {
        title: 'Using the Pharmacy POS app',
        blocks: [
          { list: [
            'To install it: on the web app open your name at the bottom of the menu → Get the phone app (or “Get the Android app” on the sign-in page), then scan the QR code with the phone or tap Download on the phone.',
            'Sign in with your own account. The first time, set Server to the pharmacy web address.',
            'The till works like the web one: scan with the camera or a handheld scanner, Pay at the bottom.',
            'The ☰ menu has today’s sales, price & stock check, receive goods, orders, day end and approvals.',
            'Install updates when offered — older versions may stop working.',
          ] },
        ],
      },
    ],
  },
  {
    id: 'problems',
    title: 'When something goes wrong',
    summary: 'Quick fixes for common messages.',
    audience: 'Everyone',
    permission: [],
    topics: [
      {
        title: 'Common problems',
        blocks: [
          { list: [
            'Receipt didn’t print: check the printer is on and has paper, then Ctrl+P.',
            '“No connection”: the bill was not saved. Press Pay again when the internet is back.',
            '“has no price”: ask the manager to set it in Price lists.',
            '“Only … in stock”: sell what is there and tell the pharmacist.',
            'Barcode not found: search by name, and tell the manager so it can be added.',
            'Signed out suddenly: your password was changed or your account switched off — ask the admin.',
          ] },
          { tip: 'Still stuck? Note the time and what the screen said, and tell the manager.' },
        ],
      },
    ],
  },
];
