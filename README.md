# Friends Rewatch Club

A private Laravel library for streaming MP4 episode files supplied by the owner. The application does not ship with episode records or video files.

## Requirements

- PHP 8.3 or newer with `pdo_mysql`, `fileinfo`, `mbstring`, `openssl`, and `xml`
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
6. Put MP4 files in `storage/app/private/friends/Season 01` through `Season 10`.
7. Optionally add a same-basename `.vtt` or `.srt` subtitle beside each video.
8. Run `php artisan friends:discover-episodes` to index MP4 files whose names contain a season/episode tag, such as `Friends.S05E01.720p.NF.WEB-DL.mp4`.

The scanner creates no episode rows unless matching MP4s exist. It marks removed files unavailable and skips ambiguous duplicate files for the same season and episode; resolve duplicates and run it again.
Episode covers reuse same-basename private `.poster.webp`, `.poster.jpg`, `.poster.jpeg`, or `.poster.png` sidecars. When no sidecar exists, the scanner extracts embedded JPEG/PNG MP4 cover art; FFmpeg frame generation is the fallback.

Administrators can create accounts, assign administrator access, edit account names/emails, and remove other accounts from the **Accounts** page. The last administrator cannot be demoted or deleted. New passwords must be at least 12 characters.

Administrators can upload MP4 movies from **Movies → Add movies**. Each movie requires an explicit title and description; embedded JPEG/PNG cover art is used before FFmpeg frame generation is attempted. Movie files and covers stay in private storage; the application does not seed sample movies.

## Visual assets

Image assets are kept in the owner's deployment workspace under `public/images/` and are intentionally excluded from this public repository. Upload assets you have rights to use separately; the app expects season posters and branding files at their corresponding paths.

## DirectAdmin deployment

- Prefer pointing the domain document root at the Laravel `public/` directory. Do not expose the project root, `.env`, `vendor/`, or `storage/` through `public_html`.
- If DirectAdmin does not allow changing the document root and the Laravel project is in the domain's web root, the root `.htaccess` internally routes requests into `public/`; keep the `public/.htaccess` file too. This requires LiteSpeed/Apache rewrite support and `.htaccess` overrides to be enabled. Verify the site routes through Laravel before uploading real media.
- Keep `storage/app/private/friends` outside the public document root. Videos are served only through authenticated routes and support single HTTP byte ranges for seeking.
- Configure MySQL credentials in `.env`, set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-domain`, and enable HTTPS. Set `SESSION_SECURE_COOKIE=true` when serving exclusively over HTTPS.
- Install production dependencies with `composer install --no-dev --optimize-autoloader`, build assets with `npm ci && npm run build`, and run `php artisan migrate --force`.
- Upload the generated `public/build/` directory, but never upload `public/hot`; that development marker makes production pages request assets from the local Vite server.
- Ensure `storage/` and `bootstrap/cache/` are writable by the PHP process. Do not run `storage:link` for private videos.
- Movie uploads allow files up to 2 GB. `public/.user.ini` requests `upload_max_filesize=2G`, `post_max_size=2100M`, and 30-minute input/execution limits; confirm DirectAdmin and the InterServer plan honor these values and do not impose a lower request-body limit.
- Create accounts and discover MP4s using the commands above after uploading files. No scheduled task or public file URL is required.

PHP-served video ranges use the hosting account's PHP worker and outbound bandwidth. Test a large file and seeking on the actual InterServer plan; shared-host resource limits may make a dedicated media host necessary for heavy concurrent viewing.
