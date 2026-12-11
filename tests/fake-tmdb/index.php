<?php
// Fake TMDb for tests: echoes what it received.
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
header( 'Content-Type: application/json' );
if ( false !== strpos( $path, '/movie/404' ) ) {
	http_response_code( 404 );
	echo '{"success":false,"status_code":34,"status_message":"The resource you requested could not be found."}';
	exit;
}
echo json_encode( [
	'path'   => $path,
	'query'  => $_GET,
	'bearer' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
	'n'      => (int) @file_get_contents( __DIR__ . '/hits' ),
] );
file_put_contents( __DIR__ . '/hits', (int) @file_get_contents( __DIR__ . '/hits' ) + 1 );
