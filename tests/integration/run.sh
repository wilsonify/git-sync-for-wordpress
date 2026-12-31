#!/usr/bin/env bash
# Run GitSync integration tests against real WordPress, WooCommerce and
# PostgreSQL through pg4wp, using throwaway Docker containers.
#
# Requirements: Docker and the shop WordPress image (local or pullable):
#   WORDPRESS_IMAGE=ghcr.io/wilsonify/renewed-renaissance-woocommerce:php8.4.29-wp7.2-wc11.4.1-20261226-pg4wp
# The image in renewed-renaissance-woocommerce includes WordPress 7.2,
# WooCommerce 11.4.1 and pg4wp. Set WORDPRESS_IMAGE to another image with the
# same contents to run elsewhere.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
IMAGE="${WORDPRESS_IMAGE:-ghcr.io/wilsonify/renewed-renaissance-woocommerce:php8.4.29-wp7.2-wc11.4.1-20261226-pg4wp}"
PG_IMAGE="${POSTGRES_IMAGE:-postgres:16-alpine}"
PG_NAME="gitsync-it-pg"
WP_NAME="gitsync-it-wp"
NET_NAME="gitsync-it-net"

if ! command -v docker >/dev/null 2>&1; then
  echo "docker is required for the integration harness" >&2
  exit 2
fi

cleanup() {
  if [[ "${KEEP_HARNESS:-0}" != "1" ]]; then
    docker rm -f "$WP_NAME" "$PG_NAME" >/dev/null 2>&1 || true
    docker network rm "$NET_NAME" >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

docker rm -f "$WP_NAME" "$PG_NAME" >/dev/null 2>&1 || true
docker network rm "$NET_NAME" >/dev/null 2>&1 || true
docker network create "$NET_NAME" >/dev/null

docker run -d --name "$PG_NAME" --network "$NET_NAME" \
  -e POSTGRES_PASSWORD=wordpress -e POSTGRES_USER=wordpress -e POSTGRES_DB=wordpress \
  "$PG_IMAGE" >/dev/null

CONFIG_EXTRA="define('WP_HOME','http://gitsync.test'); define('WP_SITEURL','http://gitsync.test'); define('WP_CACHE', false); define('WP_REDIS_DISABLED', true); define('DISABLE_WP_CRON', true);"

docker run -d --name "$WP_NAME" --network "$NET_NAME" \
  --entrypoint sh \
  -e WORDPRESS_DB_HOST="$PG_NAME:5432" \
  -e WORDPRESS_DB_NAME=wordpress \
  -e WORDPRESS_DB_USER=wordpress \
  -e WORDPRESS_DB_PASSWORD=wordpress \
  -e WORDPRESS_TABLE_PREFIX=wp_ \
  -e WORDPRESS_CONFIG_EXTRA="$CONFIG_EXTRA" \
  -v "$ROOT:/opt/gitsync:ro" \
  "$IMAGE" -c 'sleep infinity' >/dev/null

if [[ -d "$ROOT/../renewed-renaissance-content" ]]; then
  REAL_REPO=1
else
  REAL_REPO=0
fi

echo "Waiting for PostgreSQL through WordPress..."
ready=0
for _ in $(seq 1 60); do
  if docker exec "$WP_NAME" php -r '
    $conn = @pg_connect("host=gitsync-it-pg port=5432 user=wordpress password=wordpress dbname=wordpress");
    exit($conn ? 0 : 1);
  ' >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 1
done
if [[ "$ready" != "1" ]]; then
  echo "PostgreSQL did not become ready" >&2
  docker logs "$PG_NAME" >&2 || true
  exit 1
fi

docker exec "$WP_NAME" sh -ec '
  rm -f /var/www/html/wp-content/object-cache.php
  wp --allow-root --path=/var/www/html core install \
    --url=http://gitsync.test --title="GitSync Integration" \
    --admin_user=admin --admin_password=password --admin_email=admin@example.com --skip-email >/dev/null
  rm -rf /var/www/html/wp-content/plugins/git-sync-for-wordpress
  mkdir -p /var/www/html/wp-content/plugins/git-sync-for-wordpress
  cp -a /opt/gitsync/git-sync.php /opt/gitsync/includes /opt/gitsync/assets /var/www/html/wp-content/plugins/git-sync-for-wordpress/
  wp --allow-root --path=/var/www/html plugin activate git-sync-for-wordpress/git-sync.php
  wp --allow-root --path=/var/www/html plugin activate woocommerce >/dev/null
  wp --allow-root --path=/var/www/html option update permalink_structure "/%postname%/" >/dev/null
  wp --allow-root --path=/var/www/html rewrite flush >/dev/null || true
  rm -rf /opt/content /opt/real-content
  mkdir -p /opt/content
  cp -a /opt/gitsync/tests/fixtures/content/. /opt/content/
'

if [[ "$REAL_REPO" = "1" ]]; then
  docker cp "$ROOT/../renewed-renaissance-content/." "$WP_NAME:/opt/real-content" >/dev/null
fi

echo "Running integration scenarios..."
docker exec \
  -e GITSYNC_REPO_DIR=/opt/content \
  -e GITSYNC_NO_FETCH=1 \
  -e GITSYNC_REWRITE_ORIGINS="https://www.renewed-renaissance.com,https://shop.renewed-renaissance.com" \
  -e REAL_CONTENT_AVAILABLE="$REAL_REPO" \
  "$WP_NAME" php /opt/gitsync/tests/integration/run.php
