<?php
/**
 * Manual per-category facet order operations.
 *
 * @package XFacets/FacetOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Apply, reorder, pin, unpin and restore for one (language, form, category) scope.
 *
 * Takes normalized, already authorized values; `scope_rows()` validates that the form exists and
 * can be scoped and that the term is a `product_cat` term of that language. Every change is a
 * conditional write against the version the caller read (see `XFacets_Facet_Order_Store::put()`),
 * never touches the shared form, and fires `xfacets_facet_order_changed( $term_id, $form_id,
 * $language )` so page caches can be purged. A request that changes nothing writes nothing.
 *
 * Positions are the ones shoppers see. A category does not render a facet that has no values
 * there, so every change takes the facets hidden in that scope (`XFacets_Facet_Order_Visibility`)
 * and first settles the scope on what the page shows now (`settle()`): the shown facets in their
 * rendered order, each remaining pin at the position it has on the page, the hidden facets after
 * them, and no pin on a hidden facet. The change is then made to that, so what is stored is
 * exactly what the storefront renders from the same entry, without the storefront ever asking
 * which facets are empty. The stored shape is unchanged: one order and its pins per
 * (category, form).
 */
final class XFacets_Facet_Order_Manager {

	private XFacets_Facet_Order_Store $store;

	/** @var callable(): int */
	private $clock;

	public function __construct( ?XFacets_Facet_Order_Store $store = null, ?callable $clock = null ) {
		$this->store = $store ?: new XFacets_Facet_Order_Store();
		$this->clock = $clock ?: 'time';
	}

	/**
	 * Facet rows of a form for the revision, ordering and labels: `rows_from_form()` plus the
	 * decoded title.
	 *
	 * @param object $form An `XFacets_Filter_Form`.
	 * @return array<int, array<string, mixed>>
	 */
	public static function form_rows( $form ): array {
		$titles = array();
		foreach ( $form->get_facets() as $facet ) {
			$titles[ (int) $facet->get_id() ] = wp_specialchars_decode( (string) $facet->get_title(), ENT_QUOTES );
		}
		$rows = XFacets_Facet_Usage_Revision::rows_from_form( $form );
		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['title'] = $titles[ $row['id'] ] ?? '';
		}

		return $rows;
	}

	/**
	 * Validate a scope an order may be written for, and return the current form rows.
	 *
	 * The form must exist, be scopable (exactly one `product_cat` facet that is not a
	 * contextual-children facet, not rendered outside search) and be the site's Filters (the configured default form; XFT-146), and the term must
	 * be a `product_cat` term of that exact catalogue language, so an override can only be
	 * written where the storefront would read it. Orders stored earlier for another form are
	 * kept but can no longer be read or changed here.
	 *
	 * @param array $context `lang`, `form_id`, `category_id`.
	 * @return array|WP_Error Form facet rows with titles.
	 */
	public static function scope_rows( array $context ) {
		$form = xfacets_get_filter_form( $context['form_id'] );
		if ( ! $form->get_id() ) {
			return new WP_Error( 'xfacets_facet_order_unknown_form', __( 'The filter form does not exist.', 'xfacets' ) );
		}
		$rows = self::form_rows( $form );
		// The pin, not a contextual-children facet linked to it (XFT-213).
		$category = array_values( array_filter( $rows, array( 'XFacets_Facet_Scope', 'is_scope_category_row' ) ) );
		if ( 1 !== count( $category ) || 'always' === $category[0]['show_when'] ) {
			return new WP_Error( 'xfacets_facet_order_unscopable_form', __( 'This filter form has no single hidden category facet, so it cannot have a per-category order.', 'xfacets' ) );
		}
		if ( (int) xfacets_get_default_filter_form_id() !== (int) $form->get_id() ) {
			return new WP_Error( 'xfacets_facet_order_unknown_form', __( 'The filter form does not exist.', 'xfacets' ) );
		}
		$term = get_term( $context['category_id'], 'product_cat' );
		if ( ! $term instanceof WP_Term || XFacets_Facet_Scope::term_language_key( (int) $term->term_id ) !== $context['lang'] ) {
			return new WP_Error( 'xfacets_facet_order_unknown_category', __( 'The category does not exist in this language.', 'xfacets' ) );
		}

		return $rows;
	}

	/**
	 * What the admin shows for a scope: the stored entry, the effective rendered order and its
	 * source, and the pins that still apply.
	 *
	 * @param array<int, array<string, mixed>> $rows Current form facet rows.
	 */
	public function state( array $rows, array $context ): array {
		$entry     = $this->store->get( $context['category_id'], $context['form_id'] );
		$effective = XFacets_Facet_Order_Resolver::effective( $rows, true, $entry, null, false, false, gmdate( 'Y-m-d' ) );
		$ids       = XFacets_Facet_Order_Suggester::configured_ids( $rows );

		return array(
			'mode'       => null === $entry ? 'none' : $entry['mode'],
			'version'    => null === $entry ? 0 : $entry['version'],
			'updated_at' => null === $entry ? '' : $entry['updated_at'],
			'source'     => $effective['source'],
			'order'      => $effective['order'],
			'pins'       => null === $entry ? array() : self::live_pins( $entry['pins'], $ids ),
		);
	}

	/**
	 * Store a server-computed suggestion as the manual order, keeping the current pins.
	 *
	 * @param int[] $suggested Rendered facet IDs, from `XFacets_Facet_Order_Suggester::suggest()`.
	 * @param int[] $hidden    Rendered facets without values in this scope.
	 * @return array|WP_Error The new state.
	 */
	public function apply( array $rows, array $context, array $suggested, int $version, array $hidden = array() ) {
		$sorted   = array_map( 'intval', $suggested );
		$expected = XFacets_Facet_Order_Suggester::configured_ids( $rows );
		sort( $sorted );
		sort( $expected );
		if ( $sorted !== $expected ) {
			return new WP_Error( 'xfacets_facet_order_invalid', __( 'The suggested order does not match the filter form.', 'xfacets' ) );
		}
		$current = $this->state( $rows, $context );
		$pins    = self::settle( $current['order'], $current['pins'], $hidden )['pins'];

		return $this->write(
			$rows,
			$context,
			array(
				'mode'  => 'manual',
				'order' => self::arrange( $rows, $suggested, $pins, $hidden ),
				'pins'  => $pins,
			),
			$version
		);
	}

	/**
	 * What the shared default order of a form looks like now: its measurement revision and every
	 * facet in configured order. A caller that applies a suggestion to the default order names
	 * the value it read, so a form that changed in between is refused.
	 *
	 * @param array<int, array<string, mixed>> $rows Current form facet rows.
	 */
	public static function default_version( array $rows ): string {
		$ids = array_map(
			static function ( array $row ): int {
				return (int) $row['id'];
			},
			XFacets_Facet_Order_Suggester::configured( $rows )
		);

		return substr( hash( 'sha256', XFacets_Facet_Usage_Revision::revision( $rows ) . '|' . implode( ',', $ids ) ), 0, 16 );
	}

	/**
	 * Every facet of the form with the rendered ones in a new order. Facets that are not rendered
	 * as filters outside search (the hidden category facet, hidden and search-only facets) keep
	 * the slots they have now; the rendered facets take the remaining slots in `$rendered_order`.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @param int[]                            $rendered_order Rendered facet IDs, each once.
	 * @return int[]
	 */
	public static function default_order( array $rows, array $rendered_order ): array {
		$rendered = array_flip( XFacets_Facet_Order_Suggester::configured_ids( $rows ) );
		$flow     = array_map( 'intval', array_values( $rendered_order ) );
		$order    = array();
		foreach ( XFacets_Facet_Order_Suggester::configured( $rows ) as $row ) {
			$order[] = isset( $rendered[ (int) $row['id'] ] ) ? (int) array_shift( $flow ) : (int) $row['id'];
		}

		return $order;
	}

	/**
	 * Store a server-computed suggestion as the shared default order of the form.
	 *
	 * This writes the existing configured order of the facets and nothing else: no category entry,
	 * pin or language-specific order. Pages without a fixed category and categories without a
	 * manual order of their own then render it; a category with a manual order keeps that order.
	 * Reordering does not change the measurement revision. An order equal to the current one
	 * writes nothing.
	 *
	 * The write is conditional and all or nothing (`xfacets_save_facets_order()`): under a
	 * database lock the form, read again from storage, must still have the `default_version()`
	 * this suggestion was computed from: the same facets, order and measurement revision (type,
	 * source, visibility). Otherwise, or when the write does not commit, nothing changes and
	 * whatever complete order is stored (the previous one, or a concurrent editor's) stays.
	 *
	 * @param int      $form_id   The form whose rows these are.
	 * @param int[]    $suggested Rendered facet IDs, from `XFacets_Facet_Order_Suggester::suggest()`.
	 * @param string   $version   `default_version()` the caller read.
	 * @param callable $reload    Returns the form's current rows, read again from storage.
	 * @return array|WP_Error `{version, order, changed}`.
	 */
	public static function apply_default( int $form_id, array $rows, array $suggested, string $version, callable $reload ) {
		if ( self::default_version( $rows ) !== $version ) {
			return new WP_Error( 'xfacets_facet_order_conflict', __( 'The filter form was changed elsewhere. Review the report and try again.', 'xfacets' ) );
		}
		$sorted   = array_map( 'intval', $suggested );
		$expected = XFacets_Facet_Order_Suggester::configured_ids( $rows );
		sort( $sorted );
		sort( $expected );
		if ( $sorted !== $expected ) {
			return new WP_Error( 'xfacets_facet_order_invalid', __( 'The suggested order does not match the filter form.', 'xfacets' ) );
		}
		$current = array_map(
			static function ( array $row ): int {
				return (int) $row['id'];
			},
			XFacets_Facet_Order_Suggester::configured( $rows )
		);
		$target  = self::default_order( $rows, $suggested );
		if ( $target === $current ) {
			return array(
				'version' => $version,
				'order'   => XFacets_Facet_Order_Suggester::configured_ids( $rows ),
				'changed' => false,
			);
		}

		$saved = xfacets_save_facets_order(
			$target,
			$form_id,
			static function () use ( $reload, $version ): bool {
				return self::default_version( $reload() ) === $version;
			}
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		/**
		 * Fires after a filter form's default facet order has been replaced by an applied suggestion.
		 *
		 * Runs in wp-admin when a merchant applies the suggested default order and the conditional write
		 * committed. It does not fire when the order is unchanged or the write lost a concurrent edit.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend none
		 * @xfacets-surface admin
		 * @xfacets-source-since 0.1.14 b4cd47f8
		 *
		 * @param int $form_id Filter form ID.
		 */
		do_action( 'xfacets_facet_default_order_changed', $form_id );
		$after = $reload();

		return array(
			'version' => self::default_version( $after ),
			'order'   => XFacets_Facet_Order_Suggester::configured_ids( $after ),
			'changed' => true,
		);
	}

	/**
	 * Store the order the merchant arranged by hand: the facets shown in this scope, in the order
	 * they were dropped. It must name exactly those facets, each once. Pins keep their positions,
	 * as with `apply()`: an unpinned facet dragged onto a pinned slot lands next to it. An order
	 * equal to the one already shown writes nothing.
	 *
	 * @param int[] $shown_order Every facet shown in this scope, in the new order.
	 * @param int[] $hidden      Rendered facets without values in this scope.
	 * @return array|WP_Error The new state.
	 */
	public function reorder( array $rows, array $context, array $shown_order, int $version, array $hidden = array() ) {
		$ids         = XFacets_Facet_Order_Suggester::configured_ids( $rows );
		$shown_order = array_map( 'intval', array_values( $shown_order ) );
		$current     = $this->state( $rows, $context );
		$settled     = self::settle( $current['order'], $current['pins'], $hidden );
		$hidden      = array_values( array_intersect( $settled['order'], array_map( 'intval', $hidden ) ) );
		$shown       = array_values( array_diff( $settled['order'], $hidden ) );
		$sorted      = $shown_order;
		$expected    = array_values( array_diff( $ids, $hidden ) );
		sort( $sorted );
		sort( $expected );
		if ( $sorted !== $expected ) {
			return new WP_Error( 'xfacets_facet_order_invalid', __( 'The order does not name the filters shown in this category.', 'xfacets' ) );
		}
		if ( $shown_order === $shown ) {
			return $current;
		}

		return $this->write(
			$rows,
			$context,
			array(
				'mode'  => 'manual',
				'order' => self::arrange( $rows, array_merge( $shown_order, $hidden ), $settled['pins'], $hidden ),
				'pins'  => $settled['pins'],
			),
			$version
		);
	}

	/**
	 * Pin a shown facet at a 1-based position among the shown facets.
	 *
	 * @param int[] $hidden Rendered facets without values in this scope.
	 * @return array|WP_Error
	 */
	public function pin( array $rows, array $context, int $facet_id, int $position, int $version, array $hidden = array() ) {
		$ids   = XFacets_Facet_Order_Suggester::configured_ids( $rows );
		$shown = array_values( array_diff( $ids, array_map( 'intval', $hidden ) ) );
		if ( ! in_array( $facet_id, $shown, true ) || 1 > $position || count( $shown ) < $position ) {
			return new WP_Error( 'xfacets_facet_order_invalid_pin', __( 'This facet cannot be pinned at that position.', 'xfacets' ) );
		}
		$current           = $this->state( $rows, $context );
		$settled           = self::settle( $current['order'], $current['pins'], $hidden );
		$pins              = $settled['pins'];
		$pins[ $facet_id ] = $position;

		return $this->write(
			$rows,
			$context,
			array(
				'mode'  => 'manual',
				'order' => self::arrange( $rows, $settled['order'], $pins, $hidden ),
				'pins'  => $pins,
			),
			$version
		);
	}

	/**
	 * Move an unpinned, shown facet one place up or down among the shown facets. Pinned facets
	 * keep their slots: the move skips over them, so a pin never shifts.
	 *
	 * @param int[] $hidden Rendered facets without values in this scope.
	 * @return array|WP_Error
	 */
	public function move( array $rows, array $context, int $facet_id, string $direction, int $version, array $hidden = array() ) {
		$current = $this->state( $rows, $context );
		// Shown facets first: a swap is then always with a neighbour the shopper sees.
		$settled = self::settle( $current['order'], $current['pins'], $hidden );
		$order   = $settled['order'];
		$pins    = $settled['pins'];
		$shown   = count( $order ) - count( array_intersect( $order, array_map( 'intval', $hidden ) ) );
		$index   = array_search( $facet_id, $order, true );
		if ( false === $index || $index >= $shown || array_key_exists( $facet_id, $pins ) || ! in_array( $direction, array( 'up', 'down' ), true ) ) {
			return new WP_Error( 'xfacets_facet_order_invalid_move', __( 'This facet cannot be moved.', 'xfacets' ) );
		}
		$step   = 'up' === $direction ? -1 : 1;
		$target = $index + $step;
		while ( isset( $order[ $target ] ) && array_key_exists( $order[ $target ], $pins ) ) {
			$target += $step;
		}
		if ( ! isset( $order[ $target ] ) || $target >= $shown ) {
			return new WP_Error( 'xfacets_facet_order_invalid_move', __( 'This facet cannot be moved further.', 'xfacets' ) );
		}
		$order[ $index ]  = $order[ $target ];
		$order[ $target ] = $facet_id;

		return $this->write(
			$rows,
			$context,
			array(
				'mode'  => 'manual',
				'order' => $order,
				'pins'  => $pins,
			),
			$version
		);
	}

	/**
	 * Remove a pin; the facet keeps its place in the stored order.
	 *
	 * @param int[] $hidden Rendered facets without values in this scope.
	 * @return array|WP_Error
	 */
	public function unpin( array $rows, array $context, int $facet_id, int $version, array $hidden = array() ) {
		$entry = $this->store->get( $context['category_id'], $context['form_id'] );
		if ( null === $entry || 'manual' !== $entry['mode'] || ! array_key_exists( $facet_id, $entry['pins'] ) ) {
			return $this->state( $rows, $context );
		}
		$current = $this->state( $rows, $context );
		$settled = self::settle( $current['order'], $current['pins'], $hidden );
		$pins    = $settled['pins'];
		unset( $pins[ $facet_id ] );

		return $this->write(
			$rows,
			$context,
			array(
				'mode'  => 'manual',
				'order' => $settled['order'],
				'pins'  => $pins,
			),
			$version
		);
	}

	/** Explicitly restore the configured order; this also clears the pins. @return array|WP_Error */
	public function restore( array $rows, array $context, int $version ) {
		$entry = $this->store->get( $context['category_id'], $context['form_id'] );
		if ( null === $entry || 'configured' === $entry['mode'] ) {
			return $this->state( $rows, $context );
		}

		return $this->write(
			$rows,
			$context,
			array(
				'mode'  => 'configured',
				'order' => array(),
				'pins'  => array(),
			),
			$version
		);
	}

	/**
	 * A scope as the page shows it now, in the shape it is stored in: the shown facets in their
	 * rendered order, then the hidden ones; each pin of a shown facet at the position that facet
	 * has on the page; no pin on a hidden facet.
	 *
	 * A pin is stored as a slot among all rendered facets. When a facet in front of it loses its
	 * values, the page shows the pinned facet one place earlier than the slot says. Settling
	 * records that place, so the next change starts from what the merchant sees and moves
	 * nothing they did not ask to move. A pin left on a facet that is hidden is released: it has
	 * no position on the page.
	 *
	 * @param int[]           $order  Effective rendered order of the scope.
	 * @param array<int, int> $pins
	 * @param int[]           $hidden Rendered facets without values in the scope.
	 * @return array{order: int[], pins: array<int, int>}
	 */
	public static function settle( array $order, array $pins, array $hidden ): array {
		$order  = array_map( 'intval', array_values( $order ) );
		$hidden = array_values( array_intersect( $order, array_map( 'intval', $hidden ) ) );
		if ( array() === $hidden ) {
			// Every rendered facet is shown: slots and page positions are the same thing.
			return array(
				'order' => $order,
				'pins'  => $pins,
			);
		}
		$shown   = array_values( array_diff( $order, $hidden ) );
		$settled = array();
		foreach ( $shown as $index => $id ) {
			if ( array_key_exists( $id, $pins ) ) {
				$settled[ $id ] = $index + 1;
			}
		}
		ksort( $settled );

		return array(
			'order' => array_merge( $shown, $hidden ),
			'pins'  => $settled,
		);
	}

	/**
	 * An order with the shown facets first and the hidden ones after them, pins re-applied.
	 * Without hidden facets it is the order itself.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @param int[]                            $order  Rendered facet IDs.
	 * @param array<int, int>                  $pins
	 * @param int[]                            $hidden Rendered facets without values in the scope.
	 * @return int[]
	 */
	public static function arrange( array $rows, array $order, array $pins, array $hidden ): array {
		$order  = array_map( 'intval', array_values( $order ) );
		$hidden = array_values( array_intersect( $order, array_map( 'intval', $hidden ) ) );
		if ( array() === $hidden ) {
			return $order;
		}
		// A pin on a facet that is hidden here holds no slot: it would be a gap among the shown.
		$shown_pins = array_diff_key( $pins, array_flip( $hidden ) );
		$shown      = array_values( array_diff( $order, $hidden ) );
		$shown_rows = array_values(
			array_filter(
				$rows,
				static function ( array $row ) use ( $hidden ): bool {
					return ! in_array( (int) $row['id'], $hidden, true );
				}
			)
		);

		return array_merge( XFacets_Facet_Order_Resolver::reconcile( $shown_rows, $shown, $shown_pins ), $hidden );
	}

	/** @return array|WP_Error */
	private function write( array $rows, array $context, array $target, int $version ) {
		$before = $this->store->get( $context['category_id'], $context['form_id'] );
		$stored = $this->store->put( $context['category_id'], $context['form_id'], $target, $version, (int) ( $this->clock )() );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		if ( $stored !== $before ) {
			/**
			 * Fires after the stored facet order of one category scope has changed.
			 *
			 * Runs in wp-admin after apply, reorder, pin, move, unpin or restore, only when the stored entry
			 * actually changed, so page caches of that category can be purged.
			 *
			 * @since Unknown
			 * @xfacets-stability advanced
			 * @xfacets-backend none
			 * @xfacets-surface admin
			 * @xfacets-source-since 0.1.9 aa5d2bb2
			 *
			 * @param int    $category_id `product_cat` term ID.
			 * @param int    $form_id     Filter form ID.
			 * @param string $lang        Catalogue-language key of the scope.
			 */
			do_action( 'xfacets_facet_order_changed', $context['category_id'], $context['form_id'], $context['lang'] );
		}

		return $this->state( $rows, $context );
	}

	/**
	 * Pins of facets that are still rendered, keyed by facet ID.
	 *
	 * @param array<int, int> $pins
	 * @param int[]           $ids
	 * @return array<int, int>
	 */
	private static function live_pins( array $pins, array $ids ): array {
		$live = array();
		foreach ( $pins as $id => $position ) {
			if ( in_array( (int) $id, $ids, true ) ) {
				$live[ (int) $id ] = min( (int) $position, count( $ids ) );
			}
		}
		ksort( $live );

		return $live;
	}
}
