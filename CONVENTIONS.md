# Conventions

How code is written in this project. Match what's here; when in doubt, copy the nearest
existing example.

## Backend (Laravel, `api/`)

**Controllers** live in `app/Http/Controllers/Api/`, validate inline with
`$request->validate([...])`, and return a Resource, an array, or `response()->json(...)`.
Business-rule failures throw `BusinessRuleException($message, $errors = [])` → 422
`{ message, errors? }` — never a 500. Logic shared by several controllers (pricing, stock,
sales) goes in `app/Services/`.

**JSON is snake_case** and shaped by `app/Http/Resources/*` (unwrapped — no `data` key).
Lists that page return the paginator with `->through(fn ($m) => (new XResource($m))->resolve())`
so the shape stays `{ data, current_page, last_page, per_page, total }`.

**Errors** leave the API as `{ message, errors? }`: 401 not signed in, 403 missing
permission or branch, 404 `Not found.`, 422 validation or rule, 429 rate limit.

**Anything that changes stock or money runs in a transaction and locks rows:**

```php
return DB::transaction(function () use ($validated, $branch) {
    $batches = $stock->lockBatches($branch, $batchIds);   // StockService, locks in id order
    $stock->remove($batches[$id], $qty, 'sale', $sale);    // writes the StockMovement, never below 0
});
```

Closures need every outer variable in `use (...)`. Lock several rows in a consistent order
(by id) to avoid deadlocks.

**Money** is integer paisa in `bigint` columns; quantities in base units; never floats for
money. Cast with `(int)` before arithmetic or JSON — MySQL returns `SUM()` as a string.
The one exception is **cost per base unit** (`decimal(14,4)` paisa on batches and
movements): round to integer paisa whenever it becomes an amount (`qty × cost`).

**Audit**: sensitive changes call `Activity::log($action, $description, $subject, $changes)`
(`App\Support\Activity`). For updates, record only what changed:

```php
$before = $branch->only(array_keys($data));
$branch->update($data);
Activity::log('branch.updated', "Updated branch {$branch->code}", $branch,
    Activity::diff($before, $branch->only(array_keys($data))));
```

Inside `DB::transaction()` the log row commits or rolls back with the change.

**History is never deleted.** Deactivate with `is_active`; history foreign keys use
`->restrictOnDelete()`; configuration (pivots, tokens) may cascade.

### Branch scoping

Routes that work inside a branch get the `branch` middleware and read the branch from
`$request->attributes->get('branch')`. Queries in those routes always filter by that
branch. Never take a branch id from the body for something the user does "here".

### Migrations

- Always reversible (`down()` undoes `up()`); `composer test` runs every migration
  up → down → up on MySQL before the tests.
- Production data will exist: add columns nullable or with defaults, backfill in the same
  migration, never rewrite history.
- They run automatically when the `api` container starts (once deployed).

### Permissions

1. Add it to `Permissions::GROUPS` (+ `ROLE_DEFAULTS`) in `app/Support/Permissions.php` —
   covers fresh installs via the seeder.
2. Once the app is live: also add a migration that `Permission::findOrCreate($name, 'api')`s
   it and grants it to existing roles (the seeder never changes existing roles, so admins'
   edits survive).
3. Protect the route with `->middleware('permission:area:action')` and register the page in
   `frontend/src/lib/navigation.ts` with the same permission.

### Tests

Feature tests in `api/tests/Feature/`, real MySQL (`pharmacy_test`, set in `phpunit.xml`).
`TestCase` seeds roles, a super-admin (`$this->admin()` headers) and branches BR1–BR3
(`$this->branches['BR1']`). Helpers: `login()`, `bearer($token, $branch)`,
`makeUser($roles, $branchCodes)`, `refreshCookie($response)`. Cover the permission (403),
the branch check, validation (422) and the happy path. Run `composer test` and
`vendor/bin/pint` before committing.

## Frontend (React, `frontend/`)

- **Pages** in `src/pages/`, lazy-loaded in `App.tsx` via `page(path, <X />)`. Register
  each page once in `src/lib/navigation.ts` (sidebar, phone tab bar and guard read it).
- **API** via `src/services/api.ts` only. Show errors with `showErrorToast(err, 'Fallback')`.
  Never store tokens in localStorage.
- **Active branch** from `useAuth().branch`; the client adds `X-Branch-Id` automatically.
  Branch-specific pages reload their data when the branch changes.
- **UI**: shadcn/ui (base-mira, **Phosphor** icons — not lucide), Tailwind 4, `cn()`.
- **Phones first**: cards below `md:`, tables from `md:` up; tap targets ≥ 36 px; page
  padding `p-3 sm:p-6`.
- **Money** with `formatPKR(paisa)` / `toPaisa(rupees)`; dates with `formatDate()` /
  `formatDateTime()` (`src/lib/format.ts`).
- **Exports**: build an `ExportDocument` and pass it to `<ExportMenu build={…} />`.

## Naming

| Thing | Style | Example |
|---|---|---|
| Tables / columns | snake_case, plural tables | `refresh_tokens.family_id` |
| JSON fields | snake_case | `branch_ids` |
| Permissions | `area:action` | `users:edit` |
| Activity actions | `area.verb` | `user.updated` |
| API paths | kebab-case | `/auth/sessions` |
| Services | `XService` in `app/Services/` | `PricingService` |
| React components / pages | PascalCase | `StaffPage.tsx` |

## Git

Branch from `master`, small focused commits with a why in the body; run `composer test`,
Pint, and the frontend lint + build before pushing.
