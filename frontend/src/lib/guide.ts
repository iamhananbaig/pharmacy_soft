/**
 * The staff user guide (Help → User guide). Plain, task-by-task instructions; each section
 * says who it is for (`permission`: any of them; empty = everyone). Keep the wording in step
 * with the screens' own labels when they change.
 */
export type GuideBlock =
  | { p: string }
  | { steps: string[] }
  | { list: string[] }
  | { tip: string }
  | { warn: string }
  | { keys: [string, string][] };

export interface GuideTopic { title: string; blocks: GuideBlock[] }

export interface GuideSection {
  id: string;
  title: string;
  /** Who it is for, in a few words. */
  audience: string;
  /** Shown to users with ANY of these; empty = everyone. */
  permission: string[];
  topics: GuideTopic[];
}

export const GUIDE: GuideSection[] = [
  {
    id: 'start',
    title: 'Getting started',
    audience: 'Everyone',
    permission: [],
    topics: [
      {
        title: 'Signing in and out',
        blocks: [
          { steps: [
            'Open the pharmacy web address in Chrome (on a phone, open the Pharmacy POS app).',
            'Type your email and password and press Sign in. Never use someone else’s account — every bill, return and change is recorded under the name that made it.',
            'When you leave the counter, sign out: click your name at the bottom of the menu → Sign out.',
          ] },
          { tip: 'Forgot your password? Ask the manager or admin to reset it from Admin → Staff.' },
        ],
      },
      {
        title: 'Which branch you are working in',
        blocks: [
          { p: 'Top right shows “Working in …”. Sales, stock and receiving all go to that branch. If you work at more than one branch, choose the right one there before you start.' },
          { p: 'On reports and the dashboard, a second picker “Figures for …” only chooses which branches the numbers cover — it does not change where you work.' },
        ],
      },
      {
        title: 'Finding your way',
        blocks: [
          { list: [
            'The menu on the left lists only the screens your role can use. Sections fold — click a heading to open or close it.',
            'On a phone, the bar at the bottom has the everyday screens: Home, POS, Price check, Stock.',
            'Home shows what needs attention today (low stock, expiring stock, pending requests).',
            'Press ? on the till to see its keyboard shortcuts.',
          ] },
        ],
      },
    ],
  },
  {
    id: 'till',
    title: 'Selling at the till',
    audience: 'Cashiers, pharmacists, managers',
    permission: ['sales:create'],
    topics: [
      {
        title: 'Ring up a bill',
        blocks: [
          { steps: [
            'Open POS. The cursor is already in the search box.',
            'Scan each pack with the barcode scanner (or the camera button). Scanning the same pack again adds one more.',
            'No barcode? Type part of the name, pick it with ↑ ↓ and press Enter — or click a pack price (Box, Strip, Bottle…) to sell that pack.',
            'Change a quantity with + / − (or type it in the Qty box). Change the pack in the Unit column (F3 cycles through them).',
            'Check the total on the right, take the money and press Pay (Ctrl+S).',
          ] },
          { tip: 'Search shows where a product is kept (rack) and how much is in stock. A red “Only … in stock” means you can’t sell that many — change the quantity.' },
          { warn: 'Never sell a pack whose batch says EXPIRED. The till refuses it; put the pack aside and tell the pharmacist.' },
        ],
      },
      {
        title: 'Taking payment',
        blocks: [
          { steps: [
            'Cash: type what the customer gave in “Cash received” (F8). The Change to give back shows next to it and stays on screen after the bill is saved.',
            'Card, JazzCash, Easypaisa, bank transfer: pick the method and type the reference (last 4 digits / transaction id).',
            'Part cash, part card: click “Split between methods” and enter each amount until it says “Adds up”.',
            'Press Pay. The receipt prints by itself (if the printer is set up). Ctrl+P prints the last bill again.',
          ] },
          { warn: 'If you see “No connection — the bill was NOT saved”, the bill is still on screen. Press Pay again when the internet is back — it will never be charged twice.' },
        ],
      },
      {
        title: 'Customers on account (credit / corporate)',
        blocks: [
          { steps: [
            'Press F12 (or “Walk-in · choose a customer”) and search the customer by name, code or phone.',
            'Their balance, limit and price list show on the right. Pick the authorised person if the account has several.',
            'Choose “On account” as the payment and press Pay.',
          ] },
          { p: 'If the account is on hold, over its limit or has overdue bills, the till stops you. A manager can allow it; otherwise take payment another way.' },
        ],
      },
      {
        title: 'Discounts',
        blocks: [
          { list: [
            'One item: type the % in that line’s Disc % box.',
            'Whole bill: type it in “Bill discount” on the right and choose % or Rs. It is spread over the items; each line shows its share (“= 10%”).',
            'Items marked “No disc.” can never be discounted.',
          ] },
          { p: 'You can give up to your branch’s discount limit yourself. More than that turns the line amber and Pay changes to “Ask a manager to approve the discount”:' },
          { steps: [
            'Press it and add a short note for the manager (e.g. “regular customer”).',
            'The manager gets an alert and approves or turns it down. Your screen updates by itself within seconds.',
            'While you wait you can press F6 to hold the bill and serve the next customer.',
            'Once approved, press Pay as usual.',
          ] },
        ],
      },
      {
        title: 'Deals and packages',
        blocks: [
          { list: [
            'Automatic deals (buy 2 get 1, % off, bundles, bill offers) apply by themselves — the line shows 🎁 and what it took off.',
            'A green tip like “Add 1 more … — free” means the customer is one item away from a deal: tell them.',
            'Packages: type the deal’s name (or a product in it) in the search; the deal appears above the products. Click it to add all its items with the deal.',
            '“Deal available — Apply” appears when the bill qualifies for a deal that isn’t on yet. To leave a deal off this bill, click “remove” next to it.',
          ] },
        ],
      },
      {
        title: 'Hold a bill (customer steps aside)',
        blocks: [
          { steps: [
            'Press F6 (or “Hold”) and type the customer’s name.',
            'The till clears for the next customer.',
            'To continue, press F7 (“Held bills”) and click Open — on this till or any other till of the branch.',
          ] },
          { tip: 'Held bills are cleared after 3 days. Nothing is taken from stock until the bill is paid.' },
        ],
      },
      {
        title: 'Keyboard shortcuts',
        blocks: [
          { keys: [
            ['F2', 'Search / scan box'], ['↑ ↓', 'Move through results or bill lines'], ['← →', 'Choose the pack in search results'],
            ['F3', 'Change the pack of the selected line'], ['+ / −', 'Quantity of the selected line'], ['Ctrl+D', 'Delete the selected line'],
            ['Ctrl+H', 'Sales and purchase history of the selected item'], ['F12', 'Choose a customer'], ['F8', 'Cash received box'],
            ['Ctrl+S', 'Pay'], ['Ctrl+P', 'Print the last bill again'], ['F4', 'New bill (clear)'], ['F6', 'Hold this bill'], ['F7', 'Bills on hold'], ['?', 'All shortcuts'],
          ] },
        ],
      },
    ],
  },
  {
    id: 'returns',
    title: 'Returns, reprints and voids',
    audience: 'Counter staff',
    permission: ['sales:create', 'sales:return', 'sales:view'],
    topics: [
      {
        title: 'Find a bill',
        blocks: [
          { p: 'Open Sales. Scan the barcode at the bottom of the receipt, or type the bill number or patient name. Click a bill to see its items.' },
        ],
      },
      {
        title: 'Take items back',
        blocks: [
          { steps: [
            'Open the bill and click Return.',
            'Type how many of each item come back (part of a pack is allowed, e.g. 4 tablets).',
            'Choose how to refund (cash, or back to the customer’s account) and click Return items.',
          ] },
          { p: 'The items go back into stock in the same batches. Cash refunds are rounded to the rupee.' },
        ],
      },
      {
        title: 'Cancel (void) a bill',
        blocks: [
          { p: 'Only for a mistake on today’s bill, before your drawer is closed and before anything was returned. Open the bill → Request void → give the reason. A manager approves it in Void requests; then the stock goes back and the bill no longer counts. For anything else, use Return.' },
        ],
      },
    ],
  },
  {
    id: 'check',
    title: 'Price & stock check',
    audience: 'Everyone at the counter',
    permission: ['products:view'],
    topics: [
      {
        title: 'Check a price or stock',
        blocks: [
          { p: 'Open Price & stock check and scan the pack or type its name. You see the price of every pack, the stock by batch and expiry, the rack, and stock at the other branches.' },
        ],
      },
    ],
  },
  {
    id: 'approvals',
    title: 'Approving discounts and voids',
    audience: 'Managers',
    permission: ['sales:discount-override', 'sales:void-approve'],
    topics: [
      {
        title: 'Discount approvals',
        blocks: [
          { p: 'When a cashier asks for more discount than the branch allows, a card appears in the corner of your screen (with a beep). Click Review — or open Sell → Discount approvals.' },
          { steps: ['Check the items, the discount asked and the note.', 'Approve (optionally with a note) or Turn down.', 'The cashier’s till updates by itself.'] },
          { tip: 'Each approval works once, for that bill only. Everything is recorded in the activity log.' },
        ],
      },
      {
        title: 'Void requests',
        blocks: [
          { p: 'Open Void requests, read the reason, then Approve void (stock goes back, the bill stops counting) or Reject.' },
        ],
      },
    ],
  },
  {
    id: 'cash',
    title: 'Closing the day',
    audience: 'Cashiers and managers',
    permission: ['cash:close', 'reports:view'],
    topics: [
      {
        title: 'Count and close your drawer',
        blocks: [
          { steps: [
            'At the end of your shift open Cash closing.',
            'Click Count & close next to your name, count the cash in the drawer and type it in (with the opening float, if any).',
            'Close drawer. Any difference (over / short) is saved with your note.',
          ] },
          { p: 'Cash expected = cash sales − cash refunds + cash received on customer accounts − cash paid out of your drawer (a supplier paid, or an expense the accountant marked as from your drawer). Each payout is listed on your drawer.' },
          { warn: 'Close the drawer only after every void request of the day is settled — the screen tells you if any are waiting.' },
        ],
      },
      {
        title: 'Day end',
        blocks: [
          { p: 'Day end shows the whole day: sales, takings by method, each drawer, returns, purchases and stock corrections. Use the arrows to look at an earlier day. Print or share it from there.' },
        ],
      },
    ],
  },
  {
    id: 'customers',
    title: 'Customer accounts',
    audience: 'Managers and accounts staff',
    permission: ['customers:view', 'customers:manage', 'customers:payments'],
    topics: [
      {
        title: 'Accounts and payments',
        blocks: [
          { list: [
            'Customers → Add customer: credit / corporate accounts with their credit limit, payment terms and (for companies) authorised people and a price list.',
            'Open an account to see what it owes and its history. Receive payment records money paid in; Print statement gives the customer a copy.',
            'Receivables lists who owes what and what is overdue.',
          ] },
        ],
      },
    ],
  },
  {
    id: 'receiving',
    title: 'Receiving goods (GRN)',
    audience: 'Store keepers, pharmacists',
    permission: ['purchases:receive', 'purchases:view'],
    topics: [
      {
        title: 'Enter a delivery',
        blocks: [
          { steps: [
            'Open Goods received → Receive goods, choose the purchase order (its items come in by themselves) or the supplier, and click Start.',
            'Type the supplier’s invoice number and date. No invoice yet? Leave it empty — you can add it later.',
            'Scan each pack. For every line check the batch number, the expiry (e.g. 06/27), the quantity, the free (bonus) quantity, the rate and the MRP.',
            'Two batches of the same product in one delivery? Click the batches icon on the line and type how many are of the other batch; a new line appears for its batch and expiry.',
            'Fix anything in red. Read the amber warnings (short expiry, cost changed, more than ordered).',
            'Post to stock. Then click Print batch stickers and put a sticker on every pack.',
          ] },
          { tip: '“Selling prices to check” lists items whose new MRP differs from what you sell at. Click “Sell at Rs …” (or “Sell all at new MRP”) to update the price.' },
          { p: 'A product that isn’t in the system yet: scanning it offers “Add as new product” right there.' },
        ],
      },
      {
        title: 'The invoice came later',
        blocks: [
          { p: 'Posted receipts without an invoice show “Invoice pending” in the list (filter: Invoice pending). When the invoice arrives, open the receipt → Add invoice → type its number and date → Save invoice. Stock and amounts don’t change.' },
        ],
      },
      {
        title: 'Mistakes',
        blocks: [
          { p: 'A draft can be edited or deleted freely. A posted receipt can be reversed (Reverse GRN) only while none of its stock has been sold, returned or adjusted — then enter it again correctly.' },
        ],
      },
    ],
  },
  {
    id: 'ordering',
    title: 'Ordering and returns to suppliers',
    audience: 'Managers, store keepers',
    permission: ['purchases:order', 'purchases:return'],
    topics: [
      {
        title: 'What to order',
        blocks: [
          { p: 'Short list shows products below their minimum level or selling faster than the stock lasts, with a suggested quantity. Tick what you want and click Create draft orders — one per supplier. Send them from Purchase orders (print or share by WhatsApp).' },
        ],
      },
      {
        title: 'Return stock to a supplier',
        blocks: [
          { p: 'Purchase returns → New return: choose the supplier, pick the batches going back (expired, short-dated, damaged) and the quantities, then Save return. The stock goes out and the credit comes off what you owe the supplier.' },
        ],
      },
    ],
  },
  {
    id: 'stock',
    title: 'Looking after stock',
    audience: 'Pharmacists, store keepers',
    permission: ['stock:view', 'stock:adjust', 'stock:levels'],
    topics: [
      {
        title: 'Expiry',
        blocks: [
          { p: 'Expiry lists stock expiring soon and what has expired. Return near-expiry stock to suppliers while you can; write off expired stock (it is never sold).' },
        ],
      },
      {
        title: 'Shelf count',
        blocks: [
          { steps: [
            'Open Shelf count. It lists every batch of products expiring soon (and products a scan showed were mixed up).',
            'Count what is really on the shelf and type it — the system’s figure stays hidden so the count is honest.',
            'Post count. Differences become a stock correction automatically.',
          ] },
        ],
      },
      {
        title: 'Back store',
        blocks: [
          { p: 'If the branch keeps reserve stock in a store room, Back store shows what to bring to the shelf, and moves stock between the back store and the shelf.' },
          { steps: [
            'Open Back store and pick the direction at the top of the move list: Back store → Shelf, or Shelf → Back store. One list goes one way.',
            'Add products: search by name, generic or code, or scan a pack or batch sticker. Scanning the same product again adds another pack.',
            'Or tick products on “To bring to the shelf” and press Add selected to list (or Add all to list) — the suggested amounts are filled in.',
            'Check each batch’s quantity and pack (Box, Strip, Tablet…). A line in red asks for more than there is.',
            'Press Move all. Everything on the list moves together.',
          ] },
        ],
      },
      {
        title: 'Damaged, lost or found stock',
        blocks: [
          { p: 'Adjustments → New adjustment: pick the product and batch, the quantity and the reason, then Save adjustment. Every change is kept in the stock ledger with your name.' },
        ],
      },
      {
        title: 'Minimum levels and racks',
        blocks: [
          { p: 'Stock levels: set each product’s minimum / maximum (in packs) and where it is kept. The minimum drives the Short list.' },
        ],
      },
    ],
  },
  {
    id: 'catalogue',
    title: 'Products, prices and deals',
    audience: 'Managers, pharmacists',
    permission: ['products:edit', 'prices:edit', 'deals:manage', 'catalog:import'],
    topics: [
      {
        title: 'Products',
        blocks: [
          { list: [
            'Products → Add product: the name, then under Packs & prices each pack (e.g. Bottle, and a Box that contains 20 Bottles), its barcodes and selling price; press Buy in on the pack you order. Untick “Can be discounted” for items that must never get a discount.',
            'Import product list loads a whole Excel / CSV list (download the sample file there to see the columns).',
            'Labels prints barcode labels (shelf or pack) — for products without a printed barcode, and batch stickers after receiving.',
          ] },
        ],
      },
      {
        title: 'Prices',
        blocks: [
          { p: 'Price lists: one row per product, a box per pack. Price one pack (usually the Box); the others are worked out from it (shown greyed). Type a price on another pack only if it sells at a different rate. Save the changes.' },
        ],
      },
      {
        title: 'Deals',
        blocks: [
          { steps: [
            'Deals → New deal and choose the kind: Buy X get Y free, % or Rs off, Bundle price, or Bill offer.',
            'Give it a name customers will see on the bill, add the products, the dates and the branches.',
            '“Apply by itself” on: the till gives it whenever a bill qualifies. Off: it is a package the cashier adds by searching its name.',
            'Switch a deal off when it ends (one used on bills can’t be deleted).',
          ] },
        ],
      },
    ],
  },
  {
    id: 'reports',
    title: 'Reports',
    audience: 'Managers',
    permission: ['reports:view'],
    topics: [
      {
        title: 'Which report for what',
        blocks: [
          { list: [
            'Home: today and this month at a glance.',
            'Sales & profit: totals by day, product, cashier, customer, payment method…',
            'Sales register: every item sold with bill, date, rate, discount, amount and payment — search and export it.',
            'Stock movement: per product, opening + purchased + returns − sold − expired ± adjusted = closing.',
            'Stock value, Dead & slow stock, Purchases, Price lists.',
          ] },
          { tip: 'Every report has Export → Excel or PDF. Pick the dates at the top and, with several branches, which branches the figures cover.' },
        ],
      },
    ],
  },
  {
    id: 'accounts',
    title: 'Accounts (the books)',
    audience: 'The accountant and the owner',
    permission: ['accounts:view'],
    topics: [
      {
        title: 'How the books work',
        blocks: [
          { p: 'The Accounts menu keeps double-entry books for every branch. Goods received, purchase returns, customer and supplier payments, stock adjustments and cash-closing differences post themselves the moment they are saved. Sales post once a day: after midnight each branch gets one “Day’s sales”, one “Day’s voids” and one “Day’s refunds” voucher for the day before. The accountant only enters what the app can’t know: expenses, transfers, the owner’s money and corrections.' },
          { list: [
            'Every entry (voucher, JV-…) has debits equal to credits, and belongs to a branch. Each branch has its own cash account.',
            'Entries are never edited or deleted. A mistake is put right with Reverse, which posts the opposite entry.',
            'Automatic entries are undone from their document: void the sale, reverse the GRN, void the payment.',
            'Open a day’s sales, voids or refunds voucher to see every bill or return in it, with links to the bill. Vouchers → Post sales now posts what is waiting straight away (the rest of today follows after midnight). Closing a month posts its waiting days first.',
            'The financial year runs July to June.',
          ] },
        ],
      },
      {
        title: 'Starting the books',
        blocks: [
          { steps: [
            'Accounts settings → Books start date: pick the first day, e.g. the 1st of next month. Save.',
            'Chart of accounts → Bank account: add each bank account (and check the JazzCash / Easypaisa wallets).',
            'Accounts settings → Till payments: pick where card, JazzCash, Easypaisa, bank transfer and cheque takings go.',
            'Vouchers → Opening entry, dated the start date, for each branch: cash counted, bank balances, stock at cost, what customers owe, what you owe suppliers and anything else. The box at the top shows the app’s own figures for stock and balances — press use to copy them. Balance the entry with Opening balances.',
            'Trial balance → Books check should say “agrees” for customers, suppliers and stock.',
          ] },
          { tip: 'Anything a branch did before the start date is in the opening entry, not posted again. Undoing such a document later (a void, a GRN reversal) still posts correctly.' },
        ],
      },
      {
        title: 'Expenses, transfers and the owner’s money',
        blocks: [
          { steps: [
            'Vouchers → Expense: the date, branch, expense account (Rent, Electricity…), amount, paid from (branch cash or a bank) and paid to. Post.',
            'If the cash came out of a cashier’s drawer, pick the drawer: that cashier’s cash closing counts it.',
            'Transfer: money moved between cash, bank and wallets — e.g. the day’s cash deposited in the bank.',
            'Owner capital / Owner drawings: money the owner puts in or takes out.',
            'Journal voucher: anything else (depreciation, corrections). Debits must equal credits.',
          ] },
          { warn: 'Inventory, Accounts receivable and Accounts payable follow the stock, customer and supplier records. Only automatic entries and the opening entry post to them — fix those through the stock, customer or supplier screens.' },
        ],
      },
      {
        title: 'Supplier and customer payments',
        blocks: [
          { list: [
            'Supplier payments by bank, cheque or other: pick the account it was paid from.',
            'Cash to a supplier from a cashier’s drawer: pick the drawer, so cash closing adds up.',
            'Customer payments by bank, card or wallet: pick the account it went into, or leave it to go where that method is set.',
          ] },
        ],
      },
      {
        title: 'Card and wallet payouts',
        blocks: [
          { p: 'The bank or provider keeps a fee on every card / wallet payment and pays out the rest later — sometimes several days together (after holidays), sometimes short.' },
          { steps: [
            'Accounts settings → Till payments: next to each method, its account (e.g. Card payments to receive) and the bank’s fee %. Each sale books the fee to Bank charges, so the account holds exactly what the bank owes.',
            'When money arrives: Card & wallet payouts → pick the method → tick the days it covers (one or several) → date, amount received, the bank account it arrived in, the bank’s reference.',
            'If it is short, decide: write part off as bank charges, and the rest stays open on the latest day ticked — still to come with the next payout.',
            'Record payout. Days the bank hasn’t paid for more than a week are marked in red.',
          ] },
          { tip: 'A payout recorded by mistake: Reverse it in the Payouts list — its days become open again.' },
        ],
      },
      {
        title: 'Reports and closing a month',
        blocks: [
          { list: [
            'Profit & loss: income − cost of sales = gross profit; − expenses = net profit. For any dates, any branch, month by month.',
            'Balance sheet: what the business has, owes and owns on a date. This year’s profit and earlier years’ profit appear under equity.',
            'Cash & bank: each cash, bank and wallet account’s opening, in, out and closing. Open one for its statement.',
            'Trial balance and Books check: the books balance, and agree with customer balances, supplier balances and stock.',
            'Chart of accounts: click any account for its statement.',
          ] },
          { steps: [
            'When a month is checked, Accounts settings → Closed months: pick its last day. Nothing dated in it can be posted any more.',
          ] },
          { tip: '“Till payments to sort out” collects takings of a payment method with no account set. Set the account in Accounts settings, then move the amount with a journal voucher.' },
        ],
      },
    ],
  },
  {
    id: 'admin',
    title: 'Admin',
    audience: 'Owner and admins',
    permission: ['settings:edit', 'users:create', 'branches:manage', 'backups:manage'],
    topics: [
      {
        title: 'Staff and roles',
        blocks: [
          { p: 'Admin → Staff: add each person with their own account, give them a role (cashier, pharmacist, branch manager, store keeper…) and the branches they work at. Deactivate people who leave — their history stays.' },
        ],
      },
      {
        title: 'Settings',
        blocks: [
          { list: [
            'Till & receipt: payment methods, invoice prefix, discount limit, above-MRP rule, receipt text and printer.',
            'Branches: each branch’s details, its own discount limit and whether it has a back store.',
            'Getting started (Home) walks through the first setup step by step.',
          ] },
        ],
      },
      {
        title: 'Backups',
        blocks: [
          { p: 'Admin → Backup & restore → Download backup now, at least once a week, and keep the file off the computer (USB, Google Drive). Only the super-admin can restore a backup — it replaces all data, after saving a copy of the current data.' },
        ],
      },
    ],
  },
  {
    id: 'phone',
    title: 'The phone app',
    audience: 'Staff using phones or handhelds',
    permission: [],
    topics: [
      {
        title: 'Using the Pharmacy POS app',
        blocks: [
          { list: [
            'Sign in with your own account. The first time, set Server to the pharmacy web address (ask the manager).',
            'The till works like the web one: scan with the camera or a handheld scanner, tap a line for discount or quantity, Bill discount and Hold bill under the items, Pay at the bottom.',
            'The ☰ menu has today’s sales, price & stock check, receive goods, orders, day end and (for managers) approvals.',
            'When an update is offered, install it — older versions may stop working.',
          ] },
        ],
      },
    ],
  },
  {
    id: 'problems',
    title: 'When something goes wrong',
    audience: 'Everyone',
    permission: [],
    topics: [
      {
        title: 'Common problems',
        blocks: [
          { list: [
            'Receipt didn’t print: check the printer is on and has paper, then Ctrl+P (or “Print again”). Printer settings are in Admin → Till & receipt.',
            '“No connection”: the bill was not saved. Wait for the internet and press Pay again — it is never charged twice.',
            '“has no price”: the product has no selling price yet — ask the manager to set it in Price lists.',
            '“Only … in stock”: the system has less than you are selling. Sell what is there, and tell the pharmacist — a shelf count may be needed.',
            'A barcode isn’t found: search by name instead, and tell the manager so the barcode can be added to the product.',
            'Signed out suddenly: your password was changed or your account switched off — ask the admin.',
          ] },
          { tip: 'Still stuck? Note the time and what the screen said, and tell the manager.' },
        ],
      },
    ],
  },
];
