<?php
return [
	'tmdb_read_token' => 'test-token',
	'tmdb_base_url'   => 'http://127.0.0.1:8792/3',
	'storage_dir'     => __DIR__ . '/../storage-test',
	'rate_limit'      => [ 'per_minute' => 40, 'per_day' => 1000 ],
	'stats_token'     => 'secret-stats',
	'operator_name'   => 'Test Operator',
	'contact_email'   => 'relay@example.org',
];
