<?php
/**
 * Render or check the Hooks and filters reference candidate from hooks.json.
 *
 * Development tooling; release packaging excludes `tests/`. See tests/tools/README.md.
 *
 * Usage:
 *   php tests/tools/hook-reference.php render --md=<file> --html=<file> [--root=<plugin>]
 *   php tests/tools/hook-reference.php check  --md=<file> --html=<file> [--root=<plugin>]
 *   php tests/tools/hook-reference.php render --md=<file> --html=<file> --manifest=<file> --snapshot
 *
 * Without --snapshot the manifest is the plugin's own hooks.json, and it must match the source
 * contracts exactly (the same check as hook-manifest.php check), so a stale manifest is never
 * rendered. --snapshot renders another manifest file as an identified snapshot, without that
 * source check.
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/lib/hook-reference.php';

/**
 * Print to standard error and exit.
 */
function xfacets_hook_reference_fail( string $message, int $code = 1 ): never {
	fwrite( STDERR, $message . "\n" );
	exit( $code );
}

$options = array(
	'command'  => '',
	'root'     => dirname( __DIR__, 2 ),
	'manifest' => '',
	'md'       => '',
	'html'     => '',
	'snapshot' => false,
);
foreach ( array_slice( (array) ( $_SERVER['argv'] ?? array() ), 1 ) as $arg ) {
	if ( '--snapshot' === $arg ) {
		$options['snapshot'] = true;
	} elseif ( preg_match( '/^--(root|manifest|md|html)=(.*)$/', $arg, $match ) ) {
		$options[ $match[1] ] = $match[2];
	} elseif ( '' === $options['command'] && in_array( $arg, array( 'render', 'check' ), true ) ) {
		$options['command'] = $arg;
	} else {
		xfacets_hook_reference_fail( 'Unknown argument: ' . $arg, 2 );
	}
}

if ( '' === $options['command'] || '' === $options['md'] || '' === $options['html'] ) {
	xfacets_hook_reference_fail( 'Usage: php tests/tools/hook-reference.php render|check --md=<file> --html=<file> [--root=<plugin>] [--manifest=<file> --snapshot]', 2 );
}

$root = realpath( $options['root'] );
if ( false === $root ) {
	xfacets_hook_reference_fail( 'Plugin root not found: ' . $options['root'], 2 );
}
$own_manifest = $root . '/hooks.json';
$manifest_arg = '' === $options['manifest'] ? $own_manifest : $options['manifest'];
$manifest_path = realpath( $manifest_arg );
if ( false === $manifest_path ) {
	xfacets_hook_reference_fail( 'Manifest not found: ' . $manifest_arg, 2 );
}

$bytes    = (string) file_get_contents( $manifest_path );
$manifest = json_decode( $bytes, true );

if ( ! $options['snapshot'] ) {
	if ( realpath( $own_manifest ) !== $manifest_path ) {
		xfacets_hook_reference_fail( 'Only the plugin\'s own hooks.json is source-checked. Pass --snapshot to render another manifest as an identified snapshot.' );
	}
	$analysis = xfacets_hook_contract_analyse( xfacets_hook_contract_read_sources( $root ) );
	if ( ! empty( $analysis['errors'] ) ) {
		xfacets_hook_reference_fail( 'The plugin source has ' . count( $analysis['errors'] ) . ' hook contract error(s). Run: php tests/tools/hook-manifest.php check' );
	}
	if ( xfacets_hook_contract_encode( $analysis['manifest'] ) !== $bytes ) {
		xfacets_hook_reference_fail( 'hooks.json is out of date with the source docblocks. Run: php tests/tools/hook-manifest.php generate' );
	}
}

$problems = xfacets_hook_reference_validate( $manifest );
if ( ! empty( $problems ) ) {
	xfacets_hook_reference_fail( "The manifest cannot be rendered:\n- " . implode( "\n- ", $problems ) );
}

$hash       = hash( 'sha256', $bytes );
$availability = 'The header version is not a release. This snapshot does not verify which released downloads contain an entry, and an `Unknown` since value does not establish an introduction version.';
$provenance   = $options['snapshot']
	? sprintf( 'Rendered from a supplied hooks.json snapshot (schema %d, plugin header version %s, SHA-256 `%s`) that was not checked against plugin source here. ', $manifest['schema'], $manifest['plugin']['version'], $hash ) . $availability
	: sprintf( 'Generated from the plugin\'s source-checked hooks.json (schema %d, plugin header version %s, SHA-256 `%s`), an unreleased candidate snapshot of the current source. ', $manifest['schema'], $manifest['plugin']['version'], $hash ) . $availability;

try {
	$tools = dirname( __DIR__ ) . '/tools/reference';
	$doc   = xfacets_hook_reference_document( $manifest, require $tools . '/curated.php', $tools, $provenance );
} catch ( RuntimeException $error ) {
	xfacets_hook_reference_fail( $error->getMessage() );
}

$outputs = array(
	$options['md']   => xfacets_hook_reference_markdown( $doc ),
	$options['html'] => xfacets_hook_reference_html( $doc, (string) file_get_contents( dirname( __DIR__ ) . '/tools/reference/preview.css' ) ),
);

if ( 'render' === $options['command'] ) {
	foreach ( $outputs as $path => $content ) {
		if ( false === file_put_contents( $path, $content ) ) {
			xfacets_hook_reference_fail( 'Could not write ' . $path );
		}
	}
	echo 'Rendered the reference (' . count( array_filter( $manifest['hooks'], static fn( $h ) => in_array( $h['stability'], array( 'public', 'advanced' ), true ) ) ) . " supported PHP hooks).\n";
	exit( 0 );
}

$stale = array();
foreach ( $outputs as $path => $content ) {
	if ( ! is_file( $path ) || (string) file_get_contents( $path ) !== $content ) {
		$stale[] = $path;
	}
}
if ( ! empty( $stale ) ) {
	xfacets_hook_reference_fail( "Out of date with the manifest and curated text:\n- " . implode( "\n- ", array_map( 'basename', $stale ) ) . "\nRun the same command with render." );
}
echo "The reference matches the manifest and curated text.\n";
exit( 0 );
