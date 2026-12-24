#!/usr/bin/env bash
set -euo pipefail

project_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repository_root="$(cd "$project_dir/.." && pwd)"
signing_dir="${FRIENDS_TV_ANDROID_SIGNING_DIR:-$HOME/.config/friends-tv/android-signing}"
keystore_path="${FRIENDS_TV_ANDROID_KEYSTORE:-$signing_dir/friends-tv-release.p12}"
password_path="$signing_dir/keystore-password"

if [[ ! -r "$keystore_path" || ! -r "$password_path" ]]; then
    printf 'Android signing files are missing or unreadable in %s\n' "$signing_dir" >&2
    exit 1
fi

export BUBBLEWRAP_KEYSTORE_PASSWORD="$(< "$password_path")"
export BUBBLEWRAP_KEY_PASSWORD="$BUBBLEWRAP_KEYSTORE_PASSWORD"

cd "$project_dir"
npx --yes @bubblewrap/cli@1.28.1 build \
    --manifest="$project_dir/twa-manifest.json" \
    --signingKeyPath="$keystore_path" \
    --signingKeyAlias=friendstv \
    --config="$signing_dir/bubblewrap-config.json"

install -D -m 0644 "$project_dir/app-release-signed.apk" "$repository_root/public/downloads/friends-tv.apk"
