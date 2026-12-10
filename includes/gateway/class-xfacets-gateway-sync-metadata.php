<?php
/**
 * Builds the bounded plugin configuration published with managed sync.
 *
 * @package XFacets/Gateway
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Type;

/** Keeps WordPress configuration reads and MCP metadata policy out of the HTTP client. */
final class XFacets_Gateway_Sync_Metadata {

	const SCHEMA_VERSION = 1;
	const MAX_FACETS     = 128;
	const MAX_LABEL      = 100;
	const MAX_SOURCE_KEY = 128;
	const STATE_OPTION   = 'xfacets_gateway_sync_metadata_state';

	/** @var callable|null */
	private $facet_loader;

	/** @var callable|null */
	private $clock;

	public function __construct( $facet_loader = null, $clock = null ) {
		$this->facet_loader = is_callable( $facet_loader ) ? $facet_loader : null;
		$this->clock        = is_callable( $clock ) ? $clock : null;
	}

	/**
	 * Build the exact version-1 metadata envelope.
	 *
	 * @param object $synonyms          Synonym datastore exposing `get_state()`.
	 * @param int    $synonym_rule_count Number of deployable rules in this exact payload.
	 * @return array|WP_Error
	 */
	public function build( $synonyms, $synonym_rule_count ) {
		$plugin_version = defined( 'XFacets_VERSION' ) ? XFacets_VERSION : '';
		if ( ! $this->valid_identifier( $plugin_version, 32 ) ) {
			return $this->error( 'invalid_plugin_version', 'The plugin version cannot be published safely.' );
		}
		if ( ! is_object( $synonyms ) || ! method_exists( $synonyms, 'get_state' ) || ! method_exists( $synonyms, 'language' )
			|| ! is_int( $synonym_rule_count ) || 0 > $synonym_rule_count || 10000 < $synonym_rule_count
		) {
			return $this->error( 'invalid_synonym_state', 'The synonym revision cannot be published safely.' );
		}

		$language  = $synonyms->language();
		$canonical = function_exists( 'xfacets_normalize_catalog_language' )
			? xfacets_normalize_catalog_language( $language )
			: ( is_string( $language ) && strlen( $language ) <= 20 && 1 === preg_match( '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/', $language ) ? $language : '' );
		if ( ! is_string( $language ) || '' === $canonical || $language !== $canonical
			|| ( function_exists( 'xfacets_is_active_catalog_language' ) && ! xfacets_is_active_catalog_language( $language ) )
		) {
			return $this->error( 'invalid_synonym_language', 'A canonical active synonym language is required.' );
		}

		$state = $synonyms->get_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		if ( ! is_array( $state ) || ! is_int( $state['revision'] ?? null ) || 0 > $state['revision'] ) {
			return $this->error( 'invalid_synonym_state', 'The synonym revision cannot be published safely.' );
		}

		$definitions = $this->facet_definitions();
		if ( is_wp_error( $definitions ) ) {
			return $definitions;
		}

		$encoded = wp_json_encode( $definitions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $encoded ) ) {
			return $this->error( 'invalid_facet_metadata', 'The facet configuration cannot be published safely.' );
		}

		$facet_revision   = hash( 'sha256', $encoded );
		$synonym_revision = (string) $state['revision'];
		$publication      = $this->publication_state( $facet_revision, $synonym_revision, $language );
		if ( is_wp_error( $publication ) ) {
			return $publication;
		}

		return array(
			'metadata_schema_version' => self::SCHEMA_VERSION,
			'plugin_version'          => $plugin_version,
			'facet_revision'          => $facet_revision,
			'facet_published_at'      => $publication['facet_published_at'],
			'facet_definitions'       => $definitions,
			'synonym_revision'        => $synonym_revision,
			'synonym_published_at'    => $publication['synonym_published_at'],
			'synonym_rule_count'      => $synonym_rule_count,
		);
	}

	/** @return array|WP_Error */
	private function facet_definitions() {
		$raw = $this->facet_loader
			? call_user_func( $this->facet_loader )
			: $this->load_wordpress_facets();

		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || self::MAX_FACETS < count( $raw ) ) {
			return $this->error( 'invalid_facet_metadata', 'The facet configuration cannot be published safely.' );
		}

		$definitions = array();
		foreach ( $raw as $definition ) {
			if ( ! is_array( $definition ) || array( 'source_type', 'source_key', 'facet_type', 'label' ) !== array_keys( $definition ) ) {
				return $this->error( 'invalid_facet_metadata', 'The facet configuration cannot be published safely.' );
			}
			if ( ! in_array( $definition['source_type'], $this->allowed_sources(), true )
				|| ! in_array( $definition['facet_type'], array( XFacets_Enum_Facet_Type::REFINEMENT_LIST, XFacets_Enum_Facet_Type::RANGE ), true )
				|| ! $this->valid_source_key( $definition['source_key'] )
				|| ! $this->valid_label( $definition['label'] )
			) {
				return $this->error( 'invalid_facet_metadata', 'The facet configuration cannot be published safely.' );
			}

			$definitions[] = $definition;
		}

		usort(
			$definitions,
			static fn( $left, $right ) => strcmp(
				implode( "\0", array_values( $left ) ),
				implode( "\0", array_values( $right ) )
			)
		);

		return $definitions;
	}

	/** @return list<array{source_type:string,source_key:string,facet_type:string,label:string}> */
	private function load_wordpress_facets(): array {
		$ids = get_posts(
			array(
				'post_status'    => 'publish',
				'post_type'      => 'xfacets_facet',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		$definitions = array();
		foreach ( $ids ?: array() as $id ) {
			$facet = xfacets_factory_create_facet( $id );
			if ( XFacets_Enum_Facet_Source::SEARCH_FIELDS === $facet->get_source()
				|| XFacets_Enum_Facet_Type::SEARCH === $facet->get_type()
			) {
				continue;
			}

			$source_key    = $facet->get_source_value();
			$definitions[] = array(
				'source_type' => $facet->get_source(),
				'source_key'  => is_string( $source_key ) ? $source_key : '',
				'facet_type'  => $facet->get_type(),
				'label'       => $facet->get_title(),
			);
		}

		return $definitions;
	}

	/** @return string[] */
	private function allowed_sources(): array {
		return array(
			XFacets_Enum_Facet_Source::TAXONOMY,
			XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE,
			XFacets_Enum_Facet_Source::META_FIELD,
			XFacets_Enum_Facet_Source::PRODUCT_SPECIFICATION,
			XFacets_Enum_Facet_Source::WOOCOMMERCE,
		);
	}

	private function valid_source_key( $value ): bool {
		return is_string( $value )
			&& self::MAX_SOURCE_KEY >= strlen( $value )
			&& 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $value );
	}

	private function valid_label( $value ): bool {
		return is_string( $value )
			&& '' !== $value
			&& 1 === preg_match( '//u', $value )
			&& 0 !== preg_match( '/\S/u', $value )
			&& 0 === preg_match( '/[\x00-\x1F\x7F]/u', $value )
			&& self::MAX_LABEL >= $this->character_length( $value );
	}

	private function valid_identifier( $value, int $max_bytes ): bool {
		return is_string( $value )
			&& $max_bytes >= strlen( $value )
			&& 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._+-]*$/', $value );
	}

	private function character_length( string $value ): int {
		$result = preg_match_all( '/./us', $value, $matches );
		return false === $result ? PHP_INT_MAX : $result;
	}

	/** @return array|WP_Error */
	private function publication_state( string $facet_revision, string $synonym_revision, string $language ) {
		$stored = get_option( self::STATE_OPTION, array() );
		if ( array() === $stored ) {
			$stored = array(
				'schema_version'     => 2,
				'facet_revision'     => '',
				'facet_published_at' => '',
				'languages'          => array(),
			);
		} elseif ( ! is_array( $stored ) || 2 !== ( $stored['schema_version'] ?? null ) || ! is_array( $stored['languages'] ?? null ) ) {
			// Retired flat state is never assigned to a guessed language or overwritten.
			return $this->error( 'invalid_publication_state', 'The configuration publication state is invalid.' );
		}
		$now = $this->clock ? call_user_func( $this->clock ) : gmdate( 'Y-m-d\TH:i:s\Z' );
		if ( ! is_string( $now ) || ! $this->valid_timestamp( $now ) ) {
			return $this->error( 'invalid_publication_time', 'The configuration publication time is invalid.' );
		}

		$facet_published_at   = $facet_revision === ( $stored['facet_revision'] ?? null )
			&& $this->valid_timestamp( $stored['facet_published_at'] ?? null )
			? $stored['facet_published_at']
			: $now;
		$language_state       = is_array( $stored['languages'][ $language ] ?? null ) ? $stored['languages'][ $language ] : array();
		$synonym_published_at = $synonym_revision === ( $language_state['synonym_revision'] ?? null )
			&& $this->valid_timestamp( $language_state['synonym_published_at'] ?? null )
			? $language_state['synonym_published_at']
			: $now;

		$next                           = array(
			'schema_version'     => 2,
			'facet_revision'     => $facet_revision,
			'facet_published_at' => $facet_published_at,
			'languages'          => $stored['languages'],
		);
		$next['languages'][ $language ] = array(
			'synonym_revision'     => $synonym_revision,
			'synonym_published_at' => $synonym_published_at,
		);
		ksort( $next['languages'], SORT_STRING );
		if ( $next !== $stored ) {
			update_option( self::STATE_OPTION, $next, false );
		}

		return array(
			'facet_revision'       => $facet_revision,
			'facet_published_at'   => $facet_published_at,
			'synonym_revision'     => $synonym_revision,
			'synonym_published_at' => $synonym_published_at,
		);
	}

	private function valid_timestamp( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value ) ) {
			return false;
		}

		$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value, new DateTimeZone( 'UTC' ) );
		return false !== $date && $date->format( 'Y-m-d\TH:i:s\Z' ) === $value;
	}

	private function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'xfacets_gateway_' . $code, $message );
	}
}
