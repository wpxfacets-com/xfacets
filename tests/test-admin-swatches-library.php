<?php
/**
 * XFT-188: the shared swatch library — validation, exact identity, bounds, the atomic
 * compare-and-write repository and the authorized admin endpoints.
 *
 * Runs the production library, repository and admin controller against the in-memory WordPress
 * of `tests/fixtures/swatches-wp.php`, whose `$wpdb` applies MySQL's semantics to the options row
 * (a duplicate INSERT fails, the guarded UPDATE compares bytes) and can change the row between the
 * repository's read and its write.
 *
 * Run with: php tests/test-admin-swatches-library.php
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/swatches-wp.php';
require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-swatches.php';

/** A valid color swatch as the editor posts it. */
function xfs_color( array $overrides = array() ) {
	return array_merge(
		array(
			'name'     => 'Black',
			'type'     => 'color',
			'color'    => '#222222',
			'mappings' => array(),
		),
		$overrides
	);
}

function xfs_meta( $field, $value ) {
	return array( 'source' => 'meta_field', 'field' => $field, 'value' => $value );
}

function xfs_attr( $field, $term_id ) {
	return array( 'source' => 'product_attribute', 'field' => $field, 'term_id' => $term_id );
}

/** Save through the repository as the endpoint does; returns the committed library or the error. */
function xfs_save( array $input, $id = 0, $revision = null ) {
	$swatch = XFacets_Swatch_Library::normalize_swatch( $input );
	if ( is_wp_error( $swatch ) ) {
		return $swatch;
	}
	$revision = $revision ?? XFacets_Swatch_Repository::read_fresh()['revision'];

	return XFacets_Swatch_Repository::compare_and_write(
		$revision,
		static fn( $library ) => XFacets_Swatch_Library::with_swatch( $library, $swatch, $id )
	);
}

function xfs_code( $error ) {
	return is_wp_error( $error ) ? $error->get_error_code() : 'not an error: ' . json_encode( $error );
}

/** Call an endpoint with POST fields; returns the JSON response it sent. */
function xfs_call( $method, array $post ) {
	$_POST = array_map( static fn( $value ) => is_string( $value ) ? addslashes( $value ) : $value, $post );
	try {
		XFacets_Admin_Swatches::$method();
	} catch ( XFS_Json_Response $response ) {
		return $response;
	}
	xfacets_fail( "$method sent no JSON response." );
}

$tests = array(

	// --- Validation ------------------------------------------------------------------------------

	'colors are strict #rrggbb and stored lower-case' => function () {
		xfs_reset();
		xfacets_same( '#abcdef', XFacets_Swatch_Library::normalize_swatch( xfs_color( array( 'color' => '#ABCDEF' ) ) )['color'], 'Upper case is normalized.' );
		foreach ( array( '#fff', '#ffffff00', 'red', '#GGGGGG', '222222', ' #222222', '#222222 ', '', null, array( '#222222' ) ) as $bad ) {
			xfacets_same( 'xfacets_swatches_invalid_color', xfs_code( XFacets_Swatch_Library::normalize_swatch( xfs_color( array( 'color' => $bad ) ) ) ), 'Rejected: ' . json_encode( $bad ) );
		}
	},
	'there is no text type and names are bounded' => function () {
		xfs_reset();
		xfacets_same( 'xfacets_swatches_invalid_type', xfs_code( XFacets_Swatch_Library::normalize_swatch( xfs_color( array( 'type' => 'text' ) ) ) ), 'Text swatches do not exist.' );
		xfacets_same( 'xfacets_swatches_invalid_name', xfs_code( XFacets_Swatch_Library::normalize_swatch( xfs_color( array( 'name' => '   ' ) ) ) ), 'An empty name is rejected.' );
		xfacets_same( 'xfacets_swatches_invalid_name', xfs_code( XFacets_Swatch_Library::normalize_swatch( xfs_color( array( 'name' => str_repeat( 'a', 61 ) ) ) ) ), '61 characters are too many.' );
		xfacets_same( str_repeat( 'é', 60 ), XFacets_Swatch_Library::normalize_swatch( xfs_color( array( 'name' => str_repeat( 'é', 60 ) ) ) )['name'], '60 multibyte characters (120 bytes) fit.' );
		xfacets_same( 240, strlen( XFacets_Swatch_Library::normalize_swatch( xfs_color( array( 'name' => str_repeat( '😀', 60 ) ) ) )['name'] ), '60 four-byte characters are exactly the 240-byte maximum.' );
	},
	'meta values are exact: case, literal 0, delimiters and Unicode forms stay distinct' => function () {
		xfs_reset();
		$swatch = XFacets_Swatch_Library::normalize_swatch( xfs_color( array( 'mappings' => array(
			xfs_meta( 'color', 'Red' ),
			xfs_meta( 'color', 'red' ),
			xfs_meta( 'color', '0' ),
			xfs_meta( 'color', ' Red ' ),
			xfs_meta( 'color', "Cafe\u{0301}" ),
			xfs_meta( 'color', "Caf\u{00E9}" ),
		) ) ) );
		xfacets_false( is_wp_error( $swatch ), 'Every exact variant is its own value.' );
		xfacets_same( array( 'Red', 'red', '0', ' Red ', "Cafe\u{0301}", "Caf\u{00E9}" ), array_column( $swatch['mappings'], 'value' ), 'Values are stored byte for byte, never trimmed or normalized.' );
		foreach ( array( '', 0, null, true, array( 'a' ), serialize( array( 'red' ) ), str_repeat( 'é', 101 ), "\xff\xfe" ) as $bad ) {
			xfacets_same( 'xfacets_swatches_invalid_meta_value', xfs_code( XFacets_Swatch_Library::normalize_mapping( xfs_meta( 'color', $bad ) ) ), 'Rejected meta value: ' . json_encode( $bad ) );
		}
		xfacets_same( 200, strlen( XFacets_Swatch_Library::normalize_mapping( xfs_meta( 'color', str_repeat( 'é', 100 ) ) )['value'] ), '200 bytes is the maximum.' );
	},
	'length-prefixed identities never collide across delimiters' => function () {
		$a = XFacets_Swatch_Library::identity( 'meta_field', 'a|b', 'c' );
		$b = XFacets_Swatch_Library::identity( 'meta_field', 'a', 'b|c' );
		$c = XFacets_Swatch_Library::identity( 'meta_field', 'a:1:b', 'c' );
		$d = XFacets_Swatch_Library::identity( 'meta_field', 'a', '1:b:c' );
		xfacets_same( 4, count( array_unique( array( $a, $b, $c, $d ) ) ), 'Four different tuples, four identities.' );
		xfs_reset();
		$saved = xfs_save( xfs_color( array( 'mappings' => array( xfs_meta( 'a|b', 'c' ) ) ) ) );
		$other = xfs_save( xfs_color( array( 'name' => 'Other', 'mappings' => array( xfs_meta( 'a', 'b|c' ) ) ) ) );
		xfacets_false( is_wp_error( $other ), 'A delimiter-shaped tuple is not a duplicate: ' . xfs_code( $other ) );
	},
	'meta keys follow the indexer rule: protected and denied keys are refused' => function () {
		xfs_reset();
		foreach ( array( '_price', '_secret_color', 'api_key', 'customer_password' ) as $key ) {
			xfacets_same( 'xfacets_swatches_protected_meta_key', xfs_code( XFacets_Swatch_Library::normalize_mapping( xfs_meta( $key, 'Red' ) ) ), "$key must be refused." );
		}
		xfacets_false( is_wp_error( XFacets_Swatch_Library::normalize_mapping( xfs_meta( '_thumbnail_id', '5' ) ) ), 'The indexer allowlist applies the same way.' );
		xfacets_false( is_wp_error( XFacets_Swatch_Library::normalize_mapping( xfs_meta( 'Product_Color', 'Red' ) ) ), 'Case is part of the key, not a reason to refuse.' );
	},
	'attribute mappings need an existing term of a global attribute' => function () {
		xfs_reset();
		$black = xfs_term( 'pa_color', 'black', 'Black' );
		$cat   = xfs_term( 'product_cat', 'black', 'Black' );
		xfacets_same( array( 'source' => 'product_attribute', 'field' => 'pa_color', 'term_id' => $black ), XFacets_Swatch_Library::normalize_mapping( xfs_attr( 'pa_color', (string) $black ) ), 'A term ID string is accepted and stored as an int.' );
		xfacets_same( 'xfacets_swatches_invalid_term', xfs_code( XFacets_Swatch_Library::normalize_mapping( xfs_attr( 'pa_material', $black ) ) ), 'A term of another attribute is refused.' );
		xfacets_same( 'xfacets_swatches_invalid_attribute', xfs_code( XFacets_Swatch_Library::normalize_mapping( xfs_attr( 'product_cat', $cat ) ) ), 'Generic taxonomies are out of scope.' );
		xfacets_same( 'xfacets_swatches_invalid_term', xfs_code( XFacets_Swatch_Library::normalize_mapping( xfs_attr( 'pa_color', 999 ) ) ), 'A missing term is refused.' );
		xfacets_same( 'xfacets_swatches_invalid_term', xfs_code( XFacets_Swatch_Library::normalize_mapping( xfs_attr( 'pa_color', 'black' ) ) ), 'A slug is not an identity.' );
	},
	'images must be allowed local image attachments' => function () {
		xfs_reset();
		xfs_attachment( 7, '2026/10/cotton.jpg' );
		xfs_attachment( 8, '2026/10/logo.svg', 'image/svg+xml' );
		xfs_attachment( 9, '2026/10/sheet.pdf', 'application/pdf' );
		xfacets_same( 7, XFacets_Swatch_Library::normalize_swatch( array( 'name' => 'Cotton', 'type' => 'image', 'attachment_id' => '7', 'mappings' => array() ) )['attachment_id'], 'A JPEG attachment is accepted.' );
		foreach ( array( 8, 9, 404, 0, -1, 'x' ) as $bad ) {
			xfacets_same( 'xfacets_swatches_invalid_image', xfs_code( XFacets_Swatch_Library::normalize_swatch( array( 'name' => 'Bad', 'type' => 'image', 'attachment_id' => $bad, 'mappings' => array() ) ) ), 'Rejected attachment ' . json_encode( $bad ) );
		}
	},

	// --- Conflicts, bounds and IDs ---------------------------------------------------------------

	'one value maps to at most one swatch, within and across swatches' => function () {
		xfs_reset();
		xfacets_same( 'xfacets_swatches_duplicate', xfs_code( XFacets_Swatch_Library::normalize_swatch( xfs_color( array( 'mappings' => array( xfs_meta( 'color', 'Red' ), xfs_meta( 'color', 'Red' ) ) ) ) ) ), 'A duplicate inside one swatch is refused.' );
		$first = xfs_save( xfs_color( array( 'mappings' => array( xfs_meta( 'color', 'Red' ) ) ) ) );
		$clash = xfs_save( xfs_color( array( 'name' => 'Crimson', 'mappings' => array( xfs_meta( 'color', 'Red' ) ) ) ) );
		xfacets_same( 'xfacets_swatches_conflict', xfs_code( $clash ), 'Another swatch cannot take the same value.' );
		xfacets_contains( 'Black', $clash->get_error_message(), 'The message names the owning swatch.' );
		xfacets_same( 1, count( xfs_stored_library()['swatches'] ), 'A refused save writes nothing.' );
		$edit = xfs_save( xfs_color( array( 'color' => '#000000', 'mappings' => array( xfs_meta( 'color', 'Red' ), xfs_meta( 'color', 'red' ) ) ) ), 1 );
		xfacets_false( is_wp_error( $edit ), 'A swatch may keep its own mappings when edited.' );
	},
	'ids are allocated from the stored row and never reused' => function () {
		xfs_reset();
		xfs_save( xfs_color( array( 'name' => 'A' ) ) );
		xfs_save( xfs_color( array( 'name' => 'B' ) ) );
		$library = XFacets_Swatch_Repository::read_fresh();
		$deleted = XFacets_Swatch_Repository::compare_and_write( $library['revision'], static fn( $l ) => XFacets_Swatch_Library::without_swatch( $l, 2 ) );
		$third   = xfs_save( xfs_color( array( 'name' => 'C' ) ) );
		xfacets_same( array( 1, 3 ), array_column( $third['swatches'], 'id' ), 'ID 2 is not reused after deletion.' );
		xfacets_same( 4, $third['next_id'], 'next_id only grows.' );
		xfacets_same( 4, $third['revision'], 'Every write bumps the revision.' );
	},
	'deleting a swatch removes its mappings and nothing else' => function () {
		xfs_reset();
		$black = xfs_term( 'pa_color', 'black', 'Black' );
		xfs_attachment( 7, '2026/10/cotton.jpg' );
		xfs_save( array( 'name' => 'Cotton', 'type' => 'image', 'attachment_id' => 7, 'mappings' => array( xfs_attr( 'pa_color', $black ) ) ) );
		$library = XFacets_Swatch_Repository::read_fresh();
		$after   = XFacets_Swatch_Repository::compare_and_write( $library['revision'], static fn( $l ) => XFacets_Swatch_Library::without_swatch( $l, 1 ) );
		xfacets_same( array(), $after['swatches'], 'The swatch and its mapping are gone.' );
		xfacets_true( isset( $GLOBALS['xfs']['terms'][ $black ] ), 'The term remains.' );
		xfacets_true( isset( $GLOBALS['xfs']['posts'][7] ), 'The attachment remains.' );
		xfacets_same( 'xfacets_swatches_not_found', xfs_code( XFacets_Swatch_Repository::compare_and_write( $after['revision'], static fn( $l ) => XFacets_Swatch_Library::without_swatch( $l, 1 ) ) ), 'Deleting it again reports not found.' );
	},
	'count and serialized-byte bounds reject the whole write' => function () {
		xfs_reset();
		$long_key = str_repeat( 'k', 250 );
		$mappings = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$mappings[] = xfs_meta( $long_key, sprintf( '%03d', $i ) . str_repeat( 'v', 190 ) );
		}
		xfacets_same( 'xfacets_swatches_limit', xfs_code( XFacets_Swatch_Library::normalize_swatch( xfs_color( array( 'mappings' => array_merge( $mappings, array( xfs_meta( 'x', 'y' ) ) ) ) ) ) ), '26 mappings exceed the per-swatch limit.' );
		$saved = 0;
		$error = null;
		for ( $n = 0; $n < 200; $n++ ) {
			$batch = array_map( static fn( $m ) => xfs_meta( $m['field'], $n . '-' . substr( $m['value'], 0, 180 ) ), $mappings );
			$result = xfs_save( xfs_color( array( 'name' => "S$n", 'mappings' => $batch ) ) );
			if ( is_wp_error( $result ) ) {
				$error = $result;
				break;
			}
			++$saved;
		}
		xfacets_same( 'xfacets_swatches_limit', xfs_code( $error ), 'Long mappings hit the byte budget before the count limits.' );
		$stored = xfs_stored_library();
		xfacets_same( $saved, count( $stored['swatches'] ), 'The refused write left the previous library intact.' );
		xfacets_true( strlen( serialize( $stored ) ) <= XFacets_Swatch_Library::MAX_LIBRARY_BYTES, 'The stored library is within the budget.' );
		xfacets_contains( (string) XFacets_Swatch_Library::MAX_LIBRARY_BYTES, $error->get_error_message(), 'The message states the limit.' );
		xfacets_same( strlen( serialize( $stored ) ), XFacets_Swatch_Library::serialized_bytes( $stored ), 'The budget is measured on the stored encoding.' );
	},

	// --- Atomic compare-and-write ----------------------------------------------------------------

	'the first write is a non-autoloaded INSERT; a racing first write loses as stale' => function () {
		xfs_reset();
		$GLOBALS['wpdb']->before_write = static function () {
			$other = XFacets_Swatch_Library::empty_library();
			$other['revision'] = 1;
			$other['next_id']  = 2;
			$other['swatches'] = array( array( 'id' => 1, 'name' => 'Theirs', 'type' => 'color', 'color' => '#111111', 'mappings' => array() ) );
			xfs_store_library( $other );
		};
		$result = xfs_save( xfs_color( array( 'name' => 'Mine' ) ), 0, 0 );
		xfacets_same( 'xfacets_swatches_stale_revision', xfs_code( $result ), 'The losing INSERT never upserts.' );
		xfacets_same( 'Theirs', xfs_stored_library()['swatches'][0]['name'], 'The winner is intact.' );
		xfacets_same( 'Theirs', $result->get_error_data()['library']['swatches'][0]['name'], 'The stale answer carries the fresh library.' );
		xfacets_same( 'off', $GLOBALS['xfs']['options']['xfacets_swatches']['autoload'], 'The option is not autoloaded.' );
	},
	'two writers at the same revision: the second is rejected and nothing is lost' => function () {
		xfs_reset();
		xfs_save( xfs_color( array( 'name' => 'Base', 'mappings' => array( xfs_meta( 'color', 'Base' ) ) ) ) );
		$seen = XFacets_Swatch_Repository::read_fresh()['revision'];
		// Writer B commits between writer A's read and write.
		$GLOBALS['wpdb']->before_write = static function () use ( $seen ) {
			$GLOBALS['wpdb']->before_write = null;
			$b = xfs_save( xfs_color( array( 'name' => 'B', 'mappings' => array( xfs_meta( 'color', 'B' ) ) ) ), 0, $seen );
			xfacets_false( is_wp_error( $b ), 'Writer B commits.' );
		};
		$a = xfs_save( xfs_color( array( 'name' => 'A', 'mappings' => array( xfs_meta( 'color', 'A' ) ) ) ), 0, $seen );
		xfacets_same( 'xfacets_swatches_stale_revision', xfs_code( $a ), 'Writer A loses instead of overwriting B.' );
		$stored = xfs_stored_library();
		xfacets_same( array( 'Base', 'B' ), array_column( $stored['swatches'], 'name' ), 'B and the base survive; A wrote nothing.' );
		xfacets_same( array( 1, 2 ), array_column( $stored['swatches'], 'id' ), 'No duplicate or skipped IDs.' );
		$retry = xfs_save( xfs_color( array( 'name' => 'A', 'mappings' => array( xfs_meta( 'color', 'A' ) ) ) ), 0, $a->get_error_data()['library']['revision'] );
		xfacets_same( array( 1, 2, 3 ), array_column( $retry['swatches'], 'id' ), 'Saving again from the fresh revision succeeds with a new ID.' );
	},
	'a stale editor revision is rejected before any write' => function () {
		xfs_reset();
		xfs_save( xfs_color() );
		$count  = count( $GLOBALS['wpdb']->queries );
		$result = xfs_save( xfs_color( array( 'name' => 'Old tab' ) ), 0, 0 );
		xfacets_same( 'xfacets_swatches_stale_revision', xfs_code( $result ), 'Revision 0 is stale after the first save.' );
		xfacets_same( 1, count( $GLOBALS['wpdb']->queries ) - $count, 'Only the read ran.' );
	},
	'a failed write reports persistence_failed and invalidates the cache' => function () {
		xfs_reset();
		xfs_save( xfs_color() );
		get_option( 'xfacets_swatches' );
		xfacets_true( false !== wp_cache_get( 'xfacets_swatches', 'options' ), 'Fixture: the option is cached.' );
		$GLOBALS['wpdb']->fail_writes = true;
		$result = xfs_save( xfs_color( array( 'name' => 'Lost' ) ), 1 );
		xfacets_same( 'xfacets_swatches_persistence_failed', xfs_code( $result ), 'A failed UPDATE is reported, never claimed as saved.' );
		xfacets_false( wp_cache_get( 'xfacets_swatches', 'options' ), 'The cached copy is dropped.' );
		$GLOBALS['wpdb']->fail_writes = false;
		$GLOBALS['wpdb']->fail_reads  = true;
		xfacets_same( 'xfacets_swatches_persistence_failed', xfs_code( xfs_save( xfs_color( array( 'name' => 'x' ) ), 1, 1 ) ), 'A failed read writes nothing.' );
	},
	'a stale persistent cache cannot satisfy the check; writes read the database' => function () {
		xfs_reset();
		xfs_save( xfs_color() );
		$stale = XFacets_Swatch_Library::empty_library();
		wp_cache_set( 'xfacets_swatches', serialize( $stale ), 'options' );
		xfacets_same( 'xfacets_swatches_stale_revision', xfs_code( xfs_save( xfs_color( array( 'name' => 'x' ) ), 0, 0 ) ), 'Revision 0 from a stale cache is still stale.' );
		$ok = xfs_save( xfs_color( array( 'name' => 'x' ) ), 0, 1 );
		xfacets_same( 2, $ok['revision'], 'The database revision decides.' );
		xfacets_same( 2, XFacets_Swatch_Repository::get()['revision'], 'After the write, readers see the committed library.' );
	},
	'a corrupt option is an error for writes and an empty library for the storefront' => function () {
		xfs_reset();
		$GLOBALS['xfs']['options']['xfacets_swatches'] = array( 'value' => serialize( array( 'schema' => 99 ) ), 'autoload' => 'off' );
		xfacets_same( 'xfacets_swatches_corrupt', xfs_code( XFacets_Swatch_Repository::read_fresh() ), 'The admin sees the error.' );
		xfacets_same( 'xfacets_swatches_corrupt', xfs_code( xfs_save( xfs_color(), 0, 0 ) ), 'Nothing overwrites it silently.' );
		XFacets_Swatch_Repository::reset();
		xfacets_same( array(), XFacets_Swatch_Repository::get()['swatches'], 'The storefront falls back to plain values.' );
	},

	// --- Endpoints -------------------------------------------------------------------------------

	'endpoints require manage_options and the swatches nonce' => function () {
		foreach ( array( 'ajax_save', 'ajax_delete', 'ajax_values' ) as $method ) {
			xfs_reset();
			$GLOBALS['xfs']['can'] = false;
			$response = xfs_call( $method, array( 'revision' => '0', 'swatch' => json_encode( xfs_color() ), 'id' => '1' ) );
			xfacets_same( array( false, 403, 'forbidden' ), array( $response->success, $response->status, $response->data['code'] ), "$method without the capability." );
			xfs_reset();
			$GLOBALS['xfs']['nonce'] = false;
			$response = xfs_call( $method, array( 'revision' => '0', 'swatch' => json_encode( xfs_color() ), 'id' => '1' ) );
			xfacets_same( array( false, 403 ), array( $response->success, $response->status ), "$method without the nonce." );
			xfacets_same( null, xfs_stored_library(), "$method wrote nothing." );
		}
	},
	'save validates input strictly and answers with codes' => function () {
		xfs_reset();
		$ok = xfs_call( 'ajax_save', array( 'revision' => '0', 'id' => '0', 'swatch' => json_encode( xfs_color( array( 'mappings' => array( xfs_meta( 'color', "O'Brien \"Red\"" ) ) ) ) ) ) );
		xfacets_true( $ok->success, 'A valid save succeeds.' );
		xfacets_same( "O'Brien \"Red\"", xfs_stored_library()['swatches'][0]['mappings'][0]['value'], 'Slashed POST data is unslashed exactly once.' );
		xfacets_same( 1, $ok->data['library']['revision'], 'The answer carries the new revision.' );
		foreach ( array(
			'revision missing'   => array( 'id' => '0', 'swatch' => json_encode( xfs_color() ) ),
			'revision negative'  => array( 'revision' => '-1', 'id' => '0', 'swatch' => json_encode( xfs_color() ) ),
			'revision padded'    => array( 'revision' => '01', 'id' => '0', 'swatch' => json_encode( xfs_color() ) ),
			'swatch not JSON'    => array( 'revision' => '1', 'id' => '0', 'swatch' => '{' ),
			'swatch too large'   => array( 'revision' => '1', 'id' => '0', 'swatch' => str_repeat( ' ', 70000 ) ),
			'swatch array field' => array( 'revision' => '1', 'id' => '0', 'swatch' => array( 'name' => 'x' ) ),
		) as $label => $post ) {
			$response = xfs_call( 'ajax_save', $post );
			xfacets_same( array( false, 400 ), array( $response->success, $response->status ), $label );
		}
		$stale = xfs_call( 'ajax_save', array( 'revision' => '0', 'id' => '0', 'swatch' => json_encode( xfs_color( array( 'name' => 'Late' ) ) ) ) );
		xfacets_same( array( false, 409, 'stale_revision' ), array( $stale->success, $stale->status, $stale->data['code'] ), 'A stale save is a 409.' );
		xfacets_same( 1, $stale->data['library']['revision'], 'It carries the fresh library.' );
		$clash = xfs_call( 'ajax_save', array( 'revision' => '1', 'id' => '0', 'swatch' => json_encode( xfs_color( array( 'name' => 'Clash', 'mappings' => array( xfs_meta( 'color', "O'Brien \"Red\"" ) ) ) ) ) ) );
		xfacets_same( array( 409, 'conflict' ), array( $clash->status, $clash->data['code'] ), 'A conflict is a 409.' );
		$GLOBALS['wpdb']->fail_writes = true;
		$failed = xfs_call( 'ajax_save', array( 'revision' => '1', 'id' => '1', 'swatch' => json_encode( xfs_color() ) ) );
		xfacets_same( array( 500, 'persistence_failed' ), array( $failed->status, $failed->data['code'] ), 'A storage failure is a 500.' );
	},
	'delete removes one swatch and a missing one returns the fresh library' => function () {
		xfs_reset();
		xfs_save( xfs_color() );
		$response = xfs_call( 'ajax_delete', array( 'revision' => '1', 'id' => '1' ) );
		xfacets_true( $response->success, 'Deleted.' );
		xfacets_same( array(), $response->data['library']['swatches'], 'The answer lists the remaining swatches.' );
		$again = xfs_call( 'ajax_delete', array( 'revision' => '2', 'id' => '1' ) );
		xfacets_same( array( 409, 'not_found', 2 ), array( $again->status, $again->data['code'], $again->data['library']['revision'] ), 'A repeated delete reports not found with the fresh library.' );
		$bad = xfs_call( 'ajax_delete', array( 'revision' => '2', 'id' => 'x' ) );
		xfacets_same( 400, $bad->status, 'A malformed ID is refused.' );
	},
	'the admin view resolves term names, deleted terms and image states in one term query' => function () {
		xfs_reset();
		$black = xfs_term( 'pa_color', 'black', 'Black', 'en' );
		$gone  = xfs_term( 'pa_color', 'gone', 'Gone' );
		xfs_attachment( 7, '2026/10/cotton.jpg' );
		xfs_save( xfs_color( array( 'mappings' => array( xfs_attr( 'pa_color', $black ), xfs_attr( 'pa_color', $gone ), xfs_meta( 'color', '0' ) ) ) ) );
		xfs_save( array( 'name' => 'Cotton', 'type' => 'image', 'attachment_id' => 7, 'mappings' => array() ) );
		unset( $GLOBALS['xfs']['terms'][ $gone ] );
		$library = XFacets_Swatch_Repository::read_fresh();
		$library['swatches'][] = array( 'id' => 9, 'name' => 'Pending', 'type' => 'image', 'attachment_id' => 0, 'pending_url' => 'https://other.test/a.jpg', 'mappings' => array() );
		$GLOBALS['xfs']['term_queries'] = 0;
		$view = XFacets_Admin_Swatches::admin_view( $library );
		xfacets_same( 1, $GLOBALS['xfs']['term_queries'], 'One term query for every mapping.' );
		$maps = $view['swatches'][0]['mappings'];
		xfacets_same( array( 'term_id' => $black, 'slug' => 'black', 'name' => 'Black', 'lang' => 'en' ), $maps[0]['term'], 'Live terms show name, slug and language.' );
		xfacets_same( null, $maps[1]['term'], 'A deleted term is flagged by a null term.' );
		xfacets_same( 'Color', $maps[0]['field_label'], 'The attribute label is shown.' );
		xfacets_same( '0', $maps[2]['value'], 'Meta values stay exact.' );
		xfacets_same( 'https://shop.test/wp-content/uploads/2026/10/cotton-150x150.jpg', $view['swatches'][1]['image']['thumb'], 'The thumbnail is listed.' );
		xfacets_same( array( 'attachment_id' => 0, 'thumb' => '', 'missing' => false, 'pending_url' => 'https://other.test/a.jpg' ), $view['swatches'][2]['image'], 'A pending image shows its reference URL in the admin only.' );
	},
);

xfacets_run( $tests, 'swatch library' );
