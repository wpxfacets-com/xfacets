<?php
/**
 * Ownership guards of the facet-usage integration harness (tests/integration/facet-usage/runtime.sh).
 *
 * Every case runs a copy of runtime.sh inside a disposable sandbox with a fake plugin tree, a
 * fake HOME and a fake `docker` that records each call and keeps container labels in files. So
 * even a regressed guard can only ever reach sandbox paths. Assertions check the files that
 * survive and the Docker operations that were actually executed.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/assertions.php';

const XFH_MARKER = '.xft141-int-runtime';

const XFH_FAKE_DOCKER = <<<'SH'
#!/usr/bin/env bash
set -u
S=$FAKE_DOCKER_STATE
printf '%s\n' "$*" >>"$S/calls.log"
[ ! -e "$S/unavailable" ] || { echo "Cannot connect to the Docker daemon" >&2; exit 1; }
next() { local c=$(( $(cat "$S/count-$1" 2>/dev/null || echo 0) + 1 )); echo "$c" >"$S/count-$1"; echo "$c"; }
case "$1" in
	version) exit 0 ;;
	create)
		shift; label=
		while [ $# -gt 0 ]; do
			case "$1" in --label) label=${2#*=}; shift 2 ;; *) shift ;; esac
		done
		c=$(next create)
		[ "$(cat "$S/fail-create" 2>/dev/null)" != "$c" ] || { echo "create failed" >&2; exit 1; }
		id=$(printf 'fake-%s-%s-%s' "$c" "$$" "$RANDOM" | sha256sum | cut -c1-64)
		printf '%s' "$label" >"$S/containers/$id"
		echo "$id" ;;
	start)
		c=$(next start)
		[ "$(cat "$S/fail-start" 2>/dev/null)" != "$c" ] || { echo "start failed" >&2; exit 1; } ;;
	container)
		id=${!#}
		[ -f "$S/containers/$id" ] || { echo "Error: No such container: $id" >&2; exit 1; }
		cat "$S/containers/$id"; echo ;;
	rm)
		id=${!#}
		[ ! -e "$S/fail-rm" ] || { echo "removal failed" >&2; exit 1; }
		rm -f "$S/containers/$id"; echo "$id" ;;
esac
SH;

/** @return array<string,string> A fresh sandbox. */
function xfh_sandbox(): array {
	$root = sys_get_temp_dir() . '/xfh-' . bin2hex( random_bytes( 8 ) );
	$paths = array(
		'root'    => $root,
		'plugin'  => $root . '/plugin',
		'home'    => $root . '/home',
		'work'    => $root . '/work',
		'source'  => $root . '/wp-source',
		'server'  => $root . '/server',
		'bin'     => $root . '/bin',
		'docker'  => $root . '/docker-state',
		'harness' => $root . '/plugin/tests/integration/facet-usage',
	);
	foreach ( array( $paths['home'], $paths['work'], $paths['source'] . '/wp-content/plugins/woocommerce', $paths['server'] . '/services/es-gateway/vendor', $paths['bin'], $paths['docker'] . '/containers', $paths['harness'] ) as $dir ) {
		mkdir( $dir, 0700, true );
	}
	copy( dirname( __DIR__ ) . '/tests/integration/facet-usage/runtime.sh', $paths['harness'] . '/runtime.sh' );
	file_put_contents( $paths['bin'] . '/docker', XFH_FAKE_DOCKER );
	chmod( $paths['bin'] . '/docker', 0700 );
	touch( $paths['docker'] . '/calls.log' );
	register_shutdown_function( 'xfh_remove_tree', $root );

	return $paths;
}

function xfh_remove_tree( string $root ): void {
	if ( ! str_starts_with( $root, sys_get_temp_dir() . '/xfh-' ) || ! is_dir( $root ) ) {
		return;
	}
	exec( 'chmod -R u+rwx ' . escapeshellarg( $root ) . ' && rm -rf ' . escapeshellarg( $root ) );
}

/** @return array{0:int,1:string,2:string} Exit code, stdout, stderr. */
function xfh_run( array $sb, string $command, string $dir ): array {
	$env = array(
		'PATH'                => $sb['bin'] . ':' . getenv( 'PATH' ),
		'HOME'                => $sb['home'],
		'FAKE_DOCKER_STATE'   => $sb['docker'],
		// Discover repositories inside this synthetic sandbox, without inheriting an outer
		// checkout when TMPDIR is a private, ignored directory within the documentation project.
		'GIT_CEILING_DIRECTORIES' => $sb['root'],
		'XFT_INT_DIR'         => $dir,
		'XFT_INT_WP_SOURCE'   => $sb['source'],
		'XFT_INT_SERVER_ROOT' => $sb['server'],
		'XFT_INT_ES_PORT'     => '1',
	);
	$process = proc_open( array( 'bash', $sb['harness'] . '/runtime.sh', $command ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $sb['root'], $env );
	$out     = (string) stream_get_contents( $pipes[1] );
	$err     = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );

	return array( proc_close( $process ), $out, $err );
}

/** @return string[] Docker invocations since the sandbox was created. */
function xfh_calls( array $sb ): array {
	return array_values( array_filter( explode( "\n", (string) file_get_contents( $sb['docker'] . '/calls.log' ) ) ) );
}

function xfh_mutating_calls( array $sb ): array {
	return array_values( array_filter( xfh_calls( $sb ), static fn( $call ) => 1 === preg_match( '/^(rm|create|start|stop|kill) /', $call ) ) );
}

/** @return array<string,string> Container ID => runtime label, as the fake Docker holds them. */
function xfh_containers( array $sb ): array {
	$containers = array();
	foreach ( glob( $sb['docker'] . '/containers/*' ) as $file ) {
		$containers[ basename( $file ) ] = (string) file_get_contents( $file );
	}
	ksort( $containers );

	return $containers;
}

function xfh_fake_container( array $sb, string $label ): string {
	$id = hash( 'sha256', random_bytes( 16 ) );
	file_put_contents( $sb['docker'] . '/containers/' . $id, $label );

	return $id;
}

function xfh_marker( string $path, string $runtime, array $containers, int $created_dir = 1 ): string {
	$lines = array( 'xft141-int-runtime v1', 'path=' . $path, 'runtime_id=' . $runtime, 'created_dir=' . $created_dir );
	foreach ( $containers as $role => $id ) {
		$lines[] = 'container=' . $role . ':' . $id;
	}

	return implode( "\n", $lines ) . "\n";
}

/**
 * An owned runtime exactly as `up` leaves it: a new directory, its marker, labelled containers
 * recorded by full ID, and some runtime files.
 *
 * @return array{runtime:string,containers:array<string,string>}
 */
function xfh_owned_runtime( array $sb, string $dir ): array {
	$runtime = bin2hex( random_bytes( 16 ) );
	mkdir( $dir . '/wordpress/wp-content', 0700, true );
	mkdir( $dir . '/state', 0700 );
	file_put_contents( $dir . '/wordpress/index.php', '<?php' );
	file_put_contents( $dir . '/state/http.jsonl', '' );
	symlink( $sb['plugin'], $dir . '/wordpress/wp-content/xfacets' );
	$containers = array();
	foreach ( array( 'db', 'es', 'gateway' ) as $role ) {
		$containers[ $role ] = xfh_fake_container( $sb, $runtime );
	}
	file_put_contents( $dir . '/' . XFH_MARKER, xfh_marker( realpath( $dir ), $runtime, $containers ) );

	return array( 'runtime' => $runtime, 'containers' => $containers );
}

function xfh_foreign_dir( string $dir ): void {
	mkdir( $dir, 0700, true );
	file_put_contents( $dir . '/keep.txt', 'user data' );
}

$tests = array();

$tests['a_foreign_directory_is_refused_by_down_and_up'] = static function (): void {
	$sb  = xfh_sandbox();
	$dir = $sb['work'] . '/foreign';
	xfh_foreign_dir( $dir );

	list( $code, , $err ) = xfh_run( $sb, 'down', $dir );
	xfacets_not_same( 0, $code, 'down succeeded on a directory it does not own.' );
	xfacets_contains( 'not a runtime owned by this harness', $err, 'down did not explain the refusal.' );
	xfacets_same( 'user data', @file_get_contents( $dir . '/keep.txt' ), 'down deleted foreign data.' );
	xfacets_same( array(), xfh_calls( $sb ), 'down called Docker for a foreign directory.' );

	list( $code, , $err ) = xfh_run( $sb, 'up', $dir );
	xfacets_not_same( 0, $code, 'up claimed a directory with data.' );
	xfacets_not_contains( 'down', $err, 'up suggested down for an unknown directory.' );
	xfacets_false( file_exists( $dir . '/' . XFH_MARKER ), 'up wrote a marker into foreign data.' );
	xfacets_same( array( 'keep.txt' ), array_values( array_diff( scandir( $dir ), array( '.', '..' ) ) ), 'up changed a foreign directory.' );
	xfacets_same( array(), xfh_calls( $sb ), 'up called Docker for a foreign directory.' );
};

$tests['missing_corrupt_injected_or_mismatched_markers_are_refused'] = static function (): void {
	$sb    = xfh_sandbox();
	$good  = $sb['work'] . '/owned';
	mkdir( $good );
	$owned = xfh_owned_runtime( $sb, $good );
	$id    = $owned['runtime'];
	$real  = static fn( $dir ) => realpath( $dir );

	$variants = array(
		'missing'           => null,
		'wrong header'      => static fn( $dir ) => str_replace( 'xft141-int-runtime v1', 'xft141-int-runtime v2', xfh_marker( $real( $dir ), $id, array() ) ),
		'command injection' => static fn( $dir ) => "xft141-int-runtime v1\npath=" . $real( $dir ) . "\nruntime_id=\$(touch " . $dir . "/pwned)\ncreated_dir=1\n",
		'unknown line'      => static fn( $dir ) => xfh_marker( $real( $dir ), $id, array() ) . "rm -rf " . $dir . "\n",
		'duplicate path'    => static fn( $dir ) => xfh_marker( $real( $dir ), $id, array() ) . 'path=' . $real( $dir ) . "\n",
		'bad container'     => static fn( $dir ) => xfh_marker( $real( $dir ), $id, array() ) . "container=db:xft141-int-db\n",
		'other path'        => static fn( $dir ) => (string) file_get_contents( $good . '/' . XFH_MARKER ),
		'marker symlink'    => 'symlink',
	);
	foreach ( $variants as $name => $marker ) {
		$dir = $sb['work'] . '/variant-' . md5( $name );
		xfh_foreign_dir( $dir );
		if ( 'symlink' === $marker ) {
			symlink( $good . '/' . XFH_MARKER, $dir . '/' . XFH_MARKER );
		} elseif ( null !== $marker ) {
			file_put_contents( $dir . '/' . XFH_MARKER, $marker( $dir ) );
		}
		list( $code ) = xfh_run( $sb, 'down', $dir );
		xfacets_not_same( 0, $code, $name . ': down accepted the marker.' );
		xfacets_true( file_exists( $dir . '/keep.txt' ), $name . ': down deleted data.' );
		xfacets_false( file_exists( $dir . '/pwned' ), $name . ': the marker was executed.' );
	}
	xfacets_same( array(), xfh_mutating_calls( $sb ), 'A refused marker led to a Docker mutation.' );
	xfacets_count( 3, xfh_containers( $sb ), 'Another runtime lost its containers.' );
	xfacets_true( file_exists( $good . '/wordpress/index.php' ), 'The runtime whose marker was copied lost data.' );
};

$tests['symlinked_scratch_is_refused_but_equivalent_canonical_paths_work'] = static function (): void {
	$sb     = xfh_sandbox();
	$target = $sb['work'] . '/target';
	xfh_foreign_dir( $target );
	symlink( $target, $sb['work'] . '/link' );

	foreach ( array( 'down', 'up' ) as $command ) {
		list( $code, , $err ) = xfh_run( $sb, $command, $sb['work'] . '/link' );
		xfacets_not_same( 0, $code, $command . ' accepted a symlinked scratch directory.' );
		xfacets_contains( 'symlink', $err, $command . ' did not name the symlink.' );
	}
	xfacets_same( 'user data', @file_get_contents( $target . '/keep.txt' ), 'The symlink target lost data.' );

	// The same owned runtime reached through a symlinked parent is the same canonical path.
	mkdir( $sb['work'] . '/real' );
	mkdir( $sb['work'] . '/real/rt' );
	xfh_owned_runtime( $sb, $sb['work'] . '/real/rt' );
	symlink( $sb['work'] . '/real', $sb['work'] . '/alias' );
	list( $code ) = xfh_run( $sb, 'down', $sb['work'] . '/alias/rt' );
	xfacets_same( 0, $code, 'An equivalent path to an owned runtime was refused.' );
	xfacets_false( file_exists( $sb['work'] . '/real/rt' ), 'The owned runtime was not removed.' );
	xfacets_true( is_dir( $sb['work'] . '/real' ), 'The parent of the runtime was removed.' );
};

$tests['protected_and_unsafe_paths_are_refused_before_any_change'] = static function (): void {
	$sb     = xfh_sandbox();
	$unsafe = array(
		'/',
		'/tmp',
		'/var/tmp',
		'relative/scratch',
		$sb['home'],
		$sb['root'],
		$sb['plugin'],
		$sb['harness'] . '/scratch',
		$sb['source'] . '/scratch',
		$sb['server'] . '/services',
		$sb['work'] . '/..',
	);
	foreach ( $unsafe as $path ) {
		$existed = file_exists( $path );
		list( $code ) = xfh_run( $sb, 'up', $path );
		xfacets_not_same( 0, $code, 'up accepted ' . $path . '.' );
		xfacets_same( $existed, file_exists( $path ), 'up created ' . $path . '.' );
	}

	// A valid-looking marker inside the (fake) home directory must not unlock its deletion.
	file_put_contents( $sb['home'] . '/keep.txt', 'user data' );
	file_put_contents( $sb['home'] . '/' . XFH_MARKER, xfh_marker( realpath( $sb['home'] ), bin2hex( random_bytes( 16 ) ), array() ) );
	list( $code ) = xfh_run( $sb, 'down', $sb['home'] );
	xfacets_not_same( 0, $code, 'down accepted the home directory.' );
	xfacets_true( file_exists( $sb['home'] . '/keep.txt' ), 'down deleted home data.' );
	xfacets_same( array(), xfh_calls( $sb ), 'An unsafe path reached Docker.' );
};

$tests['repository_inside_sandbox_remains_protected'] = static function (): void {
	$sb   = xfh_sandbox();
	$repo = $sb['work'] . '/repository';
	mkdir( $repo, 0700 );
	$process = proc_open( array( 'git', 'init', '--quiet', $repo ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $sb['root'] );
	foreach ( $pipes as $pipe ) {
		stream_get_contents( $pipe );
		fclose( $pipe );
	}
	xfacets_same( 0, proc_close( $process ), 'Synthetic repository initialization failed.' );
	list( $code, $out, $err ) = xfh_run( $sb, 'up', $repo . '/scratch' );
	xfacets_not_same( 0, $code, 'The sandbox ceiling must not hide a repository inside it.' );
	xfacets_contains( 'inside a Git working tree', $out . $err, 'The repository guard did not run.' );
	xfacets_false( file_exists( $repo . '/scratch' ), 'A protected repository acquired scratch files.' );
	xfacets_same( array(), xfh_calls( $sb ), 'A repository path reached fake Docker.' );
};

$tests['owned_cleanup_removes_only_recorded_labelled_containers'] = static function (): void {
	$sb      = xfh_sandbox();
	$other   = bin2hex( random_bytes( 16 ) );
	$foreign = array( xfh_fake_container( $sb, '' ) => '', xfh_fake_container( $sb, $other ) => $other );
	ksort( $foreign );
	$dir   = $sb['work'] . '/runtime';
	mkdir( $dir );
	$owned = xfh_owned_runtime( $sb, $dir );

	list( $code, $out ) = xfh_run( $sb, 'down', $dir );
	xfacets_same( 0, $code, 'Owned cleanup failed.' );
	xfacets_contains( 'removed', $out, 'Owned cleanup did not report success.' );
	xfacets_false( file_exists( $dir ), 'The owned runtime directory was not removed.' );
	xfacets_true( is_dir( $sb['plugin'] ), 'Cleanup followed the plugin symlink.' );
	$removed = array_map( static fn( $call ) => substr( $call, strlen( 'rm -f ' ) ), xfh_mutating_calls( $sb ) );
	sort( $removed );
	$expected = array_values( $owned['containers'] );
	sort( $expected );
	xfacets_same( $expected, $removed, 'Cleanup must remove exactly the recorded containers, by ID.' );
	xfacets_same( $foreign, xfh_containers( $sb ), 'An unlabelled or other-runtime container was removed.' );

	// Repeating is safe, and a foreign directory that appears later is not claimed.
	list( $code, $out ) = xfh_run( $sb, 'down', $dir );
	xfacets_same( 0, $code, 'A repeated cleanup failed.' );
	xfacets_contains( 'nothing was removed', $out, 'A repeated cleanup did not say it was a no-op.' );
	xfh_foreign_dir( $dir );
	list( $code ) = xfh_run( $sb, 'down', $dir );
	xfacets_not_same( 0, $code, 'A later foreign directory at the same path was claimed.' );
	xfacets_true( file_exists( $dir . '/keep.txt' ), 'A later foreign directory lost data.' );
	xfacets_count( 3, xfh_mutating_calls( $sb ), 'Repeated cleanup mutated Docker again.' );
};

$tests['a_tampered_container_record_is_never_removed'] = static function (): void {
	$sb      = xfh_sandbox();
	$foreign = xfh_fake_container( $sb, bin2hex( random_bytes( 16 ) ) );
	$dir     = $sb['work'] . '/runtime';
	mkdir( $dir );
	xfh_owned_runtime( $sb, $dir );
	file_put_contents( $dir . '/' . XFH_MARKER, 'container=gateway:' . $foreign . "\n", FILE_APPEND );

	list( $code, , $err ) = xfh_run( $sb, 'down', $dir );
	xfacets_not_same( 0, $code, 'Cleanup reported success although a record was not owned.' );
	xfacets_contains( 'does not carry this runtime', $err, 'The label mismatch was not reported.' );
	xfacets_true( isset( xfh_containers( $sb )[ $foreign ] ), 'A container with another label was removed.' );
	xfacets_true( file_exists( $dir . '/' . XFH_MARKER ), 'The recovery marker was removed after a refusal.' );
	xfacets_true( file_exists( $dir . '/wordpress/index.php' ), 'Files were removed after a refusal.' );
};

$tests['partial_setup_cleans_up_only_this_run'] = static function (): void {
	$sb      = xfh_sandbox();
	$foreign = xfh_fake_container( $sb, '' );
	file_put_contents( $sb['docker'] . '/fail-start', '2' );
	$dir = $sb['work'] . '/new-runtime';

	list( $code, , $err ) = xfh_run( $sb, 'up', $dir );
	xfacets_not_same( 0, $code, 'A failed setup reported success.' );
	xfacets_contains( 'removing only this runtime', $err, 'The failed setup did not clean up.' );
	xfacets_false( file_exists( $dir ), 'The directory created by the failed setup remains.' );
	xfacets_same( array( $foreign => '' ), xfh_containers( $sb ), 'Cleanup after a failed setup touched another container or missed its own.' );
	$created = count( array_filter( xfh_calls( $sb ), static fn( $call ) => str_starts_with( $call, 'create ' ) ) );
	$removed = count( array_filter( xfh_calls( $sb ), static fn( $call ) => str_starts_with( $call, 'rm -f ' ) ) );
	xfacets_same( array( 2, 2 ), array( $created, $removed ), 'Cleanup must remove exactly the containers this run created.' );

	// A pre-existing empty directory is emptied but kept.
	$empty = $sb['work'] . '/empty';
	mkdir( $empty );
	file_put_contents( $sb['docker'] . '/fail-create', '3' );
	unlink( $sb['docker'] . '/fail-start' );
	list( $code ) = xfh_run( $sb, 'up', $empty );
	xfacets_not_same( 0, $code, 'A failed setup reported success.' );
	xfacets_same( array(), array_values( array_diff( scandir( $empty ), array( '.', '..' ) ) ), 'A failed setup left files behind.' );
	xfacets_same( array( $foreign => '' ), xfh_containers( $sb ), 'The second failed setup leaked or removed containers.' );
};

$tests['docker_or_removal_failures_keep_recovery_metadata_and_fail'] = static function (): void {
	$sb  = xfh_sandbox();
	$dir = $sb['work'] . '/runtime';
	mkdir( $dir );
	xfh_owned_runtime( $sb, $dir );

	touch( $sb['docker'] . '/unavailable' );
	list( $code, , $err ) = xfh_run( $sb, 'down', $dir );
	xfacets_not_same( 0, $code, 'Cleanup reported success without Docker.' );
	xfacets_contains( 'Docker is unavailable', $err, 'The Docker outage was not reported.' );
	xfacets_true( file_exists( $dir . '/' . XFH_MARKER ) && file_exists( $dir . '/wordpress/index.php' ), 'Recovery metadata or files were removed without Docker.' );
	unlink( $sb['docker'] . '/unavailable' );

	touch( $sb['docker'] . '/fail-rm' );
	list( $code, , $err ) = xfh_run( $sb, 'down', $dir );
	xfacets_not_same( 0, $code, 'Cleanup reported success although removal failed.' );
	xfacets_contains( 'cleanup is incomplete', $err, 'The removal failure was not reported.' );
	xfacets_true( file_exists( $dir . '/' . XFH_MARKER ), 'The recovery marker was removed after a failed removal.' );
	xfacets_count( 3, xfh_containers( $sb ), 'Containers vanished although removal failed.' );
	unlink( $sb['docker'] . '/fail-rm' );

	list( $code ) = xfh_run( $sb, 'down', $dir );
	xfacets_same( 0, $code, 'Recovery with the kept metadata failed.' );
	xfacets_false( file_exists( $dir ), 'Recovery did not remove the runtime.' );
	xfacets_same( array(), xfh_containers( $sb ), 'Recovery left containers behind.' );

	// A failed setup whose own cleanup fails keeps its marker for a later down.
	file_put_contents( $sb['docker'] . '/fail-start', '2' );
	touch( $sb['docker'] . '/fail-rm' );
	$new = $sb['work'] . '/failed-setup';
	list( $code ) = xfh_run( $sb, 'up', $new );
	xfacets_not_same( 0, $code, 'A failed setup reported success.' );
	xfacets_true( file_exists( $new . '/' . XFH_MARKER ), 'A failed setup lost its recovery marker.' );
	xfacets_count( 2, xfh_containers( $sb ), 'The failed setup did not record its two containers.' );
	unlink( $sb['docker'] . '/fail-rm' );
	list( $code ) = xfh_run( $sb, 'down', $new );
	xfacets_same( 0, $code, 'down could not recover a failed setup.' );
	xfacets_same( array(), xfh_containers( $sb ), 'Recovery of a failed setup left containers.' );
	xfacets_false( file_exists( $new ), 'Recovery of a failed setup left its directory.' );
};

xfacets_run( $tests, 'Facet usage harness ownership tests' );
