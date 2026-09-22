#!/bin/bash
# Switch api.worldwideadverts.info from zainiii163/tearence_backend
# to MGNITLTD/worldwideadverts-backend (run ON THE HOSTINGER SERVER).
set -euo pipefail

APP_DIR="${APP_DIR:-$HOME/domains/api.worldwideadverts.info/public_html}"
KEY_FILE="${KEY_FILE:-$HOME/.ssh/id_ed25519_wwa_backend}"
REPO="git@github.com:MGNITLTD/worldwideadverts-backend.git"

echo "==> App dir: $APP_DIR"
cd "$APP_DIR"

if [ ! -f .env ]; then
  echo "ERROR: .env missing — aborting."
  exit 1
fi

echo "==> Backing up .env"
cp .env ".env.backup.$(date +%Y%m%d%H%M%S)"

if [ ! -f "$KEY_FILE" ]; then
  echo "==> Creating deploy key: $KEY_FILE"
  ssh-keygen -t ed25519 -N "" -C "wwa-api-hostinger" -f "$KEY_FILE"
  echo ""
  echo "ADD THIS DEPLOY KEY to GitHub → MGNITLTD/worldwideadverts-backend → Settings → Deploy keys (read-only):"
  cat "${KEY_FILE}.pub"
  echo ""
  echo "Then re-run this script."
  exit 0
fi

mkdir -p "$HOME/.ssh"
if ! grep -q "Host github.com-mgnit" "$HOME/.ssh/config" 2>/dev/null; then
  cat >> "$HOME/.ssh/config" <<EOF

Host github.com-mgnit
  HostName github.com
  User git
  IdentityFile $KEY_FILE
  IdentitiesOnly yes
EOF
  chmod 600 "$HOME/.ssh/config"
fi

GIT_SSH_URL="git@github.com-mgnit:MGNITLTD/worldwideadverts-backend.git"

echo "==> Setting origin to MGNITLTD"
git remote set-url origin "$GIT_SSH_URL"

echo "==> Fetching MGNITLTD main"
GIT_SSH_COMMAND="ssh -i $KEY_FILE -o IdentitiesOnly=yes" git fetch origin main

echo "==> Resetting to origin/main (keeps .env)"
git reset --hard origin/main

echo "==> Composer + Laravel optimize"
composer config audit.block-insecure false
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan storage:link || true
php artisan route:clear
php artisan config:clear
php artisan cache:clear
php artisan config:cache
php artisan route:cache
chmod -R 775 storage bootstrap/cache

echo "==> Done. Verify:"
echo "curl -s https://api.worldwideadverts.info/api/v1/health"
