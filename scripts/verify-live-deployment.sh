#!/usr/bin/env bash

set -Eeuo pipefail

php_bin="${PHP_BIN:-php}"
app_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"

cd "$app_root"

printf 'Commit: '
git rev-parse --short HEAD
printf 'Streaming controller: '
"$php_bin" artisan tinker --execute 'echo method_exists(App\Support\PrivateMediaLibrary::class, "binaryStream") ? "native-binary-ready" : "missing";'
printf 'Diagnostic route: '
"$php_bin" artisan route:list --path=manage/library/movies/{movie}/diagnostic --json
printf 'Movie routes: '
"$php_bin" artisan route:list --path=movies/{movie}/stream --json
printf 'Movie preparation source: '
grep -n 'prepare' app/Http/Controllers/Admin/MoviePreparationController.php | head -10
