<?php
/** Prevents a direct Elasticsearch transport from returning to the customer plugin runtime. */

declare(strict_types=1);

$root = dirname( __DIR__ );
$failures = array();

if ( file_exists( $root . '/includes/cacheserver/class-xfacets-elasticserver.php' ) ) {
	$failures[] = 'The retired direct Elasticsearch adapter exists.';
}
if ( file_exists( $root . '/includes/datastores/class-xfacets-search-analytics-datastore.php' ) ) {
	$failures[] = 'The retired direct Search Analytics datastore exists.';
}
if ( file_exists( $root . '/includes/search-analytics/class-xfacets-search-analytics-index.php' ) ) {
	$failures[] = 'The customer plugin still owns the physical Search Analytics index contract.';
}

$forbidden = array(
	'XFacets_Elasticserver'     => 'The runtime still names the retired direct adapter.',
	'XFacets_Search_Analytics_Datastore' => 'The runtime still names the retired direct analytics datastore.',
	'search_analytics_request'  => 'The runtime still exposes a direct analytics transport primitive.',
	'xfacets()->cache_server'   => 'The runtime still reads the retired direct client.',
);

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $root . '/includes', FilesystemIterator::SKIP_DOTS )
);

foreach ( $iterator as $file ) {
	if ( 'php' !== strtolower( $file->getExtension() ) ) {
		continue;
	}
	$source = file_get_contents( $file->getPathname() );
	foreach ( $forbidden as $needle => $message ) {
		if ( false !== strpos( $source, $needle ) ) {
			$failures[] = $message . ' File: ' . substr( $file->getPathname(), strlen( $root ) + 1 );
		}
	}
}

$main = file_get_contents( $root . '/includes/class-xfacets-main.php' );
if ( false !== strpos( $main, 'public $cache_server' ) ) {
	$failures[] = 'The plugin container still exposes a direct cache_server property.';
}

if ( $failures ) {
	fwrite( STDERR, "FAIL gateway-only runtime\n- " . implode( "\n- ", array_unique( $failures ) ) . "\n" );
	exit( 1 );
}

echo "PASS gateway-only runtime contains no direct Elasticsearch adapter or client wiring.\n";
