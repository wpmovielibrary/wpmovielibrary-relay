<?php
/**
 * TMDb client with a file cache.
 */

namespace WPMovieLibrary\Relay;

final class Upstream {

	private $config;
	private $cache_dir;

	public function __construct( array $config ) {
		$this->config    = $config;
		$this->cache_dir = rtrim( $config['storage_dir'], '/' ) . '/cache';
	}

	/**
	 * Fetch a TMDb resource, from the cache when fresh.
	 *
	 * @return array [ status code, JSON body, bool fetched from TMDb ]
	 */
	public function get( $path, array $params, $kind ) {

		$url  = rtrim( $this->config['tmdb_base_url'], '/' ) . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
		$file = $this->cache_file( $path, $params );
		$ttl  = $this->config['ttl'][ $kind ] ?? $this->config['ttl']['default'];

		if ( $file && is_file( $file ) && filemtime( $file ) > time() - $ttl ) {
			$body = $this->read( $file );
			if ( null !== $body )
				return [ 200, $body, false ];
		}

		$headers = [ 'Accept: application/json', 'User-Agent: WPMovieLibrary-Relay/1.0' ];
		if ( '' !== $this->config['tmdb_read_token'] ) {
			$headers[] = 'Authorization: Bearer ' . $this->config['tmdb_read_token'];
		} else {
			$params['api_key'] = $this->config['tmdb_api_key'];
		}
		if ( $params )
			$url .= '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );

		$ch = curl_init( $url );
		curl_setopt_array( $ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT        => 15,
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
		] );
		$body   = curl_exec( $ch );
		$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		$error  = curl_error( $ch );

		if ( false === $body || 0 === $status ) {
			error_log( "wpmoly-relay: upstream error on {$path}: {$error}" );
			// Serve a stale copy rather than nothing
			$stale = $file && is_file( $file ) ? $this->read( $file ) : null;
			if ( null !== $stale )
				return [ 200, $stale, false ];
			return [ 502, Relay::error_json( 502, 'TMDb could not be reached, please try again later.' ), true ];
		}

		if ( 200 === $status && null !== json_decode( $body ) && $file ) {
			$this->write( $file, $body );
			if ( 1 === mt_rand( 1, 200 ) )
				$this->purge();
		}

		return [ $status, $body, true ];
	}

	/**
	 * Remove old cache files, then the oldest ones while the cache is
	 * over its size limit. Small shared hostings have small disk quotas.
	 *
	 * @return array [ files left, bytes left ]
	 */
	public function purge() {

		if ( ! is_dir( $this->cache_dir ) )
			return [ 0, 0 ];

		$max_age = (int) ( $this->config['cache_max_age'] ?? 30 * 86400 );
		$max_mb  = (int) ( $this->config['cache_max_mb'] ?? 0 );
		$now     = time();
		$files   = [];
		$total   = 0;

		foreach ( glob( $this->cache_dir . '/*/*' ) ?: [] as $path ) {
			$mtime = @filemtime( $path );
			if ( false === $mtime )
				continue;
			// Leftover temporary files from interrupted writes
			$is_tmp = str_ends_with( $path, '.tmp' );
			if ( ( $is_tmp && $mtime < $now - 3600 ) || ( ! $is_tmp && $mtime < $now - $max_age ) ) {
				@unlink( $path );
				continue;
			}
			$size     = (int) @filesize( $path );
			$files[]  = [ $mtime, $size, $path ];
			$total   += $size;
		}

		if ( $max_mb > 0 && $total > $max_mb * 1048576 ) {
			// Oldest first, down to 80% of the limit
			sort( $files );
			$target = (int) ( $max_mb * 1048576 * 0.8 );
			while ( $files && $total > $target ) {
				[ , $size, $path ] = array_shift( $files );
				if ( @unlink( $path ) )
					$total -= $size;
			}
		}

		return [ count( $files ), $total ];
	}

	private function cache_file( $path, array $params ) {

		if ( ! is_dir( $this->cache_dir ) && ! @mkdir( $this->cache_dir, 0750, true ) )
			return null;

		$key = sha1( $path . '?' . http_build_query( $params ) );

		return $this->cache_dir . '/' . substr( $key, 0, 2 ) . '/' . $key . '.json.gz';
	}

	private function read( $file ) {

		$data = @file_get_contents( $file );
		if ( false === $data )
			return null;

		$body = @gzdecode( $data );

		return false === $body ? null : $body;
	}

	private function write( $file, $body ) {

		$dir = dirname( $file );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0750, true ) )
			return;

		// Atomic replace, so readers never see a partial file
		$tmp = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		// JSON compresses about tenfold
		if ( false !== @file_put_contents( $tmp, gzencode( $body, 6 ) ) )
			@rename( $tmp, $file );
	}
}
