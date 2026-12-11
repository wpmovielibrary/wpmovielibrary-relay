# WPMovieLibrary TMDb relay

Small PHP service behind `https://api.wplibraries.com`. It lets WPMovieLibrary
fetch movie data from TMDb without each site registering its own API key.

- `/api/...`: the historical routes of WPMovieLibrary 2.x, unchanged, so
  existing installs work again without an update.
- `/3/...`: a whitelisted subset of the TMDb v3 API, for later versions.
- `/`, `/privacy`: home and privacy policy pages (linked from the plugin
  readme, as WordPress.org requires for external services).
- `/stats?token=...`: usage statistics (`&format=json` for JSON).

No framework, no Composer. PHP 8.1+ with `curl` and `pdo_sqlite`.

## What it stores

- TMDb responses, cached on disk (`storage/cache`), 1 to 7 days.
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
checks routes, cache, errors, rate limiting, statistics and that no IP
address is stored.
