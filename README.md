# Friends TV Private Library

A private Laravel library for streaming owner-supplied MP4 movies and series episodes. The Friends catalog entry is created by the database migration; no sample episodes, movies, or video files are shipped.

## Requirements

- PHP 8.3 or newer with `pdo_mysql`, `fileinfo`, `gd` with WebP support, `mbstring`, `openssl`, and `xml`
- Composer 2
- Node.js and npm for building frontend assets
- MySQL 8 or a compatible MySQL database

This project uses Laravel 13. Confirm that your DirectAdmin PHP selector supports PHP 8.3+ and that Composer can run on your hosting account before deploying.

## Local setup

1. Copy `.env.example` to `.env` and set `APP_URL`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`.
2. Run `composer install` and `npm ci && npm run build`.
3. Generate an application key with `php artisan key:generate`.
4. Create the MySQL database and run `php artisan migrate`.
5. Create the first administrator from a terminal with `php artisan friends:create-user owner@example.com --admin`. Enter a strong password of at least 12 characters when prompted. Public registration is not available.
6. Put Friends MP4 files in `storage/app/private/friends/Season 01` through `Season 10`.
7. Optionally add a same-basename `.vtt` or `.srt` subtitle beside each video.
8. Run `php artisan friends:discover-episodes` to index MP4 files whose names contain a season/episode tag, such as `Friends.S05E01.720p.NF.WEB-DL.mp4`; it also creates posters when they are missing.

The Friends scanner creates no episode rows unless matching MP4s exist. It only updates Friends episodes, marks removed Friends files unavailable, and skips ambiguous duplicate files for the same season and episode; resolve duplicates and run it again. It does not change availability for other series.
Existing same-basename private `.poster.webp` sidecars are preserved. Missing episode or movie posters use embedded MP4 cover art first, then an FFmpeg video frame when FFmpeg is installed, and finally a branded poster built from the library artwork. Generated posters are stored beside their videos in private storage as `.poster.webp`; FFmpeg is optional, but PHP GD must support WebP.
Run `php artisan friends:generate-posters` to backfill posters for episodes and movies already in the database. The command keeps valid existing sidecars and reports any files that could not be processed.

Administrators can create accounts, assign administrator access, edit account names/emails, and remove other accounts from the **Accounts** page. The last administrator cannot be demoted or deleted. New passwords must be at least 12 characters.

Administrators manage media from **Library Studio**. Upload one movie MP4 at a time with its required title and description, and optionally add a JPG, PNG, or WebP poster; if no poster is supplied, the app generates one. Movie uploads are sent as sequential 4 MiB chunks to private staging, can retry interrupted chunks, and can resume after reselecting the same file if the page or connection is interrupted. Incomplete sessions are private to the initiating administrator and expire after seven days. Chunking improves reliability, not internet speed. To add a series, create its title, season count, and optional description/poster. When uploading episodes, choose the series, season, and episode number for each MP4; filenames do not need a season/episode code. Season and episode numbers are scoped to the series, and each series supports up to 99 seasons with up to 99 episodes per season. Episode files are stored under `storage/app/private/series/{slug}/Season ##`. Optional same-basename `.vtt` or `.srt` subtitle sidecars can be placed in that private season folder before uploading the matching MP4. Movie/series posters and all videos remain private.

TopCinema and Shoof Aflam provide movie discovery and metadata. Searches use the existing Oracle Chromium service through the SSH tunnel and CDP; set `MOVIE_SOURCE_CDP_URL` to the tunnel endpoint. Search results can be selected and their details merged. Neither metadata provider supplies an approved downloadable video, so results remain unplayable until an authorized MP4 is imported or a local file is uploaded. To enable the direct MP4 import form, set `MOVIE_AUTHORIZED_MEDIA_HOSTS` to a comma-separated list of approved exact hostnames; the administrator must confirm their right to store each video. The existing download pipeline verifies the file before publishing it in the private library. Searches are globally single-flight: a cache-backed atomic lock allows one search across users, sessions, and tabs; concurrent attempts receive HTTP 409. The lock is released when the search finishes, so the next search can start immediately. Configure `MOVIE_SOURCE_SESSION_LIMIT=1`, `MOVIE_SOURCE_SESSION_QUEUE_TIMEOUT_SECONDS=0`, and `MOVIE_SOURCE_SEARCH_LOCK_SECONDS=360` in `.env`. Use a lock-capable cache store shared by every application host.

The **Friends TV** page combines available movies and series with **All**, **Movies**, and **Series** filters and search. Friends retains its dedicated home and season pages. Viewing progress remains per user and per episode/movie; autoplay only advances within the current series.

## Visual assets

Image assets are kept in the owner's deployment workspace under `public/images/` and are intentionally excluded from this public repository. Upload assets you have rights to use separately; the app expects season posters and branding files at their corresponding paths.

## DirectAdmin deployment

- Prefer pointing the domain document root at the Laravel `public/` directory. Do not expose the project root, `.env`, `vendor/`, or `storage/` through `public_html`.
- If DirectAdmin does not allow changing the document root and the Laravel project is in the domain's web root, the root `.htaccess` internally routes requests into `public/`; keep the `public/.htaccess` file too. This requires LiteSpeed/Apache rewrite support and `.htaccess` overrides to be enabled. Verify the site routes through Laravel before uploading real media.
- Keep `storage/app/private/friends`, `storage/app/private/movies`, and `storage/app/private/series` outside the public document root. Videos are served only through authenticated routes and support single HTTP byte ranges for seeking.
- Configure MySQL credentials in `.env`, set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-domain`, and enable HTTPS. Set `SESSION_SECURE_COOKIE=true` when serving exclusively over HTTPS.
- Install production dependencies with `composer install --no-dev --optimize-autoloader`, then run `php artisan migrate --force` followed by `php artisan optimize:clear` from the Laravel application root after deploying the new release.
- Build frontend assets with `npm ci && npm run build` before release and commit `public/build/` alongside the source. Deploying that commit updates the manifest and hashed CSS/JavaScript together, so no separate asset upload is needed. Never commit or upload `public/hot`; that development marker makes production pages request assets from a local Vite server.
- To update a live DirectAdmin checkout, run `bash scripts/update-live.sh` after configuring the repository remote and PHP binary. Set `PHP_BIN=/usr/local/bin/php83` when needed. The script pulls `main`, rebuilds assets, runs migrations, and clears/rebuilds Laravel caches. It briefly enables maintenance mode and brings the site back up after the update.
- Before troubleshooting live playback, run `PHP_BIN=/path/to/php bash scripts/verify-live-deployment.sh`. It verifies the deployed commit, native stream support, and required movie diagnostic/stream routes.
- To convert uploaded movies to browser-compatible H.264/AAC MP4 playback, run `FFMPEG_BINARY=/usr/bin/ffmpeg PHP_BIN=/path/to/php bash scripts/prepare-live-movies.sh`. The command inspects every available private movie, skips compatible files, and atomically replaces unsupported or non-fast-start MP4 files. Run it while no one is watching and allow shared-host time for long conversions.
- Ensure `storage/` and `bootstrap/cache/` are writable by the PHP process. Do not run `storage:link` for private videos.
- To backfill missing or invalid posters on the live site, run `bash scripts/fix-live-posters.sh` from the Laravel project root. If DirectAdmin uses a different CLI PHP binary, set it explicitly, for example `PHP_BIN=/usr/local/bin/php83 bash scripts/fix-live-posters.sh`. The script preserves valid posters and requires GD with WebP support.
- Movie uploads allow files up to 2 GB and episode uploads up to 500 MB. `public/.user.ini` requests `upload_max_filesize=2G`, `post_max_size=2100M`, and 30-minute input/execution limits; confirm DirectAdmin and the InterServer plan honor these values and do not impose a lower request-body limit.
- Create accounts and discover MP4s using the commands above after uploading files. No scheduled task or public file URL is required.

PHP-served video ranges use the hosting account's PHP worker and outbound bandwidth. Test a large file and seeking on the actual InterServer plan; shared-host resource limits may make a dedicated media host necessary for heavy concurrent viewing.
