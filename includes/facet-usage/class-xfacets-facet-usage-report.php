<?php
/**
 * Merchant facet-usage report for one category context.
 *
 * @package XFacets/FacetUsage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns one context's local aggregates (`XFacets_Facet_Usage_Store::facets()`) into the merchant view: state, rates,
 * current and suggested positions, and the CSV of exactly those aggregates.
 *
 * Pure: no WordPress reads, no storage, no order is applied. Unknown data is never presented as a
 * measured zero, a used > eligible row keeps its raw counts without a rate, and a suggestion is
 * produced only for a consistent, fresh report with enough eligible sessions.
 */
final class XFacets_Facet_Usage_Report {

	const RANGES     = array( 7, 30, 90 );
	const PAGE_SIZES = array( 10, 25, 50 );

	/** Report states that show measured rows and may be exported. */
	const EXPORTABLE_STATES = array( 'ok', 'insufficient', 'stale', 'inconsistent' );

	const CSV_COLUMNS = array(
		'language',
		'form_id',
		'form',
		'category_id',
		'category',
		'range_days',
		'window_start',
		'window_end',
		'data_through',
		'missing_days',
		'stale',
		'report_status',
		'form_revisions',
		'context_eligible_sessions',
		'facet_id',
		'facet',
		'used_sessions',
		'eligible_sessions',
		'usage_rate_percent',
		'row_status',
		'current_position',
		'suggested_position',
	);

	/**
	 * @param array<int, array<string, mixed>> $rows     Current form facet rows (id, type,
	 *                                                   display_type, source, source_value,
	 *                                                   show_when, order, title).
	 * @param array<string, mixed>             $response `XFacets_Facet_Usage_Store::facets()`.
	 * @param array<int|string, int|string>    $pins     Explicit pins of the scope.
	 * @param int[]|null                       $current  Effective rendered order of the scope;
	 *                                                   configured order when null.
	 * @param int[]                            $hidden   Rendered facets without values in the
	 *                                                   scope: shoppers do not see them, so they
	 *                                                   take no position and the suggestion puts
	 *                                                   them after the shown facets.
	 */
	public static function prepare( array $rows, array $response, array $pins = array(), ?array $current = null, array $hidden = array() ): array {
		$eligible     = (int) $response['eligible_sessions'];
		$inconsistent = 'inconsistent' === $response['status'];
		$stale        = true === $response['stale'];
		$suggest      = ! $inconsistent
			&& ! $stale
			&& true === $response['suggest']
			&& XFacets_Facet_Order_Suggester::MIN_CONTEXT_SESSIONS <= $eligible;

		if ( $inconsistent ) {
			$state = 'inconsistent';
		} elseif ( 0 === $eligible ) {
			$state = 'no_data';
		} elseif ( $stale ) {
			$state = 'stale';
		} elseif ( XFacets_Facet_Order_Suggester::MIN_CONTEXT_SESSIONS > $eligible ) {
			$state = 'insufficient';
		} else {
			$state = 'ok';
		}

		$usage = array();
		foreach ( $response['rows'] as $row ) {
			$usage[ (int) $row['facet_id'] ] = $row;
		}

		$current = $current ?? XFacets_Facet_Order_Suggester::configured_ids( $rows );
		$hidden  = array_values( array_intersect( $current, array_map( 'intval', $hidden ) ) );
		// What Apply would store: the pins where the page shows them now, the shown facets ranked
		// among themselves, and the hidden ones after them.
		$pins       = XFacets_Facet_Order_Manager::settle( $current, $pins, $hidden )['pins'];
		$shown_rows = array_values(
			array_filter(
				$rows,
				static function ( array $row ) use ( $hidden ): bool {
					return ! in_array( (int) $row['id'], $hidden, true );
				}
			)
		);
		$suggested  = $suggest ? array_merge( XFacets_Facet_Order_Suggester::suggest( $shown_rows, $usage, $pins ), $hidden ) : null;
		// Positions are counted over the facets shoppers see.
		$current_at   = array_flip( array_values( array_diff( $current, $hidden ) ) );
		$suggested_at = null === $suggested ? array() : array_flip( array_values( array_diff( $suggested, $hidden ) ) );
		$titles       = array();
		$types        = array();
		foreach ( $rows as $row ) {
			$titles[ (int) $row['id'] ] = (string) ( $row['title'] ?? '' );
			$types[ (int) $row['id'] ]  = (string) $row['type'];
		}

		$report_rows = array();
		foreach ( $usage as $id => $row ) {
			$used       = (int) $row['used_sessions'];
			$visits     = (int) $row['eligible_sessions'];
			$consistent = $used <= $visits;
			if ( ! $consistent ) {
				$row_status = 'inconsistent';
			} elseif ( 0 === $visits ) {
				$row_status = 'not_measured';
			} elseif ( true !== $row['sufficient'] ) {
				$row_status = 'insufficient';
			} else {
				$row_status = 'measured';
			}

			$report_rows[] = array(
				'facet_id'           => $id,
				'title'              => $titles[ $id ] ?? '',
				'used_sessions'      => $used,
				'eligible_sessions'  => $visits,
				// Never a rate for used > eligible or for a facet without eligible sessions.
				'rate_bp'            => $consistent && 0 < $visits ? intdiv( $used * 10000, $visits ) : null,
				'status'             => $row_status,
				'partial'            => $consistent && 0 < $visits && $visits < $eligible,
				'hidden'             => in_array( $id, $hidden, true ),
				'current_position'   => isset( $current_at[ $id ] ) ? $current_at[ $id ] + 1 : null,
				'suggested_position' => isset( $suggested_at[ $id ] ) ? $suggested_at[ $id ] + 1 : null,
			);
		}
		usort(
			$report_rows,
			static function ( array $left, array $right ): int {
				return self::compare_rows( $left, $right );
			}
		);

		$facets = array();
		foreach ( $current as $id ) {
			$facets[] = array(
				'facet_id' => $id,
				'title'    => $titles[ $id ] ?? '',
				'fixed'    => 'search' === ( $types[ $id ] ?? '' ),
			);
		}

		return array(
			'state'             => $state,
			'range'             => (int) $response['range'],
			'window'            => $response['window'],
			'through'           => $response['through'],
			'missing_days'      => (int) $response['missing_days'],
			'stale'             => $stale,
			'status'            => $response['status'],
			'revisions'         => (int) $response['revisions'],
			'revision'          => XFacets_Facet_Usage_Revision::revision( $rows ),
			'eligible_sessions' => $eligible,
			'suggest'           => $suggest,
			'min_sessions'      => XFacets_Facet_Order_Suggester::MIN_CONTEXT_SESSIONS,
			'rows'              => $report_rows,
			'facets'            => $facets,
			'current_order'     => $current,
			'suggested_order'   => $suggested,
			'hidden'            => $hidden,
		);
	}

	/**
	 * CSV of the prepared aggregates, one line per facet row, with the context repeated so each
	 * line stands alone. Text cells are neutralized against spreadsheet formula injection.
	 *
	 * @param array<string, mixed> $report  Output of prepare().
	 * @param array<string, mixed> $context lang, form_id, form, category_id, category.
	 */
	public static function csv( array $report, array $context ): string {
		$handle = new SplTempFileObject();
		$handle->fputcsv( self::CSV_COLUMNS, ',', '"', '' );
		foreach ( $report['rows'] as $row ) {
			$handle->fputcsv(
				array(
					self::cell( $context['lang'] ),
					(int) $context['form_id'],
					self::cell( $context['form'] ),
					(int) $context['category_id'],
					self::cell( $context['category'] ),
					$report['range'],
					$report['window']['start'],
					$report['window']['end'],
					(string) $report['through'],
					$report['missing_days'],
					$report['stale'] ? 'yes' : 'no',
					$report['status'],
					$report['revisions'],
					$report['eligible_sessions'],
					$row['facet_id'],
					self::cell( $row['title'] ),
					$row['used_sessions'],
					$row['eligible_sessions'],
					null === $row['rate_bp'] ? '' : sprintf( '%d.%02d', intdiv( $row['rate_bp'], 100 ), $row['rate_bp'] % 100 ),
					$row['status'],
					(string) $row['current_position'],
					(string) $row['suggested_position'],
				),
				',',
				'"',
				''
			);
		}
		$handle->rewind();
		$csv = '';
		while ( ! $handle->eof() ) {
			$csv .= (string) $handle->fgets();
		}

		return $csv;
	}

	/** Inconsistent rows first, then measured rates descending, then unmeasured; ties by position. */
	private static function compare_rows( array $left, array $right ): int {
		$group = static function ( array $row ): int {
			if ( 'inconsistent' === $row['status'] ) {
				return 0;
			}

			return null === $row['rate_bp'] ? 2 : 1;
		};

		return ( $group( $left ) <=> $group( $right ) )
			?: ( (int) $right['rate_bp'] <=> (int) $left['rate_bp'] )
			?: ( ( $left['current_position'] ?? PHP_INT_MAX ) <=> ( $right['current_position'] ?? PHP_INT_MAX ) )
			?: ( $left['facet_id'] <=> $right['facet_id'] );
	}

	private static function cell( $value ): string {
		$value = (string) $value;

		return 1 === preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}
}
