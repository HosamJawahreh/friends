#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

PHP_BIN="${PHP_BIN:-php}"

"$PHP_BIN" artisan down --secret="${APP_DOWN_SECRET:-friends-live-update}"
trap '"$PHP_BIN" artisan up >/dev/null 2>&1 || true' EXIT

git pull --ff-only origin main
npm ci
npm run build
"$PHP_BIN" artisan migrate --force
"$PHP_BIN" artisan optimize:clear
"$PHP_BIN" artisan optimize

"$PHP_BIN" artisan up
