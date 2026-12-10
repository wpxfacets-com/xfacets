<?php
/**
 * Generate and check the hook contract manifest (`hooks.json`) from emission-site docblocks.
 *
 * Development tooling: it never loads WordPress or the plugin, and release packaging excludes
 * `tests/`. See tests/tools/README.md for the docblock convention.
 *
 * Usage:
 *   php tests/tools/hook-manifest.php check              Validate contracts; compare with hooks.json.
 *   php tests/tools/hook-manifest.php generate           Validate contracts; write hooks.json.
 *   php tests/tools/hook-manifest.php summary            Inventory counts and every owned site.
 *   php tests/tools/hook-manifest.php compat <file>      Compare with a verified released manifest.
 *   php tests/tools/hook-manifest.php provenance [--suggest]
 *                                                        Verify @xfacets-source-since against Git
 *                                                        history (local only, never fetches).
 *
 * Every command accepts --root=<plugin directory>; the default is this checkout.
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/lib/hook-contract.php';

/**
 * Print a line to standard error.
 */
function xfacets_hook_manifest_err( string $message ): void {
	fwrite( STDERR, $message . "\n" );
}

/**
 * Print validation errors and return their count.
 */
function xfacets_hook_manifest_report( array $errors ): int {
	foreach ( $errors as $error ) {
		xfacets_hook_manifest_err( sprintf( 'ERROR [%s] %s: %s', $error['code'], $error['where'], $error['message'] ) );
	}

	return count( $errors );
}

/**
 * Run a Git command in `$root` and return its standard output, or null on failure.
 */
function xfacets_hook_manifest_git( string $root, array $args ): ?string {
	$command = 'git -C ' . escapeshellarg( $root ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $args ) ) . ' 2>/dev/null';
	$output  = array();
	$code    = 0;
	exec( $command, $output, $code );

	return 0 === $code ? implode( "\n", $output ) : null;
}

/**
 * Read many blobs through one `git cat-file --batch` process.
 *
 * @param string[] $shas
 * @return array<string,string> Blob SHA => contents.
 */
function xfacets_hook_manifest_blobs( string $root, array $shas ): array {
	if ( empty( $shas ) ) {
		return array();
	}

	$process = proc_open(
		array( 'git', '-C', $root, 'cat-file', '--batch' ),
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
		),
		$pipes
	);

	if ( ! is_resource( $process ) ) {
		return array();
	}

	fwrite( $pipes[0], implode( "\n", $shas ) . "\n" );
	fclose( $pipes[0] );

	$blobs = array();
	foreach ( $shas as $sha ) {
		$header = fgets( $pipes[1] );
		if ( false === $header || ! preg_match( '/^([0-9a-f]+) blob (\d+)$/', trim( $header ), $match ) ) {
			continue;
		}
		$size = (int) $match[2];
		$data = '';
		while ( strlen( $data ) < $size ) {
			$chunk = fread( $pipes[1], $size - strlen( $data ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$data .= $chunk;
		}
		fgets( $pipes[1] );
		$blobs[ $sha ] = $data;
	}

	fclose( $pipes[1] );
	proc_close( $process );

	return $blobs;
}

/**
 * Names emitted by the source tree at one commit, plus its plugin header version.
 *
 * Lenient on purpose, because historical revisions carry no contract docblocks: a literal
 * owned call counts, and for a dynamic call inside class K every owned-prefix string literal
 * passed to `new K(…)` counts. Browser names count when they appear as a string literal in code
 * (not comments) of a browser source. Scans are cached per blob.
 *
 * @return array{php:array<string,true>,js:array<string,true>,version:string}
 */
function xfacets_hook_manifest_emitted_at( string $root, string $commit, array &$cache ): array {
	if ( isset( $cache['commits'][ $commit ] ) ) {
		return $cache['commits'][ $commit ];
	}

	$listing = (string) xfacets_hook_manifest_git( $root, array( 'ls-tree', '-r', $commit ) );
	$files   = array();
	foreach ( explode( "\n", $listing ) as $row ) {
		if ( ! preg_match( '/^\d+ blob ([0-9a-f]+)\t(.+)$/', $row, $match ) ) {
			continue;
		}
		$path     = $match[2];
		$segments = explode( '/', $path );
		if ( in_array( $segments[0], array( 'vendor', 'tests' ), true ) || in_array( 'node_modules', $segments, true ) ) {
			continue;
		}
		if ( array_filter( $segments, static fn( string $s ): bool => str_starts_with( $s, '.' ) ) ) {
			continue;
		}
		if ( str_ends_with( $path, '.php' ) || xfacets_hook_contract_is_js_source( $path ) ) {
			$files[ $path ] = $match[1];
		}
	}

	$missing = array_values( array_diff( array_unique( array_values( $files ) ), array_keys( $cache['blobs'] ?? array() ) ) );
	foreach ( xfacets_hook_manifest_blobs( $root, $missing ) as $sha => $contents ) {
		$cache['blobs'][ $sha ] = $contents;
	}

	$php     = array();
	$js      = array();
	$version = '';
	$news    = array();
	$dynamic = array();

	foreach ( $files as $path => $sha ) {
		$contents = $cache['blobs'][ $sha ] ?? '';

		if ( str_ends_with( $path, '.php' ) ) {
			if ( ! isset( $cache['scans'][ $sha ] ) ) {
				$cache['scans'][ $sha ] = xfacets_hook_contract_scan_php( $path, $contents );
			}
			$scan = $cache['scans'][ $sha ];
			foreach ( $scan['calls'] as $call ) {
				if ( null !== $call['name'] && xfacets_hook_contract_is_owned( $call['name'] ) ) {
					$php[ $call['name'] ] = true;
				} elseif ( null === $call['name'] && '' !== $call['class'] ) {
					$dynamic[ $call['class'] ] = true;
				}
			}
			$news = array_merge( $news, $scan['news'] );

			if ( ! str_contains( $path, '/' ) && '' === $version && preg_match( '/Plugin Name:/', $contents ) && preg_match( '/^[ \t\/*#@]*Version:\s*(\S+)/mi', $contents, $match ) ) {
				$version = $match[1];
			}
			continue;
		}

		$code = xfacets_hook_contract_js_lex( $contents, str_ends_with( $path, '.vue' ) )['code'];
		if ( preg_match_all( '/([\'"`])(' . XFACETS_HOOK_CONTRACT_JS_NAME . ')\1/', $code, $matches ) ) {
			foreach ( $matches[2] as $name ) {
				$js[ $name ] = true;
			}
		}
	}

	foreach ( $news as $new ) {
		if ( isset( $dynamic[ $new['class'] ] ) ) {
			foreach ( $new['literals'] as $literal ) {
				if ( null !== $literal && xfacets_hook_contract_is_owned( $literal ) ) {
					$php[ $literal ] = true;
				}
			}
		}
	}

	$cache['commits'][ $commit ] = array(
		'php'     => $php,
		'js'      => $js,
		'version' => $version,
	);

	return $cache['commits'][ $commit ];
}

/**
 * First commit on HEAD's history whose tree emits `$name` while none of its parents does.
 *
 * Candidates come from `git log -m -G` (any added or removed line mentioning the name, including
 * lines a merge commit introduced itself), oldest first, so a name that first appeared in a
 * comment and became an emission later is still found.
 *
 * @return array{commit:string,version:string}|null
 */
function xfacets_hook_manifest_introduction( string $root, string $name, string $kind, array &$cache ): ?array {
	$pathspec   = 'php' === $kind ? array( '*.php', ':(exclude)tests/', ':(exclude)vendor/' ) : array( 'assets/' );
	$candidates = (string) xfacets_hook_manifest_git( $root, array_merge( array( 'log', '-m', '--reverse', '--format=%H %P', '-G', str_replace( '.', '\\.', $name ), 'HEAD', '--' ), $pathspec ) );

	foreach ( array_unique( array_filter( explode( "\n", $candidates ) ) ) as $row ) {
		$parts   = explode( ' ', trim( $row ) );
		$commit  = array_shift( $parts );
		$tree    = xfacets_hook_manifest_emitted_at( $root, $commit, $cache );
		$present = isset( $tree[ $kind ][ $name ] );

		if ( ! $present ) {
			continue;
		}

		$in_parent = false;
		foreach ( $parts as $parent ) {
			$in_parent = $in_parent || isset( xfacets_hook_manifest_emitted_at( $root, $parent, $cache )[ $kind ][ $name ] );
		}

		if ( ! $in_parent ) {
			return array(
				'commit'  => $commit,
				'version' => $tree['version'],
			);
		}
	}

	return null;
}

/**
 * Verify (or, with --suggest, propose) `@xfacets-source-since` for every hook and browser name.
 */
function xfacets_hook_manifest_provenance( string $root, array $manifest, bool $suggest ): int {
	if ( null === xfacets_hook_manifest_git( $root, array( 'rev-parse', '--verify', 'HEAD' ) ) ) {
		xfacets_hook_manifest_err( 'Git history is not available under ' . $root . '; provenance cannot be verified here.' );

		return 2;
	}

	if ( 'true' === trim( (string) xfacets_hook_manifest_git( $root, array( 'rev-parse', '--is-shallow-repository' ) ) ) ) {
		xfacets_hook_manifest_err( 'This is a shallow clone; the earliest revisions are missing, so provenance cannot be verified here.' );

		return 2;
	}

	$cache    = array();
	$problems = 0;
	$entries  = array();
	foreach ( $manifest['hooks'] as $hook ) {
		$entries[] = array( $hook['name'], 'php', $hook['source_since'] );
	}
	foreach ( $manifest['browser'] as $event ) {
		$entries[] = array( $event['name'], 'js', $event['source_since'] );
	}

	foreach ( $entries as list( $name, $kind, $recorded ) ) {
		$found = xfacets_hook_manifest_introduction( $root, $name, $kind, $cache );

		if ( null === $found ) {
			echo sprintf( "UNRESOLVED %s: no introducing commit found in local history.\n", $name );
			$problems += null === $recorded ? 0 : 1;
			continue;
		}

		$short = substr( $found['commit'], 0, 8 );
		if ( $suggest ) {
			echo sprintf( "%-50s @xfacets-source-since %s %s\n", $name, '' !== $found['version'] ? $found['version'] : '?', $short );
			continue;
		}

		if ( null === $recorded ) {
			echo sprintf( "MISSING  %s: history shows %s %s.\n", $name, $found['version'], $short );
			++$problems;
		} elseif ( ! str_starts_with( $found['commit'], $recorded['commit'] ) || $found['version'] !== $recorded['version'] ) {
			echo sprintf( "MISMATCH %s: recorded %s %s, history shows %s %s.\n", $name, $recorded['version'], $recorded['commit'], $found['version'], $short );
			++$problems;
		} else {
			echo sprintf( "OK       %s %s %s\n", $name, $recorded['version'], $recorded['commit'] );
		}
	}

	if ( ! $suggest ) {
		echo 0 === $problems ? "\nEvery recorded source provenance matches local history.\n" : "\n{$problems} provenance problem(s).\n";
	}

	return 0 === $problems ? 0 : 1;
}

$args    = array_slice( (array) ( $_SERVER['argv'] ?? array() ), 1 );
$root    = dirname( __DIR__, 2 );
$command = '';
$rest    = array();

foreach ( $args as $arg ) {
	if ( str_starts_with( $arg, '--root=' ) ) {
		$root = substr( $arg, strlen( '--root=' ) );
	} elseif ( '' === $command && ! str_starts_with( $arg, '--' ) ) {
		$command = $arg;
	} else {
		$rest[] = $arg;
	}
}

$root_real = realpath( $root );
if ( false === $root_real || ! is_dir( $root_real ) ) {
	xfacets_hook_manifest_err( 'Plugin root not found: ' . $root );
	exit( 2 );
}

$manifest_path = $root_real . '/hooks.json';
$result        = xfacets_hook_contract_analyse( xfacets_hook_contract_read_sources( $root_real ) );
$encoded       = xfacets_hook_contract_encode( $result['manifest'] );

switch ( $command ) {
	case 'generate':
		if ( xfacets_hook_manifest_report( $result['errors'] ) > 0 ) {
			xfacets_hook_manifest_err( 'hooks.json was not written: fix the contract errors above first.' );
			exit( 1 );
		}
		file_put_contents( $manifest_path, $encoded );
		echo 'Wrote hooks.json (' . count( $result['manifest']['hooks'] ) . " hooks).\n";
		exit( 0 );

	case 'check':
		$failed   = xfacets_hook_manifest_report( $result['errors'] ) > 0;
		$existing = is_file( $manifest_path ) ? (string) file_get_contents( $manifest_path ) : null;

		if ( null === $existing ) {
			xfacets_hook_manifest_err( 'hooks.json is missing. Run: php tests/tools/hook-manifest.php generate' );
			$failed = true;
		} elseif ( $existing !== $encoded ) {
			$decoded = json_decode( $existing, true );
			foreach ( is_array( $decoded ) ? xfacets_hook_contract_diff( $decoded, $result['manifest'] ) : array( 'hooks.json is not valid JSON.' ) as $line ) {
				xfacets_hook_manifest_err( 'DRIFT ' . $line );
			}
			xfacets_hook_manifest_err( 'hooks.json is out of date with the source docblocks. Run: php tests/tools/hook-manifest.php generate' );
			$failed = true;
		}

		if ( $failed ) {
			exit( 1 );
		}
		echo 'hooks.json matches the source contracts (' . count( $result['manifest']['hooks'] ) . " hooks).\n";
		exit( 0 );

	case 'summary':
		foreach ( $result['stats'] as $key => $value ) {
			echo sprintf( "%-22s %d\n", $key, $value );
		}
		echo "\n";
		foreach ( xfacets_hook_contract_scan_all( xfacets_hook_contract_read_sources( $root_real )['php'] )['calls'] as $call ) {
			if ( null !== $call['name'] && ! xfacets_hook_contract_is_owned( $call['name'] ) ) {
				continue;
			}
			echo sprintf(
				"%s:%d  %s  %s  args=%d  doc=%s\n",
				$call['file'],
				$call['line'],
				$call['type'],
				$call['name'] ?? $call['expression'],
				$call['arguments'],
				xfacets_hook_contract_doc_kind( $call['doc'] )['kind']
			);
		}
		xfacets_hook_manifest_report( $result['errors'] );
		exit( 0 );

	case 'compat':
		$previous_path = $rest[0] ?? '';
		if ( ! is_file( $previous_path ) ) {
			xfacets_hook_manifest_err( 'Pass the verified hooks.json of the previous release: compat <file>' );
			exit( 2 );
		}
		$previous = json_decode( (string) file_get_contents( $previous_path ), true );
		xfacets_hook_manifest_report( $result['errors'] );
		$problems = xfacets_hook_contract_compat( is_array( $previous ) ? $previous : array(), $result['manifest'], $result['errors'] );
		foreach ( $problems as $problem ) {
			xfacets_hook_manifest_err( 'INCOMPATIBLE ' . $problem );
		}
		if ( ! empty( $problems ) ) {
			exit( 1 );
		}
		echo 'Compatible with the ' . ( $previous['plugin']['version'] ?? 'given' ) . " manifest.\n";
		exit( 0 );

	case 'provenance':
		if ( xfacets_hook_manifest_report( $result['errors'] ) > 0 ) {
			xfacets_hook_manifest_err( 'Provenance is only checked for valid contracts: fix the errors above first.' );
			exit( 1 );
		}
		exit( xfacets_hook_manifest_provenance( $root_real, $result['manifest'], in_array( '--suggest', $rest, true ) ) );

	default:
		xfacets_hook_manifest_err( 'Usage: php tests/tools/hook-manifest.php check|generate|summary|compat <file>|provenance [--suggest] [--root=<dir>]' );
		exit( 2 );
}
