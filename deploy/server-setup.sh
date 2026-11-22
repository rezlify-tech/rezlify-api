#!/usr/bin/env bash
# One-time setup of a fresh Ubuntu 24.04 Lightsail server for the Rezlify API.
# Run as the default user:   sudo bash server-setup.sh
# Safe to run again: steps that are already done are skipped.
set -euo pipefail

APP_DIR=/var/www/rezlify-api
DB_NAME=rezlify
DB_USER=rezlify
PHP=8.4

if [[ $EUID -ne 0 ]]; then echo "Run with sudo: sudo bash server-setup.sh"; exit 1; fi

echo "==> Time zone (Lagos) and updates"
timedatectl set-timezone Africa/Lagos
apt-get update -y
DEBIAN_FRONTEND=noninteractive apt-get upgrade -y

echo "==> 2GB swap (stops builds and migrations running out of memory)"
if ! swapon --show | grep -q /swapfile; then
  fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile
  echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

echo "==> PHP ${PHP}, Nginx, PostgreSQL, Supervisor, Certbot"
apt-get install -y software-properties-common ca-certificates curl unzip git ufw
add-apt-repository -y ppa:ondrej/php
apt-get update -y
apt-get install -y nginx postgresql supervisor certbot python3-certbot-nginx \
  php${PHP}-fpm php${PHP}-cli php${PHP}-pgsql php${PHP}-mbstring php${PHP}-xml php${PHP}-curl \
  php${PHP}-zip php${PHP}-bcmath php${PHP}-intl php${PHP}-gd php${PHP}-opcache

echo "==> Composer"
if ! command -v composer >/dev/null; then
  curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
fi

echo "==> PHP settings (photo and delivery uploads, memory)"
cat > /etc/php/${PHP}/fpm/conf.d/99-rezlify.ini <<INI
upload_max_filesize = 26M
post_max_size = 110M
memory_limit = 256M
max_execution_time = 60
expose_php = Off
opcache.enable = 1
opcache.memory_consumption = 128
opcache.validate_timestamps = 0
INI
cp /etc/php/${PHP}/fpm/conf.d/99-rezlify.ini /etc/php/${PHP}/cli/conf.d/99-rezlify.ini
# The CLI (queue, scheduler) should pick up new code without a restart of PHP itself.
sed -i 's/opcache.validate_timestamps = 0/opcache.validate_timestamps = 1/' /etc/php/${PHP}/cli/conf.d/99-rezlify.ini
systemctl restart php${PHP}-fpm

echo "==> Database"
if ! sudo -u postgres psql -tAc "SELECT 1 FROM pg_roles WHERE rolname='${DB_USER}'" | grep -q 1; then
  DB_PASS=$(openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 28)
  sudo -u postgres psql -c "CREATE USER ${DB_USER} WITH PASSWORD '${DB_PASS}';"
  sudo -u postgres psql -c "CREATE DATABASE ${DB_NAME} OWNER ${DB_USER};"
  echo
  echo "    Database password (put it in .env as DB_PASSWORD, then delete this file):"
  echo "${DB_PASS}" | tee /root/rezlify-db-password.txt
  chmod 600 /root/rezlify-db-password.txt
  echo
else
  echo "    Database user already exists, skipping."
fi

echo "==> App folder"
usermod -aG www-data ubuntu
mkdir -p ${APP_DIR}
chown -R ubuntu:www-data ${APP_DIR}
chmod 2775 ${APP_DIR}

echo "==> Scheduler (expiring unpaid orders, auto-release, payout retries)"
cat > /etc/cron.d/rezlify <<CRON
* * * * * www-data cd ${APP_DIR} && php artisan schedule:run >> /dev/null 2>&1
CRON
chmod 644 /etc/cron.d/rezlify

echo "==> Firewall: SSH, HTTP, HTTPS only (Reverb and the database stay private)"
ufw allow OpenSSH
ufw allow 'Nginx Full'
ufw --force enable

echo
echo "Done. Next: put the code in ${APP_DIR} (see deploy/README.md, step 4)."
