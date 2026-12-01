#!/bin/bash
set -euo pipefail

# ==============================================================================
# Entrepreneurs Automation — Main Domain Split Deployment Script
#
# Security-hardened layout on cPanel:
#   - Laravel core (app, config, .env, storage, vendor) -> /home/entrepre/ea_app
#   - Web root only (public/* + split index.php)        -> /home/entrepre/public_html
# ==============================================================================

SSH_USER="${DEPLOY_SSH_USER:-entrepre}"
SSH_HOST="${DEPLOY_SSH_HOST:-entrepreneursautomation.com}"
SSH_PORT="${DEPLOY_SSH_PORT:-22}"
APP_DIR="${DEPLOY_APP_DIR:-/home/entrepre/ea_app}"
WEB_ROOT="${DEPLOY_WEB_ROOT:-/home/entrepre/public_html}"

echo "========================================="
echo "🚀 Entrepreneurs Automation Deploy"
echo "   Started: $(date)"
echo "========================================="

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR"

echo "💻 1/4 Building production frontend assets..."
if command -v npm >/dev/null 2>&1; then
    npm run build
else
    echo "⚠️  npm not found locally; uploading existing public/build."
fi

ARCHIVE_PATH="/tmp/ea_deploy_$(date +%Y%m%d_%H%M%S).tar.gz"
REMOTE_ARCHIVE="~/$(basename "$ARCHIVE_PATH")"

echo "📦 2/4 Packaging clean release archive (excluding .git, .env, *.md, tests)..."
COPYFILE_DISABLE=1 tar -czf "$ARCHIVE_PATH" \
    --exclude='.git' \
    --exclude='node_modules' \
    --exclude='vendor' \
    --exclude='.env' \
    --exclude='.env.backup' \
    --exclude='.env.production' \
    --exclude='*.md' \
    --exclude='storage/logs/*.log' \
    --exclude='storage/framework/cache/data/*' \
    --exclude='storage/framework/sessions/*' \
    --exclude='storage/framework/views/*' \
    --exclude='tests' \
    --exclude='audit_evidence_bo2' \
    --exclude='scratch' \
    --exclude='.phpunit*' \
    --exclude='.DS_Store' \
    --exclude='*/.DS_Store' \
    --exclude='public/hot' \
    --exclude='public/storage' \
    .

trap 'rm -f "$ARCHIVE_PATH"' EXIT

echo "☁️  3/4 Uploading release to ${SSH_USER}@${SSH_HOST}..."
scp -P "$SSH_PORT" "$ARCHIVE_PATH" "${SSH_USER}@${SSH_HOST}:${REMOTE_ARCHIVE}"

echo "⚙️  4/4 Extracting split layout, updating Composer & Laravel caches..."
ssh -p "$SSH_PORT" "${SSH_USER}@${SSH_HOST}" bash -s <<EOF
set -euo pipefail
mkdir -p "$APP_DIR" "$WEB_ROOT"

tar -xzf ${REMOTE_ARCHIVE} -C "$APP_DIR"
rm -f ${REMOTE_ARCHIVE}

# Sync only public/* into web root without deleting .well-known
cp -a "$APP_DIR/public/." "$WEB_ROOT/"
rm -rf "$APP_DIR/public"

# Write split front-controller pointing to ../ea_app
cat > "$WEB_ROOT/index.php" <<'PHP'
<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

if (file_exists(\$maintenance = __DIR__.'/../ea_app/storage/framework/maintenance.php')) {
    require \$maintenance;
}

require __DIR__.'/../ea_app/vendor/autoload.php';

/** @var Application \$app */
\$app = require_once __DIR__.'/../ea_app/bootstrap/app.php';
\$app->usePublicPath(__DIR__);

\$app->handleRequest(Request::capture());
PHP

cd "$APP_DIR"
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chmod -R 775 storage bootstrap/cache

if [ -f "/home/entrepre/composer.phar" ]; then
    php /home/entrepre/composer.phar install --no-dev --optimize-autoloader --no-interaction
else
    composer install --no-dev --optimize-autoloader --no-interaction
fi

php artisan migrate --force --no-interaction
php artisan db:seed --class=PermissionSeeder --force --no-interaction
php artisan db:seed --class=RoleSeeder --force --no-interaction
php artisan db:seed --class=ChannelSeeder --force --no-interaction
php artisan db:seed --class=SubscriptionPlanSeeder --force --no-interaction
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan queue:restart || true
EOF

echo "========================================="
echo "✅ Deployment Complete: https://${SSH_HOST}"
echo "========================================="
