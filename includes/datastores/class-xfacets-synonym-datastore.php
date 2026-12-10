<?php
/**
 * Synonym rule datastore.
 *
 * @package XFacets/Datastores
 */

namespace XFacets\Datastores;

use WP_Error;
use XFacets\Models\XFacets_Synonym_Rule;
use XFacets_Install;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom synonym tables ({prefix}xfacets_synonyms / {prefix}xfacets_synonym_terms) have no WordPress core API.

/**
 * Reads and writes synonym rules to their own tables.
 *
 * A table rather than an option because a curated set can reach thousands of rules, and an
 * option would mean rewriting the whole blob to toggle one rule, plus shipping every rule into
 * the page bootstrap. Elasticsearch itself allows up to 100.000 rules in a set, so the ceiling
 * is the admin screen, not the search engine.
 *
 * Revision bookkeeping stays in an option: it is four scalars read on every page load, and a
 * table for one row would be theatre.
 */
class XFacets_Synonym_Datastore {

	const STATE_OPTION = 'xfacets_es_synonyms_state';

	/**
	 * Point at which the UI warns that a set is getting unwieldy.
	 *
	 * Advisory only. There is deliberately no hard row limit here: Elasticsearch already
	 * enforces one (`synonyms.max_synonym_rules`, 100.000 by default) and rejects an oversized
	 * set with an authoritative message the deployer surfaces as-is. A second, invented ceiling
	 * would either never fire or block a set the cluster would have accepted.
	 */
	const WARN_RULES = 1000;

	const DEFAULT_PER_PAGE = 25;
	const MAX_PER_PAGE     = 200;

	/** @var string */
	private $language;

	/**
	 * Bind every operation to one canonical language.
	 *
	 * @param string|null $language Explicit language, or the validated site default.
	 */
	public function __construct( $language = null ) {
		if ( null === $language && function_exists( 'xfacets_get_default_catalog_language' ) ) {
			$language = xfacets_get_default_catalog_language();
		}
		if ( null === $language ) {
			$language = 'en'; // Standalone test/CLI compatibility before WordPress bootstrap.
		}
		if ( is_wp_error( $language ) ) {
			throw new \InvalidArgumentException( esc_html( $language->get_error_message() ) );
		}
		$language = function_exists( 'xfacets_normalize_catalog_language' )
			? xfacets_normalize_catalog_language( $language )
			: strtolower( trim( (string) $language ) );
		if ( '' === $language ) {
			throw new \InvalidArgumentException( 'A canonical synonym language is required.' );
		}
		if ( function_exists( 'xfacets_is_active_catalog_language' ) && ! xfacets_is_active_catalog_language( $language ) ) {
			throw new \InvalidArgumentException( 'The synonym language is not active.' );
		}
		$this->language = $language;
	}

	/** @return string */
	public function language() {
		return $this->language;
	}

	/**
	 * Name of the synonym set in Elasticsearch.
	 *
	 * Filterable because one cluster shared by several installations would otherwise have every
	 * site overwrite the same set.
	 *
	 * @return string
	 */
	public static function get_set_name() {
		/**
		 * Filters the Elasticsearch synonym set name of the legacy plugin-built mapping.
		 *
		 * The result is cast to a string. Managed indexes receive synonym rules through the gateway;
		 * this name is never sent to it.
		 *
		 * @since Unknown
		 * @xfacets-stability legacy
		 * @xfacets-backend managed
		 * @xfacets-surface sync
		 * @xfacets-source-since 0.1.0 233e3cff
		 * @xfacets-inactive Only the legacy mapping file calls get_set_name(), and that file is required only by XFacets_Product_Indexable::generate_mapping(), which has no production caller.
		 *
		 * @param string $name Synonym set name. Default `xfacets-global`.
		 * @return string Synonym set name.
		 */
		return (string) apply_filters( 'xfacets_synonyms_set_name', 'xfacets-global' );
	}

	/** @return string */
	private function rules_table() {
		return XFacets_Install::get_synonyms_table_name();
	}

	/** @return string */
	private function terms_table() {
		return XFacets_Install::get_synonym_terms_table_name();
	}

	/* --------------------------------------------------------------------- reads */

	/**
	 * One page of rules, plus the counts the UI needs to render without a second request.
	 *
	 * @param array $args search, type, status, page, per_page.
	 * @return array
	 */
	public function get_page( array $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'search'   => '',
				'type'     => '',
				'status'   => '',
				'page'     => 1,
				'per_page' => self::DEFAULT_PER_PAGE,
			)
		);

		$per_page = min( self::MAX_PER_PAGE, max( 1, (int) $args['per_page'] ) );
		$page     = max( 1, (int) $args['page'] );

		list( $where, $params ) = $this->build_where( $args );

		$rules = $this->rules_table();

		$count_sql = "SELECT COUNT(*) FROM {$rules} r {$where}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is internal and $where comes from build_where() with bound $params.
		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );

		$offset   = ( $page - 1 ) * $per_page;
		$list_sql = "SELECT r.* FROM {$rules} r {$where} ORDER BY r.updated_at DESC, r.id DESC LIMIT %d OFFSET %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is internal and $where comes from build_where() with bound $params.
		$rows = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, $offset ) ) ), ARRAY_A );

		return array(
			'rules'    => array_map( array( $this, 'hydrate' ), $rows ?: array() ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) max( 1, ceil( $total / $per_page ) ),
			'counts'   => $this->get_counts(),
		);
	}

	/**
	 * Totals for the filter bar.
	 *
	 * @return array
	 */
	public function get_counts() {
		global $wpdb;

		$rules = $this->rules_table();

		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal.
			$wpdb->prepare( "SELECT status, enabled, COUNT(*) AS total FROM {$rules} WHERE language = %s GROUP BY status, enabled", $this->language ),
			ARRAY_A
		);

		$counts = array(
			'all'      => 0,
			'active'   => 0,
			'pending'  => 0,
			'rejected' => 0,
			'disabled' => 0,
		);

		foreach ( $rows ?: array() as $row ) {
			$total          = (int) $row['total'];
			$counts['all'] += $total;
			$status         = (string) $row['status'];

			if ( empty( $row['enabled'] ) ) {
				$counts['disabled'] += $total;

				continue;
			}

			if ( isset( $counts[ $status ] ) ) {
				$counts[ $status ] += $total;
			}
		}

		return $counts;
	}

	/**
	 * Every rule, ordered deterministically. Used by CSV export.
	 *
	 * @return array
	 */
	public function get_all() {
		global $wpdb;

		$rules = $this->rules_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$rules} WHERE language = %s ORDER BY id ASC", $this->language ), ARRAY_A );

		return array_map( array( $this, 'hydrate' ), $rows ?: array() );
	}

	/**
	 * Rules that belong in Elasticsearch: approved and switched on.
	 *
	 * The deploy path reads the whole active set by design — the Synonyms API takes one document
	 * — so this is the one place a full read is unavoidable.
	 *
	 * @return array
	 */
	public function get_active() {
		global $wpdb;

		$rules  = $this->rules_table();
		$active = XFacets_Synonym_Rule::STATUS_ACTIVE;

		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal.
			$wpdb->prepare( "SELECT * FROM {$rules} WHERE language = %s AND status = %s AND enabled = 1 ORDER BY id ASC", $this->language, $active ),
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), $rows ?: array() );
	}

	/**
	 * A single rule.
	 *
	 * @param int $id Rule id.
	 * @return array|null
	 */
	public function get( $id ) {
		global $wpdb;

		$rules = $this->rules_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$rules} WHERE id = %d AND language = %s", (int) $id, $this->language ), ARRAY_A );

		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Rules that share a left-hand term with another active rule.
	 *
	 * Elasticsearch merges overlapping rules, which produces expansions nobody asked for. This
	 * is a `GROUP BY` on the term index rather than a scan of every rule in PHP, which is the
	 * whole reason the child table exists.
	 *
	 * @param array $limit_to_ids Optional: only report overlaps involving these rules.
	 * @return array Map of rule id => list of conflicting rule ids.
	 */
	public function find_overlaps( array $limit_to_ids = array() ) {
		global $wpdb;

		$rules  = $this->rules_table();
		$terms  = $this->terms_table();
		$active = XFacets_Synonym_Rule::STATUS_ACTIVE;

		$params = array( $active, $this->language );
		$filter = '';

		if ( ! empty( $limit_to_ids ) ) {
			$ids          = array_map( 'intval', $limit_to_ids );
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$filter       = " AND t.term IN ( SELECT t2.term FROM {$terms} t2 WHERE t2.rule_id IN ({$placeholders}) AND t2.side = 'source' )";
			$params       = array_merge( $params, $ids );
		}

		$sql      = "SELECT t.term, t.rule_id
			FROM {$terms} t
			INNER JOIN {$rules} r ON r.id = t.rule_id
			WHERE t.side = 'source' AND r.status = %s AND r.language = %s AND r.enabled = 1 {$filter}
			AND t.term IN (
				SELECT t3.term FROM {$terms} t3
				INNER JOIN {$rules} r3 ON r3.id = t3.rule_id
				WHERE t3.side = 'source' AND r3.status = %s AND r3.language = %s AND r3.enabled = 1
				GROUP BY t3.term HAVING COUNT( DISTINCT t3.rule_id ) > 1
			)";
		$params[] = $active;
		$params[] = $this->language;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table names are internal and $filter uses %d placeholders bound via $params.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

		$by_term = array();
		foreach ( $rows ?: array() as $row ) {
			$by_term[ $row['term'] ][] = (int) $row['rule_id'];
		}

		$overlaps = array();
		foreach ( $by_term as $ids ) {
			foreach ( $ids as $id ) {
				$others = array_values( array_diff( $ids, array( $id ) ) );
				if ( empty( $others ) ) {
					continue;
				}

				$overlaps[ $id ] = array_values( array_unique( array_merge( $overlaps[ $id ] ?? array(), $others ) ) );
			}
		}

		return $overlaps;
	}

	/* -------------------------------------------------------------------- writes */

	/**
	 * Insert a rule.
	 *
	 * @param array $raw Submitted rule.
	 * @return array|WP_Error Stored rule.
	 */
	public function insert( $raw ) {
		$state = $this->current_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		global $wpdb;

		$raw['language'] = $this->language;
		$rule            = XFacets_Synonym_Rule::canonicalize( $raw );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}

		$merge_key = XFacets_Synonym_Rule::merge_key( $rule['type'], $rule['terms'] );
		if ( null !== $this->find_by_merge_key( $merge_key ) ) {
			return new WP_Error( 'duplicate_synonym', __( 'This rule already exists.', 'xfacets' ) );
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		$inserted = $wpdb->insert(
			$this->rules_table(),
			array(
				'language'     => $this->language,
				'type'         => $rule['type'],
				'terms'        => implode( ', ', $rule['terms'] ),
				'target'       => implode( ', ', $rule['target'] ),
				'merge_key'    => $merge_key,
				'enabled'      => $rule['enabled'] ? 1 : 0,
				'status'       => $rule['status'],
				'origin'       => $rule['origin'],
				'cloud_id'     => $rule['cloud_id'],
				'suggested_at' => $rule['suggested_at'] ?: null,
				'decided_at'   => $rule['decided_at'] ?: null,
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);

		if ( ! $inserted ) {
			return new WP_Error( 'synonym_insert_failed', __( 'The rule could not be saved.', 'xfacets' ) );
		}

		$id = (int) $wpdb->insert_id;
		$this->replace_terms( $id, $rule );
		$state = $this->touch_revision();

		return is_wp_error( $state ) ? $state : $this->get( $id );
	}

	/**
	 * Update an existing rule.
	 *
	 * @param int   $id  Rule id.
	 * @param array $raw Submitted rule.
	 * @return array|WP_Error Stored rule.
	 */
	public function update( $id, $raw ) {
		$state = $this->current_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		global $wpdb;

		$id      = (int) $id;
		$current = $this->get( $id );
		if ( null === $current ) {
			return new WP_Error( 'unknown_synonym', __( 'That rule no longer exists.', 'xfacets' ) );
		}

		$raw['language'] = $this->language;
		$rule            = XFacets_Synonym_Rule::canonicalize( $raw );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}

		$merge_key = XFacets_Synonym_Rule::merge_key( $rule['type'], $rule['terms'] );
		$clash     = $this->find_by_merge_key( $merge_key );
		if ( null !== $clash && (int) $clash['id'] !== $id ) {
			return new WP_Error( 'duplicate_synonym', __( 'Another rule already uses these terms.', 'xfacets' ) );
		}

		// Editing a cloud suggestion locally severs the link on purpose: otherwise the next sync
		// would overwrite what the admin just changed.
		$origin = ( XFacets_Synonym_Rule::ORIGIN_CLOUD === $current['origin'] && $this->content_changed( $current, $rule ) )
			? XFacets_Synonym_Rule::ORIGIN_LOCAL
			: $current['origin'];

		$updated = $wpdb->update(
			$this->rules_table(),
			array(
				'type'       => $rule['type'],
				'terms'      => implode( ', ', $rule['terms'] ),
				'target'     => implode( ', ', $rule['target'] ),
				'merge_key'  => $merge_key,
				'enabled'    => $rule['enabled'] ? 1 : 0,
				'status'     => $rule['status'],
				'origin'     => $origin,
				'decided_at' => $rule['decided_at'] ?: $current['decided_at'] ?: null,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'id'       => $id,
				'language' => $this->language,
			)
		);

		if ( false === $updated ) {
			return new WP_Error( 'synonym_update_failed', __( 'The rule could not be saved.', 'xfacets' ) );
		}

		$this->replace_terms( $id, $rule );
		$state = $this->touch_revision();

		return is_wp_error( $state ) ? $state : $this->get( $id );
	}

	/**
	 * Delete rules.
	 *
	 * @param array $ids Rule ids.
	 * @return int|WP_Error Number of rules removed.
	 */
	public function delete( array $ids ) {
		$state = $this->current_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rules        = $this->rules_table();
		$terms        = $this->terms_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Internal table name; dynamic %d placeholders match $ids.
		$scoped = $wpdb->prepare( "SELECT id FROM {$rules} WHERE language = %s AND id IN ({$placeholders})", array_merge( array( $this->language ), $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table name and pre-prepared $scoped subquery.
		$wpdb->query( "DELETE FROM {$terms} WHERE rule_id IN ({$scoped})" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Internal table name; dynamic %d placeholders match $ids.
		$removed = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$rules} WHERE language = %s AND id IN ({$placeholders})", array_merge( array( $this->language ), $ids ) ) );

		$state = $this->touch_revision();

		return is_wp_error( $state ) ? $state : $removed;
	}

	/**
	 * Bulk enable/disable.
	 *
	 * @param array $ids     Rule ids.
	 * @param bool  $enabled Target state.
	 * @return int|WP_Error Number of rules changed.
	 */
	public function set_enabled( array $ids, $enabled ) {
		$state = $this->current_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rules        = $this->rules_table();
		$params       = array_merge( array( $enabled ? 1 : 0, gmdate( 'Y-m-d H:i:s' ), $this->language ), $ids );

		$changed = (int) $wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table name is internal; dynamic %d placeholders match $params.
			$wpdb->prepare( "UPDATE {$rules} SET enabled = %d, updated_at = %s WHERE language = %s AND id IN ({$placeholders})", $params )
		);

		$state = $this->touch_revision();

		return is_wp_error( $state ) ? $state : $changed;
	}

	/**
	 * Replace the entire rule set. Used by a CSV import in `replace` mode.
	 *
	 * @param array $rules Canonical rules.
	 * @return int|WP_Error Number of rules written.
	 */
	public function replace_all( array $rules ) {
		$state = $this->current_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		global $wpdb;

		$rules_table = $this->rules_table();
		$terms       = $this->terms_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table names.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$terms} WHERE rule_id IN (SELECT id FROM {$rules_table} WHERE language = %s)", $this->language ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table name.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$rules_table} WHERE language = %s", $this->language ) );

		return $this->insert_many( $rules );
	}

	/**
	 * Insert rules, skipping those that already exist. Used by a CSV import in `merge` mode.
	 *
	 * @param array $rules Canonical rules.
	 * @return int|WP_Error Number of rules written.
	 */
	public function insert_many( array $rules ) {
		$state = $this->current_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		$written = 0;

		foreach ( $rules as $rule ) {
			$result = $this->insert( $rule );
			if ( is_wp_error( $result ) ) {
				// Duplicates are the expected failure here and are reported by the importer's
				// own summary, so they must not abort the whole file.
				if ( 'duplicate_synonym' === $result->get_error_code() ) {
					continue;
				}

				return $result;
			}

			++$written;
		}

		return $written;
	}

	/**
	 * Look up a rule by its identity hash.
	 *
	 * @param string $merge_key sha256 digest.
	 * @return array|null
	 */
	public function find_by_merge_key( $merge_key ) {
		global $wpdb;

		$rules = $this->rules_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$rules} WHERE language = %s AND merge_key = %s", $this->language, $merge_key ), ARRAY_A );

		return $row ? $this->hydrate( $row ) : null;
	}

	/** @return int */
	public function count() {
		global $wpdb;

		$rules = $this->rules_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$rules} WHERE language = %s", $this->language ) );
	}

	/** @return string[] Canonical languages that currently own at least one rule. */
	public static function get_languages() {
		global $wpdb;

		$rules = XFacets_Install::get_synonyms_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		$languages = $wpdb->get_col( "SELECT DISTINCT language FROM {$rules} ORDER BY language ASC" );

		return array_values( array_filter( array_map( 'strval', $languages ?: array() ) ) );
	}

	/* --------------------------------------------------------------------- state */

	/**
	 * Revision bookkeeping.
	 *
	 * @return array|WP_Error
	 */
	public function get_state() {
		$stored = $this->current_state();
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$state = $stored['languages'][ $this->language ] ?? array();

		return array(
			'revision'          => max( 0, (int) ( $state['revision'] ?? 0 ) ),
			'deployed_revision' => max( 0, (int) ( $state['deployed_revision'] ?? 0 ) ),
			'deployed_at'       => (string) ( $state['deployed_at'] ?? '' ),
			'deploy_error'      => (string) ( $state['deploy_error'] ?? '' ),
			'payload_hash'      => (string) ( $state['payload_hash'] ?? '' ),
		);
	}

	/**
	 * Bump the revision, but only when the deployable payload actually changed.
	 *
	 * Editing a rejected or disabled rule changes nothing Elasticsearch would see, so it must
	 * not flip the screen into "pending deploy" and send someone redeploying for nothing.
	 *
	 * @return array|WP_Error Updated state.
	 */
	public function touch_revision() {
		$state = $this->get_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$hash = $this->get_payload_hash();

		if ( $hash === $state['payload_hash'] ) {
			return $state;
		}

		$state['revision']     = $state['revision'] + 1;
		$state['payload_hash'] = $hash;

		$saved = $this->save_state( $state );

		return is_wp_error( $saved ) ? $saved : $state;
	}

	/**
	 * Fingerprint of what Elasticsearch would receive.
	 *
	 * Reads one indexed column for active rules rather than hydrating them, and sorts so that
	 * row order cannot masquerade as a change.
	 *
	 * @return string
	 */
	public function get_payload_hash() {
		global $wpdb;

		$rules  = $this->rules_table();
		$active = XFacets_Synonym_Rule::STATUS_ACTIVE;

		$keys = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal.
			$wpdb->prepare( "SELECT merge_key FROM {$rules} WHERE language = %s AND status = %s AND enabled = 1", $this->language, $active )
		);

		$keys = $keys ?: array();
		sort( $keys );

		// The target side is not in `merge_key`, so it has to be folded in separately or
		// changing an expansion would deploy nothing.
		$targets = $this->get_target_fingerprint();

		return hash( 'sha256', implode( ',', $keys ) . '|' . $targets );
	}

	/**
	 * Fingerprint of the right-hand sides of active directional rules.
	 *
	 * @return string
	 */
	private function get_target_fingerprint() {
		global $wpdb;

		$rules       = $this->rules_table();
		$active      = XFacets_Synonym_Rule::STATUS_ACTIVE;
		$directional = XFacets_Synonym_Rule::TYPE_DIRECTIONAL;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal.
				"SELECT merge_key, target FROM {$rules} WHERE language = %s AND status = %s AND enabled = 1 AND type = %s",
				$this->language,
				$active,
				$directional
			),
			ARRAY_A
		);

		$pairs = array();
		foreach ( $rows ?: array() as $row ) {
			$target = XFacets_Synonym_Rule::normalize_terms( $row['target'] );
			$target = is_wp_error( $target ) ? array() : $target;
			sort( $target );

			$pairs[] = $row['merge_key'] . '>' . implode( ',', $target );
		}

		sort( $pairs );

		return implode( ';', $pairs );
	}

	/**
	 * Record a successful deploy.
	 *
	 * @param int $revision Revision whose payload reached Elasticsearch.
	 * @return array|WP_Error Updated state.
	 */
	public function mark_deployed( $revision ) {
		$state = $this->get_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		// Taking the revision that was actually pushed, capped at the current one, keeps a save
		// that landed mid-flight from being marked as deployed.
		$state['deployed_revision'] = min( (int) $revision, $state['revision'] );
		$state['deployed_at']       = gmdate( 'c' );
		$state['deploy_error']      = '';

		$saved = $this->save_state( $state );

		return is_wp_error( $saved ) ? $saved : $state;
	}

	/**
	 * Record a failed deploy without touching `deployed_revision`.
	 *
	 * @param string $message Error surfaced to the admin.
	 * @return array|WP_Error Updated state.
	 */
	public function mark_deploy_failed( $message ) {
		$state = $this->get_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		$state['deploy_error'] = (string) $message;

		$saved = $this->save_state( $state );

		return is_wp_error( $saved ) ? $saved : $state;
	}

	/**
	 * Deploy state derived from the two revisions.
	 *
	 * @param array|null $state Optional pre-loaded state.
	 * @return array
	 */
	public function get_deploy_state( $state = null ) {
		$state = null === $state ? $this->get_state() : $state;
		if ( is_wp_error( $state ) ) {
			return array(
				'state'             => 'error',
				'revision'          => null,
				'deployed_revision' => null,
				'deployed_at'       => '',
				'error'             => $state->get_error_message(),
			);
		}
		$pending = $state['revision'] > $state['deployed_revision'];

		return array(
			'state'             => '' !== $state['deploy_error'] ? 'error' : ( $pending ? 'pending' : 'live' ),
			'revision'          => $state['revision'],
			'deployed_revision' => $state['deployed_revision'],
			'deployed_at'       => $state['deployed_at'],
			'error'             => $state['deploy_error'],
		);
	}

	/**
	 * Build the Elasticsearch Synonyms API body from the active rules.
	 *
	 * @return array
	 */
	public function to_synonyms_set() {
		$entries = array();

		foreach ( $this->get_active() as $rule ) {
			$entries[] = array(
				'id'       => 'xf-' . $rule['id'],
				'synonyms' => XFacets_Synonym_Rule::to_solr( $rule ),
			);
		}

		return array( 'synonyms_set' => $entries );
	}

	/* ------------------------------------------------------------------- internal */

	/**
	 * Turn a database row into the shape the rest of the plugin uses.
	 *
	 * @param array $row Database row.
	 * @return array
	 */
	private function hydrate( array $row ) {
		$terms  = XFacets_Synonym_Rule::normalize_terms( $row['terms'] ?? '' );
		$target = XFacets_Synonym_Rule::normalize_terms( $row['target'] ?? '' );

		return array(
			'id'           => (int) $row['id'],
			'language'     => (string) ( $row['language'] ?? $this->language ),
			'type'         => (string) $row['type'],
			'terms'        => is_wp_error( $terms ) ? array() : $terms,
			'target'       => is_wp_error( $target ) ? array() : $target,
			'enabled'      => (bool) (int) $row['enabled'],
			'status'       => (string) $row['status'],
			'origin'       => (string) $row['origin'],
			'cloud_id'     => (string) $row['cloud_id'],
			'suggested_at' => (string) ( $row['suggested_at'] ?? '' ),
			'decided_at'   => (string) ( $row['decided_at'] ?? '' ),
			'updated_at'   => (string) ( $row['updated_at'] ?? '' ),
		);
	}

	/**
	 * Rewrite a rule's rows in the term index.
	 *
	 * @param int   $id   Rule id.
	 * @param array $rule Canonical rule.
	 * @return void
	 */
	private function replace_terms( $id, array $rule ) {
		global $wpdb;

		$terms = $this->terms_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$terms} WHERE rule_id = %d", $id ) );

		foreach ( array(
			'source' => $rule['terms'],
			'target' => $rule['target'],
		) as $side => $list ) {
			foreach ( $list as $term ) {
				$wpdb->insert(
					$terms,
					array(
						'rule_id' => $id,
						'side'    => $side,
						'term'    => $term,
					)
				);
			}
		}
	}

	/**
	 * Whether an update changes anything a cloud suggestion would care about.
	 *
	 * @param array $current Stored rule.
	 * @param array $next    Incoming rule.
	 * @return bool
	 */
	private function content_changed( array $current, array $next ) {
		return $current['type'] !== $next['type']
			|| $current['terms'] !== $next['terms']
			|| $current['target'] !== $next['target'];
	}

	/**
	 * Build the WHERE clause shared by the list and count queries.
	 *
	 * @param array $args Query arguments.
	 * @return array [ where SQL, params ]
	 */
	private function build_where( array $args ) {
		$clauses = array( 'r.language = %s' );
		$params  = array( $this->language );

		if ( '' !== trim( (string) $args['type'] ) ) {
			$clauses[] = 'r.type = %s';
			$params[]  = trim( (string) $args['type'] );
		}

		$status = trim( (string) $args['status'] );
		if ( 'disabled' === $status ) {
			$clauses[] = 'r.enabled = 0';
		} elseif ( '' !== $status ) {
			$clauses[] = 'r.status = %s AND r.enabled = 1';
			$params[]  = $status;
		}

		$search = XFacets_Synonym_Rule::normalize_term( (string) $args['search'] );
		if ( '' !== $search ) {
			global $wpdb;

			// Matching through the term index rather than `LIKE` on the joined string: the term
			// column is indexed, and a prefix match on a real term beats a substring match that
			// would also hit the middle of unrelated words.
			$terms     = $this->terms_table();
			$clauses[] = "r.id IN ( SELECT ts.rule_id FROM {$terms} ts WHERE ts.term LIKE %s )";
			$params[]  = $wpdb->esc_like( $search ) . '%';
		}

		return array(
			'WHERE ' . implode( ' AND ', $clauses ),
			$params,
		);
	}

	/** Read the current language envelope; conversion belongs only to the install runner.
	 *
	 * @return array|WP_Error
	 */
	private function current_state() {
		$stored = get_option( self::STATE_OPTION, array() );
		if ( array() === $stored ) {
			return array(
				'schema_version' => 2,
				'languages'      => array(),
			);
		}
		if ( ! is_array( $stored ) || 2 !== ( $stored['schema_version'] ?? null ) || ! is_array( $stored['languages'] ?? null )
			|| ( array_key_exists( $this->language, $stored['languages'] ) && ! is_array( $stored['languages'][ $this->language ] ) )
		) {
			return new WP_Error( 'xfacets_synonyms_invalid_state', __( 'The synonym deployment state is invalid. Complete the database upgrade before changing or publishing synonyms.', 'xfacets' ) );
		}

		$row = $stored['languages'][ $this->language ] ?? array();
		if ( array() !== $row ) {
			$valid = is_int( $row['revision'] ?? null ) && 0 <= $row['revision']
				&& is_int( $row['deployed_revision'] ?? null ) && 0 <= $row['deployed_revision'] && $row['deployed_revision'] <= $row['revision'];
			foreach ( array( 'deployed_at', 'deploy_error', 'payload_hash' ) as $key ) {
				$valid = $valid && ( ! array_key_exists( $key, $row ) || is_string( $row[ $key ] ) );
			}
			if ( ! $valid ) {
				return new WP_Error( 'xfacets_synonyms_invalid_state', __( 'The synonym deployment state is invalid. Complete the database upgrade before changing or publishing synonyms.', 'xfacets' ) );
			}
		}

		return $stored;
	}

	/** Persist only this language while preserving every sibling language state. */
	private function save_state( array $state ) {
		$stored = $this->current_state();
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$stored['schema_version']               = 2;
		$stored['languages'][ $this->language ] = $state;
		ksort( $stored['languages'], SORT_STRING );
		update_option( self::STATE_OPTION, $stored, false );

		if ( $stored !== get_option( self::STATE_OPTION, array() ) ) {
			return new WP_Error( 'xfacets_synonyms_state_save_failed', __( 'The synonym deployment state could not be saved.', 'xfacets' ) );
		}

		return true;
	}
}
