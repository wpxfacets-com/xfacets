<?php
/**
 * The Hooks and filters reference candidate: coverage, boundaries, anchors, escaping,
 * availability wording, input rejection, drift detection and the executable recipes.
 *
 * Expectations come from the manifest's tiers and from hand-written fixtures, never from a
 * previous rendering.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/assertions.php';
require_once __DIR__ . '/lib/hook-reference.php';

$xfr_root     = dirname( __DIR__ );
$xfr_tools    = $xfr_root . '/tests/tools/reference';
$xfr_manifest = json_decode( (string) file_get_contents( $xfr_root . '/hooks.json' ), true );
$xfr_curated  = require $xfr_tools . '/curated.php';

/**
 * Render a manifest with the real curated text.
 *
 * @return array{doc:array,md:string,html:string}
 */
function xfr_render( array $manifest, ?array $curated = null ): array {
	global $xfr_tools, $xfr_curated;
	$doc = xfacets_hook_reference_document( $manifest, $curated ?? $xfr_curated, $xfr_tools, 'Provenance sentence.' );

	return array(
		'doc'  => $doc,
		'md'   => xfacets_hook_reference_markdown( $doc ),
		'html' => xfacets_hook_reference_html( $doc, '/* css */' ),
	);
}

/** Names of manifest entries in one tier. */
function xfr_tier( array $entries, string $tier ): array {
	return array_column( array_values( array_filter( $entries, static fn( array $e ): bool => $tier === $e['stability'] ) ), 'name' );
}

/** The part of a document between two markers. */
function xfr_between( string $text, string $from, string $to ): string {
	$start = strpos( $text, $from );
	$end   = false === $start ? false : strpos( $text, $to, $start );

	return false === $start || false === $end ? '' : substr( $text, $start, $end - $start );
}

/** Run the CLI; returns exit code and combined output. */
function xfr_cli( array $args ): array {
	$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/tools/hook-reference.php' ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $args ) ) . ' 2>&1';
	exec( $command, $output, $code );

	return array( $code, implode( "\n", $output ) );
}

$rendered = xfr_render( $xfr_manifest );
$tests    = array();

$tests['every_public_and_advanced_entry_is_rendered_and_only_there'] = static function () use ( $xfr_manifest, $rendered ): void {
	$html = $rendered['html'];
	preg_match_all( '/<h3 class="xkit-docs__subheading" id="(php|js)-[^"]+"><code>([^<]+)<\/code>/', $html, $matches, PREG_SET_ORDER );
	$entries = array();
	foreach ( $matches as $match ) {
		$entries[ $match[1] ][] = html_entity_decode( $match[2], ENT_QUOTES );
	}

	$public   = xfr_tier( $xfr_manifest['hooks'], 'public' );
	$advanced = xfr_tier( $xfr_manifest['hooks'], 'advanced' );
	$browser  = xfr_tier( $xfr_manifest['browser'], 'public' );
	// 24 public PHP hooks including taxonomy browse destination URLs (XFT-277) and Search Analytics visitor consent.
	xfacets_same( array( 24, 30, 6 ), array( count( $public ), count( $advanced ), count( $browser ) ), 'The accepted manifest tiers changed; review the reference structure.' );
	xfacets_same( array_merge( $public, $advanced ), $entries['php'], 'The PHP entries are not exactly the public then advanced hooks.' );
	xfacets_same( $browser, $entries['js'], 'The browser entries are not exactly the public browser contracts.' );

	$details = xfr_between( $html, '<details>', '</details>' );
	foreach ( $advanced as $name ) {
		xfacets_contains( 'id="' . xfacets_hook_reference_anchor( 'php', $name ) . '"', $details, $name . ' is not inside the collapsed advanced section.' );
	}
	foreach ( $public as $name ) {
		xfacets_not_contains( 'id="' . xfacets_hook_reference_anchor( 'php', $name ) . '"', $details, $name . ' is hidden in the advanced section.' );
	}

	$unsupported = xfr_between( $html, 'id="unsupported"', 'id="about"' );
	foreach ( array_merge( xfr_tier( $xfr_manifest['hooks'], 'internal' ), xfr_tier( $xfr_manifest['hooks'], 'legacy' ) ) as $name ) {
		xfacets_not_contains( 'id="' . xfacets_hook_reference_anchor( 'php', $name ) . '"', $html, $name . ' got a supported entry.' );
		xfacets_contains( '<code>' . htmlspecialchars( $name ) . '</code>', $unsupported, $name . ' is missing from the boundary section.' );
	}
	foreach ( array_merge( xfr_tier( $xfr_manifest['browser'], 'internal' ), xfr_tier( $xfr_manifest['browser'], 'legacy' ) ) as $name ) {
		xfacets_not_contains( 'id="' . xfacets_hook_reference_anchor( 'js', $name ) . '"', $html, $name . ' got a supported entry.' );
		xfacets_contains( '<code>' . htmlspecialchars( $name ) . '</code>', $unsupported, $name . ' is missing from the boundary section.' );
	}
	foreach ( $xfr_manifest['inherited'] as $family ) {
		xfacets_contains( '<code>' . htmlspecialchars( $family['pattern'] ) . '</code>', $unsupported, $family['pattern'] . ' is missing from the boundary section.' );
	}
	foreach ( array_unique( array_column( $xfr_manifest['third_party_invocations'], 'name' ) ) as $name ) {
		xfacets_contains( '<code>' . htmlspecialchars( $name ) . '</code>', $unsupported, $name . ' is missing from the third-party list.' );
	}
	xfacets_same( 0, preg_match( '/class="xkit-docs__subheading" id="recipe-[^"]*"[\s\S]*?(xfacets_initial_load_data_from_server|xfacets-filter-drawer-open|xfacets_i18n|xfacets_api_base)[\s\S]*?id="php-hooks"/', $html ), 'A recipe uses an internal name.' );
};

$tests['anchors_are_unique_and_every_link_resolves'] = static function () use ( $rendered ): void {
	foreach ( array( 'html' => '/\sid="([^"]+)"/', 'md' => '/<a id="([^"]+)"><\/a>/' ) as $format => $pattern ) {
		preg_match_all( $pattern, $rendered[ $format ], $ids );
		xfacets_same( count( $ids[1] ), count( array_unique( $ids[1] ) ), $format . ': duplicate anchors.' );
		preg_match_all( 'html' === $format ? '/href="#([^"]+)"/' : '/\]\(#([^)]+)\)/', $rendered[ $format ], $links );
		xfacets_same( array(), array_values( array_diff( array_unique( $links[1] ), $ids[1] ) ), $format . ': links without a target.' );
	}

	$colliding = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/hooks.json' ), true );
	$extra     = $colliding['browser'][0];
	$extra['name']        = 'xfacets:results.updated';
	$colliding['browser'][] = $extra;
	try {
		xfr_render( $colliding );
		xfacets_fail( 'Two names with one anchor rendered.' );
	} catch ( RuntimeException $error ) {
		xfacets_contains( 'share the anchor #js-xfacets-results-updated', $error->getMessage(), 'The collision was not named.' );
	}

	$curated            = $GLOBALS['xfr_curated'];
	$curated['recipes'][0]['intro'] = 'See [[xfacets_after_display_results]].';
	try {
		xfr_render( $GLOBALS['xfr_manifest'], $curated );
		xfacets_fail( 'A recipe linked to an internal hook.' );
	} catch ( RuntimeException $error ) {
		xfacets_contains( '[[xfacets_after_display_results]]', $error->getMessage(), 'The unresolved link was not named.' );
	}
};

$tests['types_arguments_returns_and_detail_fields_are_kept'] = static function () use ( $xfr_manifest, $rendered ): void {
	$md = $rendered['md'];
	foreach ( $xfr_manifest['hooks'] as $hook ) {
		if ( ! in_array( $hook['stability'], array( 'public', 'advanced' ), true ) ) {
			continue;
		}
		$anchor = xfacets_hook_reference_anchor( 'php', $hook['name'] );
		$entry  = xfr_between( $md, '<a id="' . $anchor . '">', "\n<a id=" );
		$entry  = '' === $entry ? (string) substr( $md, (int) strpos( $md, '<a id="' . $anchor . '">' ) ) : $entry;
		foreach ( $hook['params'] as $param ) {
			xfacets_contains( '`' . $param['name'] . '` (`' . $param['type'] . '`)', $entry, $hook['name'] . ': argument ' . $param['name'] . ' or its type is missing.' );
		}
		if ( null !== $hook['return'] ) {
			xfacets_contains( '**Returns** `' . $hook['return']['type'] . '`', $entry, $hook['name'] . ': the return type is missing.' );
		}
	}
	foreach ( array( '`$count_relation` (`string`)', '`$search_active` (`bool`)', 'Each item (`array`)', '`$swatch` (`array`)' ) as $field ) {
		xfacets_contains( $field, $md, 'The array payload field ' . $field . ' was not rendered from its @type description.' );
	}
	foreach ( $xfr_manifest['browser'] as $event ) {
		foreach ( 'public' === $event['stability'] ? ( $event['detail'] ?? array() ) : array() as $field ) {
			xfacets_contains( '| `detail.' . $field['key'] . '` | `' . $field['type'] . '` |', $md, $event['name'] . ': detail.' . $field['key'] . ' is missing.' );
		}
	}
};

$tests['availability_is_never_inferred_from_header_or_source_history'] = static function () use ( $xfr_manifest, $xfr_curated, $rendered ): void {
	$supported = count( xfr_tier( $xfr_manifest['hooks'], 'public' ) ) + count( xfr_tier( $xfr_manifest['hooks'], 'advanced' ) ) + count( xfr_tier( $xfr_manifest['browser'], 'public' ) );
	$unknown   = '| Introduced | Introduction version unknown |';

	// Each supported entry shows exactly what its own `since` establishes: its release version
	// when the contract names one, otherwise "unknown". Never the header or source history.
	$released_rows = array();
	foreach ( array( array( 'php', $xfr_manifest['hooks'], array( 'public', 'advanced' ) ), array( 'js', $xfr_manifest['browser'], array( 'public' ) ) ) as list( $prefix, $entries, $tiers ) ) {
		foreach ( $entries as $entry ) {
			if ( ! in_array( $entry['stability'], $tiers, true ) ) {
				continue;
			}
			$version = xfacets_hook_contract_release_version( $entry['since'] ?? null );
			$own     = xfr_between( $rendered['md'], '<a id="' . xfacets_hook_reference_anchor( $prefix, $entry['name'] ) . '">', "\n<a id=" );
			$row     = null === $version ? $unknown : '| Introduced | Introduced in version ' . $version . ' |';
			xfacets_contains( $row, $own, $entry['name'] . ' does not show the introduction its own since establishes.' );
			if ( null !== $version ) {
				$released_rows[] = $row;
			}
		}
	}
	xfacets_same( $supported - count( $released_rows ), substr_count( $rendered['md'], $unknown ), 'Not every supported entry with an Unknown since says its introduction version is unknown.' );
	xfacets_same( count( $released_rows ), substr_count( $rendered['md'], 'Introduced in version' ), 'A version was shown for an entry whose since is Unknown.' );
	foreach ( array_merge( $xfr_manifest['hooks'], $xfr_manifest['browser'] ) as $entry ) {
		if ( null !== ( $entry['source_since'] ?? null ) ) {
			xfacets_not_contains( $entry['source_since']['commit'], $rendered['md'], 'Source history (' . $entry['source_since']['commit'] . ') leaked into the reference.' );
		}
	}
	// A release version an entry's own since names may equal the header; nothing else may show it.
	$outside = str_replace( array_unique( $released_rows ), '', xfr_between( $rendered['md'], '# Hooks and filters', '<a id="about">' ) );
	xfacets_not_contains( $xfr_manifest['plugin']['version'], $outside, 'The header version appears outside the provenance note.' );

	// The notice says what this snapshot does not verify; it never claims entries are absent
	// from released downloads, nor that every introduction version is unknown.
	$notice = $xfr_curated['notice']['title'] . ' ' . $xfr_curated['notice']['text'];
	foreach ( array( 'release availability not verified', 'does not verify which released downloads contain an entry', 'an introduction version shown as unknown has not been established' ) as $claim ) {
		xfacets_contains( $claim, $notice, 'The availability notice no longer says: ' . $claim );
	}
	$overclaims = '/not released yet|none of these|no entry is established|not (?:yet )?(?:in|established in) (?:a|any) released|absent from|every introduction|each one is unknown|all (?:of these|entries) (?:are|is) unknown/i';
	xfacets_same( 0, preg_match( $overclaims, $notice ), 'The availability notice overclaims: ' . $notice );

	// A snapshot with one real release version: that entry shows it, the rest stay unknown, and
	// the same notice is still accurate. Every other since is reset first, so this holds whatever
	// release versions the current manifest already carries.
	$released = $xfr_manifest;
	foreach ( $released['hooks'] as &$hook ) {
		$hook['since'] = 'xfacets_facet_values' === $hook['name'] ? '0.1.18 Added.' : 'Unknown';
	}
	unset( $hook );
	foreach ( $released['browser'] as &$event ) {
		$event['since'] = 'Unknown';
	}
	unset( $event );
	$md = xfr_render( $released )['md'];
	xfacets_same( 1, substr_count( $md, '| Introduced | Introduced in version 0.1.18 |' ), 'A real release version was not shown exactly once.' );
	xfacets_contains( '| Introduced | Introduced in version 0.1.18 |', xfr_between( $md, '<a id="php-xfacets_facet_values">', "\n<a id=" ), 'The release version is not on its own entry.' );
	xfacets_same( $supported - 1, substr_count( $md, $unknown ), 'A known release version changed other entries.' );
	xfacets_contains( '**Candidate reference — release availability not verified**', $md, 'The notice is missing with a known release version.' );
	xfacets_same( 0, preg_match( $overclaims, xfr_between( $md, '# Hooks and filters', '<a id="introduction">' ) ), 'The rendered notice overclaims with a known release version.' );
};

$tests['action_kind_is_neutral_and_each_entry_states_its_semantics'] = static function () use ( $xfr_manifest, $rendered ): void {
	$md      = $rendered['md'];
	$hooks   = array_column( $xfr_manifest['hooks'], null, 'name' );
	$actions = array_filter( $hooks, static fn( array $h ): bool => 'action' === $h['type'] && in_array( $h['stability'], array( 'public', 'advanced' ), true ) );
	xfacets_same( count( $actions ), substr_count( $md, '| Kind | Action (no return value) |' ), 'Not every supported action has the neutral kind label.' );
	xfacets_same( 0, preg_match( '/\| Kind \| Action \((?!no return value\))/', $md ), 'An action kind label claims a semantic.' );
	xfacets_not_contains( 'observe)', $md, 'An action is labelled observational in its kind.' );

	$entry = static fn( string $name ): string => xfr_between( $md, '<a id="' . xfacets_hook_reference_anchor( 'php', $name ) . '">', "\n<a id=" );
	$cases = array(
		// Mutable: the canonical description says so, and the kind label does not contradict it.
		'xfacets_after_page_facets_query' => array( 'advanced', 'The result object is mutable and facets and analytics read it afterwards.' ),
		// Observational: said by its own source-derived description.
		'xfacets_after_product_search'    => array( 'public', 'The argument is a copy: changing it changes nothing.' ),
	);
	foreach ( $cases as $name => list( $tier, $sentence ) ) {
		xfacets_same( array( 'action', $tier ), array( $hooks[ $name ]['type'], $hooks[ $name ]['stability'] ), $name . ' changed kind or tier; review this test.' );
		xfacets_contains( $sentence, $hooks[ $name ]['description'], $name . ': the canonical description no longer says: ' . $sentence );
		xfacets_contains( '| Kind | Action (no return value) |', $entry( $name ), $name . ': the kind label is not neutral.' );
		xfacets_contains( $sentence, $entry( $name ), $name . ': the rendered entry lost its semantics.' );
	}
	xfacets_contains( 'Observational.', $entry( 'xfacets_after_product_search' ), 'The listing action is no longer explicitly observational.' );
};

$tests['hostile_manifest_text_is_escaped'] = static function () use ( $xfr_manifest ): void {
	$hostile = $xfr_manifest;
	foreach ( $hostile['hooks'] as &$hook ) {
		if ( 'xfacets_excluded_meta_keys' === $hook['name'] ) {
			$hook['summary']     = '<script>alert(1)</script> *bold* [x](javascript:alert(1)) | pipe';
			$hook['description'] = "Line `code <b>` and </details><img src=x onerror=alert(1)>\n\n# Not a heading";
			$hook['params'][0]['description'] = 'Cell | with `a|b` pipe';
		}
	}
	unset( $hook );
	$out = xfr_render( $hostile );

	foreach ( array( '<script>', '<img', '</details><img', 'href="javascript' ) as $raw ) {
		xfacets_not_contains( $raw, $out['html'], 'HTML contains raw ' . $raw );
	}
	xfacets_contains( '&lt;script&gt;alert(1)&lt;/script&gt;', $out['html'], 'The hostile summary was not escaped.' );
	xfacets_contains( '<code>code &lt;b&gt;</code>', $out['html'], 'A code span was not escaped.' );
	xfacets_same( 1, substr_count( $out['html'], '</details>' ), 'Manifest text closed the advanced section.' );

	xfacets_contains( '\\<script\\>alert(1)\\</script\\> \\*bold\\* \\[x\\](javascript:alert(1)) \\| pipe', $out['md'], 'The hostile summary was not escaped in Markdown.' );
	xfacets_contains( "\n\\# Not a heading", $out['md'], 'A heading marker in manifest text was not escaped.' );
	xfacets_same( 1, substr_count( $out['md'], '</details>' ), 'Manifest text closed the advanced section in Markdown.' );
};

/**
 * Malformed manifests, each with the field-specific problem the validator must report. The
 * renderer reads every one of these fields, so accepting any of them fails inside rendering.
 *
 * @return array<string,array{0:mixed,1:string}>
 */
function xfr_malformed( array $manifest ): array {
	$edit = static function ( callable $change ) use ( $manifest ) {
		$change( $manifest );

		return $manifest;
	};
	$browser = static fn( string $name ): int => (int) array_search( $name, array_column( $manifest['browser'], 'name' ), true );
	$hook    = static fn( string $name ): int => (int) array_search( $name, array_column( $manifest['hooks'], 'name' ), true );
	$event   = $manifest['browser'][0]['name'];
	$legacy  = $hook( xfr_tier( $manifest['hooks'], 'legacy' )[0] );
	$dynamic = $hook( 'xfacets_search_products_circuit_breaker' );

	return array(
		'wrong schema'               => array( array_merge( $manifest, array( 'schema' => 2 ) ), 'schema 2 is not the supported schema' ),
		'other plugin'               => array( array_merge( $manifest, array( 'plugin' => array( 'slug' => 'other', 'version' => '1.0.0' ) ) ), 'not a manifest of the xfacets plugin' ),
		'not an object'              => array( 'text', 'it is not a JSON object.' ),
		'no summary'                 => array( $edit( static function ( &$m ) { $m['hooks'][0]['summary'] = ''; } ), 'hook ' . $manifest['hooks'][0]['name'] . ': summary must be a nonempty string.' ),
		'numeric hook description'   => array( $edit( static function ( &$m ) { $m['hooks'][0]['description'] = 7; } ), ': description must be a string.' ),
		'numeric param description'  => array( $edit( static function ( &$m ) { $m['hooks'][0]['params'][0]['description'] = 7; } ), ': params[0].description must be a string.' ),
		'numeric since'              => array( $edit( static function ( &$m ) { $m['hooks'][0]['since'] = 18; } ), ': since must be a string or null.' ),
		'array deprecated'           => array( $edit( static function ( &$m ) { $m['hooks'][0]['deprecated'] = array( 'x' ); } ), ': deprecated must be a string or null.' ),
		'array dynamic note'         => array( $edit( static function ( &$m ) use ( $dynamic ) { $m['hooks'][ $dynamic ]['dynamic']['note'] = array( 'x' ); } ), 'hook xfacets_search_products_circuit_breaker: dynamic.note must be a string or null.' ),
		'scalar dynamic'             => array( $edit( static function ( &$m ) use ( $dynamic ) { $m['hooks'][ $dynamic ]['dynamic'] = 'x'; } ), 'hook xfacets_search_products_circuit_breaker: dynamic must be an object or null.' ),
		'scalar site'                => array( $edit( static function ( &$m ) use ( $legacy ) { $m['hooks'][ $legacy ]['sites'][0] = 1; } ), ': sites[0] must be an object.' ),
		'array inactive reason'      => array( $edit( static function ( &$m ) use ( $legacy ) { $m['hooks'][ $legacy ]['sites'][0]['inactive_reason'] = array( 'x' ); } ), ': sites[0].inactive_reason must be a string or null.' ),
		'numeric browser summary'    => array( $edit( static function ( &$m ) { $m['browser'][0]['summary'] = 42; } ), 'browser entry ' . $event . ': summary must be a nonempty string.' ),
		'null browser description'   => array( $edit( static function ( &$m ) { $m['browser'][0]['description'] = null; } ), 'browser entry ' . $event . ': description must be a string.' ),
		'numeric browser since'      => array( $edit( static function ( &$m ) { $m['browser'][0]['since'] = 1; } ), 'browser entry ' . $event . ': since must be a string or null.' ),
		'numeric limit'              => array( $edit( static function ( &$m ) { $m['browser'][0]['limits'] = array( 1 ); } ), 'browser entry ' . $event . ': limits[0] must be a string.' ),
		'keyed limits'               => array( $edit( static function ( &$m ) { $m['browser'][0]['limits'] = array( 'a' => 'x' ); } ), 'browser entry ' . $event . ': limits must be a list.' ),
		'blank detail type'          => array( $edit( static function ( &$m ) use ( $browser ) { $m['browser'][ $browser( 'xfacets:results-updated' ) ]['detail'][0]['type'] = ''; } ), 'browser entry ' ),
		'no inherited'               => array( array_diff_key( $manifest, array( 'inherited' => true ) ), 'inherited must be a list.' ),
		'scalar inherited entry'     => array( array_merge( $manifest, array( 'inherited' => array( 42 ) ) ), 'inherited entry 0 must be an object with pattern, type and note.' ),
		'null inherited pattern'     => array( $edit( static function ( &$m ) { $m['inherited'][0]['pattern'] = null; } ), 'inherited entry 0: pattern must be a nonempty string.' ),
		'unknown inherited type'     => array( $edit( static function ( &$m ) { $m['inherited'][0]['type'] = 'hook'; } ), 'inherited entry 0: type must be "filter" or "action".' ),
		'array inherited note'       => array( $edit( static function ( &$m ) { $m['inherited'][0]['note'] = array(); } ), 'inherited entry 0: note must be a string.' ),
		'null third-party name'      => array( array_merge( $manifest, array( 'third_party_invocations' => array( array( 'name' => null ) ) ) ), 'third_party_invocations entry 0: name must be a nonempty string.' ),
		'scalar third-party entry'   => array( array_merge( $manifest, array( 'third_party_invocations' => array( 'loop_shop_per_page' ) ) ), 'third_party_invocations entry 0 must be an object with a name.' ),
		'numeric inherited legend'   => array( $edit( static function ( &$m ) { $m['legend']['inherited'] = 5; } ), 'legend: inherited must be a string or null.' ),
		'scalar legend'              => array( array_merge( $manifest, array( 'legend' => 'x' ) ), 'legend must be an object.' ),
	);
}

$tests['malformed_input_is_rejected_with_a_field_specific_reason'] = static function () use ( $xfr_manifest ): void {
	foreach ( xfr_malformed( $xfr_manifest ) as $label => list( $manifest, $problem ) ) {
		$problems = xfacets_hook_reference_validate( $manifest );
		xfacets_true( ! empty( $problems ), $label . ' was accepted for rendering.' );
		xfacets_contains( $problem, implode( "\n", $problems ), $label . ' was rejected without its field-specific problem.' );
	}
	xfacets_same( array(), xfacets_hook_reference_validate( $xfr_manifest ), 'The real manifest was rejected.' );
};

$tests['cli_refuses_malformed_snapshots_without_warnings_or_output'] = static function () use ( $xfr_manifest ): void {
	$dir = sys_get_temp_dir() . '/xfr-' . bin2hex( random_bytes( 5 ) );
	mkdir( $dir );
	$cases = array_intersect_key( xfr_malformed( $xfr_manifest ), array_flip( array( 'numeric browser summary', 'scalar inherited entry', 'null third-party name', 'array inactive reason', 'numeric inherited legend', 'not an object' ) ) );
	$cases['invalid JSON'] = array( null, 'it is not a JSON object.' );
	try {
		foreach ( $cases as $label => list( $manifest, $problem ) ) {
			$snapshot = $dir . '/' . md5( $label ) . '.json';
			file_put_contents( $snapshot, null === $manifest ? '{"schema": 1,' : (string) json_encode( $manifest ) );
			foreach ( array( 'render', 'check' ) as $command ) {
				$md   = $dir . '/out.md';
				$html = $dir . '/out.html';
				list( $code, $output ) = xfr_cli( array( $command, '--md=' . $md, '--html=' . $html, '--manifest=' . $snapshot, '--snapshot' ) );
				xfacets_same( 1, $code, $label . ' (' . $command . '): exit code ' . $code . ":\n" . $output );
				xfacets_contains( "The manifest cannot be rendered:\n- ", $output, $label . ' (' . $command . '): no refusal.' );
				xfacets_contains( $problem, $output, $label . ' (' . $command . '): the field-specific problem is missing.' );
				xfacets_same( 0, preg_match( '/Warning|Notice|Deprecated|Fatal|TypeError|Stack trace|Uncaught| on line \d/', $output ), $label . ' (' . $command . "): the refusal leaked a PHP diagnostic:\n" . $output );
				xfacets_true( ! is_file( $md ) && ! is_file( $html ), $label . ' (' . $command . '): an output file was written.' );
			}
		}
	} finally {
		exec( 'rm -rf ' . escapeshellarg( $dir ) );
	}
};

$tests['cli_renders_deterministically_checks_drift_and_refuses_stale_input'] = static function () use ( $xfr_root ): void {
	$dir = sys_get_temp_dir() . '/xfr-' . bin2hex( random_bytes( 5 ) );
	mkdir( $dir );
	$md   = $dir . '/a.md';
	$html = $dir . '/a.html';
	try {
		list( $code, $output ) = xfr_cli( array( 'render', '--md=' . $md, '--html=' . $html ) );
		xfacets_same( 0, $code, "render failed:\n" . $output );
		$first = array( file_get_contents( $md ), file_get_contents( $html ) );
		list( $code ) = xfr_cli( array( 'render', '--md=' . $md, '--html=' . $html ) );
		xfacets_same( $first, array( file_get_contents( $md ), file_get_contents( $html ) ), 'Two renders differ.' );
		xfacets_same( 0, preg_match( '#/home/|/tmp/|\d{4}-\d{2}-\d{2}T#', $first[0] . $first[1] ), 'A machine path or timestamp reached the output.' );
		xfacets_contains( hash_file( 'sha256', $xfr_root . '/hooks.json' ), $first[0], 'The provenance note lacks the manifest hash.' );
		$about = xfr_between( $first[0], '<a id="about">', "\n\n\n" ) . substr( $first[0], (int) strpos( $first[0], '<a id="about">' ) );
		foreach ( array( 'source-checked hooks.json', 'an unreleased candidate snapshot of the current source', 'The header version is not a release.', 'This snapshot does not verify which released downloads contain an entry', 'does not establish an introduction version' ) as $claim ) {
			xfacets_contains( $claim, $about, 'The source provenance no longer says: ' . $claim );
		}
		xfacets_same( 0, preg_match( '/no entry is established|not (?:yet )?(?:in|established in) (?:a|any) released|absent from/i', $about ), 'The provenance claims entries are absent from released downloads.' );
		list( $code ) = xfr_cli( array( 'check', '--md=' . $md, '--html=' . $html ) );
		xfacets_same( 0, $code, 'check failed right after render.' );

		// Drift: a canonical field changes in a snapshot; the rendered copy is now stale.
		$snapshot = json_decode( (string) file_get_contents( $xfr_root . '/hooks.json' ), true );
		$snapshot['hooks'][0]['summary'] = 'A changed canonical summary.';
		foreach ( $snapshot['hooks'] as &$hook ) {
			$hook['since'] = 'xfacets_facet_values' === $hook['name'] ? '0.1.18 Added.' : $hook['since'];
		}
		unset( $hook );
		file_put_contents( $dir . '/snap.json', json_encode( $snapshot ) );
		list( $code, $output ) = xfr_cli( array( 'render', '--md=' . $dir . '/s.md', '--html=' . $dir . '/s.html', '--manifest=' . $dir . '/snap.json', '--snapshot' ) );
		xfacets_same( 0, $code, "snapshot render failed:\n" . $output );
		$snapshot_md = (string) file_get_contents( $dir . '/s.md' );
		xfacets_contains( 'not checked against plugin source', $snapshot_md, 'A snapshot is not identified as one.' );
		xfacets_contains( 'Introduced in version 0.1.18', $snapshot_md, 'The snapshot release version is missing.' );
		xfacets_contains( 'This snapshot does not verify which released downloads contain an entry, and an `Unknown` since value does not establish an introduction version.', $snapshot_md, 'The snapshot provenance lost its availability limits.' );
		xfacets_same( 0, preg_match( '/no entry is established|every introduction|absent from/i', $snapshot_md ), 'The snapshot provenance overclaims with a known release version.' );
		copy( $md, $dir . '/s.md' );
		copy( $html, $dir . '/s.html' );
		list( $code, $output ) = xfr_cli( array( 'check', '--md=' . $dir . '/s.md', '--html=' . $dir . '/s.html', '--manifest=' . $dir . '/snap.json', '--snapshot' ) );
		xfacets_same( 1, $code, 'check passed after a canonical field changed.' );
		xfacets_contains( 'Out of date', $output, 'The drift was not reported.' );

		// Another manifest without --snapshot is refused.
		list( $code, $output ) = xfr_cli( array( 'render', '--md=' . $md, '--html=' . $html, '--manifest=' . $dir . '/snap.json' ) );
		xfacets_same( 1, $code, 'An unchecked manifest rendered as source-verified.' );
		xfacets_contains( '--snapshot', $output, 'The refusal does not explain --snapshot.' );

		// A plugin tree whose hooks.json no longer matches its source is refused.
		mkdir( $dir . '/plugin/includes', 0777, true );
		file_put_contents( $dir . '/plugin/xfacets.php', "<?php\n/**\n * Plugin Name: Fixture\n * Version: 1.0.0\n */\n" );
		file_put_contents( $dir . '/plugin/includes/a.php', "<?php\n/**\n * Filters a fixture.\n *\n * @since Unknown\n * @xfacets-stability public\n * @xfacets-backend none\n * @xfacets-surface page\n *\n * @param int \$a Value.\n * @return int Value.\n */\n\$x = apply_filters( 'xfacets_fixture', 1 );\n" );
		file_put_contents( $dir . '/plugin/hooks.json', (string) file_get_contents( $xfr_root . '/hooks.json' ) );
		list( $code, $output ) = xfr_cli( array( 'render', '--md=' . $md, '--html=' . $html, '--root=' . $dir . '/plugin' ) );
		xfacets_same( 1, $code, 'A stale manifest was rendered.' );
		xfacets_contains( 'out of date', $output, 'The stale manifest was not reported.' );
	} finally {
		exec( 'rm -rf ' . escapeshellarg( $dir ) );
	}
};

$tests['curated_browser_prose_matches_the_event_contracts'] = static function () use ( $xfr_manifest, $xfr_curated ): void {
	$events = array_column( $xfr_manifest['browser'], null, 'name' );
	$keys   = array();
	foreach ( array( 'xfacets:results-updated', 'xfacets:search-failed' ) as $name ) {
		$keys = array_merge( $keys, array_column( $events[ $name ]['detail'], 'key' ) );
	}
	$prose = $xfr_curated['sections']['browser'];
	preg_match_all( '/`detail\.(\w+)`/', $prose, $mentioned );
	xfacets_same( array_values( array_unique( $keys ) ), array_values( array_unique( $mentioned[1] ) ), 'The introduction lists other detail fields than the event contracts.' );

	$updated = $events['xfacets:results-updated']['description'];
	$failed  = $events['xfacets:search-failed']['description'];
	foreach ( array( 'bubble to `document`' => 'Bubbles to `document`', 'cannot be cancelled' => 'not cancelable', 'with `requestId` 0' => '`requestId` 0', 'A response that a newer search replaced fires nothing' => 'superseded by a newer search fires nothing' ) as $claim => $source ) {
		xfacets_contains( $claim, $prose, 'The introduction no longer says: ' . $claim );
		xfacets_contains( $source, $updated, 'The event contract no longer supports: ' . $claim );
	}
	xfacets_contains( 'Bubbles to `document`; not cancelable', $failed, 'The failure contract no longer bubbles or is cancelable.' );
	xfacets_contains( 'deduplicate on `requestId`', implode( ' ', $events['xfacets:results-updated']['limits'] ), 'The deduplication advice is unsupported.' );
};

$tests['php_recipes_register_real_contracts_and_work'] = static function () use ( $xfr_manifest, $xfr_curated, $xfr_tools ): void {
	$hooks = array_column( $xfr_manifest['hooks'], null, 'name' );
	$cases = array(
		'recipes/facet-labels.php'      => static function ( callable $callback ): void {
			$rows    = array( array( 'slug' => 'yes', 'label' => 'yes', 'count' => 3 ), array( 'slug' => 'no', 'label' => 'no', 'count' => 1 ), array( 'slug' => 0, 'label' => 0, 'count' => 2 ) );
			$facet   = array( 'id' => 5, 'form_id' => 7, 'slug' => 'wrap', 'type' => 'refinement_list', 'display_type' => 'checkbox', 'source' => 'meta_field', 'source_value' => 'gift_wrap' );
			// REST builds values before switching to the executed locale: the ambient translator
			// below (de_DE) differs from the executed ro_RO, so ambient translation cannot pass.
			$context = array( 'contract' => 1, 'surface' => 'rest', 'engine' => 'managed', 'language' => 'ro', 'locale' => 'ro_RO', 'search_active' => false );
			xfacets_same( 'ambient-de_DE: x', __( 'x', 'my-site' ), 'The ambient translator stand-in is an identity.' );
			xfacets_same( array( 'Gift wrap available', 'No gift wrap', 0 ), array_column( $callback( $rows, $facet, $context ), 'label' ), 'The label recipe did not supply its fixed English labels (ambient translation?).' );
			xfacets_same( $rows, $callback( $rows, array_merge( $facet, array( 'source_value' => 'colour' ) ), $context ), 'The label recipe changed another facet.' );
		},
		'recipes/excluded-meta-key.php' => static function ( callable $callback ): void {
			xfacets_same( array( 'supplier_cost' ), $callback( array() ), 'The exclusion recipe did not add the key.' );
		},
		'recipes/search-bar-config.php' => static function ( callable $callback ): void {
			$result = $callback( array( 'show_recent' => true, 'completion_limit' => 6, 'placeholder' => 'Search' ) );
			xfacets_same( array( false, 8, 'Search' ), array( $result['show_recent'], $result['completion_limit'], $result['placeholder'] ), 'The Search Bar recipe did not change only its keys.' );
		},
	);
	$files = array_column( array_filter( $xfr_curated['recipes'], static fn( $r ) => 'php' === $r['lang'] ), 'file' );

	// The page says the labels are fixed English and where a localized callback finds its locale.
	$labels = array_column( $xfr_curated['recipes'], null, 'file' )['recipes/facet-labels.php'];
	foreach ( array( 'This example supplies fixed English labels.', 'use the `language` or `locale` of the third argument, `$context`', 'before WordPress switches to the catalogue locale' ) as $claim ) {
		xfacets_contains( $claim, $labels['after'], 'The label recipe no longer says: ' . $claim );
	}
	xfacets_same( '$context', $hooks['xfacets_facet_values']['params'][2]['name'] ?? null, 'xfacets_facet_values no longer passes $context third.' );
	foreach ( array( '$language', '$locale' ) as $key ) {
		xfacets_contains( $key, $hooks['xfacets_facet_values']['params'][2]['description'], 'The $context contract no longer documents ' . $key . '.' );
	}
	xfacets_contains( 'rows are built before the product HTML switches to that locale', $hooks['xfacets_facet_values']['description'], 'The facet-values contract no longer documents the REST locale boundary.' );
	xfacets_same( array_keys( $cases ), $files, 'A published PHP recipe has no execution test.' );

	foreach ( $cases as $file => $assert ) {
		$path = $xfr_tools . '/' . $file;
		exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $path ) . ' 2>&1', $lint, $lint_code );
		xfacets_same( 0, $lint_code, $file . ' has a syntax error.' );

		$GLOBALS['xfr_registered'] = array();
		( static function () use ( $path ): void {
			require $path;
		} )();
		xfacets_count( 1, $GLOBALS['xfr_registered'], $file . ' must register exactly one callback.' );
		list( $kind, $name, $callback, $priority, $accepted ) = $GLOBALS['xfr_registered'][0];
		xfacets_true( isset( $hooks[ $name ] ) && in_array( $hooks[ $name ]['stability'], array( 'public', 'advanced' ), true ), $file . ' uses ' . $name . ', which is not a supported hook.' );
		xfacets_same( $hooks[ $name ]['type'], $kind, $file . ' registers a ' . $kind . ' on a ' . $hooks[ $name ]['type'] . '.' );
		$reflection = new ReflectionFunction( $callback );
		xfacets_same( $reflection->getNumberOfParameters(), $accepted, $file . ': the accepted-argument count differs from the callback parameters.' );
		xfacets_true( $accepted >= 1 && $accepted <= count( $hooks[ $name ]['params'] ), $file . ': accepts more arguments than ' . $name . ' passes.' );
		$assert( $callback );
	}
};

$tests['js_recipe_handles_duplicate_containers_and_zero_matches'] = static function () use ( $xfr_tools ): void {
	exec( 'node --version 2>&1', $version, $node_code );
	xfacets_same( 0, $node_code, 'Node.js is required to execute the JavaScript recipe.' );
	exec( 'node --test ' . escapeshellarg( $xfr_tools . '/results-counter.test.mjs' ) . ' 2>&1', $output, $code );
	xfacets_same( 0, $code, "The JavaScript recipe test failed:\n" . implode( "\n", $output ) );
};

// Hook API stand-ins for executing recipes: record, do not run.
function add_filter( $name, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['xfr_registered'][] = array( 'filter', $name, $callback, $priority, $accepted_args );

	return true;
}

function add_action( $name, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['xfr_registered'][] = array( 'action', $name, $callback, $priority, $accepted_args );

	return true;
}

// An ambient translator that differs from the executed locale, never an identity.
function __( $text, $domain = 'default' ) {
	return 'ambient-de_DE: ' . $text;
}

xfacets_run( $tests, 'hook reference tests' );
