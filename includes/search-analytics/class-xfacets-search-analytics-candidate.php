<?php
/**
 * Request-scoped search analytics candidate.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Carries only the semantic inputs needed to decide whether a search commit may be recorded.
 *
 * Deliberately absent: user/session identifiers, IP, URL, referrer, user agent, selected facet
 * values, Elasticsearch DSL and response payloads.
 */
final class XFacets_Search_Analytics_Candidate {

	const MARKER_PARAM = 'xfacets_search_event';

	private string $query;
	private string $language;
	private string $event_id;
	private int $page;
	private int $offset;
	private bool $has_non_search_filters;
	private bool $has_search_facet;
	private bool $rest_request;

	public function __construct(
		string $query,
		string $language,
		string $event_id,
		int $page = 1,
		int $offset = 0,
		bool $has_non_search_filters = false,
		bool $has_search_facet = false,
		bool $rest_request = false
	) {
		$this->query                  = $query;
		$this->language               = $language;
		$this->event_id               = $event_id;
		$this->page                   = $page;
		$this->offset                 = $offset;
		$this->has_non_search_filters = $has_non_search_filters;
		$this->has_search_facet       = $has_search_facet;
		$this->rest_request           = $rest_request;
	}

	public function query(): string {
		return $this->query;
	}

	public function language(): string {
		return $this->language;
	}

	public function event_id(): string {
		return $this->event_id;
	}

	public function page(): int {
		return $this->page;
	}

	public function offset(): int {
		return $this->offset;
	}

	public function has_non_search_filters(): bool {
		return $this->has_non_search_filters;
	}

	public function has_search_facet(): bool {
		return $this->has_search_facet;
	}

	public function is_rest_request(): bool {
		return $this->rest_request;
	}

	/**
	 * Return the finalized semantic facet context after the query builder has inspected the
	 * clauses it actually added. The original candidate remains immutable.
	 */
	public function with_facet_context( bool $has_non_search_filters, bool $has_search_facet ): self {
		return new self(
			$this->query,
			$this->language,
			$this->event_id,
			$this->page,
			$this->offset,
			$has_non_search_filters,
			$has_search_facet,
			$this->rest_request
		);
	}
}
