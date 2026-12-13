# Pharmacy — multi-branch POS & inventory

Context for AI coding assistants. Read [CONVENTIONS.md](CONVENTIONS.md) before changing
code; [API.md](API.md) and [SCHEMA.md](SCHEMA.md) are the references; [PLAN.md](PLAN.md)
is the design and roadmap (what each phase adds).

Same stack and rules as the team's `mess_soft` project (Laravel + React). Differences:
JWT + rotating refresh tokens instead of Sanctum, branches (`X-Branch-Id`), money in
paisa, stock in batches, tests on real MySQL.

## Layout

```
api/                               Laravel 13 (PHP 8.4+)
  app/Auth/                        JwtGuard (the `api` guard), TokenService (issue / rotate / revoke),
                                   ClientInfo, IssuedTokens
  app/Http/Controllers/Api/        Auth, User, Role, Branch, Setting, ActivityLog, Product, Lookup (generics /
                                   manufacturers / categories), PriceList, CatalogImport, Label, Supplier, Stock,
                                   StockAdjustment, StockCount (near-expiry shelf counts), StockMove (back store ↔ shelf), StockImport (opening stock), PurchaseOrder (+ short list), Grn,
                                   PurchaseReturn, SupplierAccount (balances, ledger, payments), Pos (search / scan),
                                   Sale (+ returns, void requests, receipt), VoidRequest, ReturnRequest (returns need approval), CashClosing, Customer, Report (dashboard + reports),
                                   DayEnd (day-end summary), Todo (Home checklist), Setup (Getting started status), Device, Deal, HeldBill (bills on hold),
                                   DiscountRequest (discounts over the branch limit → manager),
                                   Account (chart, accounts settings, ledger, trial balance), Journal (vouchers),
                                   Settlement (card / wallet payouts), BankReconciliation (tick bank lines cleared — `journal_lines.cleared_on`)
  app/Http/Middleware/             EnsureBranchAccess (`branch` alias)
  app/Http/Resources/              JSON shapes (no `data` wrapper — JsonResource::withoutWrapping())
  app/Models/                      User, Role (extends Spatie), Branch, RefreshToken, Setting, ActivityLog,
                                   Product, ProductUnit, ProductBarcode, Generic, Manufacturer, Category,
                                   Supplier, PriceList, PriceListItem, Batch, StockMovement, BranchProduct,
                                   StockAdjustment, StockImport, StockImportRow, SupplierProduct, PurchaseOrder(+Item),
                                   Grn, GrnItem, PurchaseReturn(+Item), SupplierPayment, SupplierLedgerEntry, Customer,
                                   CustomerContact, Sale, SaleItem, SaleItemBatch, SalePayment, SaleReturn(+Item),
                                   VoidRequest, ReturnRequest, CustomerLedgerEntry, CustomerPayment, CashClosing, FiscalSubmission,
                                   Account, JournalEntry, JournalLine
  app/Services/                    ProductService (units + barcodes), PricingService (price resolution),
                                   CatalogImportService (distributor lists), StockService (every stock change),
                                   StockImportService (opening stock), ProductFinder (barcode / GS1 / code),
                                   PurchaseOrderService (POs + reorder suggestions), GrnService (receiving),
                                   PurchaseReturnService, ReportService (report queries), SaleService (quote + sell), DealService (deals on a bill), SaleReturnService, ReturnRequestService (asked → approved returns), VoidService, JournalService (the only way into the books),
                                   Bookkeeper (automatic entries for every document),
                                   SettlementService (card / wallet payouts against open takings),
                                   Fiscal/ (FiscalProvider, NoopFiscalProvider — bound in AppServiceProvider)
  app/Support/                     Activity (audit log), Permissions (catalogue + role defaults), Sequence
                                   (counters), Barcode (EAN-13 / GTIN), CatalogText (match keys, pack parsing),
                                   Gs1 (DataMatrix parsing), ExpiryDate (spreadsheet dates), SupplierLedger
                                   (what a branch owes a supplier), CustomerLedger (balances + ageing), PaymentMethods,
                                   ReportBranches (which branches a report covers), CashDrawers (expected cash per drawer),
                                   ChartOfAccounts (starting chart, branch cash accounts), AccountsConfig, Books (balances,
                                   ledger), AccountsAccess (branch checks for accounts routes),
                                   PaymentAccounts (bank account / drawer of a payment)
  app/Exceptions/                  BusinessRuleException (→ 422)
  bootstrap/app.php                routing (/api/v1), middleware aliases, JSON errors
  config/jwt.php                   token lifetimes, cookie flag
  database/migrations/  seeders/   RolesAndPermissionSeeder (idempotent), AdminSeeder, DemoDataSeeder (non-prod)
  routes/api.php                   all routes; `permission:` and `branch` middleware per route
  routes/console.php               scheduled tasks (auth:prune-tokens, accounts:post-sales nightly)
  tests/Feature/                   PHPUnit on MySQL (pharmacy_test)
frontend/                          React 19 + Vite 8 + TS + Tailwind 4 + shadcn/ui (base-mira, Phosphor icons)
  src/services/api.ts              Axios: in-memory access token, refresh on 401 (Web Locks), X-Branch-Id
  src/contexts/AuthContext.tsx     session restore from refresh cookie, user, active branch
  src/lib/navigation.ts            single list of pages → sidebar, phone tab bar, route guards
  src/pages/                       Home (stock alerts), StockCheck, Stock, Expiry, ShelfCount, BackStore, StockLevels, Adjustments,
                                   OpeningStock, StockLedger, Products, PriceLists, Labels, ProductImport, Suppliers, CatalogSetup,
                                   Grns + Grn (receiving), Reorder (short list), PurchaseOrders + PurchaseOrder,
                                   PurchaseReturns, SupplierBalances + SupplierLedger, Pos, Sales, Voids, CashClosing,
                                   Customers + CustomerAccount, Receivables, TillSettings, Vouchers, ChartOfAccounts + AccountLedger,
                                   TrialBalance (+ books check), VouchersToPost (stock vouchers waiting for the accountant), FixedAssets (register, depreciation, categories), Expenses (bills, payments, payees), BankReconciliation, PaySupplier + PayExpenses (payment pages; vouchers print from VoucherView via lib/voucherPrint.ts), SupplierInvoices, Withholding (tax withheld, deposits, rates), ProfitLoss, BalanceSheet, CashBank, Settlements, AccountsSettings
                                   (start date, closed months, till method accounts; components/accounts), Reports (Home = dashboard; stock movement tab), DayEnd, Deals, DiscountApprovals,
                                   Staff, Roles, Branches, Settings, Activity, Backup, Guide + GuideSlides (staff user guide and a training slideshow made from it; text in lib/guide.ts, slides + PDF download in lib/guideSlides.ts,
                                   screenshots in public/guide/*.webp, short videos in public/guide/videos/*.mp4 recorded by
                                   scripts/guide-videos (README there) — keep all of them in step with the screens), Login, NotFound; Setup + SetupShop/Branches/Catalogue/
                                   OpeningStock/Till/Staff/BackStore/Stickers/Balances (guided setups, components/setup/Wizard)
  src/lib/ean13.ts                 EAN-13 bars for label PDFs (jsPDF); lib/batchSticker.ts batch stickers
  src/lib/qty.ts  src/lib/sheet.ts base units → "2 Box 3 Strip"; reading xlsx/csv for the import pages
  src/components/ProductDialog.tsx add / edit a product (Products page; quick-add of an unknown barcode on a GRN)
  src/components/BranchFilter.tsx  + hooks/useBranchChoice.ts: one branch or several combined, for reports
  src/components/QuickSearch.tsx   Ctrl+K in the top bar: pages, products (→ /stock-check?product=), customers,
                                   suppliers, receipt numbers (→ /sales?receipt=); AttentionBell = GET /todo as a bell (lib/todo.ts)
  src/components/StatTiles.tsx     figures above a list that filter it (Stock, Goods received, Customers)
  src/components/DateInput.tsx     the app's date field (drop-in for <Input type="date">; expiry entry stays a typed date)
  src/components/StatusBadge.tsx   colours statuses by word (green fine / amber look / red problem); ui/table.tsx is a card on its own
  src/lib/tones.ts                 one colour per menu section (menu icons, PageHeader icon chip) + fixed tile hues; theme tokens in index.css are tinted toward the brand hue
  src/components/payables/         PayInvoicesDialog, AdvanceDialog, TaxLines (accountant's supplier payments)
  src/components/purchasing/       SupplierSelect, EditCell (save-on-blur table cells), PoBadge, PurchaseHistory
  src/components/sales/            CustomerPicker (F12), ItemHistorySheet (Ctrl+H), ReceiptDialog
  src/components/AppDownloadDialog.tsx  "Get the phone app" (user menu, sign-in page): APK link from GET /app/android + QR code
  src/lib/escpos.ts  receiptPrint.ts ESC/POS receipt encoder; print via paired printer or the browser
  src/services/printer.ts          Web Bluetooth / Web Serial printers (from mess_soft) + PrinterConnectPanel, SlipPreview
  src/hooks/useScanListener.ts     barcode scans caught wherever the focus is
  src/components/CameraScanButton.tsx  camera scanning (phones / webcams) next to scan boxes; lib/cameraScan.ts loads
                                   zxing-wasm lazily (self-hosted .wasm) — needs https:// or localhost
.github/workflows/android-release.yml  tag android-vX.Y → signed APK on a GitHub Release (key in repo secrets)
deploy/DEPLOY.md                   production: Docker (web nginx, app PHP-FPM, scheduler) + native MySQL over
                                   TCP + Cloudflare Tunnel; docker-compose*.yml, .env.docker.example at root
android/                           Kotlin app (plain Views, no Compose) — see android/README.md: POS, sales,
                                   price & stock (+ batch corrections), receive goods, purchase orders + reorder,
                                   opening stock counts, dashboard and day end (Reports.kt). Quantities shown in packs
                                   (Inventory.kt `Packs`)
```

## Commands

```bash
cd api && composer test                 # migrations up/down/up on pharmacy_test, then PHPUnit
cd api && php artisan test --filter=X   # quick single test
cd api && vendor/bin/pint <files>       # format PHP (only files you changed)
cd api && php artisan migrate:fresh --seed   # reset the dev DB (demo admin: admin@pharmacy.local / password)
cd frontend && npm run lint && npm run build
docker compose up -d --wait               # production stack (needs .env from .env.docker.example)
docker compose exec app php artisan app:create-admin you@x.pk   # first super-admin / locked out
```

Local dev: `php artisan serve` (:8000) and `npm run dev` (:5173, proxies `/api`).
OpenAPI docs: http://localhost:8000/api/docs.

## Domain rules

- **Money** is integer **paisa** (`bigint`); UI shows `Rs.1,250` / `Rs.12.50` via `formatPKR()`.
- **Timezone** `Asia/Karachi`, stored as local time (app timezone + MySQL session `+05:00`).
- **Branches**: every operational row has `branch_id`. Branch-specific routes use the
  `branch` middleware; the client sends `X-Branch-Id`; the middleware checks the user is
  assigned to it (or has `branches:all`) and puts it on `$request->attributes->get('branch')`.
- **Catalogue** is global; a product has pack units (base unit ×1 = stock unit, strip, box…)
  and barcodes per unit. Selling prices come from `PricingService` (customer list → branch
  override list → main list, with prices derived between packs) — never read
  `price_list_items` directly for a sale.
- **Stock** lives in `batches` (per branch, batch no. + expiry), in base units. Change it
  **only through `StockService`** (`receive` / `add` / `remove`, inside `DB::transaction`,
  batches locked via `lockBatches` in id order): it writes the `stock_movements` row and
  refuses to go negative. Sellable = not expired (expiry ≥ today). FEFO at the POS (Phase 4).
- **Costs per base unit are `decimal(14,4)` paisa** (`batches.unit_cost`, `mrp`,
  `stock_movements.unit_cost`) because a box price ÷ tablets is rarely whole; every total /
  value is rounded to integer paisa.
- **History is never deleted**: deactivate (`is_active = false`); history FKs are `RESTRICT`.
- **Roles** (Spatie, guard `api`): super-admin (passes every check via `Gate::before`,
  can't be edited), admin, branch-manager, pharmacist, cashier, store-keeper. Users can hold
  several roles. Only a super-admin can grant super-admin or edit one.
- **Purchasing**: a GRN is a server-side draft until posted (`GrnService::post`: stock,
  PO received qty, supplier's last price, supplier ledger — one transaction). Cost per base
  unit spreads the paid amount over paid + **bonus** units. What a branch owes a supplier
  is only ever written through `SupplierLedger::post` (append-only, signed).
- **Back store** (`branches.has_back_store`): a batch's `reserve_qty` of its `qty_on_hand` is in the
  back store, the rest on the shelf. GRNs receive into the back store (unless `to_shelf`); the till
  sells the shelf first (FEFO), then the back store with a warning; `StockService::move()` moves
  between them (movement `source = move`, qty 0). `remove()` takes `$from` (shelf-first for sales,
  reserve-first for supplier returns / GRN reversal). Refill list + moves: `StockMoveController`.
- **Batch control**: packs here carry plain EAN-13s (no batch), so posted GRNs print **batch
  stickers** (`Barcode::batch()`, `29…`; products' in-store codes are `20…`). Scanning one sells
  that batch; if the system already sold it out, the till sells FEFO and the line keeps
  `scanned_batch_id`, which puts the product on the **shelf count** (`StockCountController`:
  blind count of every batch of near-expiry products, differences → adjustment reason `count`).
- **Sales**: only `SaleService` sells. The till sends unit + qty (+ discount %, scanned
  batch); the server prices (PricingService), picks batches FEFO, checks credit and writes
  stock, payments and the customer ledger in one transaction. `client_ref` makes `POST
  /sales` (and returns) safe to retry. Receipt layout lives in `frontend/src/lib/escpos.ts`
  — the Android app will port it; change both together.
- **Deals & discount limit**: `DealService` applies running deals inside `SaleService::price`
  (bundles → buy X get Y → % / Rs off → the line's own discount → best bill offer); lines keep
  `deal_discount`, sales `sale_deals`. A line's own discount over the branch limit
  (`Branch::discountLimit()`) needs a manager's `DiscountRequest` for that bill (`client_ref`);
  the till polls it, managers get `ApprovalAlert` on every page.
- **Supplier invoices & payments**: a GRN is goods only (`grn_date`, no invoice no. or advance tax); the accountant posts each supplier invoice
  against one GRN (`SupplierPayables::postInvoice`, matched or with a reason), then pays invoices with advances
  (general or per PO) and withholding tax (income + sales, dated filer / non-filer rates, deposits with CPR).
  `supplier_payments.settled` is what a payment takes off the balance (`amount` is paid out).
- **Fixed assets**: `FixedAssets` — GRN `kind` = asset (typed `grn_asset_items`, no stock) → `fixed_assets` register (one per
  unit, tag FA-…); `asset_categories` (cost / accumulated / expense accounts, % a year straight line); monthly
  `depreciation_runs` in order (one voucher per branch), undo the latest; disposal posts the gain / loss (4910).
- **Expenses payable**: `ExpensePayables` — bills (Dr expense / Cr the party's `payable_account_id` ledger or Expenses payable, kept on the bill) owed to
  payees — which are suppliers (`for_goods` false = expenses only), paid in
  batches; `build()` makes the payment voucher used both for the live preview and for posting.
- **Accounts**: double-entry books. Every entry goes through `JournalService::post()` (balanced,
  no groups / inactive accounts, not before `AccountsConfig` start date or in a closed month)
  and is never edited — `reverse()` posts the opposite. Inventory / receivables / payables
  are control accounts: only automatic entries and the opening entry post to them. Each
  branch has a cash account (`ChartOfAccounts::cashFor`). Financial year July–June.
  Accounts routes aren't branch-scoped: `branch_id` comes with the request (`AccountsAccess`).
  Sales, voids and returns post as daily summary vouchers for the whole business, lines tagged by branch (`Bookkeeper::postDay`, nightly
  `accounts:post-sales`, on demand, and before a month closes); every other document that moves
  money or stock calls `Bookkeeper` inside its transaction (a new one must too); day vouchers and stock documents
  (GRN, purchase return, adjustment, opening stock and their reversals) are held for the accountant when `stock_vouchers` = review
  (`Bookkeeper::held` / `postHeld`, page Vouchers to post) — a held voucher is rebuilt from its document, never stored; undo entries are
  built from the document, not from its entry. Cash out of a cashier's
  drawer (`drawer_user_id`) lowers that drawer's expected cash (`CashDrawers::payouts`).
- **Audit**: sensitive changes go through `Activity::log()` with before → after.

## Auth in one paragraph

Login returns a 15-minute JWT access token (claims `sub`, `tv` = user's `token_version`,
`sid` = session id). The refresh token is random, stored as a SHA-256 hash in
`refresh_tokens`, sent as an HttpOnly cookie (web) or in the body (`X-Client: android`).
Each refresh rotates it; replaying a rotated token revokes the whole session (family).
`JwtGuard` reloads the user on every request and rejects the token if the user is inactive
or `token_version` changed — so deactivation and password changes sign people out
immediately (`User::signOutEverywhere()`). Permissions are never read from the token.

## Gotchas

- There is no Sanctum and no session auth: the default guard is `api` (driver `jwt`).
  Spatie roles/permissions use guard_name `api`.
- Tests: `TestCase::call()` forgets auth guards before every request (they cache the
  user). JSON test requests only send cookies after `->withCredentials()`; use
  `withUnencryptedCookie()` (API routes don't encrypt cookies).
- MySQL `json` columns reorder object keys — compare with `assertEquals`, not `assertSame`.
- MySQL returns `SUM()` as a string — cast before returning JSON.
- `ConvertEmptyStringsToNull` is on: a cleared text field arrives as `null`.
- Route defaults (e.g. `lookup` on the generics/manufacturers/categories routes) are
  passed to controller methods *positionally after* path parameters — read them with
  `$request->route('lookup')` instead of a method argument.
- Closures in `DB::transaction(...)` must `use` every outer variable.
- New models don't know column defaults until refreshed — mirror important defaults in
  `$attributes` (see `Branch`, `User`).
- Production is PHP-FPM in Docker today (deploy/DEPLOY.md), but keep code Octane-safe: never
  keep per-request state in singletons or static props; put it on `$request->attributes`.
- The web app keeps the access token in memory only; a page reload restores the session
  via `POST /auth/refresh` with the cookie. Two tabs refreshing at once would trigger reuse
  detection — `refreshAccessToken()` serialises refreshes with `navigator.locks`.
- `.env` files hold real secrets and are gitignored — never commit them.
