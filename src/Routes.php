<?php
/**
 * Maps relay URLs to TMDb API v3 requests.
 *
 * Two families of routes:
 * - /api/...  the historical routes used by WPMovieLibrary 2.x, kept as is
 *             so that existing installs work without an update;
 * - /3/...    a whitelisted subset of the TMDb v3 API, query parameters
 *             included, for later versions of the plugin.
 */

namespace WPMovieLibrary\Relay;

final class Routes {

	/**
	 * TMDb v3 paths allowed through /3/. '{id}' is a numeric TMDb id,
	 * '{ext}' an external id (IMDb...).
	 */
	const V3_PATHS = [
		'configuration',
		'configuration/countries',
		'configuration/languages',
		'configuration/jobs',
		'configuration/primary_translations',
		'genre/movie/list',
		'search/movie',
		'search/person',
		'search/collection',
		'search/multi',
		'find/{ext}',
		'movie/{id}',
		'movie/{id}/alternative_titles',
		'movie/{id}/credits',
		'movie/{id}/external_ids',
		'movie/{id}/images',
		'movie/{id}/keywords',
		'movie/{id}/release_dates',
		'movie/{id}/translations',
		'movie/{id}/videos',
		'collection/{id}',
		'collection/{id}/images',
		'person/{id}',
		'person/{id}/external_ids',
		'person/{id}/images',
		'person/{id}/movie_credits',
	];

	/** Query parameters forwarded on /3/ routes. */
	const V3_PARAMS = [
		'language', 'query', 'page', 'include_adult', 'year',
		'primary_release_year', 'region', 'append_to_response',
		'include_image_language', 'external_source',
	];

	/** Sub-resources allowed in append_to_response. */
	const APPENDABLE = [
		'alternative_titles', 'credits', 'external_ids', 'images', 'keywords',
		'release_dates', 'translations', 'videos', 'movie_credits',
	];

	/**
	 * Resolve a request path and query string.
	 *
	 * @param string $path  Decoded path segments joined by '/', no leading slash.
	 * @param array  $query $_GET
	 *
	 * @return array|null ['path' => TMDb path, 'params' => [...], 'kind' => cache kind, 'cors' => bool] or null if not allowed.
	 */
	public static function resolve( array $segments, array $query ) {

		if ( isset( $segments[0] ) && 'api' === $segments[0] )
			return self::legacy( array_slice( $segments, 1 ) );

		if ( isset( $segments[0] ) && '3' === $segments[0] )
			return self::v3( array_slice( $segments, 1 ), $query );

		return null;
	}

	/**
	 * Historical WPMovieLibrary 2.x routes.
	 */
	private static function legacy( array $s ) {

		$n = count( $s );

		if ( 1 === $n && 'configuration' === $s[0] )
			return self::route( 'configuration', [], 'configuration' );

		// /api/search/movie/{query}(/{lang})
		if ( $n >= 3 && $n <= 4 && 'search' === $s[0] && 'movie' === $s[1] ) {
			$query = trim( $s[2] );
			if ( '' === $query || mb_strlen( $query ) > 200 )
				return null;
			$params = [ 'query' => $query, 'page' => 1, 'include_adult' => 'false' ];
			if ( 4 === $n ) {
				if ( ! self::is_lang( $s[3] ) )
					return null;
				$params['language'] = $s[3];
			} else {
				$params['language'] = 'en';
			}
			return self::route( 'search/movie', $params, 'search' );
		}

		if ( $n < 2 || 'movie' !== $s[0] || ! self::is_movie_id( $s[1] ) )
			return null;

		$id = $s[1];

		// /api/movie/{id}(/{lang})
		if ( 2 === $n )
			return self::route( "movie/{$id}", [ 'language' => 'en' ], 'default' );
		if ( 3 === $n && self::is_lang( $s[2] ) && ! in_array( $s[2], [ 'casts', 'releases', 'images', 'trailers', 'videos' ], true ) )
			return self::route( "movie/{$id}", [ 'language' => $s[2] ], 'default' );

		$sub = $s[2];

		// /api/movie/{id}/casts and /releases take no language
		if ( 3 === $n && in_array( $sub, [ 'casts', 'releases' ], true ) )
			return self::route( "movie/{$id}/{$sub}", [], 'default' );

		// /api/movie/{id}/images(/{lang}): the language was always ignored
		// to get images in every language
		if ( 'images' === $sub && $n <= 4 && ( 3 === $n || self::is_lang( $s[3] ) ) )
			return self::route( "movie/{$id}/images", [], 'default' );

		// /api/movie/{id}/trailers|videos(/{lang})
		if ( in_array( $sub, [ 'trailers', 'videos' ], true ) && $n <= 4 ) {
			$params = [];
			if ( 4 === $n ) {
				if ( ! self::is_lang( $s[3] ) )
					return null;
				$params['language'] = $s[3];
			}
			return self::route( "movie/{$id}/videos", $params, 'default' );
		}

		return null;
	}

	/**
	 * Whitelisted TMDb v3 routes.
	 */
	private static function v3( array $s, array $query ) {

		if ( empty( $s ) || count( $s ) > 4 )
			return null;

		$pattern = [];
		foreach ( $s as $i => $segment ) {
			if ( preg_match( '/^\d{1,10}$/', $segment ) && $i > 0 ) {
				$pattern[] = '{id}';
			} elseif ( 'find' === ( $s[0] ?? '' ) && 1 === $i && preg_match( '/^[A-Za-z0-9_-]{1,40}$/', $segment ) ) {
				$pattern[] = '{ext}';
			} else {
				$pattern[] = $segment;
			}
		}

		if ( ! in_array( implode( '/', $pattern ), self::V3_PATHS, true ) )
			return null;

		$params = [];
		foreach ( self::V3_PARAMS as $key ) {
			if ( ! isset( $query[ $key ] ) || ! is_string( $query[ $key ] ) || '' === $query[ $key ] )
				continue;
			$value = $query[ $key ];
			if ( mb_strlen( $value ) > 200 )
				return null;
			if ( 'append_to_response' === $key ) {
				$parts = array_intersect( explode( ',', $value ), self::APPENDABLE );
				if ( empty( $parts ) )
					continue;
				$value = implode( ',', $parts );
			}
			$params[ $key ] = $value;
		}
		ksort( $params );

		$kind = 'default';
		if ( 'search' === $s[0] || 'find' === $s[0] )
			$kind = 'search';
		elseif ( 'configuration' === $s[0] || 'genre' === $s[0] )
			$kind = 'configuration';

		return self::route( implode( '/', $s ), $params, $kind, true );
	}

	private static function route( $path, array $params, $kind, $cors = false ) {
		return [ 'path' => $path, 'params' => $params, 'kind' => $kind, 'cors' => $cors ];
	}

	private static function is_lang( $value ) {
		return (bool) preg_match( '/^[a-zA-Z]{2}(-[a-zA-Z]{2})?$/', $value );
	}

	private static function is_movie_id( $value ) {
		return (bool) preg_match( '/^(\d{1,10}|tt\d{5,10})$/', $value );
	}
}
