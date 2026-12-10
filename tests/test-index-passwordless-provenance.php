<?php
/** Safe passwordless provenance through the real product document preparation path; no WordPress bootstrap. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
require __DIR__ . '/lib/assertions.php';

final class WP_Post {
	public int $ID;
	public int $post_parent = 0;
	public int $post_author = 0;
	public string $post_date = '2026-11-21 10:00:00';
	public string $post_date_gmt = '2026-11-21 10:00:00';
	public string $post_title = 'Synthetic public product';
	public string $post_excerpt = '';
	public string $post_content = '';
	public string $post_status = 'publish';
	public string $post_name = 'synthetic-product';
	public string $post_modified = '2026-11-21 10:00:00';
	public string $post_modified_gmt = '2026-11-21 10:00:00';
	public string $post_type = 'product';
	public string $post_mime_type = '';
	public int $comment_count = 0;
	public string $comment_status = 'closed';
	public int $menu_order = 0;
	public string $guid = 'https://synthetic.test/product';
	public mixed $post_password = '';

	public function __construct( int $id, mixed $password = '' ) {
		$this->ID = $id;
		$this->post_password = $password;
	}
}

function get_post( $id ) { return $GLOBALS['provenance_posts'][ $id ] ?? null; }
function get_userdata( $id ) { return false; }
function get_permalink( $id ) { return 'https://synthetic.test/product/' . $id; }
function get_post_meta( $id ) { return array(); }
function get_post_thumbnail_id( $post ) { return 0; }
function get_object_taxonomies( $type, $output ) { return array(); }
function date_i18n( $format, $timestamp ) { return gmdate( $format, $timestamp ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function apply_filters( $name, $value, ...$args ) {
	if ( 'xfacets_is_indexable' === $name && isset( $GLOBALS['provenance_is_indexable_filter'] ) ) {
		return ( $GLOBALS['provenance_is_indexable_filter'] )( $value, ...$args );
	}
	if ( 'xfacets_es_prepare_document' === $name ) {
		$GLOBALS['provenance_hook_calls'][] = array( 'document' => $value, 'post_id' => $args[0]->ID, 'indexable' => $args[1] );
		$callback = $GLOBALS['provenance_filter'] ?? null;
		return null === $callback ? $value : $callback( $value, ...$args );
	}
	return $value;
}

require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-abstract-indexable.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-indexable.php';

/** Reset all fixture state; the original WP_Post object remains mutable just as in a hook. */
function provenance_indexable( mixed $password = '' ): \XFacets\Indexables\XFacets_Product_Indexable {
	$GLOBALS['provenance_posts'] = array( 41 => new WP_Post( 41, $password ) );
	$GLOBALS['provenance_filter'] = null;
	$GLOBALS['provenance_is_indexable_filter'] = null;
	$GLOBALS['provenance_hook_calls'] = array();
	return new \XFacets\Indexables\XFacets_Product_Indexable( new class() {
		public function get_search_bar_fields(): array { return array(); }
	} );
}

/** Exercise the real public preparation method, including normalization and the real private builder. */
function provenance_document( \XFacets\Indexables\XFacets_Product_Indexable $indexable ): mixed {
	$rows = $indexable->prepare_gateway_documents( array( 41 ) );
	xfacets_same( 41, $rows[0]['id'], 'The public preparation method changed the root ID.' );
	return $rows[0]['document'];
}

$tests = array();
$tests['actual_passwordless_post_gets_only_literal_empty_sentinel_after_one_final_hook'] = static function (): void {
	$indexable = provenance_indexable();
	$document = provenance_document( $indexable );
	xfacets_same( '', $document['post_password'], 'Known-empty source lost its exact empty sentinel.' );
	xfacets_count( 1, $GLOBALS['provenance_hook_calls'], 'Final document hook timing or invocation count changed.' );
	$hook = $GLOBALS['provenance_hook_calls'][0];
	xfacets_false( array_key_exists( 'post_password', $hook['document'] ), 'Sentinel was exposed before the existing hook.' );
	xfacets_same( $indexable, $hook['indexable'], 'Hook indexable argument changed.' );
	unset( $document['post_password'] );
	xfacets_same( $hook['document'], $document, 'Unrelated prepared fields changed after the hook.' );
};
$tests['protected_missing_null_and_nonstring_password_sources_are_excluded_before_preparation'] = static function (): void {
	foreach ( array( 'synthetic-protected-value', '0', null, false, 0, array() ) as $password ) {
		$indexable = provenance_indexable( $password );
		xfacets_false( (bool) $indexable->is_indexable( 41 ), 'Unproven or protected product must not be indexable.' );
		xfacets_same( array(), $indexable->prepare_gateway_documents( array( 41 ) ), 'Protected or unproven product must never produce a gateway document.' );
	}
	$indexable = provenance_indexable();
	unset( $GLOBALS['provenance_posts'][41]->post_password );
	xfacets_false( (bool) $indexable->is_indexable( 41 ), 'Product missing post_password property must not be indexable.' );
	xfacets_same( array(), $indexable->prepare_gateway_documents( array( 41 ) ), 'Product missing post_password must never produce a gateway document.' );
};
$tests['filter_cannot_spoof_protected_source_by_mutating_document_and_original_post'] = static function (): void {
	$indexable = provenance_indexable( 'synthetic-protected-value' );
	$GLOBALS['provenance_filter'] = static function ( $document, $post ) {
		$post->post_password = '';
		$document['post_password'] = '';
		$document['extension_field'] = 'retained';
		return $document;
	};
	xfacets_same( array(), $indexable->prepare_gateway_documents( array( 41 ) ), 'Protected product must be excluded before prepare_document filter runs.' );
	xfacets_count( 0, $GLOBALS['provenance_hook_calls'], 'Document hook must not run for a password-protected product.' );
};
$tests['filter_supplied_password_is_removed_and_public_fact_is_snapshotted_before_mutation'] = static function (): void {
	$indexable = provenance_indexable();
	$GLOBALS['provenance_filter'] = static function ( $document, $post ) {
		$post->post_password = 'synthetic-hook-mutation';
		$document['post_password'] = 'synthetic-injected-value';
		return $document;
	};
	$document = provenance_document( $indexable );
	xfacets_same( '', $document['post_password'], 'Known-empty original fact was replaced by hook-controlled data.' );
	xfacets_not_contains( 'synthetic-injected-value', json_encode( $document ), 'Hook-supplied password escaped.' );
	xfacets_not_contains( 'synthetic-hook-mutation', json_encode( $document ), 'Mutated source password escaped.' );
};
$tests['unknown_source_property_cannot_be_created_by_final_hook'] = static function (): void {
	$indexable = provenance_indexable();
	unset( $GLOBALS['provenance_posts'][41]->post_password );
	$GLOBALS['provenance_filter'] = static function ( $document, $post ) {
		$post->post_password = '';
		$document['post_password'] = '';
		return $document;
	};
	xfacets_same( array(), $indexable->prepare_gateway_documents( array( 41 ) ), 'Missing source post_password must be rejected before the final hook.' );
};
$tests['nonarray_hook_returns_preserve_the_existing_failure_path'] = static function (): void {
	foreach ( array( false, null, 'invalid-document', (object) array( 'post_password' => 'synthetic-invalid-value' ) ) as $invalid ) {
		$indexable = provenance_indexable();
		$GLOBALS['provenance_filter'] = static fn() => $invalid;
		xfacets_same( $invalid, provenance_document( $indexable ), 'Nonarray return was converted into a valid-looking document.' );
	}
};
$tests['variation_input_uses_parent_provenance_without_copying_it_to_nested_children'] = static function (): void {
	// Passwordless parent with password-bearing child: parent remains indexable without child password overriding provenance.
	$indexable = provenance_indexable( '' );
	$child = new WP_Post( 42, 'synthetic-child-protected' );
	$child->post_type = 'product_variation';
	$child->post_parent = 41;
	$GLOBALS['provenance_posts'][42] = $child;
	$children = array( array( 'id' => 42, 'parent_id' => 41, 'sku' => 'SYNTHETIC-CHILD' ) );
	$GLOBALS['provenance_filter'] = static function ( $document ) use ( $children ) {
		$document['children'] = $children;
		return $document;
	};
	$rows = $indexable->prepare_gateway_documents( array( 42, 41 ) );
	xfacets_count( 1, $rows, 'Variation and parent became separate root documents.' );
	xfacets_same( 41, $rows[0]['id'], 'Variation did not resolve to the actual parent.' );
	xfacets_same( '', $rows[0]['document']['post_password'], 'Child password overrode passwordless parent provenance.' );
	xfacets_same( $children, $rows[0]['document']['children'], 'Parent sentinel changed unrelated nested child data.' );

	// Password-protected parent with passwordless child: parent and variation are excluded completely.
	$protected_indexable = provenance_indexable( 'synthetic-parent-protected' );
	$open_child = new WP_Post( 42, '' );
	$open_child->post_type = 'product_variation';
	$open_child->post_parent = 41;
	$GLOBALS['provenance_posts'][42] = $open_child;
	xfacets_same( array(), $protected_indexable->prepare_gateway_documents( array( 42, 41 ) ), 'Password-protected parent must not be indexed through its variation.' );
};
$tests['password_protected_product_is_not_indexable_for_incremental_sync'] = static function (): void {
	$public_indexable = provenance_indexable( '' );
	xfacets_true( (bool) $public_indexable->is_indexable( 41 ), 'Published passwordless product must be indexable.' );

	$protected_indexable = provenance_indexable( 'secret-pass' );
	xfacets_false( (bool) $protected_indexable->is_indexable( 41 ), 'Password-protected published product must not be indexable.' );

	$GLOBALS['provenance_is_indexable_filter'] = static fn() => true;
	xfacets_false( (bool) $protected_indexable->is_indexable( 41 ), 'xfacets_is_indexable filter must not admit a password-protected product.' );
	xfacets_same( array(), $protected_indexable->prepare_gateway_documents( array( 41 ) ), 'Filtered password-protected product must never produce a gateway document.' );
};
xfacets_run( $tests, 'passwordless source provenance tests' );
