<?php
// Cache purge check, run by tests/run.sh: age limit, size limit, temp files.
const DAY_IN_SECONDS = 86400;
require __DIR__ . '/../src/Relay.php';
require __DIR__ . '/../src/Upstream.php';

$dir = sys_get_temp_dir() . '/relay-purge-' . getmypid();
@mkdir( "$dir/cache/aa", 0700, true );
$now  = time();
$make = function ( $name, $age, $kb ) use ( $dir, $now ) {
	file_put_contents( "$dir/cache/aa/$name", str_repeat( 'x', $kb * 1024 ) );
	touch( "$dir/cache/aa/$name", $now - $age );
};
$make( 'old.json.gz', 40 * DAY_IN_SECONDS, 1 );
$make( 'stale.tmp', 2 * 3600, 1 );
$make( 'recent.tmp', 60, 1 );
for ( $i = 0; $i < 12; $i++ )
	$make( "f$i.json.gz", 1000 - $i * 10, 100 );

$up = new WPMovieLibrary\Relay\Upstream( [ 'storage_dir' => $dir, 'cache_max_age' => 30 * DAY_IN_SECONDS, 'cache_max_mb' => 1 ] );
[ $count, $bytes ] = $up->purge();

$left = array_map( 'basename', glob( "$dir/cache/aa/*" ) );
$ok   = ! in_array( 'old.json.gz', $left ) && ! in_array( 'stale.tmp', $left ) && in_array( 'recent.tmp', $left )
	&& $bytes <= 0.8 * 1048576 && ! in_array( 'f0.json.gz', $left ) && in_array( 'f11.json.gz', $left ) && count( $left ) === $count;

array_map( 'unlink', glob( "$dir/cache/aa/*" ) );
rmdir( "$dir/cache/aa" ); rmdir( "$dir/cache" ); rmdir( $dir );
echo $ok ? "ok   cache purge\n" : "FAIL cache purge (" . implode( ',', $left ) . ")\n";
exit( $ok ? 0 : 1 );
