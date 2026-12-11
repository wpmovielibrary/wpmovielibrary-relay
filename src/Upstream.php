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
			$body = file_get_contents( $file );
			if ( false !== $body )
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
		curl_close( $ch );

		if ( false === $body || 0 === $status ) {
			error_log( "wpmoly-relay: upstream error on {$path}: {$error}" );
			// Serve a stale copy rather than nothing
			if ( $file && is_file( $file ) )
				return [ 200, file_get_contents( $file ), false ];
			return [ 502, Relay::error_json( 502, 'TMDb could not be reached, please try again later.' ), true ];
		}

		if ( 200 === $status && null !== json_decode( $body ) && $file )
			$this->write( $file, $body );

		return [ $status, $body, true ];
	}

	private function cache_file( $path, array $params ) {

		if ( ! is_dir( $this->cache_dir ) && ! @mkdir( $this->cache_dir, 0750, true ) )
			return null;

		$key = sha1( $path . '?' . http_build_query( $params ) );

		return $this->cache_dir . '/' . substr( $key, 0, 2 ) . '/' . $key . '.json';
	}

	private function write( $file, $body ) {

		$dir = dirname( $file );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0750, true ) )
			return;

		// Atomic replace, so readers never see a partial file
		$tmp = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( false !== @file_put_contents( $tmp, $body ) )
			@rename( $tmp, $file );
	}
}
