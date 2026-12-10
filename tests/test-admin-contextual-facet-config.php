<?php
/**
 * XFT-213: admin configuration of contextual child terms.
 *
 * Runs the production facet model, datastore, resolver rules and the editor's save path (shared by
 * the AJAX save and the JSON import) against an in-memory store: every link rule, save and reload,
 * unchanged defaults, the source-facet edit/delete policy, and the editor bootstrap data.
 *
 * Run with: php tests/test-admin-contextual-facet-config.php
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/admin-contextual-facet-store.php';

/** The WP_Error code of a refused save, or '' when it saved. */
function xft213c_refusal( $result ) {
	return is_wp_error( $result ) ? (string) $result->get_error_code() : '';
}

$tests = array(
	'existing and new facets default off and unlinked' => function () {
		xft213a_reset();
		$id    = xft213a_save( xft213a_post() );
		$facet = xft213a_reload( $id );
		xfacets_false( $facet->get_include_descendants(), 'A facet saved without the keys must stay off.' );
		xfacets_same( 0, $facet->get_context_source_facet(), 'A facet saved without the keys must stay unlinked.' );
		xfacets_same( false, $facet->to_admin_array()['include_descendants'], 'The editor payload must carry the off value.' );
		xfacets_same( 0, $facet->to_admin_array()['context_source_facet'], 'The editor payload must carry no link.' );

		unset( $GLOBALS['xft213a_meta'][ $id ]['_include_descendants'], $GLOBALS['xft213a_meta'][ $id ]['_context_source_facet'] );
		$legacy = xft213a_reload( $id );
		xfacets_false( $legacy->get_include_descendants(), 'A facet stored before the feature must read off.' );
		xfacets_same( 0, $legacy->get_context_source_facet(), 'A facet stored before the feature must read unlinked.' );
	},
	'a pin and a linked facet persist after save and reload' => function () {
		xft213a_reset();
		$pin    = xft213a_save( xft213a_pin() );
		$linked = xft213a_save( xft213a_post( array( 'context_source_facet' => (string) $pin ) ) );
		xfacets_true( is_int( $pin ) && is_int( $linked ), 'Both facets must save.' );
		xfacets_true( xft213a_reload( $pin )->get_include_descendants(), 'Include descendants must persist on the hidden pin.' );
		xfacets_same( $pin, xft213a_reload( $linked )->get_context_source_facet(), 'The link must persist by ID.' );

		// Editing the linked facet again with the editor's payload keeps the link.
		$again = xft213a_save( xft213a_post( array( 'id' => (string) $linked, 'context_source_facet' => $pin, 'title' => 'Shop by type' ) ) );
		xfacets_same( $linked, $again, 'The edit must save the same facet.' );
		xfacets_same( $pin, xft213a_reload( $linked )->get_context_source_facet(), 'A re-save must keep the link.' );
		xfacets_same( array(), XFacets_Admin_Filter_Forms::context_problems( 7 ), 'A valid link must report no problem.' );
	},
	'include descendants is stored only on a hidden, unlinked, eligible taxonomy facet' => function () {
		xft213a_reset();
		$visible = xft213a_save( xft213a_post( array( 'include_descendants' => 'true' ) ) );
		xfacets_false( xft213a_reload( $visible )->get_include_descendants(), 'A displayed facet must store it off.' );
		$flat = xft213a_save( xft213a_pin( array( 'taxonomy' => 'product_tag', 'slug' => 'tag-pin' ) ) );
		xfacets_false( xft213a_reload( $flat )->get_include_descendants(), 'A flat taxonomy must store it off.' );
		$specs = xft213a_save( xft213a_pin( array( 'taxonomy' => 'product_specifications', 'slug' => 'spec-pin' ) ) );
		xfacets_false( xft213a_reload( $specs )->get_include_descendants(), 'Product specifications are not eligible in v1 (Q5).' );
		$attribute = xft213a_save( xft213a_pin( array( 'source' => 'product_attribute', 'taxonomy' => 'pa_color', 'slug' => 'color-pin' ) ) );
		xfacets_false( xft213a_reload( $attribute )->get_include_descendants(), 'A pa_* attribute is not eligible (Q5).' );
		$off = xft213a_save( xft213a_pin( array( 'include_descendants' => 'false', 'slug' => 'exact-pin' ) ) );
		xfacets_false( xft213a_reload( $off )->get_include_descendants(), 'An unticked box must store it off.' );
	},
	'a link on a facet that cannot carry one is stored as 0' => function () {
		xft213a_reset();
		$pin = xft213a_save( xft213a_pin() );
		foreach ( array(
			'hidden facet'      => array( 'show_when' => 'hidden' ),
			'search only'       => array( 'show_when' => 'search_only' ),
			'range display'     => array( 'display_type' => 'range' ),
			'flat taxonomy'     => array( 'taxonomy' => 'product_tag' ),
			'specifications'    => array( 'taxonomy' => 'product_specifications' ),
			'product attribute' => array( 'source' => 'product_attribute', 'taxonomy' => 'pa_color' ),
		) as $case => $overrides ) {
			$id = xft213a_save( xft213a_post( array_merge( array( 'slug' => sanitize_title( $case ), 'context_source_facet' => (string) $pin ), $overrides ) ) );
			xfacets_true( is_int( $id ), "The $case facet must save." );
			xfacets_same( 0, xft213a_reload( $id )->get_context_source_facet(), "The $case facet must store no link." );
		}
	},
	'every link rule refuses with a clear error and saves nothing' => function () {
		xft213a_reset();
		$pin       = xft213a_save( xft213a_pin() );
		$shown     = xft213a_save( xft213a_post( array( 'title' => 'Shown category', 'slug' => 'shown' ) ) );
		$other_tax = xft213a_save( xft213a_pin( array( 'taxonomy' => 'xft213_collection', 'slug' => 'collection-pin' ) ) );
		$other     = xft213a_save( xft213a_pin( array( 'slug' => 'other-form-pin' ) ), 8 );
		$linked    = xft213a_save( xft213a_post( array( 'slug' => 'linked', 'context_source_facet' => (string) $pin ) ) );
		$own       = xft213a_save( xft213a_post( array( 'slug' => 'own' ) ) );
		$before    = $GLOBALS['xft213a_posts'];

		$cases = array(
			'missing_source'    => array( 'context_source_facet' => '9999' ),
			'self_reference'    => array( 'id' => (string) $own, 'slug' => 'own', 'context_source_facet' => (string) $own ),
			'other_form'        => array( 'context_source_facet' => (string) $other ),
			'chained_source'    => array( 'context_source_facet' => (string) $linked ),
			'taxonomy_mismatch' => array( 'context_source_facet' => (string) $other_tax ),
			'source_not_hidden' => array( 'context_source_facet' => (string) $shown ),
		);
		foreach ( $cases as $reason => $overrides ) {
			$result = XFacets_Admin_Filter_Forms::save_posted_facet( xft213a_post( array_merge( array( 'slug' => 'new-' . $reason ), $overrides ) ), 7 );
			xfacets_same( 'xfacets_facet_context_' . $reason, xft213c_refusal( $result ), "The $reason case must be refused." );
			xfacets_true( str_contains( $result->get_error_message(), 'Nothing was changed.' ), "The $reason message must say nothing changed." );
		}
		xfacets_same( $before, $GLOBALS['xft213a_posts'], 'A refused save must create or change no facet.' );
		xfacets_same( 0, xft213a_reload( $own )->get_context_source_facet(), 'A refused self-reference must leave the facet unlinked.' );
	},
	'a non-numeric link is no link' => function () {
		xft213a_reset();
		$id = xft213a_save( xft213a_post( array( 'context_source_facet' => '12abc' ) ) );
		xfacets_same( 0, xft213a_reload( $id )->get_context_source_facet(), 'A malformed ID must not be coerced into a link.' );
	},
	'edits that would break a dependent link are refused while it exists (Q4)' => function () {
		xft213a_reset();
		$pin    = xft213a_save( xft213a_pin() );
		$linked = xft213a_save( xft213a_post( array( 'context_source_facet' => (string) $pin ) ) );
		$pin2   = xft213a_save( xft213a_pin( array( 'slug' => 'second-pin' ) ) );
		$base   = array( 'id' => (string) $pin );

		foreach ( array(
			'taxonomy'  => array( 'taxonomy' => 'xft213_collection' ),
			'source'    => array( 'source' => 'product_attribute', 'taxonomy' => 'pa_color' ),
			'show_when' => array( 'show_when' => 'always' ),
			'own link'  => array( 'show_when' => 'always', 'context_source_facet' => (string) $pin2 ),
		) as $case => $overrides ) {
			$result = XFacets_Admin_Filter_Forms::save_posted_facet( xft213a_pin( array_merge( $base, $overrides ) ), 7 );
			xfacets_true( is_wp_error( $result ), "Changing the source's $case must be refused." );
			xfacets_true( str_contains( $result->get_error_message(), '“Subcategories”' ), "The $case refusal must name the dependent facet." );
		}
		$stored = xft213a_reload( $pin );
		xfacets_same( 'hidden', $stored->get_show_when(), 'The source must stay hidden.' );
		xfacets_same( 'product_cat', $stored->get_source_value(), 'The source must keep its taxonomy.' );

		// Edits that keep the link valid are allowed, including an exact (non-descendant) pin.
		xfacets_same( $pin, xft213a_save( xft213a_pin( array_merge( $base, array( 'title' => 'Page category' ) ) ) ), 'A rename must save.' );
		xfacets_same( $pin, xft213a_save( xft213a_pin( array_merge( $base, array( 'include_descendants' => 'false' ) ) ) ), 'An exact pin stays a valid source.' );
		xfacets_false( xft213a_reload( $pin )->get_include_descendants(), 'The opt-in must turn off.' );

		// Once the dependent is unlinked, the source can change freely.
		xft213a_save( xft213a_post( array( 'id' => (string) $linked, 'context_source_facet' => '0' ) ) );
		xfacets_same( $pin, xft213a_save( xft213a_pin( array_merge( $base, array( 'show_when' => 'always' ) ) ) ), 'Without dependents the edit must save.' );
	},
	'deleting a source is allowed and reports its dependents as inert (Q4)' => function () {
		xft213a_reset();
		$pin    = xft213a_save( xft213a_pin() );
		$linked = xft213a_save( xft213a_post( array( 'context_source_facet' => (string) $pin ) ) );

		$response = xft213a_call( 'ajax_filter_forms_delete_facet', array( '_xfacets_nonce' => 'ok', 'facet_id' => (string) $pin ) );
		xfacets_false( $response['err'], 'Deleting the source must succeed.' );
		xfacets_same( null, get_post( $pin ), 'The source must be deleted.' );
		$problems = (array) $response['context_problems'];
		xfacets_same( array( $linked ), array_keys( $problems ), 'The response must list the dependent.' );
		xfacets_same( 'missing_source', $problems[ $linked ]['reason'], 'The dependent must be reported as missing its source.' );
		xfacets_true( str_contains( $problems[ $linked ]['message'], '“Subcategories” shows no values' ), 'The notice must name the dependent.' );
		xfacets_same( $pin, xft213a_reload( $linked )->get_context_source_facet(), 'The dependent keeps its link and resolves inert at query time.' );
	},
	'the editor flag resolves the only eligible source and ignores a posted ID' => function () {
		xft213a_reset();
		xft213a_save( xft213a_pin( array( 'taxonomy' => 'xft213_collection', 'slug' => 'collection-pin' ) ) );
		xft213a_save( xft213a_pin( array( 'slug' => 'other-form-pin' ) ), 8 );
		xft213a_save( xft213a_post( array( 'title' => 'Shown category', 'slug' => 'shown' ) ) );
		$pin = xft213a_save( xft213a_pin() );

		$linked = xft213a_save( xft213a_post( array( 'context_subterms' => 'true', 'context_source_facet' => '9999' ) ) );
		xfacets_true( is_int( $linked ), 'The facet must save.' );
		xfacets_same( $pin, xft213a_reload( $linked )->get_context_source_facet(), 'The only hidden facet on the same taxonomy in the form must be stored as the source.' );

		// A linked hidden facet on the taxonomy is not a candidate (chained), so the source stays unique.
		$GLOBALS['xft213a_meta'][ $linked ]['_show_when'] = 'hidden';
		$again = xft213a_save( xft213a_post( array( 'slug' => 'again', 'context_subterms' => true ) ) );
		xfacets_same( $pin, xft213a_reload( $again )->get_context_source_facet(), 'A linked facet must not count as a second source.' );
		$GLOBALS['xft213a_meta'][ $linked ]['_show_when'] = 'always';

		$off = xft213a_save( xft213a_post( array( 'id' => (string) $linked, 'context_subterms' => 'false', 'context_source_facet' => (string) $pin ) ) );
		xfacets_same( 0, xft213a_reload( $off )->get_context_source_facet(), 'The flag off must unlink whatever ID is posted.' );

		$hidden = xft213a_save( xft213a_post( array( 'slug' => 'hidden-flag', 'show_when' => 'hidden', 'context_subterms' => 'true' ) ) );
		xfacets_true( is_int( $hidden ), 'A facet that cannot carry the option must save, not be refused.' );
		xfacets_same( 0, xft213a_reload( $hidden )->get_context_source_facet(), 'A facet that cannot carry the option must store no link.' );
	},
	'the editor flag refuses a save without a source or with several' => function () {
		xft213a_reset();
		xft213a_save( xft213a_pin( array( 'taxonomy' => 'xft213_collection', 'slug' => 'collection-pin' ) ) );
		xft213a_save( xft213a_pin( array( 'slug' => 'other-form-pin' ) ), 8 );
		$shown  = xft213a_save( xft213a_post( array( 'title' => 'Shown category', 'slug' => 'shown' ) ) );
		$before = $GLOBALS['xft213a_posts'];

		$none = XFacets_Admin_Filter_Forms::save_posted_facet( xft213a_post( array( 'slug' => 'none', 'context_subterms' => 'true' ) ), 7 );
		xfacets_same( 'xfacets_facet_context_no_source', xft213c_refusal( $none ), 'No eligible source must be refused.' );
		xfacets_true( str_contains( $none->get_error_message(), 'Add a facet on the same taxonomy with Display this filter: Never first' ), 'The message must say how to fix it.' );
		xfacets_true( str_contains( $none->get_error_message(), 'Nothing was changed.' ), 'The message must say nothing changed.' );
		$edit = XFacets_Admin_Filter_Forms::save_posted_facet( xft213a_post( array( 'id' => (string) $shown, 'slug' => 'shown', 'title' => 'Renamed', 'context_subterms' => 'true' ) ), 7 );
		xfacets_same( 'xfacets_facet_context_no_source', xft213c_refusal( $edit ), 'An edit without a source must be refused too.' );
		xfacets_same( $before, $GLOBALS['xft213a_posts'], 'A refused save must create or change no facet.' );

		xft213a_save( xft213a_pin() );
		xft213a_save( xft213a_pin( array( 'slug' => 'second-pin', 'include_descendants' => 'false' ) ) );
		$before  = $GLOBALS['xft213a_posts'];
		$several = XFacets_Admin_Filter_Forms::save_posted_facet( xft213a_post( array( 'slug' => 'several', 'context_subterms' => 'true' ) ), 7 );
		xfacets_same( 'xfacets_facet_context_several_sources', xft213c_refusal( $several ), 'Several eligible sources must be refused.' );
		xfacets_true( str_contains( $several->get_error_message(), 'Keep only one hidden facet on this taxonomy, or turn this option off.' ), 'The message must say how to fix it.' );
		xfacets_same( $before, $GLOBALS['xft213a_posts'], 'A refused save must create or change no facet.' );
		xfacets_same( 'several', xft213a_reload( xft213a_save( xft213a_post( array( 'slug' => 'several', 'context_subterms' => 'false' ) ) ) )->get_slug(), 'The option off must save.' );
	},
	'a re-save with the editor flag re-resolves a deleted source' => function () {
		xft213a_reset();
		$pin    = xft213a_save( xft213a_pin() );
		$linked = xft213a_save( xft213a_post( array( 'context_subterms' => 'true' ) ) );
		xft213a_call( 'ajax_filter_forms_delete_facet', array( '_xfacets_nonce' => 'ok', 'facet_id' => (string) $pin ) );
		xfacets_same( $pin, xft213a_reload( $linked )->get_context_source_facet(), 'The dependent keeps the deleted ID until saved again.' );
		xfacets_same( array( $linked ), array_keys( XFacets_Admin_Filter_Forms::context_problems( 7 ) ), 'The broken link must still be reported.' );

		$pin2 = xft213a_save( xft213a_pin( array( 'slug' => 'new-pin' ) ) );
		xft213a_save( xft213a_post( array( 'id' => (string) $linked, 'context_subterms' => 'true', 'context_source_facet' => (string) $pin ) ) );
		xfacets_same( $pin2, xft213a_reload( $linked )->get_context_source_facet(), 'The re-save must link the new pin.' );
		xfacets_same( array(), XFacets_Admin_Filter_Forms::context_problems( 7 ), 'The link must be valid again.' );
	},
	'the editor config lists eligible taxonomies and warns about large branches' => function () {
		xft213a_reset();
		$method = new ReflectionMethod( XFacets_Admin_Filter_Forms::class, 'contextual_config' );
		$config = $method->invoke(
			null,
			array(
				array( 'value' => 'product_cat', 'label' => 'Categories' ),
				array( 'value' => 'xft213_collection', 'label' => 'Collections' ),
				array( 'value' => 'product_tag', 'label' => 'Tags' ),
				array( 'value' => 'product_specifications', 'label' => 'Specifications' ),
			)
		);
		xfacets_same( array( 'product_cat', 'xft213_collection' ), $config['eligible_taxonomies'], 'Only hierarchical, generic-builder taxonomies are eligible.' );
		xfacets_same( array(), (array) $config['large_branches'], 'Small trees must not warn.' );

		// 101 descendants under one term crosses the private threshold; 100 does not.
		$GLOBALS['xft213a_terms']['xft213_collection'] = array( 500 => array( 'big', 'Big branch', 0 ) );
		for ( $i = 1; $i <= 100; $i++ ) {
			$GLOBALS['xft213a_terms']['xft213_collection'][ 500 + $i ] = array( "c$i", "C$i", 500 );
		}
		$config = $method->invoke( null, array( array( 'value' => 'xft213_collection', 'label' => 'Collections' ) ) );
		xfacets_same( array(), (array) $config['large_branches'], 'Exactly 100 descendants must not warn.' );

		$GLOBALS['xft213a_terms']['xft213_collection'][ 601 ] = array( 'deep', 'Deep', 501 );
		$config   = $method->invoke( null, array( array( 'value' => 'xft213_collection', 'label' => 'Collections' ) ) );
		$warnings = (array) $config['large_branches'];
		xfacets_same( array( 'xft213_collection' ), array_keys( $warnings ), 'More than 100 descendants must warn for that taxonomy.' );
		xfacets_true( str_contains( $warnings['xft213_collection'], '“Big branch” with 101 subterms' ), 'The warning must name the largest branch.' );
		xfacets_true( str_contains( $warnings['xft213_collection'], 'served by WordPress' ), 'The warning must explain the fallback.' );
	},
	'descendant counts survive a corrupt hierarchy cycle' => function () {
		$counts = XFacets_Admin_Filter_Forms::descendant_counts( array( 1 => 0, 2 => 1, 3 => 2, 4 => 5, 5 => 4 ) );
		xfacets_same( array( 1 => 2, 2 => 1, 3 => 0, 4 => 1, 5 => 1 ), $counts, 'Counts must be right and a cycle must terminate.' );
	},
	'the large-branch threshold is private, not a public filter' => function () {
		$constant = new ReflectionClassConstant( XFacets_Admin_Filter_Forms::class, 'LARGE_BRANCH_DESCENDANTS' );
		xfacets_true( $constant->isPrivate(), 'The threshold must be a private constant.' );
		xfacets_same( 100, $constant->getValue(), 'The threshold must be 100.' );
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-filter-forms.php' );
		xfacets_false( str_contains( $source, 'apply_filters' ), 'The filter-form admin must add no filter hook.' );
	},
);

xfacets_run( $tests, 'admin contextual facet config tests' );
