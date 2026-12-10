<?php
/**
 * Query-time resolver for hierarchical pins and contextual child facets.
 *
 * @package XFacets/Search
 */

use XFacets\Enums\XFacets_Enum_Facet_Display_Type;
use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Type;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves, just before a product query is built, the two roles of the contextual-children
 * feature (XFT-213):
 *
 * - a **descendant pin**: a hidden taxonomy facet with Include descendants, whose selected terms
 *   match their whole branch (the term and every descendant);
 * - a **contextual facet**: a visible taxonomy refinement list linked by ID to such a hidden pin,
 *   which offers the pin term's direct children, each matching its whole branch.
 *
 * The result is written only to the facets' runtime props (`query_values`, `query_tt_ids`, their
 * `_excluded` twins, `context_children` and `context_state`). `selected_values` and
 * `selected_values_excluded` are never changed, so the page render and REST payloads keep the
 * original selection. Facets without the opt-in or a link keep every runtime prop at its default,
 * so legacy forms query exactly as before.
 *
 * Never widen: an invalid link, an unusable pin or an out-of-branch value resolves to an explicit
 * empty set — an inclusion that matches nothing and an exclusion that removes nothing — and never
 * to an omitted clause.
 *
 * The term tree is read through core (`get_terms()`, `get_term_children()`), whose caches core
 * invalidates on every term change. The per-request memo is keyed on the terms cache's
 * `last_changed` value too, so a hierarchy change in the same request is never served stale.
 *
 * @since Unknown
 */
final class XFacets_Facet_Context {

	/** `context_state` of a linked facet whose context resolved. */
	const STATE_ACTIVE = 'active';

	/** Prefix of `context_state` for a linked facet that cannot resolve; followed by a reason. */
	const STATE_INERT = 'inert:';

	/**
	 * Per-request memo of resolved terms and branches, keyed by lookup.
	 *
	 * @var array<string, mixed>
	 */
	private static $memo = array();

	/**
	 * Resolve the descendant pins and contextual facets of one request.
	 *
	 * Idempotent: every facet's runtime props are reset first, so resolving the same request again
	 * yields the same result.
	 *
	 * @param XFacets_Facet[] $facets The request's facets.
	 *
	 * @return void
	 */
	public static function resolve( array $facets ) {
		$by_id = array();
		foreach ( $facets as $facet ) {
			if ( ! $facet instanceof XFacets_Facet ) {
				continue;
			}
			self::reset_runtime( $facet );
			$id = (int) $facet->get_id();
			if ( $id > 0 ) {
				$by_id[ $id ] = $facet;
			}
		}

		foreach ( $facets as $facet ) {
			if ( ! $facet instanceof XFacets_Facet ) {
				continue;
			}
			if ( (int) $facet->get_context_source_facet() > 0 ) {
				self::resolve_contextual( $facet, $by_id[ (int) $facet->get_context_source_facet() ] ?? null );
			} elseif ( self::is_descendant_pin( $facet ) ) {
				self::resolve_pin( $facet );
			}
		}
	}

	/**
	 * Whether a facet's Include descendants opt-in applies: a hidden, unlinked taxonomy facet over
	 * an eligible hierarchical taxonomy.
	 *
	 * @param XFacets_Facet $facet Facet.
	 *
	 * @return bool
	 */
	public static function is_descendant_pin( XFacets_Facet $facet ) {
		return true === $facet->get_include_descendants()
			&& 0 === (int) $facet->get_context_source_facet()
			&& XFacets_Enum_Facet_Source::TAXONOMY === $facet->get_source()
			&& 'hidden' === $facet->get_show_when()
			&& self::is_eligible_taxonomy( (string) $facet->get_source_value() );
	}

	/**
	 * Why a linked facet cannot use its source facet, or '' when the link is valid.
	 *
	 * Shared by the runtime (an invalid link makes the facet inert) and the admin validation.
	 *
	 * @param XFacets_Facet      $facet  The linked facet.
	 * @param XFacets_Facet|null $source The facet its `context_source_facet` names, if it is in the
	 *                                   same request; null when it is missing.
	 *
	 * @return string Reason code: `unsupported_facet`, `not_hierarchical`, `missing_source`,
	 *                `self_reference`, `other_form`, `chained_source`, `taxonomy_mismatch` or
	 *                `source_not_hidden`.
	 */
	public static function link_problem( XFacets_Facet $facet, $source ) {
		$taxonomy = (string) $facet->get_source_value();

		if ( XFacets_Enum_Facet_Source::TAXONOMY !== $facet->get_source()
			|| XFacets_Enum_Facet_Type::REFINEMENT_LIST !== $facet->get_type()
			|| ! in_array( $facet->get_display_type(), array( XFacets_Enum_Facet_Display_Type::CHECKBOX, XFacets_Enum_Facet_Display_Type::RADIO ), true )
			|| 'always' !== $facet->get_show_when() ) {
			return 'unsupported_facet';
		}
		if ( ! self::is_eligible_taxonomy( $taxonomy ) ) {
			return 'not_hierarchical';
		}
		if ( (int) $facet->get_context_source_facet() === (int) $facet->get_id() ) {
			return 'self_reference';
		}
		if ( ! $source instanceof XFacets_Facet ) {
			return 'missing_source';
		}
		if ( (int) $source->get_form_id() !== (int) $facet->get_form_id() ) {
			return 'other_form';
		}
		if ( (int) $source->get_context_source_facet() > 0 ) {
			return 'chained_source';
		}
		if ( XFacets_Enum_Facet_Source::TAXONOMY !== $source->get_source() || (string) $source->get_source_value() !== $taxonomy ) {
			return 'taxonomy_mismatch';
		}
		if ( 'hidden' !== $source->get_show_when() ) {
			return 'source_not_hidden';
		}

		return '';
	}

	/**
	 * Whether a taxonomy can carry a descendant pin or a contextual facet in v1: hierarchical and
	 * resolved by the generic taxonomy builder. Product specifications have their own builder and
	 * `pa_*` attributes are flat.
	 *
	 * @param string $taxonomy Taxonomy name.
	 *
	 * @return bool
	 */
	public static function is_eligible_taxonomy( $taxonomy ) {
		return '' !== $taxonomy
			&& 'product_specifications' !== $taxonomy
			&& 0 !== strpos( $taxonomy, 'pa_' )
			&& is_taxonomy_hierarchical( $taxonomy );
	}

	/**
	 * Forget the per-request memo. For tests and long-running processes.
	 *
	 * @return void
	 */
	public static function flush() {
		self::$memo = array();
	}

	/**
	 * @param XFacets_Facet $facet Facet.
	 *
	 * @return void
	 */
	private static function reset_runtime( XFacets_Facet $facet ) {
		$facet->query_values          = null;
		$facet->query_values_excluded = null;
		$facet->query_tt_ids          = null;
		$facet->query_tt_ids_excluded = null;
		$facet->context_children      = array();
		$facet->context_state         = '';
	}

	/**
	 * Expand a descendant pin's included and excluded values to their branches.
	 *
	 * @param XFacets_Facet $facet Descendant pin.
	 *
	 * @return void
	 */
	private static function resolve_pin( XFacets_Facet $facet ) {
		$taxonomy = (string) $facet->get_source_value();

		list( $facet->query_values, $facet->query_tt_ids )                   = self::expand_pin_values( $taxonomy, $facet->selected_values );
		list( $facet->query_values_excluded, $facet->query_tt_ids_excluded ) = self::expand_pin_values( $taxonomy, $facet->selected_values_excluded );
	}

	/**
	 * Each value's branch in the catalogue language. A value that does not resolve to exactly one
	 * term there keeps the exact-slug meaning it has without the opt-in: its own slug and the
	 * terms carrying that slug, without descendants. Nothing is ever dropped or widened.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param array  $values   Selected values.
	 *
	 * @return array{0: string[], 1: int[]} Slugs and term taxonomy IDs.
	 */
	private static function expand_pin_values( $taxonomy, array $values ) {
		$slugs  = array();
		$tt_ids = array();
		foreach ( self::values( $values ) as $value ) {
			$term_id = self::term_id( $taxonomy, $value );
			$branch  = $term_id > 0 ? self::branch( $taxonomy, $term_id ) : self::exact( $taxonomy, $value );
			$slugs   = array_merge( $slugs, $branch['slugs'] );
			$tt_ids  = array_merge( $tt_ids, $branch['tt_ids'] );
		}

		return array( array_values( array_unique( $slugs ) ), array_values( array_unique( $tt_ids ) ) );
	}

	/**
	 * Resolve a linked facet's context, or make it inert.
	 *
	 * @param XFacets_Facet      $facet  Linked facet.
	 * @param XFacets_Facet|null $source Its source facet in this request.
	 *
	 * @return void
	 */
	private static function resolve_contextual( XFacets_Facet $facet, $source ) {
		// Inert by default: an inclusion matches nothing, an exclusion removes nothing.
		$facet->query_values          = array();
		$facet->query_values_excluded = array();
		$facet->query_tt_ids          = array();
		$facet->query_tt_ids_excluded = array();

		$problem = self::link_problem( $facet, $source );
		if ( '' !== $problem ) {
			$facet->context_state = self::STATE_INERT . $problem;
			return;
		}

		$pin_values = self::values( $source->selected_values );
		if ( 1 !== count( $pin_values ) ) {
			$facet->context_state = self::STATE_INERT . 'pin_selection';
			return;
		}

		$taxonomy = (string) $facet->get_source_value();
		$parent   = self::term_id( $taxonomy, $pin_values[0] );
		if ( $parent <= 0 ) {
			$facet->context_state = self::STATE_INERT . 'unknown_pin_term';
			return;
		}

		$facet->context_children = self::children( $taxonomy, $parent );
		$facet->context_state    = self::STATE_ACTIVE;

		list( $facet->query_values, $facet->query_tt_ids )                   = self::child_branches( $facet->context_children, $facet->selected_values );
		list( $facet->query_values_excluded, $facet->query_tt_ids_excluded ) = self::child_branches( $facet->context_children, $facet->selected_values_excluded );
	}

	/**
	 * The union of the branches of the values that are allowed children. Other values add nothing.
	 *
	 * @param array $children `context_children`.
	 * @param array $values   Selected values.
	 *
	 * @return array{0: string[], 1: int[]}
	 */
	private static function child_branches( array $children, array $values ) {
		$slugs  = array();
		$tt_ids = array();
		foreach ( self::values( $values ) as $value ) {
			if ( isset( $children[ $value ] ) ) {
				$slugs  = array_merge( $slugs, $children[ $value ]['slugs'] );
				$tt_ids = array_merge( $tt_ids, $children[ $value ]['tt_ids'] );
			}
		}

		return array( array_values( array_unique( $slugs ) ), array_values( array_unique( $tt_ids ) ) );
	}

	/**
	 * Direct children of a term, each with its branch.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $parent   Parent term ID.
	 *
	 * @return array<string, array{slugs: string[], tt_ids: int[]}>
	 */
	private static function children( $taxonomy, $parent ) {
		$key = self::key( 'children', $taxonomy, (string) $parent );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}

		$children = array();
		// `lang => ''` lifts Polylang's current-language filter: the children of a term are already
		// in its language.
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'parent'     => $parent,
				'hide_empty' => false,
				'lang'       => '',
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( is_object( $term ) ) {
				$children[ (string) $term->slug ] = self::branch( $taxonomy, (int) $term->term_id );
			}
		}

		self::$memo[ $key ] = $children;
		return $children;
	}

	/**
	 * A term and all its descendants.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $term_id  Term ID.
	 *
	 * @return array{slugs: string[], tt_ids: int[]}
	 */
	private static function branch( $taxonomy, $term_id ) {
		$key = self::key( 'branch', $taxonomy, (string) $term_id );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}

		$descendants = get_term_children( $term_id, $taxonomy );
		$ids         = array_merge( array( $term_id ), is_array( $descendants ) ? array_map( 'intval', $descendants ) : array() );

		self::$memo[ $key ] = self::terms_identity(
			get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'include'    => $ids,
					'hide_empty' => false,
					'lang'       => '',
				)
			)
		);
		return self::$memo[ $key ];
	}

	/**
	 * Every term of the taxonomy carrying this exact slug, without descendants: the meaning of a
	 * value the opt-in cannot resolve.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param string $slug     Term slug.
	 *
	 * @return array{slugs: string[], tt_ids: int[]}
	 */
	private static function exact( $taxonomy, $slug ) {
		$terms  = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'slug'       => $slug,
				'hide_empty' => false,
				'lang'       => '',
			)
		);
		$result = self::terms_identity( $terms );
		// The slug itself always stays: the managed path matches it exactly, as without the opt-in.
		$result['slugs'] = array( $slug );

		return $result;
	}

	/**
	 * @param mixed $terms `get_terms()` result.
	 *
	 * @return array{slugs: string[], tt_ids: int[]}
	 */
	private static function terms_identity( $terms ) {
		$slugs  = array();
		$tt_ids = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( is_object( $term ) && isset( $term->slug, $term->term_taxonomy_id ) ) {
				$slugs[]  = (string) $term->slug;
				$tt_ids[] = (int) $term->term_taxonomy_id;
			}
		}

		return array(
			'slugs'  => $slugs,
			'tt_ids' => $tt_ids,
		);
	}

	/**
	 * The one term with this slug in the catalogue language, or 0.
	 *
	 * A taxonomy translated by the language plugin is resolved through
	 * `XFacets_Facet_Scope::term_id_in_language()`, so a slug of another language never resolves.
	 * Any other taxonomy (or a site without a language plugin) has one term per slug.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param string $slug     Term slug.
	 *
	 * @return int
	 */
	private static function term_id( $taxonomy, $slug ) {
		$adapter  = function_exists( 'xfacets_get_catalog_language_adapter' ) ? xfacets_get_catalog_language_adapter() : 'site';
		$adapter  = is_wp_error( $adapter ) ? '' : (string) $adapter;
		$language = '';
		if ( self::is_translated( $taxonomy, $adapter ) ) {
			$language = xfacets_get_current_catalog_language( $adapter );
			$language = is_wp_error( $language ) ? '' : (string) $language;
		}

		$key = self::key( 'term', $taxonomy, $slug . '|' . $adapter . '|' . $language );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}

		if ( '' !== $language ) {
			$term_id = XFacets_Facet_Scope::term_id_in_language( $slug, $language, $adapter, $taxonomy );
		} else {
			$ids     = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'slug'       => $slug,
					'hide_empty' => false,
					'fields'     => 'ids',
					'lang'       => '',
				)
			);
			$term_id = is_array( $ids ) && 1 === count( $ids ) ? (int) reset( $ids ) : 0;
		}

		self::$memo[ $key ] = $term_id;
		return $term_id;
	}

	/**
	 * Whether the language plugin translates this taxonomy's terms.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param string $adapter  Catalogue language adapter.
	 *
	 * @return bool
	 */
	private static function is_translated( $taxonomy, $adapter ) {
		if ( 'polylang' === $adapter ) {
			return function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( $taxonomy );
		}
		if ( 'wpml' === $adapter ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
			return (bool) apply_filters( 'wpml_is_translated_taxonomy', false, $taxonomy );
		}

		return false;
	}

	/**
	 * Memo key, scoped to the current state of the term caches.
	 *
	 * @param string $kind     Lookup kind.
	 * @param string $taxonomy Taxonomy name.
	 * @param string $id       Lookup identity.
	 *
	 * @return string
	 */
	private static function key( $kind, $taxonomy, $id ) {
		return $kind . '|' . $taxonomy . '|' . $id . '|' . wp_cache_get_last_changed( 'terms' );
	}

	/**
	 * Non-empty string values, deduplicated; `0` is a value.
	 *
	 * @param array $values Selected values.
	 *
	 * @return string[]
	 */
	private static function values( array $values ) {
		$result = array();
		foreach ( $values as $value ) {
			if ( ( is_string( $value ) || is_int( $value ) ) && '' !== (string) $value ) {
				$result[] = (string) $value;
			}
		}

		return array_values( array_unique( $result ) );
	}
}
