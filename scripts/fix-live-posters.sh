#!/usr/bin/env bash
set -Eeuo pipefail

script_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
app_root="$(cd -- "${script_dir}/.." && pwd)"
php_bin="${PHP_BIN:-php}"

if [[ ! -f "$app_root/artisan" || ! -f "$app_root/vendor/autoload.php" ]]; then
    printf 'Error: run this script from an installed Friends TV project.\n' >&2
    exit 1
fi

if ! command -v "$php_bin" >/dev/null 2>&1; then
    printf 'Error: PHP executable "%s" was not found. Set PHP_BIN to the DirectAdmin PHP path.\n' "$php_bin" >&2
    exit 1
fi

if ! "$php_bin" -r 'exit(extension_loaded("gd") && function_exists("imagewebp") ? 0 : 1);'; then
    printf 'Error: this PHP CLI needs GD with WebP support enabled to generate posters.\n' >&2
    exit 1
fi

if [[ ! -r "$app_root/public/images/hero/central-perk-living-room.webp" ||
      ! -r "$app_root/public/images/backgrounds/new-york-city.webp" ]]; then
    printf 'Warning: some poster artwork is missing under public/images; generated posters may use plain backgrounds.\n' >&2
fi

cd "$app_root"
printf 'Using PHP: %s\n' "$php_bin"
printf 'Generating missing or invalid episode and movie posters. Valid posters will be preserved.\n'

"$php_bin" artisan friends:generate-posters --no-interaction

printf 'Poster generation completed. Refresh the site and check the poster pages again.\n'
