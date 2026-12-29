<?php
/**
 * Facet model.
 *
 * @package XFacets/Models/Facets
 */

namespace XFacets\Models\Facets;

use XFacets\Datastores\XFacets_Facet_Datastore;
use XFacets\Enums\XFacets_Enum_Facet_Display_Type;
use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Type;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for a single facet definition (e.g. a "Brand" or "Price" filter).
 *
 * Stored as a WordPress CPT via `XFacets_Facet_Datastore`. Concrete facet types
 * (refinement list, range, rating, search, …) extend this class and implement
 * `set_facet_items()` to turn an Elasticsearch aggregation response into UI-ready
 * term values.
 *
 * WooCommerce `WC_Data` emits hooks named after `$object_type` for every facet. They are
 * compatibility notes, not XFacets-declared contracts, and their behavior is unchanged:
 *
 * @xfacets-inherited filter woocommerce_xfacets_facet_get_{prop} `( mixed $value, XFacets_Facet $facet )` on every `view`-context getter read (the default context) of slug, title, type, display_type, source, source_value, form_id, show_when, show_see_more, limit_visible_terms, order, search_fields, enable_exclude, use_swatches, value_layout, include_descendants and context_source_facet. The facet data store saves `post_title` and `post_name` from view-context reads, so a callback's value can be persisted. The plugin's Polylang integration filters titles outside wp-admin.
 * @xfacets-inherited action woocommerce_before_xfacets_facet_object_save `( XFacets_Facet $facet, $data_store )` before every facet save: admin editing, installation seeding and imports.
 * @xfacets-inherited action woocommerce_after_xfacets_facet_object_save `( XFacets_Facet $facet, $data_store )` after every facet save.
 * @xfacets-inherited filter woocommerce_pre_delete_xfacets_facet `( null $check, XFacets_Facet $facet, bool $force_delete )` before a facet is deleted; a non-null return skips that deletion. Deleting a filter form deletes its facets one by one and still deletes the form when a facet deletion is skipped.
 *
 * @since 1.0.0
 */
class XFacets_Facet extends \WC_Data implements \JsonSerializable {

	/**
	 * URL query var prefix used to read/write this facet's selected values (e.g. `f_`).
	 *
	 * @var string
	 */
	private $prefix = '';

	/**
	 * @var string
	 */
	protected $object_type = 'xfacets_facet';

	/**
	 * @var string
	 */
	protected $post_type = 'xfacets_facet';

	/**
	 * @var string
	 */
	protected $cache_group = 'facets';

	/** Values shown as a list of checkboxes or radios: the default. */
	const VALUE_LAYOUT_LIST = 'list';

	/** Values shown as compact text buttons that wrap. */
	const VALUE_LAYOUT_BUTTONS = 'buttons';

	/**
	 * Facet term values for the current page, keyed by term slug, after `set_facet_items()` has run.
	 *
	 * @var array
	 */
	public $values = array();

	/**
	 * Selected (included) values, parsed from the current request.
	 *
	 * @var array
	 */
	public $selected_values = array();

	/**
	 * Selected (excluded) values, parsed from the current request.
	 *
	 * @var array
	 */
	public $selected_values_excluded = array();

	/**
	 * Term ID of each taxonomy-backed value row, keyed by the row's slug, after
	 * `set_facet_items()` has run: the exact term whose name labels the row. Never serialized —
	 * the storefront payload keeps its `slug`/`label`/`count` shape — and used only to match
	 * swatch mappings by term identity rather than by slug or name.
	 *
	 * @var array<string, int>
	 */
	public $value_term_ids = array();

	/**
	 * Query-time included values after `XFacets_Facet_Context::resolve()`: the term slugs the
	 * query matches for this facet's selection, expanded to whole branches for a descendant pin or
	 * a contextual facet. `null` means the facet is not expanded and its `selected_values` are
	 * queried as they are. Runtime only: never stored and never serialized, so the facet state on
	 * page render and REST keeps the original selection.
	 *
	 * @var string[]|null
	 */
	public $query_values = null;

	/**
	 * Query-time excluded values, the `selected_values_excluded` counterpart of `$query_values`.
	 *
	 * @var string[]|null
	 */
	public $query_values_excluded = null;

	/**
	 * Term taxonomy IDs matching `$query_values` in the catalogue language, for the WordPress
	 * fallback. `null` when the facet is not expanded; an empty list matches nothing.
	 *
	 * @var int[]|null
	 */
	public $query_tt_ids = null;

	/**
	 * Term taxonomy IDs matching `$query_values_excluded`. `null` when the facet is not expanded;
	 * an empty list excludes nothing.
	 *
	 * @var int[]|null
	 */
	public $query_tt_ids_excluded = null;

	/**
	 * For an active contextual facet, the direct children of the pinned term, keyed by child slug,
	 * each with the slugs and term taxonomy IDs of its whole branch (the child and every
	 * descendant): `array<string, array{slugs: string[], tt_ids: int[]}>`. Runtime only.
	 *
	 * @var array<string, array{slugs: string[], tt_ids: int[]}>
	 */
	public $context_children = array();

	/**
	 * Contextual role resolution of the current request: '' for a facet without a link,
	 * `active`, or `inert:<reason>` for a linked facet that cannot resolve its context and so
	 * matches nothing and offers no values. Runtime only.
	 *
	 * @var string
	 */
	public $context_state = '';

	/**
	 * Core facet data, persisted via `WC_Data`.
	 *
	 * @var array
	 */
	protected $data = array(
		'slug'                 => '',
		'title'                => '',
		'type'                 => 'undefined',
		'display_type'         => '',
		'source'               => '',
		'source_value'         => '',
		'form_id'              => '',
		'show_when'            => 'always',
		'show_see_more'        => false,
		'limit_visible_terms'  => null,
		'order'                => 0,
		'search_fields'        => array(),
		'enable_exclude'       => false,
		'use_swatches'         => false,
		'value_layout'         => 'list',
		'include_descendants'  => false,
		'context_source_facet' => 0,
	);

	/**
	 * Load an existing facet by ID, or set up a new, empty one.
	 *
	 * @param int|self|\WP_Post $id Facet ID, another `XFacets_Facet` instance to copy the ID from,
	 *                              a post object with an `ID` property, or `0` for a new facet.
	 *
	 * @since 1.0.0
	 */
	public function __construct( $id = 0 ) {
		parent::__construct( $id );
		if ( is_numeric( $id ) && $id > 0 ) {
			$this->set_id( $id );
		} elseif ( $id instanceof self ) {
			$this->set_id( absint( $id->get_id() ) );
		} elseif ( ! empty( $id->ID ) ) {
			$this->set_id( absint( $id->ID ) );
		} else {
			$this->set_object_read( true );
		}

		$this->data_store = new XFacets_Facet_Datastore();
		if ( $this->get_id() > 0 ) {
			$this->data_store->read( $this );
		}

		$this->prefix = xfacets_get_facet_prefix();
	}

	/**
	 * Get the facet's unique slug (used as the URL query var suffix).
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return string
	 */
	public function get_slug( $context = 'view' ) {
		return $this->get_prop( 'slug', $context );
	}

	/**
	 * @param string $value
	 */
	public function set_slug( $value ) {
		$this->set_prop( 'slug', $value );
	}

	/**
	 * Get the facet's display title.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return string
	 */
	public function get_title( $context = 'view' ) {
		return $this->get_prop( 'title', $context );
	}

	/**
	 * @param string $value
	 */
	public function set_title( $value ) {
		$this->set_prop( 'title', $value );
	}

	/**
	 * Get the facet's filtering behaviour, e.g. `refinement_list`, `range`, `rating`, `search`.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return string
	 */
	public function get_type( $context = 'view' ) {
		return $this->get_prop( 'type', $context );
	}

	/**
	 * @param string $value
	 */
	public function set_type( $value ) {
		$this->set_prop( 'type', $value );
	}

	/**
	 * Get the facet's UI display type (one of `XFacets_Enum_Facet_Display_Type`).
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return string
	 */
	public function get_display_type( $context = 'view' ) {
		return $this->get_prop( 'display_type', $context );
	}

	/**
	 * @param string $value
	 */
	public function set_display_type( $value ) {
		$this->set_prop( 'display_type', $value );
	}

	/**
	 * Get the data source this facet reads its values from (e.g. taxonomy, WooCommerce, meta field).
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return string|null
	 */
	public function get_source( $context = 'view' ) {
		return $this->get_prop( 'source', $context );
	}

	/**
	 * @param string $value
	 */
	public function set_source( $value ) {
		$this->set_prop( 'source', $value );
	}

	/**
	 * Get the source-specific value, e.g. the taxonomy name or meta key `get_source()` reads from.
	 * Search facets keep their own field list in `search_fields` and store an empty value here.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @see xfacets_get_facet_source_value_woocommerce_meta()
	 * @return string|array
	 */
	public function get_source_value( $context = 'view' ) {
		return $this->get_prop( 'source_value', $context );
	}

	/**
	 * @param string|array $value
	 */
	public function set_source_value( $value ) {
		$this->set_prop( 'source_value', $value );
	}

	/**
	 * Get the ID of the `XFacets_Filter_Form` this facet belongs to.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return int
	 */
	public function get_form_id( $context = 'view' ) {
		return $this->get_prop( 'form_id', $context );
	}

	/**
	 * @param int $value
	 */
	public function set_form_id( $value ) {
		$this->set_prop( 'form_id', $value );
	}

	/**
	 * Get when this facet is rendered in the filter form UI.
	 *
	 * `always` — everywhere. `hidden` — never. `search_only` — only in search mode, which is what
	 * a category facet needs: invisible on a category archive that already pins the category,
	 * visible on the search results page where nothing pins it.
	 *
	 * This controls *rendering only*, never participation. All three values are still applied to
	 * the XFacets query, so a `search_only` facet keeps pinning scope while invisible, exactly as
	 * `hidden` does. Say that in the admin UI too — the label reads like "does nothing outside
	 * search" and someone will eventually be surprised the grid is still filtered.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return string One of `always`, `hidden`, `search_only`.
	 */
	public function get_show_when( $context = 'view' ) {
		return $this->get_prop( 'show_when', $context );
	}

	/**
	 * @param string $value One of `always`, `hidden`, `search_only`; anything else becomes `always`.
	 */
	public function set_show_when( $value ) {
		$this->set_prop( 'show_when', xfacets_sanitize_show_when( $value ) );
	}

	/**
	 * Get whether a "see more" toggle should be shown when the facet has many terms.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return bool
	 */
	public function get_show_see_more( $context = 'view' ) {
		return $this->get_prop( 'show_see_more', $context );
	}

	/**
	 * @param bool $value
	 */
	public function set_show_see_more( $value ) {
		$this->set_prop( 'show_see_more', $value );
	}

	/**
	 * Get the max number of terms visible before the "see more" toggle kicks in.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return int|null
	 */
	public function get_limit_visible_terms( $context = 'view' ) {
		return $this->get_prop( 'limit_visible_terms', $context );
	}

	/**
	 * @param int|null $value
	 */
	public function set_limit_visible_terms( $value ) {
		$this->set_prop( 'limit_visible_terms', $value );
	}

	/**
	 * Whether an expanded checkbox or radio list offers automatic value search.
	 *
	 * @return bool
	 */
	public function supports_value_search() {
		return $this->supports_value_layout()
			&& ! $this->is_button_layout()
			&& $this->get_show_see_more()
			&& false !== filter_var( $this->get_limit_visible_terms(), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	}

	/**
	 * Get the facet's display order within its filter form.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return int
	 */
	public function get_order( $context = 'view' ) {
		return $this->get_prop( 'order', $context );
	}

	/**
	 * @param int $value
	 */
	public function set_order( $value ) {
		$this->set_prop( 'order', $value );
	}

	/**
	 * Get the Search facet's own field list: canonical `source`, `source_value`, `weight` and
	 * `match` rows validated by `XFacets_Search_Config_Repository::canonicalize_fields()` when
	 * saved. Empty for every other facet type, and for a Search facet that was never configured.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return array
	 */
	public function get_search_fields( $context = 'view' ) {
		$fields = $this->get_prop( 'search_fields', $context );

		return is_array( $fields ) ? $fields : array();
	}

	/**
	 * @param array $value Canonical field rows; anything that is not an array clears the list.
	 */
	public function set_search_fields( $value ) {
		$this->set_prop( 'search_fields', is_array( $value ) ? array_values( $value ) : array() );
	}

	/**
	 * Get whether the merchant offers shoppers the per-value exclusion control on this facet.
	 *
	 * This is the stored opt-in only. Use `is_value_exclusion_enabled()` to decide whether the
	 * control may render: a flag left on a facet whose display type later changed must not
	 * expose the control on an unsupported type.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return bool
	 */
	public function get_enable_exclude( $context = 'view' ) {
		return true === $this->get_prop( 'enable_exclude', $context );
	}

	/**
	 * @param mixed $value Only `true`, `1` and the strings `1`, `true`, `yes` and `on` (case-insensitive)
	 *                     enable it; anything else, including malformed input, stores false.
	 */
	public function set_enable_exclude( $value ) {
		$this->set_prop( 'enable_exclude', self::is_enabled_flag( $value ) );
	}

	/**
	 * Whether this facet's type and display type can offer value exclusion: checkbox refinement
	 * lists only. Search, radio, rating and range facets never offer the control.
	 *
	 * @return bool
	 */
	public function supports_value_exclusion() {
		return XFacets_Enum_Facet_Type::REFINEMENT_LIST === $this->get_type()
			&& XFacets_Enum_Facet_Display_Type::CHECKBOX === $this->get_display_type();
	}

	/**
	 * Whether shoppers are offered the exclusion control: the merchant opted in, the facet supports
	 * it and its values are shown as a list. The button layout offers no exclusion control.
	 *
	 * This decides the control only. Exclusions already in the request (`{prefix}{slug}_excluded`,
	 * a rewrite query var or a hidden page pin) apply to the query whatever this returns.
	 *
	 * @return bool
	 */
	public function is_value_exclusion_enabled() {
		return $this->get_enable_exclude() && $this->supports_value_exclusion() && ! $this->is_button_layout();
	}

	/**
	 * Get whether the merchant shows swatches for this facet's mapped values.
	 *
	 * This is the stored opt-in only. Use `is_swatches_enabled()` to decide whether swatches may
	 * render: a flag left on a facet whose display type or source later changed must not apply.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return bool
	 */
	public function get_use_swatches( $context = 'view' ) {
		return true === $this->get_prop( 'use_swatches', $context );
	}

	/**
	 * @param mixed $value Only `true`, `1` and the strings `1`, `true`, `yes` and `on` (case-insensitive)
	 *                     enable it; anything else, including malformed input, stores false.
	 */
	public function set_use_swatches( $value ) {
		$this->set_prop( 'use_swatches', self::is_enabled_flag( $value ) );
	}

	/**
	 * Whether this facet can show swatches: a checkbox or radio refinement list over a product
	 * attribute or a meta field, the only sources a swatch mapping can name.
	 *
	 * @return bool
	 */
	public function supports_swatches() {
		return XFacets_Enum_Facet_Type::REFINEMENT_LIST === $this->get_type()
			&& in_array( $this->get_display_type(), array( XFacets_Enum_Facet_Display_Type::CHECKBOX, XFacets_Enum_Facet_Display_Type::RADIO ), true )
			&& in_array( $this->get_source(), array( XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, XFacets_Enum_Facet_Source::META_FIELD ), true );
	}

	/**
	 * Whether mapped values of this facet show their swatch: the merchant opted in, the facet
	 * supports it and its values are shown as a list. Buttons show text labels only.
	 *
	 * @return bool
	 */
	public function is_swatches_enabled() {
		return $this->get_use_swatches() && $this->supports_swatches() && ! $this->is_button_layout();
	}

	/**
	 * Get how the merchant shows this facet's values: `list` or `buttons`.
	 *
	 * This is the stored choice only. Use `get_effective_value_layout()` to decide how the values
	 * render: a choice left on a facet whose display type or source later changed must not apply.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return string
	 */
	public function get_value_layout( $context = 'view' ) {
		return self::VALUE_LAYOUT_BUTTONS === $this->get_prop( 'value_layout', $context ) ? self::VALUE_LAYOUT_BUTTONS : self::VALUE_LAYOUT_LIST;
	}

	/**
	 * @param mixed $value Only the exact string `buttons` selects the button layout; anything else,
	 *                     including a missing or malformed value, stores `list`.
	 */
	public function set_value_layout( $value ) {
		$this->set_prop( 'value_layout', self::VALUE_LAYOUT_BUTTONS === $value ? self::VALUE_LAYOUT_BUTTONS : self::VALUE_LAYOUT_LIST );
	}

	/**
	 * Whether this facet can show its values as buttons: a checkbox or radio refinement list over a
	 * taxonomy, a product attribute, a meta field or a product specification. The WooCommerce
	 * sources (a single "Yes" row, a price range or ratings) keep their own controls.
	 *
	 * @return bool
	 */
	public function supports_value_layout() {
		return XFacets_Enum_Facet_Type::REFINEMENT_LIST === $this->get_type()
			&& in_array( $this->get_display_type(), array( XFacets_Enum_Facet_Display_Type::CHECKBOX, XFacets_Enum_Facet_Display_Type::RADIO ), true )
			&& in_array(
				$this->get_source(),
				array( XFacets_Enum_Facet_Source::TAXONOMY, XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, XFacets_Enum_Facet_Source::META_FIELD, XFacets_Enum_Facet_Source::PRODUCT_SPECIFICATION ),
				true
			);
	}

	/**
	 * How the storefront shows this facet's values: `buttons` when the merchant chose it and the
	 * facet supports it, `list` otherwise.
	 *
	 * @return string
	 */
	public function get_effective_value_layout() {
		return self::VALUE_LAYOUT_BUTTONS === $this->get_value_layout() && $this->supports_value_layout() ? self::VALUE_LAYOUT_BUTTONS : self::VALUE_LAYOUT_LIST;
	}

	/**
	 * Whether this facet's values render as text buttons. Selection still follows the display type:
	 * checkbox selects several values, radio one.
	 *
	 * @return bool
	 */
	public function is_button_layout() {
		return self::VALUE_LAYOUT_BUTTONS === $this->get_effective_value_layout();
	}

	/**
	 * Get whether a hidden taxonomy pin matches the whole branch of its selected term: the term and
	 * every descendant, resolved when the query runs.
	 *
	 * This is the stored opt-in only. `XFacets_Facet_Context::is_descendant_pin()` decides whether it
	 * applies: it does only on a hidden facet over a hierarchical taxonomy.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return bool
	 */
	public function get_include_descendants( $context = 'view' ) {
		return true === $this->get_prop( 'include_descendants', $context );
	}

	/**
	 * @param mixed $value Only `true`, `1` and the strings `1`, `true`, `yes` and `on` (case-insensitive)
	 *                     enable it; anything else, including malformed input, stores false.
	 */
	public function set_include_descendants( $value ) {
		$this->set_prop( 'include_descendants', self::is_enabled_flag( $value ) );
	}

	/**
	 * Get the ID of the hidden pin facet whose selected term's direct children this facet shows,
	 * or 0 for an ordinary facet.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return int
	 */
	public function get_context_source_facet( $context = 'view' ) {
		return (int) $this->get_prop( 'context_source_facet', $context );
	}

	/**
	 * @param mixed $value A facet ID. Anything that is not a positive integer stores 0 (no link).
	 */
	public function set_context_source_facet( $value ) {
		$id = is_numeric( $value ) && (int) $value == $value ? (int) $value : 0;
		$this->set_prop( 'context_source_facet', max( 0, $id ) );
	}

	/**
	 * Read a boolean flag from a form post, an import file or post meta without coercing
	 * unexpected shapes into "on".
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return bool
	 */
	private static function is_enabled_flag( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( 1 === $value ) {
			return true;
		}
		if ( ! is_string( $value ) ) {
			return false;
		}

		return in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * Serialize this facet for the admin editor and export, adding the Search facet's field list
	 * and the contextual-children configuration (the pin's descendant opt-in and the linked source
	 * facet ID).
	 *
	 * The public front-end state uses `jsonSerialize()`, which deliberately leaves the field
	 * configuration out: shoppers never need it.
	 *
	 * @return array
	 */
	public function to_admin_array() {
		return array_merge(
			$this->jsonSerialize(),
			array(
				'search_fields'        => $this->get_search_fields(),
				'include_descendants'  => $this->get_include_descendants(),
				'context_source_facet' => $this->get_context_source_facet(),
			)
		);
	}

	/**
	 * Set the available options for this facet from the server response query aggregations.
	 * Must be implemented in child classes.
	 *
	 * @param XFacets_Cache_Server_Res $server_result
	 *
	 * @return void
	 * @throws \Exception
	 */
	public function set_facet_items( $server_result ) {
		throw new \Exception( 'not implemented in child' );
	}

	/**
	 * Set the facet counts from the aggs
	 *
	 * @param array                      $aggs             Slug => count map from the Elasticsearch aggregation response.
	 * @param array<string, object>|null $prefetched_terms Optional preloaded `slug => term` map.
	 *
	 * @return void
	 */
	protected function set_facets_selected_values_counts( $aggs, ?array $prefetched_terms = null ) {
		$selected_values = array_merge( $this->selected_values, $this->selected_values_excluded );
		foreach ( $selected_values as $selected_value ) {
			$term = xfacets_map_server_term_to_wp( $this, $selected_value, 0, $prefetched_terms );
			if ( $term ) {
				$term                          = $this->take_term_identity( $term );
				$count                         = ! empty( $aggs ) && isset( $aggs[ $selected_value ] ) ? $aggs[ $selected_value ] : 0;
				$term['count']                 = $count;
				$this->values[ $term['slug'] ] = $term;
			}
		}
	}

	/**
	 * Move a value row's `term_id` (set for taxonomy-backed rows) into `$value_term_ids`, so the
	 * row keeps the payload shape the storefront has always received.
	 *
	 * @param array $term Value row from `xfacets_map_server_term_to_wp()`.
	 *
	 * @return array The row without `term_id`.
	 */
	protected function take_term_identity( array $term ) {
		if ( isset( $term['term_id'] ) ) {
			$this->value_term_ids[ (string) $term['slug'] ] = (int) $term['term_id'];
			unset( $term['term_id'] );
		}

		return $term;
	}

	/**
	 * Read this facet's selected (and excluded) values from the current request — either
	 * `$_REQUEST[ prefix . slug ]` or, when a rewrite rule is used, the matching query var —
	 * and populate `$selected_values` / `$selected_values_excluded`.
	 *
	 * @return void
	 */
	public function set_selected_values_from_request() {
		$prefix               = $this->prefix;
		$facet_selected_value = $facet_selected_value_excluded = '';
		// Public storefront filter URL parameters; unslashed and strictly validated in parse_request_facet_value_to_array().
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( isset( $_REQUEST[ $prefix . $this->get_slug() ] ) && '' !== $_REQUEST[ $prefix . $this->get_slug() ] ) {
			$facet_selected_value = $_REQUEST[ $prefix . $this->get_slug() ];
		}
		if ( isset( $_REQUEST[ $prefix . $this->get_slug() . '_excluded' ] ) && '' !== $_REQUEST[ $prefix . $this->get_slug() . '_excluded' ] ) {
			$facet_selected_value_excluded = $_REQUEST[ $prefix . $this->get_slug() . '_excluded' ];
		}
		// phpcs:enable

		// Also check WP query vars if we've used a rewrite rule
		$query_value = get_query_var( $prefix . $this->get_slug() );
		if ( $query_value || 0 === $query_value || '0' === $query_value ) {
			$facet_selected_value = $query_value;
		}
		$query_value_excluded = get_query_var( $prefix . $this->get_slug() . '_excluded' );
		if ( $query_value_excluded || 0 === $query_value_excluded || '0' === $query_value_excluded ) {
			$facet_selected_value_excluded = $query_value_excluded;
		}

		if ( '' !== $facet_selected_value ) {
			$this->selected_values = $this->parse_request_facet_value_to_array( $facet_selected_value );
		}
		if ( '' !== $facet_selected_value_excluded ) {
			$this->selected_values_excluded = $this->parse_request_facet_value_to_array( $facet_selected_value_excluded );
		}
	}

	/**
	 * Set this facet's selected (and excluded) values from an explicit, already validated
	 * selection instead of the current request. The values go through the same parser as the
	 * request path, so a range facet keeps its two-numeric-bounds rule.
	 *
	 * @param string[] $values   Included values.
	 * @param string[] $excluded Excluded values.
	 * @return void
	 */
	public function set_selected_values_from_input( array $values, array $excluded = array() ): void {
		$this->selected_values          = array() === $values ? array() : $this->parse_request_facet_value_to_array( array_values( $values ) );
		$this->selected_values_excluded = array() === $excluded ? array() : $this->parse_request_facet_value_to_array( array_values( $excluded ) );
	}

	/**
	 * Normalize a raw request value into an array of selected values. A scalar is treated
	 * as a comma-separated list. Reject malformed arrays as a whole, leaving this facet
	 * value unselected so nested values cannot reach query builders or aggregation keys.
	 *
	 * @param string|int|float|array $facet_selected_value Raw value from `$_REQUEST` or a query var.
	 *
	 * @return array
	 */
	protected function parse_request_facet_value_to_array( $facet_selected_value ) {
		if ( is_array( $facet_selected_value ) ) {
			foreach ( $facet_selected_value as $value ) {
				if ( ! is_string( $value ) ) {
					return array();
				}
			}

			// The search input submits an empty array item when it is cleared. Treat it like
			// the empty scalar request so it cannot become an active, match-nothing selection.
			return array_values(
				array_filter(
					wp_unslash( $facet_selected_value ),
					static function ( $value ) {
						return '' !== $value;
					}
				)
			);
		}

		if ( ! is_string( $facet_selected_value ) && ! is_int( $facet_selected_value ) && ! is_float( $facet_selected_value ) ) {
			return array();
		}

		return explode( ',', wp_unslash( (string) $facet_selected_value ) );
	}

	/**
	 * Serialize this facet to the array shape consumed by the Vue admin UI and REST responses.
	 *
	 * @return array
	 */
	public function jsonSerialize(): array {
		return array(
			'id'                       => $this->get_id(),
			'slug'                     => $this->get_slug(),
			// Not passed through __(): the title is user data from the DB, not a source literal.
			// Translating it would silently swap any title that happens to collide with a catalog
			// msgid (a facet named "Search" or "Title" would pick up an unrelated UI string), and
			// the extractor can't see it anyway. Real per-title translation belongs in WPML /
			// Polylang string translation.
			'title'                    => $this->get_title(),
			'form_id'                  => $this->get_form_id(),
			'type'                     => $this->get_type(),
			'display_type'             => $this->get_display_type(),
			'source'                   => $this->get_source(),
			'source_value'             => array( strtolower( $this->get_source() ) => $this->get_source_value() ),
			'show_when'                => $this->get_show_when(),
			'show_see_more'            => $this->get_show_see_more(),
			'limit_visible_terms'      => $this->get_limit_visible_terms(),
			// The storefront still consumes this key as the effective capability.
			'enable_value_search'      => $this->supports_value_search(),
			'order'                    => $this->get_order(),
			// Effective value, never the raw stored flag: the storefront and the editor must not
			// offer the control on a type that cannot use it.
			'enable_exclude'           => $this->is_value_exclusion_enabled(),
			// Effective value as well: swatches render only where a mapping can match.
			'use_swatches'             => $this->is_swatches_enabled(),
			// Effective value: `buttons` only where the facet supports it, `list` everywhere else.
			'value_layout'             => $this->get_effective_value_layout(),
			'values'                   => $this->values,
			'selected_values'          => $this->selected_values,
			'selected_values_excluded' => $this->selected_values_excluded,
		);
	}
}
