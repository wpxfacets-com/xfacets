<?php
/**
 * CSV import/export for language-scoped synonym sets.
 *
 * @package XFacets/Search
 */

use XFacets\Datastores\XFacets_Synonym_Datastore;
use XFacets\Models\XFacets_Synonym_Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Round-trippable CSV: whatever `export()` produces, `import()` accepts unchanged.
 *
 * Parsing goes through `fgetcsv()` rather than `explode( ',' )` because a rule's terms are
 * themselves a comma-separated list living inside one quoted cell — splitting by hand would
 * shred every multi-term rule in the file.
 */
class XFacets_Synonym_CSV {

	/** Column order. Provenance columns are intentionally absent until cloud sync ships. */
	const COLUMNS = array( 'language', 'type', 'terms', 'target', 'enabled' );

	/** Refuse anything larger; past this an import belongs in a batched job. */
	const MAX_BYTES = 5242880;

	/** @var XFacets_Synonym_Datastore */
	private $store;

	/** @var callable|null */
	private $store_factory;

	/** @param XFacets_Synonym_Datastore|null $store Injectable datastore. */
	public function __construct( $store = null, $store_factory = null ) {
		$this->store         = $store ?: new XFacets_Synonym_Datastore();
		$this->store_factory = is_callable( $store_factory ) ? $store_factory : null;
	}

	/**
	 * Render every rule as CSV text.
	 *
	 * This is the one place besides deploy that reads the whole set, which is unavoidable for a
	 * file the admin expects to be complete.
	 *
	 * @return string
	 */
	public function export() {
		$handle = new SplTempFileObject();
		$handle->fputcsv( self::COLUMNS, ',', '"', '\\' );

		$languages = method_exists( $this->store, 'get_languages' )
			? $this->store->get_languages()
			: array();
		if ( empty( $languages ) && method_exists( $this->store, 'language' ) ) {
			$languages = array( $this->store->language() );
		}
		foreach ( $languages as $language ) {
			$store = $this->store_for_language( $language );
			foreach ( $store->get_all() as $rule ) {
				$handle->fputcsv(
					array(
						$rule['language'],
						$rule['type'],
						implode( ', ', $rule['terms'] ),
						implode( ', ', $rule['target'] ),
						empty( $rule['enabled'] ) ? '0' : '1',
					),
					',',
					'"',
					'\\'
				);
			}
		}

		$handle->rewind();
		$csv = '';
		while ( ! $handle->eof() ) {
			$csv .= (string) $handle->fgets();
		}

		return $csv;
	}

	/**
	 * Parse, validate and apply a CSV payload.
	 *
	 * Every row is validated before any of them are written, so a file with a bad row in the
	 * middle cannot leave the set half-imported.
	 *
	 * @param string $csv  Raw file contents.
	 * @param string $mode `merge` keeps existing rules, `replace` discards them first.
	 * @return array|WP_Error Import summary.
	 */
	public function import( $csv, $mode = 'merge' ) {
		if ( ! is_string( $csv ) || '' === trim( $csv ) ) {
			return new WP_Error( 'empty_csv', __( 'The file is empty.', 'xfacets' ) );
		}

		if ( strlen( $csv ) > self::MAX_BYTES ) {
			return new WP_Error(
				'csv_too_large',
				sprintf(
					/* translators: %s: maximum file size. */
					__( 'The file is larger than %s.', 'xfacets' ),
					size_format( self::MAX_BYTES )
				)
			);
		}

		$mode = in_array( $mode, array( 'merge', 'replace' ), true ) ? $mode : 'merge';

		$parsed = $this->parse( $csv );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		return $this->apply( $parsed['rows'], $parsed['rejected'], $mode, $parsed['legacy'] );
	}

	/**
	 * Read the CSV into candidate rules, validating each row on its own.
	 *
	 * @param string $csv Raw file contents.
	 * @return array|WP_Error
	 */
	private function parse( $csv ) {
		// A BOM in the first cell turns the "type" header into something no comparison matches.
		$csv = preg_replace( '/^\xEF\xBB\xBF/', '', $csv );

		$handle = new SplTempFileObject();
		$handle->fwrite( (string) $csv );
		$handle->rewind();

		$header = $handle->fgetcsv( ',', '"', '\\' );
		if ( ! is_array( $header ) || ( 1 === count( $header ) && null === $header[0] ) ) {
			return new WP_Error( 'invalid_csv', __( 'The file could not be read as CSV.', 'xfacets' ) );
		}

		$header = array_map(
			static function ( $column ) {
				return strtolower( trim( (string) $column ) );
			},
			$header
		);

		$missing = array_diff( array( 'type', 'terms' ), $header );
		if ( ! empty( $missing ) ) {
			return new WP_Error(
				'missing_csv_columns',
				sprintf(
					/* translators: %s: comma-separated list of missing column names. */
					__( 'The file is missing these columns: %s.', 'xfacets' ),
					implode( ', ', $missing )
				)
			);
		}

		$legacy           = ! in_array( 'language', $header, true );
		$default_language = method_exists( $this->store, 'language' ) ? $this->store->language() : '';
		$rows             = array();
		$rejected         = array();
		$seen             = array();
		$line             = 1;

		while ( ! $handle->eof() ) {
			$columns = $handle->fgetcsv( ',', '"', '\\' );
			if ( ! is_array( $columns ) ) {
				break;
			}
			++$line;

			// fgetcsv yields array( null ) for a blank line.
			if ( 1 === count( $columns ) && '' === trim( (string) $columns[0] ) ) {
				continue;
			}

			$row = array();
			foreach ( $header as $index => $column ) {
				$row[ $column ] = $columns[ $index ] ?? '';
			}

			$rule = XFacets_Synonym_Rule::canonicalize(
				array(
					'language' => $legacy ? $default_language : trim( (string) ( $row['language'] ?? '' ) ),
					'type'     => trim( (string) ( $row['type'] ?? '' ) ),
					'terms'    => (string) ( $row['terms'] ?? '' ),
					'target'   => (string) ( $row['target'] ?? '' ),
					'enabled'  => $this->parse_bool( $row['enabled'] ?? '1' ),
				)
			);

			if ( is_wp_error( $rule ) ) {
				$rejected[] = array(
					'line'   => $line,
					'reason' => $rule->get_error_message(),
				);

				continue;
			}

			// A file listing the same rule twice is a mistake, not an instruction to apply it
			// twice. First occurrence wins so the result cannot depend on row order.
			$key = $rule['language'] . '|' . XFacets_Synonym_Rule::merge_key( $rule['type'], $rule['terms'] );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$rows[] = $rule;
		}

		return array(
			'rows'     => $rows,
			'rejected' => $rejected,
			'legacy'   => $legacy,
		);
	}

	/**
	 * Write the validated rows.
	 *
	 * @param array  $rows     Validated candidate rules.
	 * @param array  $rejected Rows already rejected during parsing.
	 * @param string $mode     `merge` or `replace`.
	 * @return array|WP_Error
	 */
	private function apply( array $rows, array $rejected, $mode, $legacy = false ) {
		$grouped = array();
		foreach ( $rows as $rule ) {
			$grouped[ $rule['language'] ][] = $rule;
		}
		if ( empty( $grouped ) && $legacy && method_exists( $this->store, 'language' ) ) {
			$grouped[ $this->store->language() ] = array();
		}

		// Validate every affected language before the first write, including an empty replacement.
		foreach ( array_keys( $grouped ) as $language ) {
			$state = $this->store_for_language( $language )->get_state();
			if ( is_wp_error( $state ) ) {
				return $state;
			}
		}

		if ( 'replace' === $mode ) {
			$written = 0;
			foreach ( $grouped as $language => $language_rows ) {
				$result = $this->store_for_language( $language )->replace_all( $language_rows );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$written += $result;
			}

			return $this->summary( $written, 0, count( $rows ) - $written, $rejected );
		}

		$added   = 0;
		$updated = 0;
		$skipped = 0;

		foreach ( $rows as $rule ) {
			$store    = $this->store_for_language( $rule['language'] );
			$key      = XFacets_Synonym_Rule::merge_key( $rule['type'], $rule['terms'] );
			$existing = $store->find_by_merge_key( $key );

			if ( null === $existing ) {
				$result = $store->insert( $rule );
				if ( is_wp_error( $result ) ) {
					return $result;
				}

				++$added;

				continue;
			}

			// Identity is the left-hand side, so only these can differ. Provenance stays with
			// the stored rule: an import must not orphan a cloud suggestion.
			$merged = array_merge(
				$existing,
				array(
					'target'  => $rule['target'],
					'enabled' => $rule['enabled'],
				)
			);

			if ( $merged['target'] === $existing['target'] && $merged['enabled'] === $existing['enabled'] ) {
				++$skipped;

				continue;
			}

			$result = $store->update( $existing['id'], $merged );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			++$updated;
		}

		return $this->summary( $added, $updated, $skipped, $rejected );
	}

	/**
	 * Shape the response the import dialog renders.
	 *
	 * @param int   $added    Rules created.
	 * @param int   $updated  Rules changed.
	 * @param int   $skipped  Rules already identical or duplicated in the file.
	 * @param array $rejected Rows that failed validation.
	 * @return array
	 */
	private function summary( $added, $updated, $skipped, array $rejected ) {
		return array(
			'added'    => (int) $added,
			'updated'  => (int) $updated,
			'skipped'  => (int) $skipped,
			'rejected' => $rejected,
			'total'    => $this->store->count(),
		);
	}

	/**
	 * Read a boolean cell.
	 *
	 * Spreadsheets are inconsistent about how they write booleans, and a value nobody
	 * recognises should not silently disable a rule.
	 *
	 * @param mixed $value Cell value.
	 * @return bool
	 */
	private function parse_bool( $value ) {
		$value = strtolower( trim( (string) $value ) );

		if ( in_array( $value, array( '0', 'false', 'no', 'off' ), true ) ) {
			return false;
		}

		return true;
	}

	/** @return object Language-bound datastore. */
	private function store_for_language( $language ) {
		if ( method_exists( $this->store, 'language' ) && $language === $this->store->language() ) {
			return $this->store;
		}
		if ( $this->store_factory ) {
			return call_user_func( $this->store_factory, $language );
		}

		return new XFacets_Synonym_Datastore( $language );
	}
}
