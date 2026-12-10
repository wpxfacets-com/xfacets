<?php
/**
 * Guards the WP-CLI driver's wiring and the rules that keep it a driver.
 *
 * The command itself needs a live WP-CLI runtime to execute, so what is checked here is
 * everything that can go wrong without one: the request-type case, where registration happens,
 * the per-run batch-size override, and the decision that CLI output is not translated. `delete`
 * is the exception: every path ends in `WP_CLI::error()`, so it runs against a recording stub.
 *
 * Run with: php tests/test-cli-index-command.php
 */

namespace WP_CLI\Utils {

	function get_flag_value( $assoc_args, $flag, $default = null ) {
		return $assoc_args[ $flag ] ?? $default;
	}
}

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	/* ------------------------------------------------------------- WP stand-ins */

	$GLOBALS['xfacets_test_options'] = array();
	$GLOBALS['xfacets_test_filters'] = array();

	function add_action( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {}
	function __( $text, $domain = null ) { return $text; }
	function number_format_i18n( $number, $decimals = 0 ) { return (string) $number; }
	function wp_timezone() { return new DateTimeZone( 'UTC' ); }
	function wp_date( $format, $timestamp = null ) { return gmdate( $format, $timestamp ?: time() ); }
	function maybe_unserialize( $value ) { return $value; }
	function absint( $value ) { return abs( (int) $value ); }

	function add_filter( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['xfacets_test_filters'][ $tag ][] = $callback;
	}

	function apply_filters( $hook, $value, ...$args ) {
		foreach ( $GLOBALS['xfacets_test_filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}

		return $value;
	}

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['xfacets_test_options'] )
			? $GLOBALS['xfacets_test_options'][ $name ]
			: $default;
	}

	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['xfacets_test_options'][ $name ] = $value;

		return true;
	}

	function add_option( $name, $value, $deprecated = '', $autoload = null ) {
		if ( array_key_exists( $name, $GLOBALS['xfacets_test_options'] ) ) {
			return false;
		}
		$GLOBALS['xfacets_test_options'][ $name ] = $value;

		return true;
	}

	function delete_option( $name ) {
		unset( $GLOBALS['xfacets_test_options'][ $name ] );

		return true;
	}

	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( $defaults, (array) $args );
	}

	function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
		$out = array();
		foreach ( $pairs as $name => $default ) {
			$out[ $name ] = array_key_exists( $name, (array) $atts ) ? $atts[ $name ] : $default;
		}

		return $out;
	}

	class WP_Error {
		public $code;
		public $message;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_messages() { return array( $this->message ); }
	}

	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

	class XFacets_Test_Wpdb {
		public $options = 'wp_options';

		public function get_col( $query ) {
			return array_key_exists( 'xfacets_sync', $GLOBALS['xfacets_test_options'] )
				? array( $GLOBALS['xfacets_test_options']['xfacets_sync'] )
				: array();
		}
	}

	$GLOBALS['wpdb'] = new XFacets_Test_Wpdb();

	class XFacets_Control_Plane_Client {
		public static function get_max_indexed_products( $refresh = false ) { return 0; }
	}

	class XFacets_Test_Indexable {
		public function get_items_to_sync( $args = null ) { return array( 'items' => array(), 'total' => 500 ); }

		public function delete_index() {
			$GLOBALS['xfacets_test_delete_index_calls'] = ( $GLOBALS['xfacets_test_delete_index_calls'] ?? 0 ) + 1;

			return true;
		}

		/** The engine builds and validates the mapping before deleting anything. */
		public function generate_mapping() {
			return array(
				'settings' => array( 'analysis' => array( 'analyzer' => array( 'default' => array() ) ) ),
				'mappings' => array(
					'_meta'      => array( 'mapping_version' => 'test' ),
					'properties' => array(),
				),
			);
		}

		public function put_mapping( $mapping = null ) { return true; }
	}

	function xfacets_get_catalog_language_adapter() { return 'site'; }
	function xfacets_get_catalog_language_product_ids( $language, $adapter ) { return range( 1, 500 ); }

	class XFacets_Test_Managed_Product_Transport {
		public function uses_gateway() { return true; }
		public function prepare_full_sync( $indexable ) { return $GLOBALS['xfacets_test_prepare_result'] ?? array( 'index_mode' => 'language_partitions_v1', 'manifest_revision' => 4, 'gateway_session_id' => str_repeat( 'b', 32 ), 'language_manifest' => array( array( 'language' => 'en', 'eligible_products' => 500 ) ) ); }
		public function cancel_full_sync( $session_id ) { return true; }
	}

	class XFacets_Test_CLI_Halt extends Exception {}

	/** Records every WP-CLI call; error() halts like the real one, which exits. */
	class WP_CLI {
		public static $calls = array();

		public static function error( $message ) {
			self::$calls[] = array( 'error', $message );
			throw new XFacets_Test_CLI_Halt( $message );
		}

		public static function __callStatic( $name, $arguments ) {
			self::$calls[] = array( $name, $arguments[0] ?? null );
		}
	}

	$GLOBALS['xfacets_test_app'] = (object) array(
		'product_transport' => new XFacets_Test_Managed_Product_Transport(),
	);
	function xfacets() { return $GLOBALS['xfacets_test_app']; }

	function xfacets_factory_create_indexable( $type ) { return new XFacets_Test_Indexable(); }

	require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-sync-batch-result.php';
	require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-sync-state.php';
	require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-controller.php';

	/* ---------------------------------------------------------------- assertions */

	$failures = 0;

	$check = static function ( $condition, $message ) use ( &$failures ) {
		if ( $condition ) {
			echo "PASS {$message}\n";

			return;
		}

		++$failures;
		echo "FAIL {$message}\n";
	};

	$plugin_dir  = dirname( __DIR__ );
	$command_src = file_get_contents( $plugin_dir . '/includes/cli/class-xfacets-cli-index-command.php' );
	$server_src  = file_get_contents( $plugin_dir . '/includes/cli/class-xfacets-cli-server-command.php' );
	$main_src    = file_get_contents( $plugin_dir . '/includes/class-xfacets-main.php' );

	/* ------------------------------------------------------- 1. the request type exists */

	// WP-CLI runs with `is_admin()` false, so without this case the plugin cannot tell a CLI
	// request apart from a front-end one.
	$check(
		1 === preg_match( "/case 'cli':\s*return defined\( 'WP_CLI' \) && WP_CLI;/", $main_src ),
		'is_request() recognises a WP-CLI request'
	);

	/* ---------------------------------------------- 2. registration is guarded and late */

	$check(
		false !== strpos( $main_src, "WP_CLI::add_command( 'xfacets index'" ),
		'the index command is registered'
	);
	$check(
		1 === preg_match( "/is_request\( 'cli' \) && class_exists\( 'WP_CLI' \)/", $main_src ),
		'registration is guarded so a host without WP-CLI cannot fatal'
	);

	// Registration must happen inside includes(), which runs on plugins_loaded. At the top of
	// xfacets.php none of these classes exist yet.
	$includes_at = strpos( $main_src, 'public function includes()' );
	$register_at = strpos( $main_src, "WP_CLI::add_command( 'xfacets index'" );

	$check(
		false !== $includes_at && $register_at > $includes_at,
		'registration happens inside includes(), after the engine is loaded'
	);

	/* --------------------------------------------- 2b. every subcommand is present */

	foreach ( array( 'rebuild', 'status', 'cancel', 'item', 'delete' ) as $subcommand ) {
		$check(
			1 === preg_match( '/@subcommand ' . $subcommand . '\b/', $command_src ),
			sprintf( '`wp xfacets index %s` is declared', $subcommand )
		);
	}

	$check(
		false !== strpos( $main_src, "WP_CLI::add_command( 'xfacets server'" ),
		'`wp xfacets server` is registered'
	);

	/* ------------------------------- 2c. a command class with subcommands is composite */

	// WP-CLI builds a leaf Subcommand from a class that defines `__invoke()` and a composite
	// command from one that does not. A class with both `__invoke()` and methods silently
	// becomes a leaf, and every subcommand then fails as "Too many positional arguments" —
	// which is exactly how `wp xfacets index item 999999` broke.
	foreach ( array( 'index' => $command_src, 'server' => $server_src ) as $name => $src ) {
		$check(
			1 !== preg_match( '/function\s+__invoke\s*\(/', $src ),
			sprintf( 'the `%s` command class defines no __invoke(), so its subcommands route', $name )
		);
	}

	/* ------------------------------------------------- 3. CLI output is not translated */

	// WP-CLI core does not translate its output. Neither should this: a localised error string
	// is unsearchable against English documentation and breaks grep in a deploy log.
	$without_docblocks = preg_replace( '#/\*.*?\*/#s', '', $command_src );
	$server_no_docs    = preg_replace( '#/\*.*?\*/#s', '', $server_src );

	$translated = array();
	foreach ( array( '__(', '_e(', '_n(', '_x(', 'esc_html__(', 'esc_html_e(' ) as $function ) {
		if ( false !== strpos( $without_docblocks, $function ) || false !== strpos( $server_no_docs, $function ) ) {
			$translated[] = $function;
		}
	}

	$check( empty( $translated ), 'the CLI commands emit no translated strings' );

	if ( $translated ) {
		echo '     found: ' . implode( ', ', $translated ) . "\n";
	}

	/* ----------------------- 3b. diagnostics expose no Elasticsearch endpoint or credentials */

	// The customer-side command reports the semantic transport, not physical ES connection data.
	$check(
		false === strpos( $server_no_docs, "['pass']" ) && false === strpos( $server_no_docs, "['user']" ) && false === strpos( $server_no_docs, "['url']" ),
		'server status never reads legacy Elasticsearch connection settings'
	);
	$check(
		false !== strpos( $server_no_docs, "'value' => '(managed gateway)'" )
		&& false !== strpos( $server_no_docs, "'value' => '(managed entitlement)'" )
		&& false !== strpos( $server_no_docs, "'value' => '(managed assigned slot)'" ),
		'server status renders only managed semantic connection labels'
	);

	/* ------------------------------------------ 4. the command owns no sync logic */

	// Everything about batching, locking and session state belongs to the engine. A driver that
	// starts reimplementing it is how the AJAX and CLI paths drift apart.
	// The option name is matched quoted: the command legitimately mentions the
	// `xfacets_sync_batch_size` *filter*, which is the sanctioned way to override a run.
	$reimplemented = array();
	foreach ( array( 'index_items(', 'put_mapping(', 'LOCK_OPTION', "'xfacets_sync'", 'add_option(' ) as $needle ) {
		if ( false !== strpos( $without_docblocks, $needle ) ) {
			$reimplemented[] = $needle;
		}
	}

	$check( empty( $reimplemented ), 'the CLI command drives the engine rather than reimplementing it' );

	/* -------------------------------------- 5. exit status reflects failed products */

	$check(
		false !== strpos( $without_docblocks, 'allow-failures' ),
		'a run with failures can be forced to exit 0 explicitly'
	);
	$check(
		1 === preg_match( '/failed > 0 && ! \$allow_failures/', $without_docblocks ),
		'failures exit non-zero by default so a deploy pipeline notices'
	);
	$check(
		false !== strpos( $without_docblocks, '$engine->get_sync_log( true )' )
		&& 1 === preg_match( '/0 === \$failed && \$session_errors[\s\S]*?WP_CLI::error\(/', $without_docblocks ),
		'a manifest commit failure cannot be reported as a successful CLI rebuild'
	);

	/* ------------------------- 5b. the engine makes no blocking remote call to start */

	// `get_max_indexed_products( true )` issues a `wp_remote_request` with a 30-second timeout.
	// Inside `start_sync()` that made clicking Start in wp-admin, and running the CLI command,
	// appear to hang on any host with restricted outbound HTTP. Refreshing belongs to a driver,
	// where the wait can be announced.
	$engine_src = preg_replace(
		'#/\*.*?\*/|//[^\n]*#s',
		'',
		file_get_contents( $plugin_dir . '/includes/controllers/class-xfacets-indexer-controller.php' )
	);

	$check(
		false === strpos( $engine_src, 'get_max_indexed_products( true )' ),
		'the engine never forces a subscriptions API refresh'
	);
	$check(
		false !== strpos( $without_docblocks, 'get_max_indexed_products( true )' ),
		'the CLI driver refreshes the entitlement itself, before starting'
	);

	/* ------------------------------------- 6. the per-run batch size override works */

	$GLOBALS['xfacets_test_options'] = array( 'xfacets_settings' => array( 'es' => array( 'sync_batch_size' => 300 ) ) );
	$GLOBALS['xfacets_test_filters'] = array();

	$engine = new XFacets_Indexer_Controller();
	$engine->start_sync( 'product', array( 'driver' => 'cli' ) );

	$check( 300 === (int) $engine->get_sync_log()['limit'], 'without an override the session uses the stored batch size' );

	// What `--batch-size=50` does.
	add_filter( 'xfacets_sync_batch_size', static function () { return 50; } );

	$engine = new XFacets_Indexer_Controller();
	$engine->start_sync( 'product', array( 'driver' => 'cli', 'force' => true ) );

	$check( 50 === (int) $engine->get_sync_log()['limit'], 'the filter overrides the batch size for one run' );
	$check(
		300 === (int) get_option( 'xfacets_settings' )['es']['sync_batch_size'],
		'overriding the batch size does not write to the stored setting'
	);

	// A nonsense override must not produce a zero-sized batch, which would loop forever.
	$GLOBALS['xfacets_test_filters'] = array();
	add_filter( 'xfacets_sync_batch_size', static function () { return 0; } );

	$engine = new XFacets_Indexer_Controller();
	$engine->start_sync( 'product', array( 'driver' => 'cli', 'force' => true ) );

	$check( 1 === (int) $engine->get_sync_log()['limit'], 'a zero batch size is floored at 1 rather than looping forever' );

	/* ---------------------- 7. index delete refuses without reaching the index */

	// The managed gateway owns the product index. `delete` stops at the live-session check or
	// at the explicit refusal; it never prompts for confirmation or deletes anything.
	require_once $plugin_dir . '/includes/cli/class-xfacets-cli-index-command.php';

	$GLOBALS['xfacets_test_delete_index_calls'] = 0;

	$command    = new XFacets_CLI_Index_Command();
	$run_delete = static function () use ( $command ) {
		WP_CLI::$calls = array();
		try {
			$command->delete( array(), array( 'yes' => true ) );
		} catch ( XFacets_Test_CLI_Halt $halt ) {
			// Expected: every path ends in WP_CLI::error().
		}

		return WP_CLI::$calls;
	};

	// Section 6 left a fresh session running.
	$check(
		array( array( 'error', 'A re-index is running. Cancel it first with: wp xfacets index cancel' ) ) === $run_delete(),
		'index delete refuses while a reindex is running'
	);

	$GLOBALS['xfacets_test_options'] = array();
	$check(
		array( array( 'error', 'The managed gateway does not allow direct index deletion. Use the confirmed reset action in the WPXFacets dashboard.' ) ) === $run_delete(),
		'index delete otherwise ends with the explicit managed-gateway refusal and no prompt'
	);
	$check( 0 === $GLOBALS['xfacets_test_delete_index_calls'], 'index delete never deletes the product index' );

	/* -------------- 8. --force is suggested only for a takeover it can actually perform */

	$run_rebuild = static function ( array $assoc_args ) use ( $command ) {
		WP_CLI::$calls = array();
		try {
			$command->rebuild( array(), $assoc_args + array( 'yes' => true ) );
		} catch ( XFacets_Test_CLI_Halt $halt ) {
			// Expected: a refused start ends in WP_CLI::error().
		}

		return array_values( array_filter( WP_CLI::$calls, static fn( $call ) => 'error' === $call[0] ) );
	};

	$GLOBALS['xfacets_test_options'] = array( 'xfacets_settings' => array( 'es' => array( 'sync_batch_size' => 300 ) ) );
	$GLOBALS['xfacets_test_filters'] = array();
	( new XFacets_Indexer_Controller() )->start_sync( 'product', array( 'driver' => 'ajax' ) );
	$takeover = $run_rebuild( array() );
	$check(
		1 === count( $takeover )
		&& 0 === strpos( $takeover[0][1], 'A re-index started by ajax is still running' )
		&& str_ends_with( $takeover[0][1], ' Use --force to take it over.' ),
		'a live local session still suggests --force to take it over'
	);

	$GLOBALS['xfacets_test_options'] = array( 'xfacets_settings' => array( 'es' => array( 'sync_batch_size' => 300 ) ) );
	$GLOBALS['xfacets_test_prepare_result'] = new WP_Error( 'xfacets_gateway_stale_manifest_revision', 'The managed gateway rejected the request.' );
	foreach ( array( array(), array( 'force' => true ) ) as $assoc_args ) {
		$refused = $run_rebuild( $assoc_args );
		$check(
			array( array( 'error', 'The managed gateway rejected the request.' ) ) === $refused,
			sprintf( 'a gateway refusal keeps its exact message and never suggests --force (%s)', empty( $assoc_args ) ? 'plain' : 'forced' )
		);
	}
	unset( $GLOBALS['xfacets_test_prepare_result'] );

	echo "\n" . ( $failures > 0 ? "{$failures} failing checks\n" : "all checks passed\n" );

	exit( $failures > 0 ? 1 : 0 );
}
