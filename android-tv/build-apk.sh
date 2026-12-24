#!/usr/bin/env bash
set -euo pipefail

project_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repository_root="$(cd "$project_dir/.." && pwd)"
signing_dir="${FRIENDS_TV_ANDROID_SIGNING_DIR:-$HOME/.config/friends-tv/android-signing}"
keystore_path="${FRIENDS_TV_ANDROID_KEYSTORE:-$signing_dir/friends-tv-release.p12}"
password_path="$signing_dir/keystore-password"
android_sdk="${ANDROID_HOME:-$HOME/.config/friends-tv/android-sdk}"
java_home="${JAVA_HOME:-/usr/lib/jvm/java-17-openjdk-amd64}"

if [[ ! -r "$keystore_path" || ! -r "$password_path" ]]; then
    printf 'Android signing files are missing or unreadable in %s\n' "$signing_dir" >&2
    exit 1
fi

export JAVA_HOME="$java_home"
export PATH="$JAVA_HOME/bin:$PATH"
export ANDROID_HOME="$android_sdk"
export ANDROID_SDK_ROOT="$android_sdk"
export FRIENDS_TV_ANDROID_KEYSTORE="$keystore_path"
export BUBBLEWRAP_KEYSTORE_PASSWORD="$(< "$password_path")"
export BUBBLEWRAP_KEY_PASSWORD="$BUBBLEWRAP_KEYSTORE_PASSWORD"

cd "$project_dir"
./gradlew --no-daemon assembleRelease

install -D -m 0644 \
    "$project_dir/app/build/outputs/apk/release/app-release.apk" \
    "$repository_root/public/downloads/friends-tv-smart-screen.apk"
