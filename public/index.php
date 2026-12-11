<?php
/**
 * WPMovieLibrary TMDb relay entry point.
 *
 * Only this directory is meant to be exposed by the web server; the
 * configuration, the code and the storage live one level up.
 */

define( 'DAY_IN_SECONDS', 86400 );

$root = dirname( __DIR__ );
$file = getenv( 'WPMOLY_RELAY_CONFIG' ) ?: $root . '/config.php';

if ( ! is_file( $file ) ) {
	http_response_code( 500 );
	header( 'Content-Type: application/json; charset=utf-8' );
	echo '{"success":false,"status_code":500,"status_message":"Relay not configured."}';
	exit;
}

$config = array_replace_recursive( require $root . '/config.sample.php', require $file );

foreach ( [ 'Routes', 'Store', 'Upstream', 'Pages', 'Relay' ] as $class )
	require $root . '/src/' . $class . '.php';

( new WPMovieLibrary\Relay\Relay( $config ) )->handle();
