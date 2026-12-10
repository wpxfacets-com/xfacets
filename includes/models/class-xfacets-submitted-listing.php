<?php
/**
 * A bounded ranking and its separate exact lexical facet universe.
 *
 * @package XFacets/Models
 */
namespace XFacets\Models;

use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

defined( 'ABSPATH' ) || exit;

/** Does not inherit the legacy catalogue/count/analytics response contract. */
final class XFacets_Submitted_Listing {
	public ?int $count = null;
	public array $items;
	public array $submitted_search;
	public int $submitted_search_offset;
	public int $per_page;
	/** Normalized request-local text used only to prepare public pagination links. */
	public string $expression;
	public XFacets_Cache_Server_Res $lexical_facets;

	/** @param array $ranking Validated hybrid provider envelope. */
	public function __construct( array $ranking, XFacets_Cache_Server_Res $facets, int $offset, int $per_page, string $expression = '' ) {
		$this->expression              = $expression;
		$this->per_page                = $per_page;
		$this->items                   = array_map( static fn( $hit ) => array( 'post_id' => $hit['_source']['post_id'] ), $ranking['result']['hits']['hits'] );
		$this->submitted_search        = $ranking['search'];
		$this->submitted_search_offset = $offset;
		$this->lexical_facets          = $facets;
	}
}
