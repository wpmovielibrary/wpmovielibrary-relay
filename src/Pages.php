<?php
/**
 * HTML pages: home, privacy policy and statistics.
 */

namespace WPMovieLibrary\Relay;

final class Pages {

	public static function home( array $c ) {

		$plugin = self::e( $c['plugin_url'] );

		return self::layout( 'WPMovieLibrary TMDb relay', <<<HTML
<h1>WPMovieLibrary TMDb relay</h1>
<p>This service lets the <a href="{$plugin}">WPMovieLibrary</a> WordPress plugin fetch movie data from <a href="https://www.themoviedb.org/">The Movie Database (TMDb)</a> without each site having to register its own TMDb API key.</p>
<p>It only answers the few read-only requests the plugin needs: searching movies and getting their details, cast, release dates, images and videos. Responses are cached, and requests are rate limited.</p>
<p>Site owners can stop using this relay at any time by entering their own TMDb API key in the plugin settings; the plugin then talks to TMDb directly.</p>
<p><a href="privacy">Privacy policy</a></p>
<p class="tmdb">This product uses the TMDb API but is not endorsed or certified by TMDb.</p>
HTML
		);
	}

	public static function privacy( array $c ) {

		$operator  = self::e( $c['operator_name'] );
		$email     = self::e( $c['contact_email'] );
		$updated   = self::e( $c['policy_updated'] );
		$retention = (int) $c['stats_retention_days'];

		return self::layout( 'Privacy policy — WPMovieLibrary TMDb relay', <<<HTML
<h1>Privacy policy</h1>
<p>Last updated: {$updated}.</p>

<h2>Who runs this service</h2>
<p>The WPMovieLibrary TMDb relay is run by {$operator}, author of the WPMovieLibrary plugin. Contact: <a href="mailto:{$email}">{$email}</a>.</p>

<h2>When the plugin uses it</h2>
<p>WPMovieLibrary calls this relay from the WordPress administration, when a user searches or imports movies, only if no personal TMDb API key is set in the plugin settings. Visitors of WordPress sites never contact the relay.</p>

<h2>What is received</h2>
<ul>
<li>The request itself: a movie title being searched, or a TMDb movie identifier, and a language code.</li>
<li>The URL of the WordPress site and its WordPress version, which WordPress includes in every request it sends, and the version of the plugin.</li>
<li>The IP address of the server hosting the WordPress site, as for any connection.</li>
</ul>

<h2>What is kept, and why</h2>
<ul>
<li><strong>Usage statistics</strong>, to know how many sites use the plugin and which versions: for each site URL, the WordPress and plugin versions, the first and last day of use, and request counts per day. Daily counts are deleted after {$retention} days.</li>
<li><strong>TMDb responses</strong> are cached for a few days to limit the load on TMDb. They contain public movie data only.</li>
<li><strong>IP addresses are not stored.</strong> To enforce rate limits, the relay counts requests under a hash of the address salted with a random key that is replaced every day; these counters expire within a day.</li>
<li>Like any web server, the host keeps technical access logs for a limited time, for security and operation purposes.</li>
</ul>
<p>No data is sold, shared with third parties, or used for advertising. Searched titles are forwarded to TMDb, whose own <a href="https://www.themoviedb.org/privacy-policy">privacy policy</a> applies.</p>

<h2>Your choices</h2>
<p>Entering your own TMDb API key in the plugin settings stops all use of the relay. To have the statistics about your site deleted, write to the address above from an address related to the site, or mention its URL.</p>
HTML
		);
	}

	public static function stats( array $s ) {

		$rows = function( array $items, array $columns ) {
			$out = '';
			foreach ( $items as $item ) {
				$out .= '<tr>';
				foreach ( $columns as $column )
					$out .= '<td>' . self::e( (string) ( $item[ $column ] ?? '' ) ) . '</td>';
				$out .= "</tr>\n";
			}
			return $out;
		};

		$versions = $rows( $s['versions'], [ 'version', 'sites' ] );
		$days     = $rows( $s['days'], [ 'day', 'sites', 'requests', 'upstream' ] );
		$sites    = $rows( $s['sites'], [ 'host', 'first_seen', 'last_seen', 'wp_version', 'plugin_version', 'requests' ] );

		return self::layout( 'Relay statistics', <<<HTML
<h1>Relay statistics</h1>
<p>{$s['sites_30d']} sites active in the last 30 days, {$s['sites_total']} known in all. {$s['requests_30d']} requests in 30 days, {$s['upstream_30d']} sent to TMDb.</p>
<h2>Plugin versions (30 days)</h2>
<table><tr><th>Version</th><th>Sites</th></tr>
{$versions}</table>
<h2>Days</h2>
<table><tr><th>Day</th><th>Sites</th><th>Requests</th><th>To TMDb</th></tr>
{$days}</table>
<h2>Sites</h2>
<table><tr><th>Site</th><th>First seen</th><th>Last seen</th><th>WordPress</th><th>Plugin</th><th>Requests</th></tr>
{$sites}</table>
HTML
		);
	}

	private static function layout( $title, $body ) {

		$title = self::e( $title );

		return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title}</title>
<style>
body { max-width: 46rem; margin: 2rem auto; padding: 0 1rem; font: 16px/1.6 system-ui, sans-serif; color: #222; }
h1 { font-size: 1.6rem; } h2 { font-size: 1.15rem; margin-top: 2rem; }
a { color: #0b6e99; }
table { border-collapse: collapse; width: 100%; font-size: .9rem; }
th, td { text-align: left; padding: .3rem .5rem; border-bottom: 1px solid #ddd; }
.tmdb { color: #666; font-size: .85rem; margin-top: 3rem; }
</style>
</head>
<body>
{$body}
</body>
</html>
HTML;
	}

	private static function e( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}
}
