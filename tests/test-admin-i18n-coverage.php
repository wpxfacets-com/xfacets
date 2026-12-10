<?php
/**
 * Every string the Vue apps render through t() must be registered for translation server-side.
 *
 * t() falls back to the English key when a string was not localized — see
 * assets/vue/src/composables/useAdminConfig.js. An unregistered string therefore looks perfectly
 * correct in English and can never be translated, which is how the entire Data Processing
 * Agreement gate and the managed-environment switcher shipped English-only without anyone noticing.
 *
 * Known limit: this proves a string is registered *somewhere* under includes/, not that it is
 * registered in the provider that actually serves the component rendering it. Mapping component to
 * provider would mean tracking which app mounts which component, which is fragile. This check
 * catches the failure that actually happens — a string registered nowhere at all.
 */

declare(strict_types=1);

$root = dirname( __DIR__ );

/**
 * Read every PHP source under includes/ with single-quote escaping undone.
 *
 * PHP writes "installation's" as 'installation\'s', so a raw comparison against the Vue literal
 * misses it. Getting this wrong produces false positives that look exactly like real findings.
 */
function xfacets_i18n_registered_source( string $root ): string {
	$parts    = array();
	$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/includes', FilesystemIterator::SKIP_DOTS ) );

	foreach ( $iterator as $file ) {
		if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
			$parts[] = (string) file_get_contents( $file->getPathname() );
		}
	}

	return str_replace( array( "\\'", '\\"', '\\\\' ), array( "'", '"', '\\' ), implode( "\n", $parts ) );
}

/**
 * Every distinct literal passed to t() in one Vue or JS source.
 *
 * @return list<string>
 */
function xfacets_i18n_rendered_strings( string $source ): array {
	preg_match_all( '/\bt\(\s*([\'"])((?:(?!\1)[^\\\\]|\\\\.)*)\1\s*\)/', $source, $matches, PREG_SET_ORDER );

	$strings = array();
	foreach ( $matches as $match ) {
		$literal = str_replace( array( "\\'", '\\"', '\\\\' ), array( "'", '"', '\\' ), $match[2] );
		if ( ! in_array( $literal, $strings, true ) ) {
			$strings[] = $literal;
		}
	}

	return $strings;
}

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['every_rendered_string_is_registered_for_translation'] = static function () use ( $root ): void {
	$registered = xfacets_i18n_registered_source( $root );
	$iterator   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/assets/vue/src', FilesystemIterator::SKIP_DOTS ) );

	$unregistered = array();
	$checked      = 0;

	foreach ( $iterator as $file ) {
		if ( ! $file->isFile() || ! in_array( strtolower( $file->getExtension() ), array( 'vue', 'js' ), true ) ) {
			continue;
		}

		$relative = substr( $file->getPathname(), strlen( $root . '/assets/vue/src/' ) );

		foreach ( xfacets_i18n_rendered_strings( (string) file_get_contents( $file->getPathname() ) ) as $string ) {
			++$checked;

			if ( ! str_contains( $registered, $string ) ) {
				$unregistered[] = $relative . ': ' . $string;
			}
		}
	}

	xfacets_true(  $checked > 400, 'The scan found suspiciously few t() strings; the extraction is probably broken.' );
	xfacets_true( 
		array() === $unregistered,
		"These rendered strings are not registered for translation anywhere under includes/:\n  "
		. implode( "\n  ", $unregistered )
	);
};

xfacets_run( $tests, 'admin i18n coverage tests' );
