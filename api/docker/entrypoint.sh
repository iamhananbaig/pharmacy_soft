#!/bin/sh
# Container start: fix storage permissions, wait for the database, migrate and add any new
# roles/permissions (app container only, when RUN_MIGRATIONS=true), cache config, run the command.
# Never runs the other seeders: they add demo data. Create users with app:create-admin.
set -e
cd /var/www/html
rm -f /tmp/ready

mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app/public
chown -R www-data:www-data storage bootstrap/cache

for var in APP_KEY JWT_SECRET; do
  eval "value=\${$var:-}"
  if [ -z "$value" ]; then
    echo "$var is not set. See deploy/DEPLOY.md (step 1)." >&2
    exit 1
  fi
done

# Wait for the database (up to ~60s)
i=0
until php -r '
  $dsn = "mysql:host=".getenv("DB_HOST").";port=".(getenv("DB_PORT") ?: 3306);
  try { new PDO($dsn.";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); }
  catch (Throwable $e) { fwrite(STDERR, $e->getMessage()."\n"); exit(1); }'; do
  i=$((i+1)); [ $i -ge 30 ] && { echo "Database not reachable at ${DB_HOST}:${DB_PORT:-3306}" >&2; exit 1; }
  echo "Waiting for database..."; sleep 2
done

if [ "$1" = "php-fpm" ] && [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  php artisan migrate --force
  # Idempotent: adds permissions/roles a new release introduces; never changes existing roles.
  php artisan db:seed --class=RolesAndPermissionSeeder --force
fi

php artisan config:cache
php artisan route:cache
php artisan view:cache >/dev/null 2>&1 || true

touch /tmp/ready
exec "$@"
