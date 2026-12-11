# WPMovieLibrary TMDb relay

Small PHP service behind `https://api.wplibraries.com`. It lets WPMovieLibrary
fetch movie data from TMDb without each site registering its own API key.

- `/api/...`: the historical routes of WPMovieLibrary 2.x, unchanged, so
  existing installs work again without an update.
- `/3/...`: a whitelisted subset of the TMDb v3 API, for later versions.
- `/`, `/privacy`: home and privacy policy pages (linked from the plugin
  readme, as WordPress.org requires for external services).
- `/stats?token=...`: usage statistics (`&format=json` for JSON).

No framework, no Composer, no database server. PHP 8.1+ with `curl`,
`pdo_sqlite` and `zlib`.

## What it stores

- TMDb responses, gzipped on disk (`storage/cache`), fresh for 1 to 7 days,
  then kept as a fallback for TMDb outages until `cache_max_age` (30 days).
  The cache is trimmed to `cache_max_mb` (50 MB).
- Usage statistics in SQLite (`storage/relay.sqlite`): per site URL (taken
  from the User-Agent WordPress sends), WordPress and plugin versions, first
  and last day of use, request counts per day. Daily rows are purged after
  `stats_retention_days`.
- Rate limit counters keyed by a hash of the client IP salted with a random
  key renewed every day. IP addresses are never stored.

Keep `/privacy` in line with any change here.

## Install

1. Copy the whole directory to the server.
2. Point the web root of the domain to `public/` (OVH shared hosting: set the
   multisite "root folder" to `.../public`). Code, configuration and storage
   then stay out of reach.
3. `cp config.sample.php config.php` and fill in at least the TMDb token or
   key, `stats_token` (`openssl rand -hex 24`), `operator_name` and
   `contact_email`. `chmod 600 config.php`.
4. Make `storage/` writable by PHP.
5. Enable HTTPS (Let's Encrypt).

### OVH shared hosting (FTP only)

1. In the OVH manager, *Multisite*: add `api.wplibraries.com` with the root
   folder `relay/public`, and tick SSL (Let's Encrypt). Set PHP 8.x in
   `.ovhconfig` or the manager.
2. Upload by FTP into `relay/`: `public/`, `src/`, `config.sample.php` and
   your `config.php`. No `tests/`, no `.git`.
3. `relay/storage/` is created on the first request (OVH runs PHP as the
   FTP user, so it can write there).
4. Check `https://api.wplibraries.com/`, `/privacy`,
   `/api/movie/550` and `/stats?token=...`.

The disk quota of small plans is the limit to watch: keep `cache_max_mb`
well under it.

### Other servers

Check that the PHP version used by the site has `pdo_sqlite`: HestiaCP and
most panels do not install it (`apt install php8.x-sqlite3`, then restart
`php8.x-fpm`). Without it the relay still serves TMDb data, but keeps no
statistics and applies no rate limit; `/stats` with the right token says so.

Apache uses `public/.htaccess`. With nginx:

```nginx
root /path/to/wpmovielibrary-relay/public;
location / { try_files $uri /index.php$is_args$args; }
location = /index.php { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/index.php; fastcgi_pass php; }
```

Apache refuses encoded slashes in paths by default (`AllowEncodedSlashes`,
not settable in `.htaccess`): a 2.1.4 search for a title containing `/`
gets a 404. WPMovieLibrary 2.1.5 replaces slashes with spaces.

## Run locally

```sh
cp config.sample.php config.php   # then fill in the TMDb key
php -S 127.0.0.1:8791 -t public public/index.php
```

Point a local WordPress at it with, in `wp-config.php`:

```php
define( 'WPMOLY_API_RELAY_URL', 'http://127.0.0.1:8791/api' );
```

## Tests

`tests/run.sh` starts the relay against a fake TMDb (no network, no key) and
checks routes, cache, compression and purge, errors, rate limiting,
statistics and that no IP address is stored.
