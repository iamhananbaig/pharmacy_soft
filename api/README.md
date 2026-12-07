# Pharmacy API

Laravel 13 (PHP 8.4+) + MySQL 8. See the repository root [README](../README.md),
[API.md](../API.md), [SCHEMA.md](../SCHEMA.md) and [CONVENTIONS.md](../CONVENTIONS.md).

```bash
composer install
cp .env.example .env && php artisan key:generate   # fill in DB_* and JWT_SECRET
php artisan migrate --seed
php artisan serve           # http://localhost:8000/api/v1 · docs at /api/docs
composer test               # uses the pharmacy_test database
```
