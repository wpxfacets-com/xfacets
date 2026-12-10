<?php
/**
 * Render the public Hooks and filters reference from a validated hooks.json.
 *
 * Development tooling only, like tests/lib/hook-contract.php: release packaging excludes
 * `tests/`. Every reference entry comes from the manifest; the hand-written introduction,
 * availability notice, recipes and section introductions come from tests/tools/reference/curated.php
 * and are checked against the manifest (every [[name]] link must resolve to a supported entry).
 * One document model feeds both outputs, so the Markdown candidate and the HTML preview cannot
 * disagree. Output is deterministic: no time, path or revision is written.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

require_once __DIR__ . '/hook-contract.php';

const XFACETS_HOOK_REFERENCE_BACKENDS = array(
	'managed'   => 'Managed search',
	'wordpress' => 'WordPress fallback',
	'none'      => 'Not tied to a search engine',
);

const XFACETS_HOOK_REFERENCE_SURFACES = array(
	'page'  => 'Storefront pages',
	'rest'  => 'REST requests',
	'sync'  => 'Product sync',
	'admin' => 'wp-admin',
	'any'   => 'Every request that reads it',
);

const XFACETS_HOOK_REFERENCE_KINDS = array(
	'jquery-event'    => 'jQuery event (WPXFacets triggers it)',
	'dom-event'       => 'DOM event (WPXFacets dispatches it)',
	'wp-hooks-filter' => 'wp.hooks filter (your code adds it)',
	'dom-input-event' => 'DOM event (your code dispatches it)',
);

/**
 * Problems that stop a manifest from being rendered; empty when it can be.
 *
 * The compatibility validator covers schema, identity and structure; this adds every field the
 * reference prints, so a malformed snapshot is refused with field-specific problems instead of
 * failing inside the renderer.
 *
 * @param mixed $manifest Decoded hooks.json.
 * @return list<string>
 */
function xfacets_hook_reference_validate( $manifest ): array {
	$problems = xfacets_hook_contract_validate_manifest( $manifest );
	if ( ! empty( $problems ) ) {
		return $problems;
	}

	// Rules: `nonempty` text, any `string`, or `optional` (absent, null or a string).
	$rules = array(
		'nonempty' => 'a nonempty string',
		'string'   => 'a string',
		'optional' => 'a string or null',
	);
	$text  = static function ( string $where, string $field, $value, string $rule ) use ( &$problems, $rules ): void {
		$valid = match ( $rule ) {
			'nonempty' => is_string( $value ) && '' !== trim( $value ),
			'string'   => is_string( $value ),
			default    => null === $value || is_string( $value ),
		};
		if ( ! $valid ) {
			$problems[] = $where . ': ' . $field . ' must be ' . $rules[ $rule ] . '.';
		}
	};
	$list  = static function ( string $where, $value ) use ( &$problems ): bool {
		if ( is_array( $value ) && array_is_list( $value ) ) {
			return true;
		}
		$problems[] = $where . ' must be a list.';

		return false;
	};

	foreach ( $manifest['hooks'] as $hook ) {
		$where = 'hook ' . $hook['name'];
		$text( $where, 'summary', $hook['summary'] ?? null, 'nonempty' );
		$text( $where, 'description', $hook['description'] ?? null, 'string' );
		$text( $where, 'since', $hook['since'] ?? null, 'optional' );
		$text( $where, 'deprecated', $hook['deprecated'] ?? null, 'optional' );
		foreach ( $hook['params'] as $index => $param ) {
			$text( $where, 'params[' . $index . '].description', $param['description'] ?? null, 'string' );
		}
		if ( null !== $hook['return'] ) {
			$text( $where, 'return.description', $hook['return']['description'] ?? null, 'string' );
		}
		if ( null !== ( $hook['dynamic'] ?? null ) ) {
			if ( is_array( $hook['dynamic'] ) ) {
				$text( $where, 'dynamic.note', $hook['dynamic']['note'] ?? null, 'optional' );
			} else {
				$problems[] = $where . ': dynamic must be an object or null.';
			}
		}
		if ( $list( $where . ': sites', $hook['sites'] ?? null ) ) {
			foreach ( $hook['sites'] as $index => $site ) {
				if ( ! is_array( $site ) ) {
					$problems[] = $where . ': sites[' . $index . '] must be an object.';
					continue;
				}
				$text( $where, 'sites[' . $index . '].inactive_reason', $site['inactive_reason'] ?? null, 'optional' );
			}
		}
	}

	foreach ( $manifest['browser'] as $event ) {
		$where = 'browser entry ' . $event['name'];
		$text( $where, 'summary', $event['summary'] ?? null, 'nonempty' );
		$text( $where, 'description', $event['description'] ?? null, 'string' );
		$text( $where, 'since', $event['since'] ?? null, 'optional' );
		if ( $list( $where . ': limits', $event['limits'] ?? null ) ) {
			foreach ( $event['limits'] as $index => $limit ) {
				$text( $where, 'limits[' . $index . ']', $limit, 'string' );
			}
		}
	}

	if ( $list( 'inherited', $manifest['inherited'] ?? null ) ) {
		foreach ( $manifest['inherited'] as $index => $family ) {
			$where = 'inherited entry ' . $index;
			if ( ! is_array( $family ) ) {
				$problems[] = $where . ' must be an object with pattern, type and note.';
				continue;
			}
			$text( $where, 'pattern', $family['pattern'] ?? null, 'nonempty' );
			if ( ! in_array( $family['type'] ?? null, array( 'filter', 'action' ), true ) ) {
				$problems[] = $where . ': type must be "filter" or "action".';
			}
			$text( $where, 'note', $family['note'] ?? null, 'string' );
		}
	}

	if ( $list( 'third_party_invocations', $manifest['third_party_invocations'] ?? null ) ) {
		foreach ( $manifest['third_party_invocations'] as $index => $call ) {
			$where = 'third_party_invocations entry ' . $index;
			if ( ! is_array( $call ) ) {
				$problems[] = $where . ' must be an object with a name.';
				continue;
			}
			$text( $where, 'name', $call['name'] ?? null, 'nonempty' );
		}
	}

	if ( array_key_exists( 'legend', $manifest ) ) {
		if ( is_array( $manifest['legend'] ) ) {
			$text( 'legend', 'inherited', $manifest['legend']['inherited'] ?? null, 'optional' );
		} else {
			$problems[] = 'legend must be an object.';
		}
	}

	return $problems;
}

/**
 * A stable fragment identifier for a reference entry.
 *
 * @param string $prefix `php` or `js`.
 * @param string $name   Hook or event name.
 */
function xfacets_hook_reference_anchor( string $prefix, string $name ): string {
	return $prefix . '-' . trim( (string) preg_replace( '/[^a-z0-9_]+/', '-', strtolower( $name ) ), '-' );
}

/**
 * Inline spans of manifest text: only `code` spans are recognized; everything else is literal.
 *
 * @return list<array>
 */
function xfacets_hook_reference_text( string $text ): array {
	$spans = array();
	foreach ( preg_split( '/(`[^`\n]+`)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) as $part ) {
		$spans[] = 1 === preg_match( '/^`([^`]+)`$/', $part, $match ) ? array( 'code', $match[1] ) : array( 'text', $part );
	}

	return $spans;
}

/**
 * Inline spans of curated prose: `code`, **bold** and [[name]] links to supported entries.
 *
 * @param array<string,string> $links Name => anchor of every supported entry.
 * @return list<array>
 */
function xfacets_hook_reference_prose( string $text, array $links ): array {
	$spans = array();
	foreach ( preg_split( '/(`[^`\n]+`|\*\*[^*\n]+\*\*|\[\[[^\]\n]+\]\])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) as $part ) {
		if ( preg_match( '/^`([^`]+)`$/', $part, $match ) ) {
			$spans[] = array( 'code', $match[1] );
		} elseif ( preg_match( '/^\*\*([^*]+)\*\*$/', $part, $match ) ) {
			$spans[] = array( 'strong', $match[1] );
		} elseif ( preg_match( '/^\[\[([^\]]+)\]\]$/', $part, $match ) ) {
			if ( ! isset( $links[ $match[1] ] ) ) {
				throw new RuntimeException( 'Curated text links to [[' . $match[1] . ']], which is not a supported entry in the manifest.' );
			}
			$spans[] = array( 'link', $match[1], $links[ $match[1] ] );
		} else {
			$spans[] = array( 'text', $part );
		}
	}

	return $spans;
}

/**
 * Parse a flattened WordPress hash-notation description (`{ intro @type type $name desc … }`)
 * into an intro and fields; null when the description is not one.
 *
 * @return array{intro:string,fields:list<array>}|null
 */
function xfacets_hook_reference_shape( string $description ): ?array {
	if ( ! str_starts_with( ltrim( $description ), '{' ) || ! str_contains( $description, '@type' ) ) {
		return null;
	}

	$tokens = preg_split( '/(\{|\}|@type\s)/', $description, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
	$index  = 0;
	while ( isset( $tokens[ $index ] ) && '' === trim( $tokens[ $index ] ) ) {
		++$index;
	}

	$block = xfacets_hook_reference_shape_block( $tokens, $index );
	for ( ; $index < count( $tokens ); $index++ ) {
		if ( '' !== trim( $tokens[ $index ] ) ) {
			return null;
		}
	}

	return $block;
}

/**
 * One `{ … }` block of a hash-notation description, from the `{` token at `$index`.
 *
 * @param list<string> $tokens
 * @return array{intro:string,fields:list<array>}|null
 */
function xfacets_hook_reference_shape_block( array $tokens, int &$index ): ?array {
	if ( '{' !== ( $tokens[ $index ] ?? null ) ) {
		return null;
	}
	++$index;

	$intro  = '';
	$fields = array();
	while ( isset( $tokens[ $index ] ) ) {
		$token = $tokens[ $index ];
		if ( '}' === $token ) {
			++$index;

			return array(
				'intro'  => trim( (string) preg_replace( '/\s+/', ' ', $intro ) ),
				'fields' => $fields,
			);
		}
		if ( '@type ' === $token || preg_match( '/^@type\s$/', $token ) ) {
			$typed = xfacets_hook_contract_parse_typed( trim( $tokens[ $index + 1 ] ?? '' ), true );
			if ( '' === $typed['type'] || '' === $typed['name'] ) {
				return null;
			}
			$index += 2;
			$field  = array(
				'type'        => $typed['type'],
				'name'        => $typed['name'],
				'description' => trim( (string) preg_replace( '/\s+/', ' ', $typed['description'] ) ),
				'children'    => array(),
			);
			while ( isset( $tokens[ $index ] ) && '' === trim( $tokens[ $index ] ) ) {
				++$index;
			}
			if ( '{' === ( $tokens[ $index ] ?? null ) ) {
				$child = xfacets_hook_reference_shape_block( $tokens, $index );
				if ( null === $child ) {
					return null;
				}
				$field['children'] = $child['fields'];
				if ( '' !== $child['intro'] ) {
					$field['description'] = trim( $field['description'] . ' ' . $child['intro'] );
				}
			}
			$fields[] = $field;
			continue;
		}
		if ( '{' === $token || ! empty( $fields ) && '' !== trim( $token ) ) {
			return null;
		}
		$intro .= $token;
		++$index;
	}

	return null;
}

/**
 * List items for hash-notation fields.
 *
 * @return list<array>
 */
function xfacets_hook_reference_field_items( array $fields ): array {
	$items = array();
	foreach ( $fields as $field ) {
		$name    = str_starts_with( $field['name'], '...' ) ? array( array( 'text', 'Each item' ) ) : array( array( 'code', $field['name'] ) );
		$items[] = array(
			'inline'   => array_merge( $name, array( array( 'text', ' (' ), array( 'code', $field['type'] ), array( 'text', '): ' ) ), xfacets_hook_reference_text( $field['description'] ) ),
			'children' => xfacets_hook_reference_field_items( $field['children'] ),
		);
	}

	return $items;
}

/**
 * Paragraph blocks for a description: one per blank-line-separated paragraph.
 *
 * @return list<array>
 */
function xfacets_hook_reference_paragraphs( string $text ): array {
	$blocks = array();
	foreach ( preg_split( '/\n\s*\n/', $text ) as $paragraph ) {
		if ( '' !== trim( $paragraph ) ) {
			$blocks[] = array( 'type' => 'p', 'inline' => xfacets_hook_reference_text( trim( $paragraph ) ) );
		}
	}

	return $blocks;
}

/**
 * The reader-facing introduction status of a `since` value. `Unknown` and a missing value never
 * read as a release.
 *
 * @param mixed $since Manifest `since` value.
 */
function xfacets_hook_reference_introduced( $since ): string {
	$version = xfacets_hook_contract_release_version( $since );

	return null === $version ? 'Introduction version unknown' : 'Introduced in version ' . $version;
}

/**
 * Blocks for one PHP hook entry.
 *
 * @return list<array>
 */
function xfacets_hook_reference_php_entry( array $hook, string $anchor ): array {
	$labels = static fn( array $values, array $map ): string => implode( ', ', array_map( static fn( string $v ): string => $map[ $v ] ?? $v, $values ) );
	$rows   = array(
		array( array( array( 'text', 'Kind' ) ), array( array( 'text', 'filter' === $hook['type'] ? 'Filter (return a value)' : 'Action (no return value)' ) ) ),
		array( array( array( 'text', 'Stability' ) ), array( array( 'text', ucfirst( $hook['stability'] ) ) ) ),
		array( array( array( 'text', 'Search engines' ) ), array( array( 'text', $labels( $hook['backend'], XFACETS_HOOK_REFERENCE_BACKENDS ) ) ) ),
		array( array( array( 'text', 'Runs on' ) ), array( array( 'text', $labels( $hook['surface'], XFACETS_HOOK_REFERENCE_SURFACES ) ) ) ),
		array( array( array( 'text', 'Introduced' ) ), array( array( 'text', xfacets_hook_reference_introduced( $hook['since'] ?? null ) ) ) ),
	);
	if ( null !== ( $hook['deprecated'] ?? null ) ) {
		$rows[] = array( array( array( 'text', 'Deprecated' ) ), xfacets_hook_reference_text( $hook['deprecated'] ) );
	}

	$blocks = array(
		array( 'type' => 'heading', 'level' => 3, 'id' => $anchor, 'inline' => array( array( 'code', $hook['name'] ) ) ),
		array( 'type' => 'p', 'inline' => xfacets_hook_reference_text( $hook['summary'] ) ),
		array( 'type' => 'table', 'head' => array( 'Property', 'Value' ), 'rows' => $rows ),
	);
	$blocks = array_merge( $blocks, xfacets_hook_reference_paragraphs( $hook['description'] ) );

	if ( '' !== ( $hook['dynamic']['note'] ?? '' ) ) {
		$blocks[] = array( 'type' => 'p', 'inline' => array_merge( array( array( 'strong', 'This name:' ), array( 'text', ' ' ) ), xfacets_hook_reference_text( $hook['dynamic']['note'] ) ) );
	}

	if ( empty( $hook['params'] ) ) {
		$blocks[] = array( 'type' => 'p', 'inline' => array( array( 'strong', 'Arguments:' ), array( 'text', ' none.' ) ) );
	} else {
		$items = array();
		foreach ( $hook['params'] as $param ) {
			$shape   = xfacets_hook_reference_shape( $param['description'] );
			$head    = array( array( 'code', $param['name'] ), array( 'text', ' (' ), array( 'code', $param['type'] ), array( 'text', ')' ) );
			$items[] = null === $shape
				? array( 'inline' => array_merge( $head, '' === $param['description'] ? array() : array_merge( array( array( 'text', ': ' ) ), xfacets_hook_reference_text( $param['description'] ) ) ), 'children' => array() )
				: array( 'inline' => array_merge( $head, '' === $shape['intro'] ? array() : array_merge( array( array( 'text', ': ' ) ), xfacets_hook_reference_text( $shape['intro'] ) ) ), 'children' => xfacets_hook_reference_field_items( $shape['fields'] ) );
		}
		$blocks[] = array( 'type' => 'p', 'inline' => array( array( 'strong', 'Arguments' ) ) );
		$blocks[] = array( 'type' => 'list', 'ordered' => true, 'items' => $items );
	}

	if ( null !== $hook['return'] ) {
		$blocks[] = array(
			'type'   => 'p',
			'inline' => array_merge(
				array( array( 'strong', 'Returns' ), array( 'text', ' ' ), array( 'code', $hook['return']['type'] ) ),
				'' === $hook['return']['description'] ? array() : array_merge( array( array( 'text', ': ' ) ), xfacets_hook_reference_text( $hook['return']['description'] ) )
			),
		);
	}

	return $blocks;
}

/**
 * Blocks for one browser entry.
 *
 * @return list<array>
 */
function xfacets_hook_reference_browser_entry( array $event, string $anchor ): array {
	$blocks = array(
		array( 'type' => 'heading', 'level' => 3, 'id' => $anchor, 'inline' => array( array( 'code', $event['name'] ) ) ),
		array( 'type' => 'p', 'inline' => xfacets_hook_reference_text( $event['summary'] ) ),
		array(
			'type' => 'table',
			'head' => array( 'Property', 'Value' ),
			'rows' => array(
				array( array( array( 'text', 'Kind' ) ), array( array( 'text', XFACETS_HOOK_REFERENCE_KINDS[ $event['kind'] ] ?? $event['kind'] ) ) ),
				array( array( array( 'text', 'Stability' ) ), array( array( 'text', ucfirst( $event['stability'] ) ) ) ),
				array( array( array( 'text', 'Introduced' ) ), array( array( 'text', xfacets_hook_reference_introduced( $event['since'] ?? null ) ) ) ),
			),
		),
	);
	$blocks = array_merge( $blocks, xfacets_hook_reference_paragraphs( $event['description'] ) );

	if ( ! empty( $event['detail'] ) ) {
		$rows = array();
		foreach ( $event['detail'] as $field ) {
			$rows[] = array( array( array( 'code', 'detail.' . $field['key'] ) ), array( array( 'code', $field['type'] ) ), xfacets_hook_reference_text( (string) ( $field['description'] ?? '' ) ) );
		}
		$blocks[] = array( 'type' => 'table', 'head' => array( 'Field', 'Type', 'Meaning' ), 'rows' => $rows );
	}

	if ( ! empty( $event['limits'] ) ) {
		$blocks[] = array( 'type' => 'p', 'inline' => array( array( 'strong', 'Limits' ) ) );
		$blocks[] = array(
			'type'    => 'list',
			'ordered' => false,
			'items'   => array_map( static fn( string $limit ): array => array( 'inline' => xfacets_hook_reference_text( $limit ), 'children' => array() ), $event['limits'] ),
		);
	}

	return $blocks;
}

/**
 * Build the reference document model.
 *
 * @param array  $manifest   Validated manifest.
 * @param array  $curated    The array from curated.php.
 * @param string $recipe_dir Directory the curated recipe files are relative to.
 * @param string $provenance Provenance sentence for the closing section.
 * @return array Document model.
 * @throws RuntimeException On a curated link or recipe that does not resolve, or an anchor collision.
 */
function xfacets_hook_reference_document( array $manifest, array $curated, string $recipe_dir, string $provenance ): array {
	$supported = static fn( array $entry ): bool => in_array( $entry['stability'], array( 'public', 'advanced' ), true );
	$public    = array_values( array_filter( $manifest['hooks'], static fn( array $h ): bool => 'public' === $h['stability'] ) );
	$advanced  = array_values( array_filter( $manifest['hooks'], static fn( array $h ): bool => 'advanced' === $h['stability'] ) );
	$browser   = array_values( array_filter( $manifest['browser'], static fn( array $e ): bool => 'public' === $e['stability'] ) );

	$links   = array();
	$anchors = array();
	$claim   = static function ( string $anchor ) use ( &$anchors ): string {
		if ( isset( $anchors[ $anchor ] ) ) {
			throw new RuntimeException( 'Two reference entries share the anchor #' . $anchor . '.' );
		}
		$anchors[ $anchor ] = true;

		return $anchor;
	};
	foreach ( array( 'introduction', 'recipes', 'php-hooks', 'browser-events', 'advanced-hooks', 'unsupported', 'about' ) as $section_id ) {
		$claim( $section_id );
	}
	foreach ( array_merge( $public, $advanced ) as $hook ) {
		$links[ $hook['name'] ] = $claim( xfacets_hook_reference_anchor( 'php', $hook['name'] ) );
	}
	foreach ( array_filter( $manifest['browser'], $supported ) as $event ) {
		$links[ $event['name'] ] = $claim( xfacets_hook_reference_anchor( 'js', $event['name'] ) );
	}

	$prose  = static fn( string $text ): array => xfacets_hook_reference_prose( $text, $links );
	$intro  = array();
	foreach ( $curated['introduction'] as $block ) {
		$intro[] = 'list' === $block[0]
			? array( 'type' => 'list', 'ordered' => false, 'items' => array_map( static fn( string $item ): array => array( 'inline' => $prose( $item ), 'children' => array() ), $block[1] ) )
			: array( 'type' => 'p', 'inline' => $prose( $block[1] ) );
	}

	$recipes = array();
	$toc     = array();
	foreach ( $curated['recipes'] as $recipe ) {
		$path = rtrim( $recipe_dir, '/' ) . '/' . $recipe['file'];
		if ( ! is_file( $path ) ) {
			throw new RuntimeException( 'Recipe file ' . $recipe['file'] . ' does not exist.' );
		}
		$code = (string) preg_replace( '/\A<\?php\s*\R(\s*\R)?/', '', str_replace( "\r\n", "\n", (string) file_get_contents( $path ) ) );
		$recipes[] = array( 'type' => 'heading', 'level' => 3, 'id' => $claim( $recipe['id'] ), 'inline' => array( array( 'text', $recipe['title'] ) ) );
		$recipes[] = array( 'type' => 'p', 'inline' => $prose( $recipe['intro'] ) );
		$recipes[] = array( 'type' => 'code', 'lang' => $recipe['lang'], 'code' => rtrim( $code ) );
		if ( '' !== $recipe['after'] ) {
			$recipes[] = array( 'type' => 'p', 'inline' => $prose( $recipe['after'] ) );
		}
		$toc[] = array( $recipe['id'], $recipe['title'] );
	}

	$entries = static function ( array $list, string $prefix, callable $render ): array {
		$blocks = array();
		foreach ( $list as $entry ) {
			$blocks = array_merge( $blocks, $render( $entry, xfacets_hook_reference_anchor( $prefix, $entry['name'] ) ) );
		}

		return $blocks;
	};

	$name_items = static fn( array $list, callable $extra ): array => array_map(
		static fn( array $entry ): array => array( 'inline' => array_merge( array( array( 'code', $entry['name'] ), array( 'text', ': ' ) ), xfacets_hook_reference_text( $entry['summary'] ), $extra( $entry ) ), 'children' => array() ),
		$list
	);
	$no_extra   = static fn( array $entry ): array => array();
	$reason     = static function ( array $entry ): array {
		$reasons = array();
		foreach ( $entry['sites'] ?? array() as $site ) {
			if ( isset( $site['inactive_reason'] ) && ! in_array( $site['inactive_reason'], $reasons, true ) ) {
				$reasons[] = $site['inactive_reason'];
			}
		}

		return empty( $reasons ) ? array() : array_merge( array( array( 'text', ' Inactive: ' ) ), xfacets_hook_reference_text( implode( ' ', $reasons ) ) );
	};
	$by_tier    = static fn( array $list, string $tier ): array => array_values( array_filter( $list, static fn( array $e ): bool => $tier === $e['stability'] ) );

	$third = array_values( array_unique( array_column( $manifest['third_party_invocations'], 'name' ) ) );
	sort( $third, SORT_STRING );

	$inherited_rows = array();
	foreach ( $manifest['inherited'] as $family ) {
		$inherited_rows[] = array( array( array( 'code', $family['pattern'] ) ), array( array( 'text', ucfirst( $family['type'] ) ) ), xfacets_hook_reference_text( $family['note'] ) );
	}

	$unsupported = array_merge(
		array( array( 'type' => 'p', 'inline' => $prose( $curated['sections']['unsupported'] ) ) ),
		array( array( 'type' => 'heading', 'level' => 3, 'id' => $claim( 'unsupported-internal' ), 'inline' => array( array( 'text', 'Internal hooks and events' ) ) ) ),
		array( array( 'type' => 'list', 'ordered' => false, 'items' => array_merge( $name_items( $by_tier( $manifest['hooks'], 'internal' ), $no_extra ), $name_items( $by_tier( $manifest['browser'], 'internal' ), $no_extra ) ) ) ),
		array( array( 'type' => 'heading', 'level' => 3, 'id' => $claim( 'unsupported-inactive' ), 'inline' => array( array( 'text', 'Inactive entries' ) ) ) ),
		array( array( 'type' => 'list', 'ordered' => false, 'items' => array_merge( $name_items( $by_tier( $manifest['hooks'], 'legacy' ), $reason ), $name_items( $by_tier( $manifest['browser'], 'legacy' ), static fn( array $e ): array => empty( $e['limits'] ) ? array() : array_merge( array( array( 'text', ' ' ) ), xfacets_hook_reference_text( $e['limits'][0] ) ) ) ) ) ),
		array( array( 'type' => 'heading', 'level' => 3, 'id' => $claim( 'unsupported-inherited' ), 'inline' => array( array( 'text', 'WooCommerce data hooks on WPXFacets models' ) ) ) ),
		array( array( 'type' => 'p', 'inline' => xfacets_hook_reference_text( $manifest['legend']['inherited'] ?? 'Hook families WooCommerce emits for XFacets models; not XFacets contracts.' ) ) ),
		array( array( 'type' => 'table', 'head' => array( 'Name pattern', 'Kind', 'Note' ), 'rows' => $inherited_rows ) ),
		array( array( 'type' => 'heading', 'level' => 3, 'id' => $claim( 'unsupported-third-party' ), 'inline' => array( array( 'text', 'Hooks WPXFacets calls but does not own' ) ) ) ),
		array( array( 'type' => 'p', 'inline' => xfacets_hook_reference_text( 'WPXFacets also runs these WordPress, WooCommerce and WPML hooks. They belong to those projects and are documented there, not by WPXFacets.' ) ) ),
		array( array( 'type' => 'list', 'ordered' => false, 'items' => array_map( static fn( string $name ): array => array( 'inline' => array( array( 'code', $name ) ), 'children' => array() ), $third ) ) )
	);

	return array(
		'title'    => $curated['title'],
		'lead'     => $curated['lead'],
		'meta'     => $curated['meta'],
		'notice'   => array( 'title' => $curated['notice']['title'], 'inline' => $prose( $curated['notice']['text'] ) ),
		'sections' => array(
			array( 'id' => 'introduction', 'title' => 'Introduction', 'toc' => array(), 'blocks' => $intro ),
			array( 'id' => 'recipes', 'title' => 'Recipes', 'toc' => $toc, 'blocks' => $recipes ),
			array(
				'id'     => 'php-hooks',
				'title'  => 'PHP hooks (' . count( $public ) . ')',
				'toc'    => array(),
				'blocks' => array_merge( array( array( 'type' => 'p', 'inline' => $prose( $curated['sections']['php'] ) ) ), $entries( $public, 'php', 'xfacets_hook_reference_php_entry' ) ),
			),
			array(
				'id'     => 'browser-events',
				'title'  => 'Browser events (' . count( $browser ) . ')',
				'toc'    => array(),
				'blocks' => array_merge( array( array( 'type' => 'p', 'inline' => $prose( $curated['sections']['browser'] ) ) ), $entries( $browser, 'js', 'xfacets_hook_reference_browser_entry' ) ),
			),
			array(
				'id'     => 'advanced-hooks',
				'title'  => 'Advanced PHP hooks (' . count( $advanced ) . ')',
				'toc'    => array(),
				'blocks' => array(
					array( 'type' => 'p', 'inline' => $prose( $curated['sections']['advanced'] ) ),
					array( 'type' => 'details', 'summary' => 'Show the ' . count( $advanced ) . ' advanced hooks', 'blocks' => $entries( $advanced, 'php', 'xfacets_hook_reference_php_entry' ) ),
				),
			),
			array( 'id' => 'unsupported', 'title' => 'Not for integrations', 'toc' => array(), 'blocks' => $unsupported ),
			array( 'id' => 'about', 'title' => 'About this reference', 'toc' => array(), 'blocks' => array( array( 'type' => 'p', 'inline' => xfacets_hook_reference_text( $provenance ) ) ) ),
		),
	);
}

// --- Markdown -------------------------------------------------------------------------------

/**
 * Escape literal text for Markdown, table pipes included.
 */
function xfacets_hook_reference_md_escape( string $text ): string {
	return (string) preg_replace( '/([\\\\`*_\[\]<>#!|~])/', '\\\\$1', $text );
}

function xfacets_hook_reference_md_inline( array $spans, bool $cell = false ): string {
	$out = '';
	foreach ( $spans as $span ) {
		switch ( $span[0] ) {
			case 'code':
				$code = $cell ? str_replace( '|', '\\|', $span[1] ) : $span[1];
				$out .= str_contains( $code, '`' ) ? '`` ' . $code . ' ``' : '`' . $code . '`';
				break;
			case 'strong':
				$out .= '**' . xfacets_hook_reference_md_escape( $span[1] ) . '**';
				break;
			case 'link':
				$out .= '[`' . $span[1] . '`](#' . $span[2] . ')';
				break;
			default:
				$out .= xfacets_hook_reference_md_escape( $span[1] );
		}
	}

	return $out;
}

function xfacets_hook_reference_md_items( array $items, bool $ordered, int $depth ): string {
	$out = '';
	foreach ( $items as $index => $item ) {
		$marker = $ordered ? ( $index + 1 ) . '. ' : '- ';
		$out   .= str_repeat( '   ', $depth ) . $marker . xfacets_hook_reference_md_inline( $item['inline'] ) . "\n";
		if ( ! empty( $item['children'] ) ) {
			$out .= xfacets_hook_reference_md_items( $item['children'], false, $depth + 1 );
		}
	}

	return $out;
}

function xfacets_hook_reference_md_blocks( array $blocks ): string {
	$out = array();
	foreach ( $blocks as $block ) {
		switch ( $block['type'] ) {
			case 'heading':
				$out[] = '<a id="' . $block['id'] . '"></a>' . "\n\n" . str_repeat( '#', $block['level'] ) . ' ' . xfacets_hook_reference_md_inline( $block['inline'] );
				break;
			case 'p':
				$out[] = xfacets_hook_reference_md_inline( $block['inline'] );
				break;
			case 'list':
				$out[] = rtrim( xfacets_hook_reference_md_items( $block['items'], $block['ordered'], 0 ) );
				break;
			case 'code':
				$out[] = '```' . $block['lang'] . "\n" . $block['code'] . "\n```";
				break;
			case 'table':
				$lines   = array( '| ' . implode( ' | ', array_map( static fn( string $h ): string => xfacets_hook_reference_md_escape( $h ), $block['head'] ) ) . ' |' );
				$lines[] = '|' . str_repeat( ' --- |', count( $block['head'] ) );
				foreach ( $block['rows'] as $row ) {
					$lines[] = '| ' . implode( ' | ', array_map( static fn( array $cell ): string => xfacets_hook_reference_md_inline( $cell, true ), $row ) ) . ' |';
				}
				$out[] = implode( "\n", $lines );
				break;
			case 'details':
				$out[] = "<details>\n<summary>" . htmlspecialchars( $block['summary'], ENT_QUOTES ) . "</summary>\n\n" . xfacets_hook_reference_md_blocks( $block['blocks'] ) . "\n\n</details>";
				break;
		}
	}

	return implode( "\n\n", $out );
}

/**
 * The Markdown candidate.
 */
function xfacets_hook_reference_markdown( array $doc ): string {
	$out   = array( '# ' . xfacets_hook_reference_md_escape( $doc['title'] ), xfacets_hook_reference_md_escape( $doc['lead'] ), '*' . xfacets_hook_reference_md_escape( $doc['meta'] ) . '*' );
	$out[] = '> **' . xfacets_hook_reference_md_escape( $doc['notice']['title'] ) . "**\n>\n> " . xfacets_hook_reference_md_inline( $doc['notice']['inline'] );

	$toc = array( '**On this page**', '' );
	foreach ( $doc['sections'] as $section ) {
		$toc[] = '- [' . xfacets_hook_reference_md_escape( $section['title'] ) . '](#' . $section['id'] . ')';
		foreach ( $section['toc'] as list( $id, $title ) ) {
			$toc[] = '   - [' . xfacets_hook_reference_md_escape( $title ) . '](#' . $id . ')';
		}
	}
	$out[] = implode( "\n", $toc );

	foreach ( $doc['sections'] as $section ) {
		$out[] = '<a id="' . $section['id'] . '"></a>' . "\n\n## " . xfacets_hook_reference_md_escape( $section['title'] );
		$out[] = xfacets_hook_reference_md_blocks( $section['blocks'] );
	}

	return implode( "\n\n", $out ) . "\n";
}

// --- HTML -----------------------------------------------------------------------------------

function xfacets_hook_reference_h( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function xfacets_hook_reference_html_inline( array $spans ): string {
	$out = '';
	foreach ( $spans as $span ) {
		switch ( $span[0] ) {
			case 'code':
				$out .= '<code>' . xfacets_hook_reference_h( $span[1] ) . '</code>';
				break;
			case 'strong':
				$out .= '<strong>' . xfacets_hook_reference_h( $span[1] ) . '</strong>';
				break;
			case 'link':
				$out .= '<a href="#' . xfacets_hook_reference_h( $span[2] ) . '"><code>' . xfacets_hook_reference_h( $span[1] ) . '</code></a>';
				break;
			default:
				$out .= xfacets_hook_reference_h( $span[1] );
		}
	}

	return $out;
}

function xfacets_hook_reference_html_items( array $items, bool $ordered ): string {
	$tag = $ordered ? 'ol' : 'ul';
	$out = '<' . $tag . '>';
	foreach ( $items as $item ) {
		$out .= '<li>' . xfacets_hook_reference_html_inline( $item['inline'] );
		if ( ! empty( $item['children'] ) ) {
			$out .= xfacets_hook_reference_html_items( $item['children'], false );
		}
		$out .= '</li>';
	}

	return $out . '</' . $tag . '>';
}

function xfacets_hook_reference_html_blocks( array $blocks ): string {
	$out = array();
	foreach ( $blocks as $block ) {
		switch ( $block['type'] ) {
			case 'heading':
				$out[] = '<h3 class="xkit-docs__subheading" id="' . xfacets_hook_reference_h( $block['id'] ) . '">' . xfacets_hook_reference_html_inline( $block['inline'] ) . '</h3>';
				break;
			case 'p':
				$out[] = '<p>' . xfacets_hook_reference_html_inline( $block['inline'] ) . '</p>';
				break;
			case 'list':
				$out[] = xfacets_hook_reference_html_items( $block['items'], $block['ordered'] );
				break;
			case 'code':
				$out[] = '<pre class="wp-block-code" data-lang="' . xfacets_hook_reference_h( $block['lang'] ) . '"><code>' . xfacets_hook_reference_h( $block['code'] ) . '</code></pre>';
				break;
			case 'table':
				$html = '<figure class="wp-block-table xkit-docs__table"><table><thead><tr>';
				foreach ( $block['head'] as $head ) {
					$html .= '<th scope="col">' . xfacets_hook_reference_h( $head ) . '</th>';
				}
				$html .= '</tr></thead><tbody>';
				foreach ( $block['rows'] as $row ) {
					$html .= '<tr>' . implode( '', array_map( static fn( array $cell ): string => '<td>' . xfacets_hook_reference_html_inline( $cell ) . '</td>', $row ) ) . '</tr>';
				}
				$out[] = $html . '</tbody></table></figure>';
				break;
			case 'details':
				$out[] = '<details><summary>' . xfacets_hook_reference_h( $block['summary'] ) . '</summary><div class="xkit-docs__details-body">' . "\n" . xfacets_hook_reference_html_blocks( $block['blocks'] ) . "\n</div></details>";
				break;
		}
	}

	return implode( "\n", $out );
}

/**
 * The offline HTML preview, using the xkit-docs layout of the live Docs page.
 *
 * @param string $css Preview stylesheet, inlined.
 */
function xfacets_hook_reference_html( array $doc, string $css ): string {
	$toc = '';
	foreach ( $doc['sections'] as $section ) {
		$toc .= '<li class="xkit-docs__toc-item"><a class="xkit-docs__toc-link" href="#' . xfacets_hook_reference_h( $section['id'] ) . '">' . xfacets_hook_reference_h( $section['title'] ) . '</a></li>';
		foreach ( $section['toc'] as list( $id, $title ) ) {
			$toc .= '<li class="xkit-docs__toc-item xkit-docs__toc-item--sub"><a class="xkit-docs__toc-link" href="#' . xfacets_hook_reference_h( $id ) . '">' . xfacets_hook_reference_h( $title ) . '</a></li>';
		}
	}

	$sections = '';
	foreach ( $doc['sections'] as $section ) {
		$sections .= '<section class="xkit-docs__section" aria-labelledby="' . xfacets_hook_reference_h( $section['id'] ) . '">' . "\n"
			. '<h2 class="xkit-docs__heading" id="' . xfacets_hook_reference_h( $section['id'] ) . '">' . xfacets_hook_reference_h( $section['title'] ) . '</h2>' . "\n"
			. xfacets_hook_reference_html_blocks( $section['blocks'] ) . "\n</section>\n";
	}

	$icon = '<span class="editorial-callout__icon"><svg aria-hidden="true" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path d="M12 8h.01M11 12h1v5h1M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18z" stroke-linecap="round" stroke-width="2" stroke="currentColor" fill="none"></path></svg></span>';

	return '<!doctype html>' . "\n" . '<html lang="en">' . "\n<head>\n" . '<meta charset="utf-8">' . "\n"
		. '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
		. '<link rel="icon" href="data:,">' . "\n"
		. '<title>' . xfacets_hook_reference_h( $doc['title'] ) . ' — candidate preview</title>' . "\n"
		. "<style>\n" . $css . "</style>\n</head>\n<body>\n"
		. '<div class="site-content"><div class="xkit-inner-section"><div class="xkit-docs">' . "\n"
		. '<header class="xkit-docs__header">' . "\n"
		. '<h1 class="xkit-docs__title">' . xfacets_hook_reference_h( $doc['title'] ) . '</h1>' . "\n"
		. '<p class="xkit-docs__lead">' . xfacets_hook_reference_h( $doc['lead'] ) . '</p>' . "\n"
		. '<p class="xkit-docs__meta">' . xfacets_hook_reference_h( $doc['meta'] ) . '</p>' . "\n"
		. '<div class="editorial-callout" role="note" id="availability">' . $icon . '<div class="editorial-callout__content"><p class="editorial-callout__title"><strong>' . xfacets_hook_reference_h( $doc['notice']['title'] ) . '</strong></p><p>' . xfacets_hook_reference_html_inline( $doc['notice']['inline'] ) . '</p></div></div>' . "\n"
		. "</header>\n"
		. '<div class="xkit-docs__layout">' . "\n"
		. '<nav class="xkit-docs__toc" aria-label="Hooks and filters contents"><p class="xkit-docs__toc-title">On this page</p><ul class="xkit-docs__toc-list">' . $toc . "</ul></nav>\n"
		. '<div class="xkit-docs__content">' . "\n" . $sections . "</div>\n</div>\n</div></div></div>\n</body>\n</html>\n";
}
