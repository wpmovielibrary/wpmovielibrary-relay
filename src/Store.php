<?php
/**
 * SQLite storage for rate limiting and usage statistics.
 *
 * No IP address is ever written: rate limit buckets are keyed by a hash of
 * the address salted with a random key that is replaced every day, so a
 * bucket cannot be linked to an address, nor to another day's bucket.
 */

namespace WPMovieLibrary\Relay;

use PDO;

final class Store {

	/** @var PDO */
	private $db;

	public function __construct( $file ) {

		// FTP clients may skip the empty storage directory
		if ( ! is_dir( dirname( $file ) ) )
			@mkdir( dirname( $file ), 0750, true );

		$this->db = new PDO( 'sqlite:' . $file, null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
		// Default rollback journal: WAL needs shared memory, which network
		// filesystems such as those of shared hostings do not provide
		$this->db->exec( 'PRAGMA busy_timeout = 3000;' );
		$this->db->exec(
			'CREATE TABLE IF NOT EXISTS meta ( key TEXT PRIMARY KEY, value TEXT NOT NULL );
			 CREATE TABLE IF NOT EXISTS ratelimit ( bucket TEXT PRIMARY KEY, expires INTEGER NOT NULL, hits INTEGER NOT NULL );
			 CREATE TABLE IF NOT EXISTS sites (
				host TEXT PRIMARY KEY,
				first_seen TEXT NOT NULL,
				last_seen TEXT NOT NULL,
				wp_version TEXT NOT NULL DEFAULT \'\',
				plugin_version TEXT NOT NULL DEFAULT \'\',
				requests INTEGER NOT NULL DEFAULT 0
			 );
			 CREATE TABLE IF NOT EXISTS daily (
				day TEXT NOT NULL,
				host TEXT NOT NULL,
				requests INTEGER NOT NULL DEFAULT 0,
				upstream INTEGER NOT NULL DEFAULT 0,
				PRIMARY KEY ( day, host )
			 );'
		);
	}

	/**
	 * Count a request against the per-minute and per-day limits.
	 *
	 * @return int Seconds to wait before retrying, 0 if allowed.
	 */
	public function throttle( $ip, $per_minute, $per_day ) {

		$salt = $this->daily_salt();
		$now  = time();
		$wait = 0;

		$windows = [
			[ 'm', 60, $per_minute ],
			[ 'd', 86400, $per_day ],
		];

		foreach ( $windows as list( $name, $length, $limit ) ) {

			if ( $limit <= 0 )
				continue;

			$start  = $now - ( $now % $length );
			$bucket = hash( 'sha256', $salt . '|' . $ip . '|' . $name . '|' . $start );

			$this->db->prepare( 'INSERT INTO ratelimit ( bucket, expires, hits ) VALUES ( ?, ?, 1 ) ON CONFLICT( bucket ) DO UPDATE SET hits = hits + 1' )
				->execute( [ $bucket, $start + $length ] );

			$hits = (int) $this->query_value( 'SELECT hits FROM ratelimit WHERE bucket = ?', [ $bucket ] );
			if ( $hits > $limit )
				$wait = max( $wait, $start + $length - $now );
		}

		if ( 1 === mt_rand( 1, 200 ) )
			$this->db->prepare( 'DELETE FROM ratelimit WHERE expires < ?' )->execute( [ $now ] );

		return $wait;
	}

	/**
	 * Record a request in the usage statistics.
	 *
	 * @param string $host           Site host name, '' if unknown.
	 * @param string $wp_version     WordPress version, '' if unknown.
	 * @param string $plugin_version Plugin version, '' if unknown.
	 * @param bool   $upstream       Whether TMDb was queried (cache miss).
	 */
	public function record( $host, $wp_version, $plugin_version, $upstream, $retention_days ) {

		$day = gmdate( 'Y-m-d' );

		$this->db->prepare( 'INSERT INTO daily ( day, host, requests, upstream ) VALUES ( ?, ?, 1, ? ) ON CONFLICT( day, host ) DO UPDATE SET requests = requests + 1, upstream = upstream + excluded.upstream' )
			->execute( [ $day, $host, $upstream ? 1 : 0 ] );

		if ( '' !== $host ) {
			$this->db->prepare(
				'INSERT INTO sites ( host, first_seen, last_seen, wp_version, plugin_version, requests ) VALUES ( :h, :d, :d, :wp, :pv, 1 )
				 ON CONFLICT( host ) DO UPDATE SET last_seen = :d, requests = requests + 1,
					wp_version = CASE WHEN :wp <> \'\' THEN :wp ELSE wp_version END,
					plugin_version = CASE WHEN :pv <> \'\' THEN :pv ELSE plugin_version END'
			)->execute( [ ':h' => $host, ':d' => $day, ':wp' => $wp_version, ':pv' => $plugin_version ] );
		}

		if ( 1 === mt_rand( 1, 500 ) )
			$this->db->prepare( 'DELETE FROM daily WHERE day < ?' )->execute( [ gmdate( 'Y-m-d', time() - $retention_days * 86400 ) ] );
	}

	/**
	 * Summary for the stats page.
	 */
	public function stats() {

		$since = gmdate( 'Y-m-d', time() - 30 * 86400 );

		return [
			'sites_total'   => (int) $this->query_value( 'SELECT COUNT(*) FROM sites' ),
			'sites_30d'     => (int) $this->query_value( 'SELECT COUNT(*) FROM sites WHERE last_seen >= ?', [ $since ] ),
			'requests_30d'  => (int) $this->query_value( 'SELECT COALESCE( SUM( requests ), 0 ) FROM daily WHERE day >= ?', [ $since ] ),
			'upstream_30d'  => (int) $this->query_value( 'SELECT COALESCE( SUM( upstream ), 0 ) FROM daily WHERE day >= ?', [ $since ] ),
			'versions'      => $this->query_all( 'SELECT plugin_version AS version, COUNT(*) AS sites FROM sites WHERE last_seen >= ? GROUP BY plugin_version ORDER BY sites DESC', [ $since ] ),
			'days'          => $this->query_all( 'SELECT day, COUNT( DISTINCT host ) AS sites, SUM( requests ) AS requests, SUM( upstream ) AS upstream FROM daily WHERE day >= ? GROUP BY day ORDER BY day DESC', [ $since ] ),
			'sites'         => $this->query_all( 'SELECT host, first_seen, last_seen, wp_version, plugin_version, requests FROM sites ORDER BY last_seen DESC, requests DESC LIMIT 500' ),
		];
	}

	/**
	 * Random salt, replaced every day (UTC).
	 */
	private function daily_salt() {

		$day  = gmdate( 'Y-m-d' );
		$salt = $this->query_value( 'SELECT value FROM meta WHERE key = ?', [ "salt-{$day}" ] );
		if ( $salt )
			return $salt;

		$salt = bin2hex( random_bytes( 32 ) );
		$this->db->prepare( 'INSERT OR IGNORE INTO meta ( key, value ) VALUES ( ?, ? )' )->execute( [ "salt-{$day}", $salt ] );
		$this->db->prepare( 'DELETE FROM meta WHERE key LIKE \'salt-%\' AND key <> ?' )->execute( [ "salt-{$day}" ] );

		return $this->query_value( 'SELECT value FROM meta WHERE key = ?', [ "salt-{$day}" ] );
	}

	private function query_value( $sql, array $args = [] ) {
		$sth = $this->db->prepare( $sql );
		$sth->execute( $args );
		return $sth->fetchColumn();
	}

	private function query_all( $sql, array $args = [] ) {
		$sth = $this->db->prepare( $sql );
		$sth->execute( $args );
		return $sth->fetchAll( PDO::FETCH_ASSOC );
	}
}
