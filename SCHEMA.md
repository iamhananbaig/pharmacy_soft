# Database Schema

MySQL 8, `utf8mb4`. Laravel migrations in `api/database/migrations/` (models in
`api/app/Models/`). Ids are `bigint unsigned`. Times are stored as **Asia/Karachi local
time** (no UTC conversion). Money will be **paisa** in `bigint` columns.

**Foreign keys:** history tables use `RESTRICT` — deleting something that has history is
refused, never cascaded. Configuration (pivot tables, refresh tokens) may cascade.

Framework tables (`migrations`, `cache`, `cache_locks`, `jobs`, `job_batches`,
`failed_jobs`) and Spatie's `permissions`, `model_has_roles`, `model_has_permissions`,
`role_has_permissions` are standard and only summarised below.

## users
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| name | varchar(100) | |
| email | varchar(191) | unique, stored lowercase |
| password | varchar(255) | bcrypt hash; hidden from JSON |
| is_active | bool, default 1 | deactivation bumps `token_version` and revokes refresh tokens |
| token_version | int unsigned, default 0 | carried in access tokens as `tv`; bumped on deactivate, password change/reset, "sign out everywhere" |
| last_login_at | timestamp, null | |
| created_at, updated_at | timestamp | |

## roles · permissions (Spatie Permission, guard `api`)
| Table | Notes |
|---|---|
| roles | `id, name, guard_name, is_system (bool, default 0), timestamps`. `super-admin` passes every check; `is_system` roles can't be renamed or deleted |
| permissions | `id, name (area:action), guard_name, timestamps`; catalogue in `app/Support/Permissions.php` |
| role_has_permissions | role_id → roles, permission_id → permissions (CASCADE) |
| model_has_roles | role_id, model_type (`App\Models\User`), model_id — a user's roles |
| model_has_permissions | direct permissions (unused; everything goes through roles) |

## user_branches
Pivot, primary key `(user_id, branch_id)`, both FKs `CASCADE` — the branches a user works in.

## branches
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| code | varchar(10) | unique, e.g. `BR1` (receipts, documents) |
| name | varchar(100) | |
| type | enum store · warehouse, default store | `warehouse` reserved for a future central store |
| address | varchar(255), null | |
| latitude · longitude | decimal(10,7), null | where the shop is (both or neither) |
| phone | varchar(30), null | |
| licence_no | varchar(50), null | drug sale licence |
| opening_date | date, null | when the branch opens / opened (set when it is created) |
| price_list_id | → price_lists, null | RESTRICT; the branch's override list (never the main one) |
| max_discount_percent | decimal(5,2), null | discount limit here; null = `sales.max_discount_percent` |
| fbr_pos_id | varchar(50), null | FBR provision, unused yet |
| fbr_enabled | bool, default 0 | FBR provision, unused yet |
| is_active | bool, default 1 | deactivate instead of deleting |
| created_at, updated_at | timestamp | |

## refresh_tokens
One row per issued refresh token. A session is a **family**: each refresh revokes the
presented token (`revoked_at`, `replaced_by_id`) and issues the next in the same family.
Presenting a token that already has `replaced_by_id` revokes the whole family.

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| user_id | → users | CASCADE |
| family_id | char(36) | session id (UUID); also the `sid` claim of access tokens; indexed |
| token_hash | char(64) | unique; SHA-256 hex — the token itself is never stored |
| client | enum web · android | |
| device_name, user_agent | varchar, null | |
| ip | varchar(45), null | |
| session_started_at | timestamp | copied on rotation |
| created_at | timestamp | |
| last_used_at | timestamp, null | |
| expires_at | timestamp | sliding (30 days), never past `family_expires_at` |
| family_expires_at | timestamp | absolute session limit (90 days from sign-in) |
| revoked_at | timestamp, null | old revoked/expired rows are deleted after a week (`auth:prune-tokens`, daily) |
| replaced_by_id | bigint, null | the token this one was rotated into |

## settings
| Column | Type | Notes |
|---|---|---|
| key | varchar(50) | primary key; `general` |
| value | json | merged over `Setting::DEFAULTS` |
| updated_at | timestamp | |

## activity_logs
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| user_id | → users, null | SET NULL; null for failed sign-ins |
| branch_id | → branches, null | SET NULL; the active branch for branch-scoped actions |
| action | varchar(60) | `area.verb`, e.g. `user.updated`; indexed |
| subject_type, subject_id | varchar(60) / bigint, null | e.g. `User`, 12; indexed together |
| description | varchar(255) | human-readable |
| changes | json, null | `{ field: { from, to } }` |
| ip | varchar(45), null | |
| created_at | timestamp | indexed; no updated_at |

## generics · manufacturers · categories
Same shape: `id, name varchar(150) unique, is_active (default 1), timestamps`.

## suppliers
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| name | varchar(150) | unique |
| contact_person | varchar(100), null | |
| phone | varchar(30), null | |
| email | varchar(191), null | |
| address | varchar(255), null | |
| ntn | varchar(30), null | |
| payment_terms_days | smallint unsigned, default 0 | 0 = cash |
| notes | varchar(500), null | |
| is_active | bool, default 1 | |
| created_at, updated_at | timestamp | |

## sequences
Named counters, bumped under `lockForUpdate` (`App\Support\Sequence`).

| Column | Type | Notes |
|---|---|---|
| name | varchar(50) | primary key: `product_code`, `internal_barcode`, and per branch `po.{id}`, `grn.{id}`, `pr.{id}`, `pay.{id}`, `ret.{id}`, `rcp.{id}` (→ `PO-BR1-00001`…), sale invoices `inv.{id}.{YYMM}` (→ `IW-BR1-2612-1`, restarting monthly), `customer_code` |
| value | bigint unsigned | last number handed out |

## products
Global catalogue (every branch). Never deleted — `is_active`.

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| code | varchar(20) | unique; `P00001` from `sequences.product_code` unless given |
| name | varchar(150) | brand name; indexed |
| strength | varchar(50), null | `500mg`, `120mg/5ml` |
| dosage_form | varchar(30), null | one of `Product::DOSAGE_FORMS` |
| match_key | varchar(200) | indexed; `CatalogText::matchKey(name, strength)`, set on save — import duplicate detection |
| generic_id · manufacturer_id · category_id | → lookups, null | RESTRICT |
| allow_loose_sale | bool, default 1 | may sell the base unit alone |
| is_discountable | bool, default 1 | off: no line / bill discount or bill offer at the till (deals naming it still apply) |
| is_prescription | bool, default 0 | Rx only |
| tax_rate | decimal(5,2), default 0 | FBR provision (sales tax %) |
| pct_code | varchar(20), null | FBR provision (PCT/HS code) |
| notes | varchar(500), null | |
| is_active | bool, default 1 | |
| created_at, updated_at | timestamp | |

## product_units
Pack hierarchy. Stock (Phase 2) is held in base units (multiplier 1).

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| product_id | → products | RESTRICT |
| name | varchar(30) | Tablet, Strip, Box, Bottle… |
| multiplier | int unsigned | base units in this pack; unique per product |
| is_purchase_unit | bool | exactly one active per product (the pack you buy in) |
| is_sale_unit | bool, default 1 | |
| is_active | bool, default 1 | units removed from a product are deactivated, not deleted |
| created_at, updated_at | timestamp | |

## product_barcodes
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| product_id | → products | RESTRICT |
| product_unit_id | → product_units | CASCADE; the pack the code is printed on |
| barcode | varchar(64) | unique across all products |
| type | enum manufacturer · gs1 · internal | `internal` = in-store EAN-13 `20…` from `sequences.internal_barcode` |
| created_at | timestamp | |

## price_lists
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| name | varchar(100) | unique |
| is_main | bool, default 0 | exactly one — created by the migration |
| discount_percent | decimal(5,2), null | override lists only: % off for products the list doesn't price |
| is_active | bool, default 1 | inactive lists are ignored by pricing; the main list is always active |
| created_at, updated_at | timestamp | |

## price_list_items
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| price_list_id | → price_lists | CASCADE |
| product_unit_id | → product_units | CASCADE |
| price | bigint unsigned | paisa; unique `(price_list_id, product_unit_id)` |
| updated_by | → users, null | SET NULL |
| created_at, updated_at | timestamp | |

Sales (Phase 4) snapshot the price and list used, so editing a price never changes history.

## batches
Stock of one product in one branch per batch no. + expiry. Change `qty_on_hand` only
through `StockService` (it writes the movement).

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| branch_id · product_id | → branches / products | RESTRICT |
| batch_no | varchar(50), default '' | |
| expiry_date | date, null | null = doesn't expire; expired = before today |
| mfg_date | date, null | |
| qty_on_hand | int unsigned | base units; never negative |
| reserve_qty | int unsigned | of it, in the back store (branches with `has_back_store`); the rest is on the shelf |
| unit_cost | decimal(14,4) | **paisa per base unit** (fractions kept); weighted average when stock is added |
| mrp | decimal(14,4), null | paisa per base unit |
| supplier_id | → suppliers, null | RESTRICT |
| created_at, updated_at | timestamp | |

Unique `(branch_id, product_id, batch_no, expiry_date)`; index `(branch_id, expiry_date)`.

## stock_movements
Append-only ledger, one row per batch per change.

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| branch_id · batch_id · product_id | → … | RESTRICT |
| source | enum | opening · grn · sale · sale-return · void · adjustment · expiry · purchase-return · count · transfer-out · transfer-in |
| qty | int | signed, base units |
| balance_after | int unsigned | the batch's quantity after this movement |
| unit_cost | decimal(14,4) | paisa per base unit at the time |
| reference_type, reference_id | varchar(40) / bigint, null | the document: `StockImport`, `StockAdjustment`, later `Sale`, `Grn`… indexed |
| note | varchar(255), null | |
| user_id | → users, null | SET NULL |
| created_at | timestamp | index `(branch_id, product_id, created_at)` |

## branch_products
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| branch_id · product_id | → … | CASCADE (configuration); unique pair |
| min_stock | int unsigned, default 0 | base units; low stock when 0 < sellable ≤ min; 0 = no alert |
| max_stock | int unsigned, null | reorder target for the short list (else 2 × min) |
| rack | varchar(30), null | shelf location |
| created_at, updated_at | timestamp | |

## stock_adjustments
The header of a manual change or expiry write-off; its lines are the movements with
`reference_type = 'StockAdjustment'`.

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| branch_id | → branches | RESTRICT |
| reason | enum damaged · lost · found · correction · expired · count · other | `expired` = write-off; `count` = shelf count differences |
| note | varchar(500), null | |
| value | bigint | signed paisa at cost |
| user_id | → users, null | SET NULL |
| created_at, updated_at | timestamp | index `(branch_id, created_at)` |

## stock_imports · stock_import_rows
Opening stock per branch. `stock_imports`: `id, branch_id (RESTRICT), status (draft ·
posted · reversed), name, created_by, posted_by, posted_at, reversed_by, reversed_at,
timestamps`. Drafts may be deleted (their rows cascade); posted imports stay.

| stock_import_rows | Type | Notes |
|---|---|---|
| id | bigint | |
| stock_import_id | → stock_imports | CASCADE |
| row_no | int unsigned | spreadsheet row (or next number when scanned) |
| raw | json, null | what the file said + problems found while matching; null once edited by hand |
| product_id · product_unit_id | → …, null | RESTRICT |
| batch_no | varchar(50) | |
| expiry_date | date, null | |
| quantity | int unsigned | in `product_unit` |
| unit_cost · mrp | bigint unsigned, null | paisa per `product_unit` |
| rack | varchar(30), null | copied to `branch_products.rack` on post |
| errors · warnings | json, null | recomputed after every change |
| batch_id | → batches, null | set on post |
| created_at, updated_at | timestamp | |

## supplier_products
What each supplier sells us. Global (not per branch); updated when a GRN is posted.

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| supplier_id · product_id | → … | CASCADE (configuration); unique pair |
| supplier_sku | varchar(50), null | the supplier's own code |
| last_cost | decimal(14,4), null | last trade price, paisa per **base unit** (before discount / bonus) |
| last_discount_percent | decimal(5,2), null | |
| last_received_at | date, null | invoice date of that price; an older invoice posted later doesn't overwrite it |
| is_preferred | bool, default 0 | at most one per product (enforced in code); drives the short list. Set on the first delivery if the product has none |
| created_at, updated_at | timestamp | index `(product_id, is_preferred)` |

## purchase_orders · purchase_order_items
`purchase_orders`: `id, branch_id (RESTRICT), supplier_id (RESTRICT), number (unique),
status (draft · sent · partial · received · closed · cancelled), expected_date, notes,
created_by, sent_at, timestamps`. Open = draft, sent, partial: their outstanding quantity
counts as **on order**.

| purchase_order_items | Type | Notes |
|---|---|---|
| id | bigint | |
| purchase_order_id | → purchase_orders | CASCADE (items are replaced while nothing has arrived) |
| product_id · product_unit_id | → … | RESTRICT |
| quantity · bonus_qty | int unsigned | in `product_unit` |
| unit_cost | bigint unsigned, null | expected rate, paisa per `product_unit` |
| received_qty | int unsigned | **base units** received on posted GRNs (paid units only) |
| created_at, updated_at | timestamp | |

## grns · grn_items
Goods received. `grns`: `id, branch_id, supplier_id, purchase_order_id (null) (all
RESTRICT), number (unique), status (draft · posted · reversed), supplier_invoice_no,
invoice_date, discount (invoice-level, spread over the lines' cost), other_charges (owed,
not stock cost, e.g. advance tax), total (payable, set on post), notes, created_by,
posted_by, posted_at, reversed_by, reversed_at, timestamps`. Index `(supplier_id,
supplier_invoice_no)` for the duplicate-invoice check. Drafts may be deleted.

| grn_items | Type | Notes |
|---|---|---|
| id | bigint | |
| grn_id | → grns | CASCADE |
| product_id · product_unit_id | → … | RESTRICT |
| purchase_order_item_id | → purchase_order_items, null | SET NULL |
| batch_no | varchar(50) | |
| expiry_date | date, null | |
| quantity · bonus_qty | int unsigned | paid and free, in `product_unit` |
| unit_cost | bigint unsigned, null | trade price, paisa per `product_unit` |
| discount_percent | decimal(5,2) | line discount |
| mrp | bigint unsigned, null | paisa per `product_unit` |
| base_cost | decimal(14,4), null | set on post: paisa per base unit after discounts, spread over paid + free units |
| batch_id | → batches, null | set on post |
| created_at, updated_at | timestamp | |

## purchase_returns · purchase_return_items
Stock sent back to a supplier; posted when created (`purchase-return` movements).
`purchase_returns`: `id, branch_id, supplier_id (RESTRICT), number (unique), reason
(expired · near-expiry · damaged · wrong-item · excess · other), notes, total (credit,
paisa), created_by, timestamps`. Items: `purchase_return_id (CASCADE), batch_id,
product_id, product_unit_id (RESTRICT), quantity (in the unit), unit_price, amount`.

## supplier_payments
`id, branch_id, supplier_id (RESTRICT), number (unique), payment_date, amount, method
(cash · cheque · bank · other), reference, notes, created_by, voided_at, voided_by,
void_reason, timestamps`. Never deleted — a mistake is voided (a `payment-void` ledger entry
adds it back).

## supplier_ledger_entries
What each branch owes each supplier. Append-only; balance = `SUM(amount)`.

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| branch_id · supplier_id | → … | RESTRICT |
| entry_date | date | invoice / payment date |
| type | enum opening · grn · grn-reversal · payment · payment-void · return · adjustment | |
| amount | bigint | signed paisa; + = owed more |
| description | varchar(255) | |
| reference_type · reference_id | varchar(40) · bigint, null | `Grn`, `SupplierPayment`, `PurchaseReturn` |
| created_by | → users, null | SET NULL |
| created_at | timestamp | index `(branch_id, supplier_id, entry_date)` |

## customers · customer_contacts
`customers` (global): `id, code (unique, C00001), type (credit · corporate), name, phone,
cnic, ntn, address, credit_limit (bigint paisa, null = no limit), payment_terms_days,
price_list_id (→ price_lists, SET NULL — corporate rates), is_on_hold, notes, is_active,
timestamps`. `customer_contacts`: people who may buy on an account — `customer_id
(CASCADE), name, employee_no, phone, monthly_limit, is_active, timestamps`.

## sales
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| branch_id | → branches | RESTRICT |
| number | varchar(30) | unique, `IW-BR1-2612-1` (prefix from `sales.invoice_prefix`, year + month, monthly counter) |
| client_ref | uuid | idempotency key from the till; unique per branch |
| user_id | → users | the cashier (RESTRICT) |
| customer_id · customer_contact_id | → …, null | |
| price_list_id | → price_lists, null | customer's list used |
| discount_request_id | → discount_requests, null | the manager's approval the discount relied on |
| patient_name · doctor_name · reference · notes | varchar, null | |
| subtotal · discount_total · tax_total | bigint | paisa; tax is inside the prices |
| bill_discount_type · bill_discount_value | varchar(10) · decimal(12,2), null | discount on the whole bill: `percent` (value %) or `amount` (value paisa) |
| rounding | int | to the whole rupee |
| total | bigint | |
| credit_amount | bigint | part put on the customer's account |
| amount_received · change | bigint | cash tendered / given back |
| voided_at · voided_by | | voided sales stay |
| fiscal_invoice_no · fiscal_status · fiscal_submitted_at | | FBR provision; `not_required` while Noop |
| created_at, updated_at | timestamp | indexes `(branch_id, created_at)`, `(user_id, created_at)`, `(customer_id, created_at)` |

## sale_items · sale_item_batches · sale_payments
`sale_items`: `sale_id (CASCADE), product_id, product_unit_id, quantity (in the unit),
base_qty, unit_price, price_list_id, price_source (customer · branch · main),
discount_percent (the line's own), discount_amount (own + bill share + deals), deal_discount (the deals' part), bill_discount (its share of the bill discount), tax_rate, tax_amount, total, cost (at batch cost),
above_mrp, scanned_batch_id (a batch sticker scanned when the system had none of that batch left), returned_qty (base units)`. `sale_item_batches`: which batches a line came
from — `sale_item_id, batch_id (RESTRICT), qty, returned_qty, unit_cost (decimal 14,4)`.
`sale_payments`: `sale_id, method (cash · card · jazzcash · easypaisa · bank_transfer ·
credit), amount, reference`.

## sale_returns · sale_return_items
`sale_returns`: `branch_id, sale_id (RESTRICT), number (RET-…), client_ref (unique per
branch), reason, refund_method, total, user_id, timestamps`. Items: `sale_return_id,
sale_item_id, base_qty, amount`. Stock goes back with `sale-return` movements. `rounding` (signed paisa): a cash refund is paid in whole rupees when bills are rounded — `total` is what was paid out, the items keep the exact amounts.

## sale_deals
`sale_id (CASCADE), deal_id (RESTRICT), name, discount` — what each deal took off a sale.

## deals · deal_items
`deals`: `name, type (buy_get · product_off · bundle · bill_off), is_active, starts_on, ends_on,
branch_ids (json, null = every branch), buy_qty, get_qty, percent, amount (paisa: off each
pack / off the bill / bundle price), min_total, notes, created_by, timestamps`. `deal_items`:
`deal_id (CASCADE), product_id, product_unit_id (RESTRICT), quantity, role (buy · get)`.

## held_bills
`branch_id, user_id, label, payload (json: the till's draft), item_count, total, timestamps` —
bills parked at the till; dropped after 3 days.

## discount_requests
`branch_id, requested_by, client_ref (the bill), customer_id, items (json: what the till
sent), lines (json: as the manager sees it), gross, discount, limit_percent, note, status
(pending · approved · rejected · used · cancelled), bill_discount (json), reviewed_by, review_note, reviewed_at,
sale_id, timestamps`.

## void_requests
`sale_id, requested_by, reason, status (pending · approved · rejected), reviewed_by,
review_note, reviewed_at, timestamps`. Approval puts stock back (`void` movements).

## customer_ledger_entries · customer_payments
Ledger (append-only, all branches): `customer_id, branch_id, customer_contact_id,
entry_date, type (opening · sale · sale-void · return · payment · payment-void ·
adjustment), amount (signed; + = owes more), description, reference_type/id, created_by,
created_at`. Payments: `branch_id, customer_id, number (RCP-…), payment_date, amount,
method, reference, notes, created_by, voided_at/by, void_reason, timestamps`.

## cash_closings
One row per counted shift: branch × day × cashier × `shift` (1, 2, … — unique). A shift
covers what was entered after `period_from` (exclusive; null = start of the day, = the previous
shift's `period_to`) up to `period_to` (the closing time). `sales_count, gross_amount,
voided_count, voided_amount, refunds (cash), receipts (cash on accounts), payouts, credit_amount,
non_cash_amount, expected_cash (= cash sales − refunds + receipts − payouts), opening_float,
counted_cash, denominations (json, note value → count; null = total typed), variance (= counted − float − expected),
card_count / card_amount (card payments at the till in the shift), card_slips (counted), card_settled
(card machine's settlement report total), card_variance (= settled − card_amount; null = not checked), note,
closed_by, timestamps`.

## fiscal_submissions
Outbox for a future FBR provider: `sale_id, provider, status (pending · submitted ·
failed), attempts, request, response (json), last_error, timestamps`. Unused while the
provider is `NoopFiscalProvider`.

## accounts
The chart of accounts (one tree for every branch). `code (unique), name, type (asset ·
liability · equity · income · expense), parent_id (→ accounts, RESTRICT), is_group,
system_key (unique, null — accounts the app posts to: receivables, payables, inventory,
sales, sales_returns, sales_tax, cogs, rounding, stock_loss, expired_stock,
purchase_return_diff, advance_tax, capital, drawings, opening_balances, retained_earnings,
cash_over_short, and the cash / bank / wallet / expense groups), kind (general · cash · bank
· wallet), branch_id (→ branches, unique, RESTRICT — set on a branch's cash account, made
when the branch is created), bank_name, account_number, description, is_active, timestamps`.
Groups only add up; entries post to the others. Starting chart: `App\Support\ChartOfAccounts`.

## journal_entries · journal_lines
Vouchers; never edited or deleted (a mistake is reversed by another entry).
`journal_entries`: `number (unique, JV-YYMM-n), entry_date, branch_id (RESTRICT), type
(opening · journal · expense · transfer · capital · drawings · reversal, and the automatic
ones), memo, payee, reference, source_type · source_id (the document an automatic entry came
from), reversal_of_id (→ journal_entries, unique), drawer_user_id (→ users: paid from that
cashier's drawer), total (paisa), created_by, timestamps`. `journal_lines`: `journal_entry_id
(CASCADE), account_id · branch_id (RESTRICT), entry_date (copied for ledger queries), debit ·
credit (bigint paisa, one of them 0), memo`. Indexes `(account_id, entry_date)`, `(branch_id,
account_id, entry_date)`.

`supplier_payments.account_id` / `customer_payments.account_id` (→ accounts, null): the bank or
wallet a payment went through; `supplier_payments.drawer_user_id` (→ users, null): cash out of that
cashier's drawer; `cash_closings.payouts`: what left the drawer that day (in `expected_cash`).

`sales.journal_entry_id` / `sales.void_journal_entry_id` / `sale_returns.journal_entry_id` (→ journal_entries,
null): the daily sales / voids / refunds voucher that holds the bill, its void or the return (null =
not posted yet, or before the books start).

`sale_payments.fee` (paisa): what the bank / provider keeps of a card or wallet payment, at the
method's % on the day of the sale. `settlements`: `number (unique, STL-YYMM-n), method,
clearing_account_id · bank_account_id (→ accounts), settlement_date, received, written_off,
reference, notes, journal_entry_id, created_by, reversed_at, reversed_by, timestamps` — a payout
from the bank; `settlement_days`: `settlement_id (CASCADE), branch_id, date, amount` — how much of
each branch-day's takings it covered (a day may be covered by several payouts).

Accounts settings live in `settings` under the key `accounts` (`start_date`,
`locked_through`, `method_accounts`, `method_fees`) — read through `App\Support\AccountsConfig`, not the
general settings API.

