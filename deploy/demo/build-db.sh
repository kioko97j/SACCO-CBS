#!/usr/bin/env bash
# Runs while the image is built: writes .env, then creates and fills the demo database.
set -euo pipefail
cd /app/backend

db_password="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
set_env() { sed -i "/^$1=/d" .env; echo "$1=$2" >> .env; }
cp .env.example .env
# "local" keeps the simulated one-time codes visible, because the demo sends no real SMS.
set_env APP_ENV local
set_env APP_DEBUG false
set_env LOG_CHANNEL stderr
set_env LOG_LEVEL warning
set_env DB_HOST localhost
set_env DB_SOCKET /run/mysqld/mysqld.sock
set_env DB_USERNAME sacco
set_env DB_PASSWORD "$db_password"
set_env SEED_DEMO_DATA true

mkdir -p /run/mysqld storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache
chown mysql:mysql /run/mysqld
mariadbd --user=mysql &
for _ in $(seq 60); do mariadb-admin ping --silent 2>/dev/null && break; sleep 1; done

mariadb <<SQL
CREATE DATABASE sacco_cbs CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'sacco'@'localhost' IDENTIFIED BY '$db_password';
GRANT ALL PRIVILEGES ON sacco_cbs.* TO 'sacco'@'localhost';
SQL

php artisan key:generate --force
php artisan migrate --seed --force
php artisan route:cache

mariadb-admin shutdown
wait
chown -R www-data:www-data storage bootstrap/cache
chown www-data:www-data .env && chmod 600 .env
