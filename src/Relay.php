<?php
/**
 * Front controller: routing, throttling, statistics and responses.
 */

namespace WPMovieLibrary\Relay;

use Throwable;

final class Relay {

	private $config;

	/** @var Store|null */
	private $store;

	public function __construct( array $config ) {

		$this->config = $config;

		// The relay keeps working without statistics nor rate limiting if
		// the database cannot be opened.
		try {
			$dir = rtrim( $config['storage_dir'], '/' );
			if ( ! is_dir( $dir ) )
				@mkdir( $dir, 0750, true );
			$this->store = new Store( $dir . '/relay.sqlite' );
		} catch ( Throwable $e ) {
			error_log( 'wpmoly-relay: storage unavailable: ' . $e->getMessage() );
		}
	}

	public function handle() {

		$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
		$segments = $this->segments();
		$first = $segments[0] ?? '';

		if ( 'OPTIONS' === $method ) {
			$this->cors();
			http_response_code( 204 );
			return;
		}

		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
			header( 'Allow: GET, HEAD, OPTIONS' );
			$this->json( 405, self::error_json( 405, 'Method not allowed.' ) );
			return;
		}

		if ( empty( $segments ) ) {
			$this->html( Pages::home( $this->config ) );
			return;
		}

		if ( 1 === count( $segments ) && 'privacy' === $first ) {
			$this->html( Pages::privacy( $this->config ) );
			return;
		}

		if ( 1 === count( $segments ) && 'stats' === $first ) {
			$this->stats();
			return;
		}

		$route = Routes::resolve( $segments, $_GET );
		if ( null === $route ) {
			$this->json( 404, self::error_json( 34, 'The resource you requested could not be found or is not available through this relay.' ) );
			return;
		}

		if ( $route['cors'] )
			$this->cors();

		if ( $this->store ) {
			try {
				$wait = $this->store->throttle(
					$_SERVER['REMOTE_ADDR'] ?? '',
					(int) $this->config['rate_limit']['per_minute'],
					(int) $this->config['rate_limit']['per_day']
				);
			} catch ( Throwable $e ) {
				error_log( 'wpmoly-relay: throttle failed: ' . $e->getMessage() );
				$wait = 0;
			}
			if ( $wait > 0 ) {
				header( 'Retry-After: ' . $wait );
				$this->json( 429, self::error_json( 25, 'Too many requests, please try again later. You can also use your own TMDb API key in the plugin settings.' ) );
				return;
			}
		}

		$upstream = new Upstream( $this->config );
		list( $status, $body, $fetched ) = $upstream->get( $route['path'], $route['params'], $route['kind'] );

		$this->record( $fetched );

		header( 'X-Relay-Cache: ' . ( $fetched ? 'MISS' : 'HIT' ) );
		if ( 200 === $status )
			header( 'Cache-Control: public, max-age=3600' );

		$this->json( $status, $body );
	}

	/**
	 * Build a TMDb-like error body.
	 */
	public static function error_json( $code, $message ) {
		return json_encode( [ 'success' => false, 'status_code' => $code, 'status_message' => $message ] );
	}

	/**
	 * Decoded path segments, relative to the directory of the script.
	 */
	private function segments() {

		$path = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
		$base = rtrim( str_replace( '\\', '/', dirname( $_SERVER['SCRIPT_NAME'] ?? '/' ) ), '/' );
		if ( '' !== $base && 0 === strpos( $path, $base . '/' ) )
			$path = substr( $path, strlen( $base ) );

		$segments = [];
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || 'index.php' === $segment )
				continue;
			$segments[] = rawurldecode( $segment );
		}

		return $segments;
	}

	/**
	 * Record the request in the statistics. WordPress sends its version
	 * and the site URL in the User-Agent header of every HTTP request;
	 * WPMovieLibrary 2.1.5+ adds its own version in X-WPMoly-Version.
	 */
	private function record( $fetched ) {

		if ( ! $this->store )
			return;

		$host = $wp = $plugin = '';

		$agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
		if ( preg_match( '#^WordPress/([0-9][0-9a-zA-Z.\-]{0,19});\s*(https?://\S+)#', $agent, $m ) ) {
			$wp  = $m[1];
			$url = parse_url( $m[2] );
			if ( ! empty( $url['host'] ) ) {
				$host = strtolower( $url['host'] );
				if ( ! empty( $url['port'] ) )
					$host .= ':' . (int) $url['port'];
				if ( ! empty( $url['path'] ) && '/' !== $url['path'] )
					$host .= rtrim( $url['path'], '/' );
				$host = substr( $host, 0, 190 );
			}
		}

		$version = $_SERVER['HTTP_X_WPMOLY_VERSION'] ?? '';
		if ( preg_match( '/^[0-9][0-9a-zA-Z.\-]{0,19}$/', $version ) )
			$plugin = $version;

		try {
			$this->store->record( $host, $wp, $plugin, $fetched, (int) $this->config['stats_retention_days'] );
		} catch ( Throwable $e ) {
			error_log( 'wpmoly-relay: stats failed: ' . $e->getMessage() );
		}
	}

	private function stats() {

		$token = $this->config['stats_token'];
		$given = isset( $_GET['token'] ) && is_string( $_GET['token'] ) ? $_GET['token'] : '';

		if ( '' === $token || ! hash_equals( $token, $given ) ) {
			$this->json( 404, self::error_json( 34, 'Not found.' ) );
			return;
		}

		// Only shown with the right token: tell the operator why
		if ( ! $this->store ) {
			$detail = extension_loaded( 'pdo_sqlite' ) ? 'check that the storage directory is writable' : 'the pdo_sqlite PHP extension is missing';
			$this->json( 503, self::error_json( 503, 'Statistics unavailable: ' . $detail . '.' ) );
			return;
		}

		header( 'X-Robots-Tag: noindex' );
		if ( isset( $_GET['format'] ) && 'json' === $_GET['format'] ) {
			$this->json( 200, json_encode( $this->store->stats() ) );
			return;
		}

		$this->html( Pages::stats( $this->store->stats() ) );
	}

	private function cors() {
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Access-Control-Allow-Methods: GET, HEAD, OPTIONS' );
		header( 'Access-Control-Max-Age: 86400' );
	}

	private function json( $status, $body ) {
		http_response_code( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body;
	}

	private function html( $html ) {
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'" );
		echo $html;
	}
}
