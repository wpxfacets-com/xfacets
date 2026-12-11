<?php
/**
 * Every privileged Filters editor handler acts on the site's Filters only (XFT-146).
 *
 * A request naming another saved form, a missing or deleted form, a malformed ID, or a facet of
 * another form is refused and changes nothing: no form is created, renamed or deleted, no facet
 * is moved into the Filters, edited, deleted or reordered. The legacy delete-form action deletes
 * nothing. Authorization and nonce checks still come first.
 *
 * Run with: php tests/test-admin-filter-forms-ownership.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	class WP_Error {
		private $code;
		private $message;

		public function __construct( $code = '', $message = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}
	}

	/** Thrown by the JSON and die stubs so a handler ends like it does in WordPress. */
	final class XF_Exit extends Exception {
		public $payload;

		public function __construct( $payload ) {
			parent::__construct( 'exit' );
			$this->payload = $payload;
		}
	}

	function add_action() {}

	function __( $text, $domain = null ) {
		return $text;
	}

	function esc_html__( $text, $domain = null ) {
		return $text;
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}

	function sanitize_text_field( $value ) {
		return (string) $value;
	}

	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}

	function absint( $value ) {
		return abs( (int) $value );
	}

	function sanitize_title( $value ) {
		return strtolower( (string) $value );
	}

	function wp_unique_post_slug( $slug ) {
		return $slug;
	}

	function current_user_can( $capability ) {
		return ! empty( $GLOBALS['xf_admin'] ) && 'manage_options' === $capability;
	}

	function wp_verify_nonce( $nonce, $action ) {
		return 'ok' === $nonce;
	}

	function wp_send_json_success( $data ) {
		throw new XF_Exit( $data );
	}

	function wp_send_json_error( $data = null, $status_code = null ) {
		throw new XF_Exit( $data );
	}

	function wp_die( $message = '', $title = '', $args = array() ) {
		throw new XF_Exit( array( 'die' => (string) $message, 'args' => $args ) );
	}

	function wp_redirect() {
		$GLOBALS['xf_log'][] = 'redirect';
	}

	function xfacets_map_display_type_to_ui_facet_type( $display_type ) {
		return 'refinement_list';
	}

	function xfacets_get_site_filter_form_id() {
		return $GLOBALS['xf_site'];
	}

	/** Saved forms: 84 is the site's Filters, 85 a historical form. Every write is logged. */
	final class XF_Form {
		public $id;

		public function __construct( $id ) {
			$this->id = $id;
		}

		public function get_id() {
			return $this->id;
		}

		public function set_name( $name ) {
			$GLOBALS['xf_log'][] = array( 'form-name', $this->id, $name );
		}

		public function set_settings( $settings ) {
			$GLOBALS['xf_log'][] = array( 'form-settings', $this->id );
		}

		public function save() {
			$GLOBALS['xf_log'][] = array( 'form-save', $this->id );
		}

		public function delete( $force ) {
			$GLOBALS['xf_log'][] = array( 'form-delete', $this->id );
		}
	}

	function xfacets_get_filter_form( $id ) {
		$id = (int) $id;

		return new XF_Form( in_array( $id, array( 84, 85 ), true ) ? $id : 0 );
	}

	/** What `save_posted_facet()` builds; records the form it would save into. */
	final class XF_Saved_Facet {
		public $props = array();

		public function __call( $name, $args ) {
			if ( str_starts_with( $name, 'set_' ) ) {
				$this->props[ substr( $name, 4 ) ] = $args[0];
			}

			return null;
		}

		public function get_id() {
			return (int) ( $this->props['id'] ?? 0 );
		}

		public function save() {
			$GLOBALS['xf_log'][] = array( 'facet-save', $this->props['form_id'] ?? null );
		}

		public function to_admin_array() {
			return $this->props;
		}

		public function supports_value_exclusion() {
			return false;
		}

		public function supports_swatches() {
			return false;
		}
	}

	function xfacets_factory_create_facet( $id ) {
		return new XF_Saved_Facet();
	}

	function xfacets_save_facets_order( $ids, $form_id ) {
		$GLOBALS['xf_log'][] = array( 'order', $form_id );

		return true;
	}
}

namespace XFacets\Models\Facets {

	/** A stored post read as a facet: 111/112 belong to the Filters, 211 to form 85, 300 is a product. */
	class XFacets_Facet {
		private $id;
		private $form_id;

		public function __construct( $id = 0 ) {
			$posts = array( 111 => 84, 112 => 84, 211 => 85, 300 => null );
			if ( ! array_key_exists( (int) $id, $posts ) || null === $posts[ (int) $id ] ) {
				throw new \Exception( 'Invalid facet.' );
			}
			$this->id      = (int) $id;
			$this->form_id = (string) $posts[ (int) $id ];
		}

		public function get_id() {
			return $this->id;
		}

		public function get_form_id() {
			return $this->form_id;
		}

		public function delete( $force ) {
			$GLOBALS['xf_log'][] = array( 'facet-delete', $this->id );
		}
	}
}

namespace XFacets\Tests {

	use XF_Exit;
	use XFacets_Admin_Filter_Forms;

	require_once __DIR__ . '/lib/assertions.php';
	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-abstract-splenum.php';
	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source.php';
	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-display-type.php';
	require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-filter-forms.php';

	function reset( int $site = 84 ): void {
		$GLOBALS['xf_site']  = $site;
		$GLOBALS['xf_admin'] = true;
		$GLOBALS['xf_log']   = array();
		$_GET                = array();
		$_POST               = array();
	}

	/** Run one handler; returns what it sent (JSON data or the wp_die message), or null. */
	function call( string $handler, array $post = array(), array $get = array() ) {
		$_POST = $post;
		$_GET  = $get;
		try {
			XFacets_Admin_Filter_Forms::$handler();
		} catch ( XF_Exit $exit ) {
			return $exit->payload;
		}

		return null;
	}

	function facet( array $overrides = array() ): array {
		return array_merge(
			array( 'id' => '0', 'title' => 'Color', 'slug' => 'color', 'source' => 'taxonomy', 'display_type' => 'checkbox', 'source_value' => array( 'taxonomy' => 'pa_color' ), 'show_when' => 'always', 'show_see_more' => 'false', 'limit_visible_terms' => '' ),
			$overrides
		);
	}

	function edit_facet( $form_id, array $facet ): ?array {
		return call( 'ajax_filter_forms_edit_facet', array( 'action' => 'xfacets-filter-forms-edit-facet', '_xfacets_nonce' => 'ok', 'filter_form_id' => $form_id, 'facet' => $facet ) );
	}

	$foreign_forms = array( 'another form' => '85', 'deleted or missing' => '86', 'zero' => '0', 'empty' => '', 'malformed' => '84abc', 'negative' => '-84', 'array' => array( '84' ) );

	$tests = array(

		'facet edits save into the Filters: a new facet and one of their own' => static function (): void {
			reset();
			$created = edit_facet( '84', facet() );
			xfacets_same( array( 84, array( array( 'facet-save', 84 ) ) ), array( $created['filter_form_id'] ?? null, $GLOBALS['xf_log'] ), 'A new facet was not saved into the Filters.' );
			reset();
			$edited = edit_facet( '84', facet( array( 'id' => '111' ) ) );
			xfacets_same( array( false, array( array( 'facet-save', 84 ) ) ), array( isset( $edited['err'] ), $GLOBALS['xf_log'] ), 'A facet of the Filters could not be edited.' );
		},

		'facet edits naming any other form are refused and never create a form' => static function () use ( $foreign_forms ): void {
			foreach ( $foreign_forms as $label => $form_id ) {
				reset();
				$refused = edit_facet( $form_id, facet() );
				xfacets_same( array( true, array() ), array( $refused['err'] ?? false, $GLOBALS['xf_log'] ), 'Facet edit for ' . $label . ' was accepted or wrote something.' );
			}
			reset( 0 );
			$refused = edit_facet( '84', facet() );
			xfacets_same( array( true, array() ), array( $refused['err'] ?? false, $GLOBALS['xf_log'] ), 'Without Filters a facet edit created a form.' );
		},

		'a facet of another form, a missing post or a non-facet is never moved into or edited as the Filters' => static function (): void {
			foreach ( array( 'other form' => '211', 'missing' => '999', 'not a facet' => '300', 'malformed' => '11x', 'array' => array( '111' ) ) as $label => $facet_id ) {
				reset();
				$refused = edit_facet( '84', facet( array( 'id' => $facet_id ) ) );
				xfacets_same( array( true, array() ), array( $refused['err'] ?? false, $GLOBALS['xf_log'] ), 'Facet ' . $label . ' was saved into the Filters.' );
			}
			reset();
			$refused = call( 'ajax_filter_forms_edit_facet', array( 'action' => 'xfacets-filter-forms-edit-facet', '_xfacets_nonce' => 'ok', 'filter_form_id' => '84', 'facet' => 'not-an-array' ) );
			xfacets_same( array( true, array() ), array( $refused['err'] ?? false, $GLOBALS['xf_log'] ), 'A malformed facet payload was saved.' );
		},

		'form settings save only for the Filters and never create a form' => static function () use ( $foreign_forms ): void {
			reset();
			$saved = call( 'ajax_edit_filter_form', array( '_xfacets_nonce' => 'ok', 'filter_form' => array( 'id' => '84', 'name' => 'Shop filters', 'display_filter_collapse' => '1' ) ) );
			xfacets_same( array( 84, array( array( 'form-name', 84, 'Shop filters' ), array( 'form-settings', 84 ), array( 'form-save', 84 ) ) ), array( $saved['filter_form']['id'] ?? null, $GLOBALS['xf_log'] ), 'The Filters settings were not saved.' );
			foreach ( $foreign_forms as $label => $form_id ) {
				reset();
				$refused = call( 'ajax_edit_filter_form', array( '_xfacets_nonce' => 'ok', 'filter_form' => array( 'id' => $form_id, 'name' => 'Other' ) ) );
				xfacets_same( array( true, array() ), array( $refused['err'] ?? false, $GLOBALS['xf_log'] ), 'Form settings for ' . $label . ' were saved.' );
			}
			reset();
			$refused = call( 'ajax_edit_filter_form', array( '_xfacets_nonce' => 'ok' ) );
			xfacets_same( array( true, array() ), array( $refused['err'] ?? false, $GLOBALS['xf_log'] ), 'A request without a form created one.' );
		},

		'only a facet of the Filters can be deleted' => static function (): void {
			reset();
			$deleted = call( 'ajax_filter_forms_delete_facet', array( '_xfacets_nonce' => 'ok', 'facet_id' => '112' ) );
			xfacets_same( array( 112, array( array( 'facet-delete', 112 ) ) ), array( $deleted['id'] ?? null, $GLOBALS['xf_log'] ), 'A facet of the Filters could not be deleted.' );
			foreach ( array( 'other form' => '211', 'missing' => '999', 'not a facet' => '300', 'empty' => '', 'none' => null ) as $label => $facet_id ) {
				reset();
				$refused = call( 'ajax_filter_forms_delete_facet', array_filter( array( '_xfacets_nonce' => 'ok', 'facet_id' => $facet_id ), static fn( $value ) => null !== $value ) );
				xfacets_same( array( true, array() ), array( $refused['err'] ?? false, $GLOBALS['xf_log'] ), 'Facet ' . $label . ' was deleted.' );
			}
			reset( 0 );
			$refused = call( 'ajax_filter_forms_delete_facet', array( '_xfacets_nonce' => 'ok', 'facet_id' => '112' ) );
			xfacets_same( array( true, array() ), array( $refused['err'] ?? false, $GLOBALS['xf_log'] ), 'Without Filters a facet was deleted.' );
		},

		'the configured order is written for the Filters only' => static function () use ( $foreign_forms ): void {
			reset();
			$saved = call( 'ajax_update_facets_order', array( '_xfacets_nonce' => 'ok', 'form_id' => '84', 'facets_order' => array( '112', '111' ) ) );
			xfacets_same( array( array( 'error' => false ), array( array( 'order', 84 ) ) ), array( $saved, $GLOBALS['xf_log'] ), 'The Filters order was not written.' );
			foreach ( $foreign_forms as $label => $form_id ) {
				reset();
				$refused = call( 'ajax_update_facets_order', array( '_xfacets_nonce' => 'ok', 'form_id' => $form_id, 'facets_order' => array( '211' ) ) );
				xfacets_same( array( true, array() ), array( $refused['err'] ?? false, $GLOBALS['xf_log'] ), 'The order of ' . $label . ' was written.' );
			}
		},

		'the legacy delete-form action deletes nothing, not even for an authorized request' => static function (): void {
			foreach ( array( '84', '85', '86' ) as $form_id ) {
				reset();
				$refused = call( 'delete_filter_form', array(), array( 'action' => 'xfacets-delete-filter-form', '_wpnonce' => 'ok', 'id' => $form_id ) );
				xfacets_same( array( 403, array() ), array( $refused['args']['response'] ?? null, $GLOBALS['xf_log'] ), 'Form ' . $form_id . ' was deleted or not refused.' );
				xfacets_contains( 'cannot be deleted', $refused['die'] ?? '', 'The refusal does not explain itself.' );
			}
		},

		'authorization and nonces are checked before ownership' => static function (): void {
			foreach ( array(
				array( 'ajax_filter_forms_edit_facet', array( 'action' => 'xfacets-filter-forms-edit-facet', '_xfacets_nonce' => 'ok', 'filter_form_id' => '84', 'facet' => facet() ) ),
				array( 'ajax_edit_filter_form', array( '_xfacets_nonce' => 'ok', 'filter_form' => array( 'id' => '84', 'name' => 'x' ) ) ),
				array( 'ajax_filter_forms_delete_facet', array( '_xfacets_nonce' => 'ok', 'facet_id' => '112' ) ),
				array( 'ajax_update_facets_order', array( '_xfacets_nonce' => 'ok', 'form_id' => '84', 'facets_order' => array( '111' ) ) ),
			) as list( $handler, $post ) ) {
				foreach ( array( 'no capability' => array( false, $post ), 'bad nonce' => array( true, array( '_xfacets_nonce' => 'bad' ) + $post ) ) as $label => list( $admin, $request ) ) {
					reset();
					$GLOBALS['xf_admin'] = $admin;
					$refused             = call( $handler, $request );
					xfacets_same( array( true, 'Invalid security. Please reload the page and try again.', array() ), array( $refused['err'] ?? false, $refused['error_message'] ?? null, $GLOBALS['xf_log'] ), $handler . ' with ' . $label . '.' );
				}
			}
			reset();
			$GLOBALS['xf_admin'] = false;
			xfacets_same( array( null, array() ), array( call( 'delete_filter_form', array(), array( 'action' => 'xfacets-delete-filter-form', '_wpnonce' => 'ok', 'id' => '84' ) ), $GLOBALS['xf_log'] ), 'An unauthorized delete link got an answer or changed something.' );
		},
	);

	xfacets_run( $tests, 'filters editor ownership' );
}
