#!/usr/bin/env bash

set -Eeuo pipefail

script_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
app_root="$(cd -- "${script_dir}/.." && pwd)"
php_bin="${PHP_BIN:-php}"
ffmpeg_bin="${FFMPEG_BINARY:-ffmpeg}"

if [[ ! -x "$(command -v "$ffmpeg_bin" 2>/dev/null || true)" ]]; then
    printf 'Error: FFmpeg was not found. Set FFMPEG_BINARY to the FFmpeg executable.\n' >&2
    exit 1
fi

cd "$app_root"
printf 'Preparing private movies for browser playback with H.264 video and AAC audio...\n'
FFMPEG_BINARY="$ffmpeg_bin" "$php_bin" artisan friends:prepare-movies --no-interaction
