#!/usr/bin/env bash
set -euo pipefail

bench="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$bench/../.." && pwd)"
core="$bench/vendor/johnpbloch/wordpress-core"
url="http://127.0.0.1:8089"
export WP_CLI_ALLOW_ROOT=1

if ! command -v mariadbd >/dev/null 2>&1; then
  apt-get update -qq >/dev/null
  DEBIAN_FRONTEND=noninteractive apt-get install -y -qq mariadb-server >/dev/null
fi

if ! mariadb-admin ping --silent >/dev/null 2>&1; then
  service mariadb start >/dev/null
  for _ in $(seq 1 30); do
    mariadb-admin ping --silent >/dev/null 2>&1 && break
    sleep 1
  done
fi

mariadb <<'SQL'
CREATE DATABASE IF NOT EXISTS biolinks_test;
CREATE USER IF NOT EXISTS 'bl'@'localhost' IDENTIFIED BY 'bl';
CREATE USER IF NOT EXISTS 'bl'@'127.0.0.1' IDENTIFIED BY 'bl';
GRANT ALL PRIVILEGES ON biolinks_test.* TO 'bl'@'localhost';
GRANT ALL PRIVILEGES ON biolinks_test.* TO 'bl'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

composer install --working-dir="$bench" --no-interaction --quiet

wp="$bench/vendor/bin/wp --path=$core --quiet"

if [ ! -f "$core/wp-config.php" ]; then
  $wp config create --dbname=biolinks_test --dbuser=bl --dbpass=bl --dbhost=127.0.0.1 \
    --skip-check --extra-php <<'PHP'
define('WP_DEBUG', true);
PHP
fi

mkdir -p "$core/wp-content/plugins"
ln -sfn "$repo" "$core/wp-content/plugins/biolinks"

if ! $wp core is-installed 2>/dev/null; then
  $wp core install --url="$url" --title=Bench --admin_user=admin --admin_password=admin \
    --admin_email=bench@example.test --skip-email
fi

if ! $wp plugin is-active biolinks 2>/dev/null; then
  $wp plugin activate biolinks
fi
