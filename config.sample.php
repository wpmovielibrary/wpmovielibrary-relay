<?php
/**
 * Relay configuration. Copy to config.php (never committed) and fill in.
 */
return [

	// TMDb credentials: the v4 read access token is preferred (sent as a
	// header, never in URLs); the v3 API key is used when no token is set.
	'tmdb_read_token' => '',
	'tmdb_api_key'    => '',

	// Upstream base URL, only changed for tests.
	'tmdb_base_url'   => 'https://api.themoviedb.org/3',

	// Writable directory for the cache and the SQLite database. Keep it
	// outside the public web root.
	'storage_dir'     => __DIR__ . '/storage',

	// Cache lifetimes, in seconds.
	'ttl' => [
		'default'       => 3 * DAY_IN_SECONDS,
		'search'        => DAY_IN_SECONDS,
		'configuration' => 7 * DAY_IN_SECONDS,
	],

	// Cache files older than this are removed, even when kept as a
	// fallback for TMDb outages; the cache is also trimmed to its size
	// limit, in megabytes (0: no limit).
	'cache_max_age' => 30 * DAY_IN_SECONDS,
	'cache_max_mb'  => 50,

	// Requests allowed per client IP address. IP addresses are never
	// stored: counters use a hash salted with a key renewed every day.
	'rate_limit' => [
		'per_minute' => 120,
		'per_day'    => 5000,
	],

	// Usage statistics: how long per-day rows are kept.
	'stats_retention_days' => 400,

	// Secret token for the /stats page (?token=...). Empty disables it.
	'stats_token' => '',

	// Shown on the home and privacy pages.
	'operator_name'  => '',
	'contact_email'  => '',
	'plugin_url'     => 'https://wordpress.org/plugins/wpmovielibrary/',
	'policy_updated' => '2026-12-11',
];
