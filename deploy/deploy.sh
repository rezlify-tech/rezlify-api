#!/usr/bin/env bash
# Put the latest code live. Run on the server from the app folder:
#   cd /var/www/rezlify-api && bash deploy/deploy.sh
set -euo pipefail
# New files are writable by the web server's group too (it runs the queue and Reverb).
umask 002
cd /var/www/rezlify-api

echo "==> Getting the latest code"
git pull --ff-only

echo "==> Installing PHP packages"
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction

echo "==> Maintenance mode on (visitors see a short 'back soon' message)"
php artisan down --retry=15 || true

echo "==> Database changes"
php artisan migrate --force

echo "==> Caching config, routes and events"
php artisan storage:link 2>/dev/null || true
php artisan optimize

echo "==> Permissions"
sudo chown -R ubuntu:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod g+s {} +

echo "==> Restarting workers and PHP"
php artisan queue:restart
php artisan reverb:restart || true
sudo systemctl reload php8.4-fpm

php artisan up
echo "==> Live."
