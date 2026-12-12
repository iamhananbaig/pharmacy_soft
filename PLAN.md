# Pharmacy Management — Plan

Multi-branch, multi-user pharmacy POS & inventory. Same shape as `mess_soft`
(API + React SPA + nginx in Docker, native MySQL on the VM, same docs set and
conventions), on the **same stack: Laravel 13 + React**. (Phase 0 was first built in NestJS;
the project moved to Laravel on 2026-12-08 to reuse mess_soft's code, packages and
know-how — runtime speed is the same either way, see §1.)

## Why build it

This is for a **new pharmacy** that has no software yet. The obvious off-the-shelf option
(Abuzar) was rejected because it runs on **one PC with a local database**: branches couldn't
share a product master or prices, and the owner couldn't see every branch's stock, expiry and
sales in one place. The core requirement is a **single central database** that every branch,
user and device works against live. Everything else should be at least as good as a desktop
package — pharmacy staff hired in Pakistan have often billed on Abuzar, so fast
keyboard/barcode billing in particular.

What follows from that:
- **Central server availability is the product.** Hosting, HTTPS, monitoring and nightly
  off-site backups get the same care as features (DEPLOYMENT.md, Phase 0).
- **Speed at the counter** must match a local desktop app: barcode → line in well under a
  second, keyboard-only billing on the web POS, lean API payloads.
- **No data to migrate — the catalogue starts empty.** Building the product master is the
  first real job: import distributors'/companies' Excel price lists (they share these),
  plus **quick-add a product inline while receiving stock** for anything missing.
- **Opening stock gets its own import** (per branch, with batch and expiry — §4), separate
  from purchases, so shelves stocked before go-live are loaded in one step. After that,
  stock only arrives through purchases (GRNs).
- **No sales history at launch.** Minimum stock levels are set by hand at first (bulk grid);
  "suggest min levels from the last N weeks of sales" comes once history exists.
- **Opening day needs purchasing and billing together**, so the phases are ordered to
  reach a usable store (catalogue → receive stock → sell) before reports and extras (§9).

## Decisions so far

| Topic | Decision |
|---|---|
| MOQ | Means the **branch minimum stock level** (reorder point) per product, per branch |
| Hosting | **One central server**, online only — branches use it over the internet; no offline mode |
| Branches | **Independent** today: each branch buys from its own suppliers and keeps its own stock. A **central warehouse may come later** — the design leaves room for it (§2) but doesn't build it now |
| Prices | **One main price list** + **override price lists** — per branch and per corporate customer — that replace the price for selected products only (§4) |
| Launch | **Three branches** from day one (all-branch views, per-branch stock and cash from the start) |
| Barcode | **Barcode scanners supported everywhere stock is touched** — POS, receiving, returns, opening stock, lookups (§4) |
| Opening stock | **Separate per-branch Excel import** with batch, expiry and cost, preview and validation (§4) |
| Customers | **Credit and corporate customers** at launch: credit limits, payment terms, corporate price lists, statements and ageing (§4) |
| FBR | **Not integrated now**, but the schema and code leave a slot for it (§5) |
| Backend | **Laravel 13** (same as mess_soft) — chosen over NestJS for development speed and reuse; runtime speed is equivalent at this scale |
| Auth | **JWT access tokens + rotating refresh tokens** (§6) |
| Clients | Web SPA first; an **Android POS app** is likely — the API is built client-agnostic from day one (§7) |
| Controlled drugs | Not needed — no narcotics register or prescription tracking |
| Branch set-up | Opening date, address and map coordinates are entered when a branch is created |
| Above-MRP price | **Allowed with a warning** (the `above_mrp` sales setting stays on `warn`; the line is flagged on the bill) |
| Devices | Many devices per branch and per user: web counters, phones and handhelds (Sunmi built-in printer or Bluetooth printers; camera, built-in or USB/Bluetooth scanners) |
| Reports | Every report and the dashboard can show one branch or several combined, split by branch where it helps |
| Day end | A **day-end summary** (sales, takings, drawers, purchasing, stock losses, what is still open) on the web and in the Android app; the app can share or print it |

---

## 1. Architecture (mess_soft → pharmacy)

Same stack and patterns as mess_soft; the table lists only what's added or different.

| Concern | mess_soft | pharmacy |
|---|---|---|
| Runtime | Laravel 13, PHP 8.4, Octane/FrankenPHP | **PHP-FPM 8.4 behind nginx in Docker**, like test_portal (deploy/DEPLOY.md). Octane can come later if needed; code already keeps no per-request state in singletons |
| ORM / migrations | Eloquent, reversible migrations | Same. Stock/money writes in `DB::transaction()` with `lockForUpdate()` |
| Auth | Sanctum opaque bearer tokens | **JWT access token (15 min, `firebase/php-jwt`) + opaque refresh token (rotated, hashed in `refresh_tokens`)** through a custom `jwt` guard (`Auth::viaRequest`); details in §6. No Sanctum. |
| Roles/permissions | Spatie Permission, `permission:` route middleware | Same (`permission:a\|b` = any of) |
| Branch access | — | `branch` middleware: reads `X-Branch-Id`, checks the user may use it, binds the current branch |
| Validation / errors | `$request->validate()`, `{ message, errors }`, 422 for business rules | Same; `BusinessRuleException` → 422 |
| Pagination | Laravel paginator | Same |
| Audit | `Activity::log()` + `diff()` | Same (copied) |
| Rate limit | `throttle:10,1` | Same on login / refresh / password |
| API contract | API.md by hand | API.md **plus OpenAPI generated by `dedoc/scramble`** — the Android app generates its Kotlin client from it |
| Excel/CSV import | — | `openspout/openspout` (streaming) for distributor price lists, opening stock, min levels |
| Scheduler / queue | none | Laravel scheduler + `database` queue (expiry/low-stock snapshot, refresh-token cleanup; later FBR retries) — one extra `scheduler` container when deployed |
| Tests | PHPUnit, SQLite in-memory | PHPUnit feature tests **against real MySQL 8** (`pharmacy_test`) — locking and decimal behaviour must be tested on the real engine |
| Lint/format | Pint | Same |
| Frontend | React 19, Vite, TS, Tailwind 4, shadcn (base-mira, Phosphor), Recharts | **Identical** — already built for Phase 0; unchanged by the backend switch (same URL style and error shape) |
| Deploy | `api` + `nginx` containers, MySQL native via socket, NPM proxy | Same (+ `scheduler`). All branches reach this one server over HTTPS |
| Backups | `deploy/backup.sh` | Same script — one server holds every branch's data, so nightly off-site backups matter more |

### Repository layout

```
api/                                Laravel 13
  app/Http/Controllers/Api/         one controller per area (Auth, User, Role, Branch, Setting, Activity,
                                    Product, PriceList, Supplier, Batch/Stock, OpeningStock, Purchase, Grn,
                                    Sale, SaleReturn, VoidRequest, CashClosing, Customer, Report, Dashboard…)
  app/Http/Middleware/              EnsureBranchAccess (X-Branch-Id)
  app/Auth/                         JwtGuard, TokenService (issue / rotate / revoke)
  app/Models/                       Eloquent models
  app/Services/                     domain logic: Pricing (price resolution), Stock (FEFO, movements),
                                    Sales, Purchasing, Fiscal (FiscalProvider + NoopProvider, §5)
  app/Support/                      Activity (audit), Money, Gs1 (barcode parser)
  database/migrations/  seeders/    RolesAndPermissionSeeder (idempotent), DemoDataSeeder (non-prod)
  routes/api.php                    /api/v1, `permission:` and `branch` middleware per route
  tests/Feature/                    feature tests on MySQL
frontend/                           React SPA (same stack as mess_soft)
docker/                             nginx image
deploy/backup.sh
docker-compose.yml
README.md  AGENTS.md  CONVENTIONS.md  API.md  SCHEMA.md  DEPLOYMENT.md
```

### Deliberate differences from mess_soft

1. **Money in paisa (integer minor units)**, not whole rupees — medicine prices are per
   tablet/strip (e.g. Rs 12.50). UI formats with `formatPKR()`; DB `bigint`.
2. **Stock lives in batches**, not one `current_stock` number — required for expiry.
3. **Every operational row has `branch_id`.** The API resolves the active branch from an
   `X-Branch-Id` header and the `branch` middleware checks the user may act in it.
4. **Real MySQL in tests** instead of SQLite.

---

## 2. Branches, users and the future warehouse

- `branches` — code, name, address, phone, drug-sale licence no., `type`
  (`store` now; `warehouse` reserved for later), `price_list_id` (override list, nullable),
  FBR fields (§5), `is_active`.
- Branches are **independent**: own suppliers' deliveries, own stock, own cash. Products,
  suppliers and the main price list are shared across all branches.
- `user_branches` — which branches a user can work in. Roles are global (like mess_soft);
  scope comes from branch membership. `super-admin` / `admin` see all branches and get an
  "All branches" view in reports.
- Login returns `user.branches[]`; the client keeps the active branch in a header switcher
  and sends `X-Branch-Id` on every request (web and Android alike).
- Default roles (editable): **super-admin, admin, branch-manager, pharmacist, cashier,
  store-keeper** (receives stock, adjusts, counts).
- Permission naming `area:action`, e.g. `products:edit`, `purchases:receive`,
  `stock:adjust`, `stock:expire`, `stock:levels-edit`, `sales:return`, `sales:void-approve`,
  `prices:edit`, `price-lists:manage`, `stock:opening-import`, `barcodes:link`,
  `customers:manage`, `customers:credit-sale`, `customers:credit-override`,
  `customers:receive-payment`, `reports:view`, `reports:all-branches`.

**Warehouse readiness (not built now).** Because a warehouse will just be a branch with
`type = warehouse`, and stock already lives in branch batches with movements, adding it
later needs only: transfers (request → dispatch → receive, batch-level, with an in-transit
state), `transfer-out`/`transfer-in` movement sources (reserved in the enum now), and an
option for a branch's reorder suggestions to go to the warehouse instead of a supplier.
No restructuring of existing tables.

---

## 3. Domain model (main tables)

**Catalog (global, shared by branches)**
- `products` — name, `generic_id` (salt/formula), `manufacturer_id`, `category_id`,
  dosage form (tablet, syrup, injection…), strength, tax fields (§5),
  `is_active` (never delete).
- `product_barcodes` — `barcode` (unique), `product_unit_id` (a box and a strip can have
  different barcodes), `type` (`manufacturer` · `gs1` · `internal`). Many per product.
- `product_units` — pack hierarchy: base unit (tablet) → strip (×10) → box (×10 strips).
  Stock is held in **base units**; buy in boxes, sell in strips or tablets.
  `allow_loose_sale` per product.
- `generics`, `manufacturers`, `categories`, `suppliers`, `supplier_products`
  (supplier SKU, last cost, preferred supplier flag).

**Per-branch stock levels**
- `branch_products` — per branch per product: **`min_stock` (MOQ / reorder point)**,
  `max_stock` (optional, for suggested order qty), rack/shelf location, `is_listed`.
  Quantities in base units; UI shows them in the chosen pack unit.

**Pricing** (§4)
- `price_lists` — `name`, `is_main` (exactly one), `is_active`.
- `price_list_items` — `price_list_id, product_unit_id, price` (paisa), unique per pair.

**Stock**
- `batches` — `branch_id, product_id, batch_no, expiry_date, mfg_date, qty_on_hand
  (base units), unit_cost, mrp, supplier_id, grn_item_id`.
  Unique `(branch_id, product_id, batch_no, expiry_date)`.
- `stock_movements` — one row per change, **per batch**: `type`
  (in/out/adjustment/expiry/return/transfer), `source` (opening · grn · sale · sale-return · void ·
  adjustment · expiry · purchase-return · count · *transfer-out · transfer-in* reserved),
  signed qty, unit_cost, reference, user, branch. Reports and reversals depend on this
  (same rule as mess_soft).
- `stock_counts` / `stock_count_items` — physical count sessions → adjustments.
- `stock_imports` / `stock_import_rows` — opening-stock uploads per branch: file, status
  (`draft` · `validated` · `posted`), row-level errors, posted by/at.

**Purchasing (per branch, direct from suppliers)**
- `purchase_orders` / `purchase_order_items` — draft → sent → partially received → closed.
- `grns` / `grn_items` — received qty, **bonus qty** (free units, common with PK
  distributors), discount, batch no., expiry, cost, MRP. Posting a GRN creates/updates
  batches + movements in one transaction.
- `purchase_returns` — return near-expiry/damaged batches to supplier.

**Sales**
- `sales` / `sale_items` / `sale_item_batches` — line in any pack unit; price from the
  price resolution (§4) with `price_list_id` snapshotted; allocation to batches by **FEFO**
  (first-expiry-first-out); cost snapshotted per batch; tax fields and fiscal fields (§5).
  Optional `customer_id` and free-text `patient_name`.
- `customers` (global, usable at all three branches) — `type` (`walk_in` · `credit` ·
  `corporate`), name, phone, CNIC/NTN (nullable), address, `credit_limit`,
  `payment_terms_days`, `price_list_id` (corporate rates, nullable), `is_on_hold`, `is_active`.
- `customer_contacts` — for corporate customers: authorised persons / employees who may buy
  on the account (name, employee no., phone, `is_active`), optional per-person monthly limit.
- `customer_ledger` — credit sales, returns, payments received, adjustments, opening
  balance; signed paisa, with `branch_id` and source reference.
- `customer_payments` — receipts (cash/cheque/bank transfer, reference), allocated to
  invoices (FIFO by default), at any branch.
- `supplier_ledger` — GRNs, payments, purchase returns, opening balance, per branch.
- `sale_returns` — partial return to the original batches, refund method.
- `void_requests` — same request → approve flow as mess_soft.
- `cash_closings` — per cashier, per branch, per shift: a drawer can close several times a day, each closing covering what came after the previous one (same formula).

**System** — `users` (+ `token_version`), `refresh_tokens`, `devices` (§7), `roles`, `permissions`, `settings`
(global + per-branch JSON), `activity_logs`.

All history FKs `RESTRICT`; configuration FKs may `CASCADE`.

---

## 4. Key business rules

**Minimum stock (MOQ) & reorder**
- Each branch sets `min_stock` per product. **Low stock** when the branch's sellable
  on-hand (non-expired batches) ≤ `min_stock`; **out of stock** at 0; `min_stock = 0`
  means no alert (same as mess_soft's `reorder_level`).
- Bulk edit of min/max levels per branch (grid + Excel import); changes are audited.
- **Reorder suggestion** = `max_stock − on_hand − on_order` if `max_stock` is set,
  otherwise `2 × min_stock − on_hand − on_order`; rounded up to the product's purchase
  pack (e.g. whole boxes). "Create PO from suggestions" groups lines by preferred supplier.
- Dashboard + report: low stock / out of stock per branch, and an all-branch view for admins.

**Pricing — main list + overrides**
- The **main price list** holds the default selling price for every sellable product unit.
- An **override price list** contains only the products whose price differs. A branch can
  be assigned one override list (`branches.price_list_id`).
- Resolution at the POS for a product unit: **customer's list (corporate) → branch's
  override list → main list**.
  If a strip has no price but the tablet does, derive it from the base-unit price × pack size.
- Price can't exceed the batch MRP (setting: block or warn). Discounts at the POS are a
  separate permission and are recorded on the sale line.
- Each sale line stores the price used and the list it came from, so history never changes
  when prices do. Price list edits are audited (before → after).
- A corporate customer's list can also be a **flat discount %** off the resolved price
  instead of item prices (`price_lists.discount_percent`), which is how many panels work.

**Barcode scanning**
- **Hardware**: standard USB or Bluetooth scanners in keyboard ("HID") mode — no drivers.
  Recommend **2D imager scanners** (they also read QR and GS1 DataMatrix, see below).
- **Web POS**: a scan listener tells scanner input from typing (characters < ~30 ms apart
  ending in Enter), so scanning works **wherever the focus is**. Scan → lookup → line added
  (or quantity +1 if already in the cart) → ready for the next scan. Target < 300 ms.
- **Which pack**: the barcode maps to a product unit, so scanning a box adds a box and a
  strip barcode adds a strip; loose tablets via quantity/unit keys.
- **GS1 DataMatrix** (2D codes on many medicine packs: GTIN + batch + expiry): parsed
  (AI `01` GTIN, `10` batch, `17` expiry). At the POS the scanned batch is used instead of
  FEFO; at receiving and opening-stock entry, batch and expiry fill in automatically.
- **Unknown barcode**: POS shows "not found" with search; users with `products:edit` can
  link it to an existing product unit on the spot, or quick-add (receiving).
- **Used in**: POS, sale returns (scan item or receipt), GRN, purchase returns, opening
  stock entry, stock adjustments/counts, product lookup ("price & stock check" screen).
- **Items without a barcode**: generate internal EAN-13 codes (in-store `2…` range) and
  print **shelf/item labels** (name, price, barcode) as PDF for a label printer or A4 sheets.
- **Receipts** print a barcode/QR of the invoice number, so a return starts with one scan.
- **Web camera**: a camera button beside the scan boxes (POS, receiving, stock check, opening
  stock, sales/receipts) reads EAN/UPC, Code 128, QR and GS1 DataMatrix with zxing-wasm and
  feeds the same lookup as a scanner. Needs https:// (or localhost). For stock work and
  quiet counters — a 2D scanner stays the tool for busy tills.
- **Android**: camera scanning (ML Kit) on phones; built-in scanner on handhelds
  (keyboard or broadcast-intent mode).

**Opening stock import** (per branch, one-time at go-live, reusable for new branches)
- Excel/CSV template: product (barcode or code or name+strength+pack), unit, quantity,
  batch no., expiry, purchase cost, MRP, optional supplier and rack location.
- Upload → **validate** (unknown products with suggested matches, missing/past expiry,
  duplicates, bad quantities) → **preview** totals (items, units, stock value) → fix and
  re-upload or edit rows in-app → **post** in one transaction: creates batches and
  `stock_movements` with `source = opening`.
- Permission `stock:opening-import`; can be **locked per branch after go-live**
  (setting) so it can't be used to slip stock in later. A posted import can be reversed
  only while nothing from it has been sold.
- Can also be entered by scanning (GS1 codes fill batch/expiry) instead of a spreadsheet.

**Credit & corporate customers**
- **Credit sale** at POS: pick customer (search, `F12`, or scan their card barcode),
  payment method `credit` (or part cash + part credit). For corporate accounts, select the
  **authorised person** and optional reference (employee no., referral slip no.).
- **Credit limit check**: sale blocked if balance + this sale > limit, or if the account is
  on hold or overdue beyond its terms; `customers:credit-override` lets a manager allow it
  (logged).
- **Corporate prices**: the customer's price list or discount % applies automatically (§4 pricing).
- **Payments**: receive at any branch (cash, cheque, bank transfer, with reference);
  allocated to oldest invoices first; printed receipt.
- **Statements**: monthly statement per customer (PDF/Excel) — invoices, returns,
  payments, running balance; corporate statements broken down by authorised person.
- **Reports**: receivables ageing (0–30 / 31–60 / 61–90 / 90+), customer ledger,
  sales by customer, overdue list on the dashboard.
- Credit sales don't count toward the drawer in cash closing (like card/wallet in mess_soft);
  cash payments received from customers do.
- Opening balances for customers are entered once (ledger `opening` entry), if needed.

**Expiry**
- Expired batches can't be sold or counted as sellable stock (checked server-side on every write).
- Near-expiry windows configurable (default 30 / 60 / 90 days) → dashboard buckets and report.
- FEFO allocation at POS; a pharmacist may override to a specific batch (logged).
- Expiry write-off moves stock out with `source = expiry` and records the value lost.
- Optional block on receiving stock with < N months shelf life (setting, override with permission).

**Stock integrity** (as in mess_soft)
- Every stock/money write runs in `DB::transaction()` and locks the affected batch rows
  (`lockForUpdate()`) in a consistent order (by batch id) to avoid deadlocks.
- Stock can never go negative.
- Voids reverse the sale's exact batch movements; returns put stock back to the original batches.

**Audit** — price list changes, min/max level changes, adjustments, write-offs, voids,
returns, closings, staff/permissions, sign-ins.

---

## 5. FBR provision (not integrated yet)

Built now so integration later is a new provider, not a schema rewrite:

- **Tax data captured from day one**: `products.tax_rate` and `products.pct_code`
  (HS/PCT code, nullable); `sale_items.tax_rate, tax_amount`; `sales.subtotal,
  tax_total, total`. With rate 0 everything works as today.
- **Fiscal fields on `sales`** (all nullable): `fiscal_invoice_no`, `fiscal_status`
  (`not_required` · `pending` · `submitted` · `failed`), `fiscal_submitted_at`.
- **Branch fields**: `fbr_pos_id`, `fbr_enabled` (default false).
- **`fiscal_submissions`** table (request/response JSON, attempts, last error) — the
  outbox a future scheduler job retries from.
- **`FiscalProvider` interface** in `app/Services/Fiscal/` with `NoopFiscalProvider` bound
  in the service container now.
  After a sale commits, the sales service calls the provider; a failure never blocks or
  rolls back the sale (it's queued for retry).
- **Receipt** has an optional block for the FBR invoice no. and QR code, hidden when empty.

---

## 6. Authentication (JWT + refresh tokens)

**Tokens**
- **Access token** — JWT (HS256, secret from env; can move to RS256 later), **15 min**.
  Claims: `sub` (user id), `tv` (user's `token_version`), `sid` (session id), `iat/exp`.
  No permissions in the token — they're loaded fresh, so permission edits apply immediately.
- **Refresh token** — 256-bit random opaque string, **SHA-256 hash stored** in
  `refresh_tokens`; lifetime 30 days sliding (setting), absolute cap e.g. 90 days.

**`refresh_tokens`** — `id, user_id, family_id, token_hash, device_id (null), user_agent,
ip, created_at, last_used_at, expires_at, revoked_at, replaced_by_id`.

**Flows**
- `POST /auth/login` → `{ access_token, expires_in, user }` + refresh token.
- `POST /auth/refresh` → **rotation**: the presented token is revoked and a new one issued
  in the same `family_id`. If an already-rotated token is presented again (**reuse
  detection** — likely stolen), the whole family is revoked and the user must sign in again.
  The refresh runs in a transaction with the row locked, so two parallel refreshes can't both win.
- `POST /auth/logout` → revokes the current family. `GET /auth/sessions` +
  `DELETE /auth/sessions/:id` → see and sign out devices.
- **Immediate revocation**: deactivating a user, resetting or changing a password bumps
  `users.token_version` and revokes all refresh tokens. The `jwt` guard verifies the signature,
  then loads the user (needed anyway for permissions and branch access) and rejects if
  `tv ≠ token_version` or the user is inactive — so a kicked user is out on the next request,
  not after 15 minutes.

**Where clients keep tokens**
- **Web**: access token in memory only; refresh token in an `HttpOnly; Secure;
  SameSite=Strict` cookie scoped to `Path=/api/v1/auth`. The Axios interceptor refreshes
  once on 401 (single in-flight refresh shared by queued requests) and redirects to login if
  that fails. Since the SPA and API share an origin behind nginx, no CORS/CSRF exposure.
- **Android**: refresh token returned in the body (`X-Client: android`) and stored with
  EncryptedSharedPreferences / Android Keystore; OkHttp `Authenticator` does the refresh.

---

## 7. Android POS readiness

Built into the API from Phase 0 so the app needs **no backend changes** later (same as
mess_soft's Sunmi app):

- **All business logic on the server** — price resolution, FEFO batch allocation, tax,
  discounts limits, stock checks. Clients send intent (product unit + qty), never prices
  or batches (except a permitted manual batch override), so web and Android can't disagree.
- **Stable, versioned API** (`/api/v1`), OpenAPI spec published in CI; breaking changes
  go to `/v2`.
- **Idempotent writes**: `POST /sales`, returns and void requests take a client-generated
  `client_ref` (UUID, unique per branch). A retry after a dropped connection returns the
  original sale instead of selling twice — important on mobile data.
- **Devices**: `devices` table (name, platform, app version, branch, last seen,
  `is_active`). The app registers on first sign-in; an admin can block a lost device, which
  revokes its refresh tokens. Optional setting: lock a device to one branch.
- **App version gate**: app sends `X-App-Version`; the server returns `426 Upgrade
  Required` below a configured minimum, and the app shows the update dialog
  (APKs are built and published as GitHub Releases by `android-release.yml`, as in mess_soft;
  the server's `android` setting points phones at the release's download link).
- **Receipt data endpoint** (`GET /sales/:id/receipt`) returns everything the receipt
  needs, already formatted; the ESC/POS layout is ported to Kotlin like mess_soft's
  `EscPos.kt` — **change both when the layout changes** (noted in CONVENTIONS.md).
- **Barcode lookup** endpoint (`GET /products/lookup?barcode=` — accepts plain EAN/UPC or a
  raw GS1 string) returns the product unit, parsed batch/expiry, resolved price and
  available stock in the active branch; shared by web, hardware and camera scanners.
- **Lean payloads** for phones: POS product search is paginated and returns only what
  the grid needs.

---

## 8. Parity with desktop pharmacy software (Abuzar)

Abuzar (Abuzar Consultancy's WASEELA range, Windows desktop, around since 1994) publishes
little detail; its own site was unreachable when checked (Dec 2026). The list below comes
from competitor comparison pages (treat as indicative, not verified) plus what
Pakistani desktop pharmacy software commonly does. If a pharmacist you hire has billed on
Abuzar, **have them review it** before Phase 4 — they are the users it's meant to please.

| What staff may be used to | Source | Where it lands here |
|---|---|---|
| **Keyboard-only billing** with F-keys/shortcuts (Save, Print, Delete row, Ledger, Customer, Item history) | Competitor mockups / reviews — most-praised Abuzar trait | Web POS fully keyboard-driven: shortcut map (`Ctrl+S` save, `Ctrl+P` print, `Ctrl+D` delete row, `F1` ledger, `F12` customer, `Ctrl+H` item history), shown in a shortcuts dialog (mess_soft has `ShortcutsDialog`). Phase 4 |
| Sale grid showing **Stock, Purchase price, Sale price, Manufacturer, pack/pieces, Location** per line | Competitor mockup of "Cash Sale" screen | POS search results and lines show branch stock, price, manufacturer, pack size, rack location; purchase price only with permission. Phase 4 |
| **Customer and Patient** on the invoice | Same mockup | `sales.customer_id` (optional) + free-text `patient_name`. Phase 4 |
| **Item history** (past purchases/sales and rates of an item) | Same mockup (`Ctrl+H`) | Item history drawer: last purchases (supplier, rate, bonus, batch) and recent sales in the branch. Phase 3–4 |
| **Customer ledger / udhaar with credit limits** | HisaabPOS comparison | Credit + corporate customers (§4): ledger, limits, payment terms, corporate prices, statements, ageing. Phase 4 |
| **Party (supplier/distributor) ledger** and balance reports | HisaabPOS migration advice ("stock and party balance reports") | Supplier ledger, payments, party balance report. Phase 3 |
| Batch, expiry, **loose tablet** sale | Generic; Abuzar's support is "not publicly detailed" | Batches + FEFO + pack units (already planned) |
| **Short list** (items below reorder level) to order from distributor | Common in PK pharmacy software | Low-stock / reorder suggestions → PO per supplier (already planned) |
| Sale return, purchase return | Common | Already planned (Phases 3–4) |
| FBR POS invoicing (Abuzar reportedly lists an FBR module) | Howmuch / HisaabPOS comparisons | FBR provision (§5) |
| Works when internet drops | All comparisons — Abuzar is local | **Accepted trade-off** (central server, online only). Mitigate: reliable hosting, branch backup internet (4G dongle), fast reconnect |
| Product list in Excel | Migration guides | New store, nothing to migrate: import templates for products and prices (from distributor lists). Phase 1 |

**Where we must beat it** (the reason for this project): one central database, all
branches live, owner access from anywhere (web + Android), central product master and price
lists, server-side backups, multi-user with permissions and an audit trail.

---

## 9. Phases

Each phase ends with tests green, lint/build clean, and docs (API.md, SCHEMA.md) updated.

| # | Phase | Delivers |
|---|---|---|
| 0 | **Foundation** ✅ | Laravel scaffold (rebuild of the NestJS version), migrations, OpenAPI (Scramble), auth (JWT + refresh rotation, login/refresh/logout/me/password, sessions list), users, roles & permissions (+ Permissions page), branches + branch middleware + branch switcher, settings, activity log, seeders, Docker (api + nginx + scheduler; native MySQL over TCP, Cloudflare Tunnel — `deploy/DEPLOY.md`), `app:create-admin`, checks run locally (`composer test`, `npm run lint && npm run build`), frontend shell copied from mess_soft |
| 1 | **Catalog & pricing** ✅ | Products, pack units, generics, manufacturers, categories, suppliers, tax fields; main price list + override lists + branch assignment; **Excel import of distributor price lists** (column mapping, duplicate detection by name+strength+pack, preview before commit); product barcodes (multiple per product/pack), internal barcode generation, label printing |
| 2 | **Inventory core** ✅ | Batches, stock movements, **opening stock import per branch** (validate → preview → post, lockable), scan-to-enter with GS1 parsing, price & stock check screen, branch min/max levels (bulk grid + import), adjustments, expiry write-off, stock ledger; alerts: low stock, near-expiry, expired, out of stock |
| 3 | **Purchasing** ✅ | `supplier_products` (supplier SKU, last cost, preferred supplier), reorder suggestions (short list) → POs, GRN with batch/expiry/bonus (scan to receive), partial receipts, **quick-add product during GRN**, purchase returns, supplier ledger + payments + party balances, item history (purchases) |
| 4 | **POS & sales** ✅ | **Scanner-first POS** (scan anywhere, GS1 batch pick), search, unit selection, price resolution, FEFO, discounts, tax lines, payment methods, ESC/POS receipts (reuse mess_soft encoder), **idempotent sale submit**, returns, voids, cash closing; **keyboard shortcuts**, item history, customer & patient on invoice, **credit & corporate customers** (limits, terms, authorised persons, corporate prices, payments, statements, ageing), scan receipt to start a return; `fiscal/` module with Noop provider |
| 5 | **Dashboard & reports** ✅ | Per-branch and all-branch: sales, profit, stock valuation, low stock, near-expiry, dead/slow-moving, reorder, batch ledger, purchases by supplier, price-list comparison; Excel/PDF export |
| 6 | **Android POS** ✅ | Kotlin app on the same `/api/v1` (§7): sign-in, branch pick, POS, receipts on the built-in/BT printer, returns, void requests, today's sales, low-stock & expiry lookups; receiving, purchase orders, opening stock; dashboard and day end; updates from the server's `android` setting, APKs published by the tag-triggered `android-release.yml` workflow |
| 7 | **Later** | Stock counts; central warehouse + transfers; FBR provider; SMS/WhatsApp alerts; more screens in the Android app |

**Opening-day release = phases 0–4** (a new store can't open with half of them):
catalogue loaded → first order received with batch/expiry → billing, receipts and cash
closing, at **all three branches**. Within that, keep the scope tight — purchase orders,
label printing and customer statements/ageing can follow a few weeks after opening if time is
short; opening-stock import, GRN, scanner POS, credit sales with limits, returns and cash
closing cannot. Reports (phase 5) can follow shortly after opening — the
dashboard's low-stock and expiry alerts ship with phase 2.

Work backwards from the opening date: catalogue and opening-stock import must be usable
**2–3 weeks before opening** so each of the three branches can load products and stock, and
staff can rehearse billing on real data.

---

## 10. Open questions

1. **Opening date** — when do the three branches open (same day or staggered)? This sets
   the schedule (§9).
2. **Product list source** — which distributors/companies will you buy from? A sample of
   their Excel price list decides the import format.
3. **Hardware** — which Android device for the POS (Sunmi V2 like the canteen, another
   handheld with a built-in printer/scanner, or ordinary phones + Bluetooth printer)? For web
   counters: 1D or 2D scanners (2D recommended — reads batch/expiry from DataMatrix packs)?
4. **Corporate billing** — do corporate clients pay per invoice or on a monthly statement,
   and do they need tax/NTN on their invoices?
5. **Above-MRP price** — block, or warn and allow with permission?
