#!/bin/bash
# Docker entrypoint — wait for DB, run migrations, start services

# Wait for MySQL
echo "Waiting for MySQL..."
until mysqladmin ping -h"$DB_HOST" --silent 2>/dev/null; do
    sleep 2
done
echo "MySQL is ready."

# Run migrations. Any failure stops the application so schema drift is visible.
echo "Running migrations..."
mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" < /var/www/html/migrations/003_runtime_tables.sql
mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" < /var/www/html/migrations/004_fix_schema.sql
mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" < /var/www/html/migrations/005_business_logic_fixes.sql
mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" < /var/www/html/migrations/006_ai_sessions.sql
echo "Migrations complete."

# Start supervisord
exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
