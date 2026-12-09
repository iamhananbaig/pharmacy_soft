# Pharmacy Management

POS and inventory for a multi-branch pharmacy, built on **one central database**: every
branch, user and device works on the same live data. Stock is held in batches with
expiry dates, each branch has its own minimum stock levels, and prices come from one
main price list with per-branch and per-customer overrides.

Built in phases — see [PLAN.md](PLAN.md) for the full design and roadmap.

## Status

| Phase | Scope | State |
|---|---|---|
| 0 | Foundation: auth (JWT + refresh tokens), staff, roles & permissions, branches, settings, activity log, web shell, Docker deployment, CI | **Done** |
| 1 | Catalogue & pricing (products, pack units, barcodes, price lists, distributor list import, labels) | **Done** |
| 2 | Inventory (batches, opening-stock import, price & stock check, min levels, adjustments, expiry, stock ledger, alerts) | **Done** |
| 3 | Purchasing (reorder list, POs, goods received, returns, supplier ledger) | **Done** |
| 4 | POS (scanner-first billing, returns, voids, cash closing, credit & corporate customers) | **Done** |
| 5 | Dashboard & reports | **Done** |
| 6 | Android POS | **Done** |
| 7 | Later: stock counts, warehouse + transfers, FBR, SMS/WhatsApp alerts | Not started |

## Tech stack

| Layer | Stack |
|---|---|
| Backend | Laravel 13 (PHP 8.4+), Spatie Permission, `firebase/php-jwt`, Scramble (OpenAPI) — same base as mess_soft |
| Frontend | React 19, Vite 8, TypeScript, Tailwind 4, shadcn/ui (base-mira, Phosphor icons) |
| Database | MySQL 8 — `pharmacy` for development, `pharmacy_test` for tests |
| Tests | PHPUnit feature tests against real MySQL |

## Local development

Needs PHP 8.4+, Composer, Node 24+ and a MySQL 8 server with two empty databases,
`pharmacy` and `pharmacy_test`, and a user with full rights on both.

```bash
# Backend — http://localhost:8000/api/v1  (OpenAPI docs: /api/docs, local only)
cd api
composer install
cp .env.example .env && php artisan key:generate   # then DB_*, JWT_SECRET (see the file)
php artisan migrate --seed        # roles, first super-admin, demo branches & staff
php artisan serve

# Frontend — http://localhost:5173  (proxies /api to :8000)
cd frontend
npm install
npm run dev
```

The demo seeder also adds a small catalogue (Panadol, Brufen, Augmentin…), two suppliers
and main-list prices.

Demo sign-ins (local only, password `password`):

| Email | Role | Branches |
|---|---|---|
| `admin@pharmacy.local` | super-admin | all |
| `manager@pharmacy.local` | branch-manager | BR1 |
| `pharmacist@pharmacy.local` | pharmacist | BR1, BR2 |
| `cashier@pharmacy.local` | cashier | BR3 |

## Tests & checks

```bash
cd api && composer test           # pharmacy_test: migrations up/down/up, then PHPUnit
cd api && composer lint           # Pint (vendor/bin/pint to fix)
cd frontend && npm run lint && npm run build
```

## Deployment

Docker (nginx + PHP-FPM + scheduler) behind a Cloudflare Tunnel, with the VM's native MySQL —
same layout as test_portal. Step by step: [deploy/DEPLOY.md](deploy/DEPLOY.md).

```bash
cp .env.docker.example .env      # fill in keys and database
docker compose up -d --wait
docker compose exec app php artisan app:create-admin you@pharmacy.pk
```

## Repository layout

```
api/          Laravel API (controllers, models, migrations, seeders, tests) + Dockerfile
frontend/     React SPA + Dockerfile (nginx)
android/      Kotlin app for phones
deploy/       DEPLOY.md — production setup, backups, updates
docker-compose*.yml, .env.docker.example   the production stack
PLAN.md       Design and roadmap
```

## Documentation

| File | For |
|---|---|
| [PLAN.md](PLAN.md) | What is being built and why, phase by phase |
| [API.md](API.md) | Every endpoint, its permission and payload |
| [SCHEMA.md](SCHEMA.md) | Tables, columns and foreign-key rules |
| [CONVENTIONS.md](CONVENTIONS.md) | How code is written here |
| [AGENTS.md](AGENTS.md) | Context for AI coding assistants |
| [deploy/DEPLOY.md](deploy/DEPLOY.md) | Production deployment, backups, Android updates |
