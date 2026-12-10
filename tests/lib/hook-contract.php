<?php
/**
 * Hook contract extraction, validation and manifest generation for the XFacets plugin source.
 *
 * Development tooling only. It reads plugin source as text with the PHP tokenizer and never loads
 * WordPress or the plugin. `tests/tools/hook-manifest.php` is the command-line entry point and
 * `tests/test-hook-contract-*.php` exercise it. Release packaging excludes `tests/`, so none of
 * this ships; the generated `hooks.json` at the plugin root does.
 *
 * The canonical contract of an emitted hook is the docblock at its emission site. A contract
 * docblock carries `@xfacets-stability`; every other site of the same name carries a reference
 * docblock ("This filter is documented in <file>."). The tags are listed in tests/tools/README.md.
 *
 * Every function here is pure over the `$sources` array (relative path => file contents), so the
 * tests can feed small in-memory plugin trees without touching the file system.
 */

declare(strict_types=1);

const XFACETS_HOOK_CONTRACT_SCHEMA = 1;

/** Hook API functions and the hook type they emit. */
const XFACETS_HOOK_CONTRACT_FUNCTIONS = array(
	'apply_filters'            => 'filter',
	'apply_filters_ref_array'  => 'filter',
	'apply_filters_deprecated' => 'filter',
	'do_action'                => 'action',
	'do_action_ref_array'      => 'action',
	'do_action_deprecated'     => 'action',
);

/** Hook API variants whose argument list the extractor cannot map to `@param` tags. */
const XFACETS_HOOK_CONTRACT_UNSUPPORTED_FUNCTIONS = array(
	'apply_filters_ref_array',
	'apply_filters_deprecated',
	'do_action_ref_array',
	'do_action_deprecated',
);

/** Name prefixes owned by this plugin. Everything else is a third-party/core invocation. */
const XFACETS_HOOK_CONTRACT_OWNED_PREFIXES = array( 'xfacets_', 'xfs_', 'xkit-' );

const XFACETS_HOOK_CONTRACT_STABILITY = array( 'public', 'advanced', 'internal', 'legacy' );
const XFACETS_HOOK_CONTRACT_BACKENDS  = array( 'managed', 'wordpress', 'none' );
const XFACETS_HOOK_CONTRACT_SURFACES  = array( 'page', 'rest', 'sync', 'admin', 'any' );
const XFACETS_HOOK_CONTRACT_JS_KINDS  = array( 'jquery-event', 'dom-event', 'wp-hooks-filter', 'dom-input-event' );

/** `@xfacets-*` tags accepted in PHP hook docblocks; anything else is reported as a typo. */
const XFACETS_HOOK_CONTRACT_PHP_TAGS = array(
	'@xfacets-stability',
	'@xfacets-backend',
	'@xfacets-surface',
	'@xfacets-inactive',
	'@xfacets-source-since',
	'@xfacets-dynamic-source',
	'@xfacets-inherited',
);

/** `@xfacets-*` tags accepted in browser contract comments. */
const XFACETS_HOOK_CONTRACT_JS_TAGS = array(
	'@xfacets-event',
	'@xfacets-kind',
	'@xfacets-stability',
	'@xfacets-limit',
	'@xfacets-source-since',
);

/** Characters of an owned browser name after `xfacets`: legacy `xfacets-a.b`, `xfacets_a` and native `xfacets:a`. */
const XFACETS_HOOK_CONTRACT_JS_NAME = 'xfacets[\\w.:\\-]*';

/** Modules whose `KEY: 'xfacets…'` members are canonical browser names: legacy jQuery and native. */
const XFACETS_HOOK_CONTRACT_JS_ENUMS = array( 'assets/vue/src/enums/events.js', 'assets/vue/src/public-events.js' );

/** Shape of a payload key in `@property {type} detail.<key>` and in a manifest `detail` entry. */
const XFACETS_HOOK_CONTRACT_DETAIL_KEY = '/^[A-Za-z_][A-Za-z0-9_]*$/';

/** Plugin header version of the first commit after the 1.0.x line was renumbered to 0.1.0. */
const XFACETS_HOOK_CONTRACT_VERSION_RESET_COMMIT = '1c23abdc';

/**
 * Read the plugin's production PHP and browser sources from disk.
 *
 * PHP: every `.php` file except `vendor/`, `tests/`, `node_modules/` and dot-directories, which
 * matches `git ls-files '*.php'` minus vendor and tests on a clean checkout. Browser: the
 * non-minified sources under `assets/vue/src`, `assets/js`, `assets/admin/js` and
 * `assets/wp-blocks/src`.
 *
 * @return array{php:array<string,string>,js:array<string,string>} Relative path => contents,
 *                                                                 sorted by path.
 */
function xfacets_hook_contract_read_sources( string $root ): array {
	$root    = rtrim( str_replace( '\\', '/', $root ), '/' );
	$sources = array(
		'php' => array(),
		'js'  => array(),
	);

	$directory = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS );
	$filter    = new RecursiveCallbackFilterIterator(
		$directory,
		static function ( SplFileInfo $file ) use ( $root ): bool {
			$relative = substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $root ) + 1 );
			foreach ( explode( '/', $relative ) as $segment ) {
				if ( str_starts_with( $segment, '.' ) || 'node_modules' === $segment ) {
					return false;
				}
			}

			return ! in_array( explode( '/', $relative )[0], array( 'vendor', 'tests' ), true );
		}
	);

	foreach ( new RecursiveIteratorIterator( $filter ) as $file ) {
		if ( ! $file->isFile() ) {
			continue;
		}

		$relative = substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $root ) + 1 );
		$contents = (string) file_get_contents( $file->getPathname() );

		if ( str_ends_with( $relative, '.php' ) ) {
			$sources['php'][ $relative ] = $contents;
		} elseif ( xfacets_hook_contract_is_js_source( $relative ) ) {
			$sources['js'][ $relative ] = $contents;
		}
	}

	ksort( $sources['php'], SORT_STRING );
	ksort( $sources['js'], SORT_STRING );

	return $sources;
}

/**
 * Whether a relative path is a browser source the browser contract scan reads.
 */
function xfacets_hook_contract_is_js_source( string $relative ): bool {
	if ( str_ends_with( $relative, '.min.js' ) ) {
		return false;
	}

	return 1 === preg_match( '#^assets/(vue/src|js|admin/js|wp-blocks/src)/.+\.(js|vue)$#', $relative );
}

/**
 * Read the `Version:` header of the main plugin file.
 */
function xfacets_hook_contract_plugin_version( array $php_sources, string $main_file = 'xfacets.php' ): string {
	if ( isset( $php_sources[ $main_file ] ) && preg_match( '/^[ \t\/*#@]*Version:\s*(\S+)/mi', $php_sources[ $main_file ], $match ) ) {
		return $match[1];
	}

	return '';
}

/**
 * Tokenize PHP into `[id, text, line]` triples; single-character tokens get id 0.
 *
 * @return list<array{0:int,1:string,2:int}>
 */
function xfacets_hook_contract_tokens( string $code ): array {
	$tokens = array();
	$line   = 1;

	foreach ( token_get_all( $code ) as $token ) {
		if ( is_array( $token ) ) {
			$tokens[] = array( $token[0], $token[1], $token[2] );
			$line     = $token[2] + substr_count( $token[1], "\n" );
			continue;
		}

		$tokens[] = array( 0, $token, $line );
	}

	return $tokens;
}

/**
 * Whether a token carries meaning (is not whitespace or a comment).
 */
function xfacets_hook_contract_significant( array $token ): bool {
	return ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
}

/**
 * Index of the next or previous significant token, or -1.
 */
function xfacets_hook_contract_step( array $tokens, int $index, int $direction ): int {
	for ( $i = $index + $direction; $i >= 0 && $i < count( $tokens ); $i += $direction ) {
		if ( xfacets_hook_contract_significant( $tokens[ $i ] ) ) {
			return $i;
		}
	}

	return -1;
}

/**
 * Whether a token opens or closes a bracket level.
 *
 * @return int 1 for an opener, -1 for a closer, 0 otherwise.
 */
function xfacets_hook_contract_bracket( array $token ): int {
	if ( in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE ), true ) ) {
		return 1;
	}

	if ( 0 !== $token[0] ) {
		return 0;
	}

	if ( in_array( $token[1], array( '(', '[', '{' ), true ) ) {
		return 1;
	}

	return in_array( $token[1], array( ')', ']', '}' ), true ) ? -1 : 0;
}

/**
 * Split the argument list that starts at the `(` token `$open` into arguments.
 *
 * Nested brackets, strings and comments are handled by the tokenizer, so a comma inside
 * `array( 'a', 'b' )`, inside a string literal or inside a comment never splits an argument.
 * A trailing comma does not create an empty argument.
 *
 * @return array{args:list<list<int>>,close:int} Significant token indexes per argument and the
 *                                               index of the closing `)`.
 */
function xfacets_hook_contract_arguments( array $tokens, int $open ): array {
	$args    = array();
	$current = array();
	$depth   = 0;

	for ( $i = $open; $i < count( $tokens ); $i++ ) {
		$bracket = xfacets_hook_contract_bracket( $tokens[ $i ] );
		$depth  += $bracket;

		if ( 1 === $depth && 1 === $bracket && $i === $open ) {
			continue;
		}

		if ( 0 === $depth ) {
			if ( ! empty( $current ) ) {
				$args[] = $current;
			}

			return array(
				'args'  => $args,
				'close' => $i,
			);
		}

		if ( 1 === $depth && 0 === $tokens[ $i ][0] && ',' === $tokens[ $i ][1] ) {
			$args[]  = $current;
			$current = array();
			continue;
		}

		if ( xfacets_hook_contract_significant( $tokens[ $i ] ) ) {
			$current[] = $i;
		}
	}

	return array(
		'args'  => $args,
		'close' => count( $tokens ) - 1,
	);
}

/**
 * Decode an argument that is exactly one constant string literal, or return null.
 */
function xfacets_hook_contract_literal( array $tokens, array $arg ): ?string {
	if ( 1 !== count( $arg ) || T_CONSTANT_ENCAPSED_STRING !== $tokens[ $arg[0] ][0] ) {
		return null;
	}

	$text  = $tokens[ $arg[0] ][1];
	$inner = substr( $text, 1, -1 );

	if ( "'" === $text[0] ) {
		return str_replace( array( "\\\\", "\\'" ), array( "\\", "'" ), $inner );
	}

	return stripcslashes( $inner );
}

/**
 * Source text of an argument with whitespace and comments removed.
 */
function xfacets_hook_contract_expression( array $tokens, array $arg ): string {
	return implode( '', array_map( static fn( int $i ): string => $tokens[ $i ][1], $arg ) );
}

/**
 * Enclosing class/function symbol for every token index.
 *
 * `Class::method`, `function`, `Class::method{closure}`, or '' at file scope.
 *
 * @return array{symbols:list<string>,classes:list<string>} Symbol and short enclosing class name
 *                                                          per token index.
 */
function xfacets_hook_contract_scopes( array $tokens ): array {
	$symbols = array();
	$classes = array();
	$stack   = array();
	$pending = null;
	$depth   = 0;

	foreach ( $tokens as $i => $token ) {
		$id = $token[0];

		if ( in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true ) ) {
			$previous = xfacets_hook_contract_step( $tokens, $i, -1 );
			if ( -1 === $previous || T_DOUBLE_COLON !== $tokens[ $previous ][0] ) {
				$next    = xfacets_hook_contract_step( $tokens, $i, 1 );
				$name    = -1 !== $next && T_STRING === $tokens[ $next ][0] ? $tokens[ $next ][1] : 'class@anonymous';
				$pending = array( 'class', $name );
			}
		} elseif ( T_FUNCTION === $id ) {
			$next = xfacets_hook_contract_step( $tokens, $i, 1 );
			if ( -1 !== $next && 0 === $tokens[ $next ][0] && '&' === $tokens[ $next ][1] ) {
				$next = xfacets_hook_contract_step( $tokens, $next, 1 );
			}
			$pending = -1 !== $next && T_STRING === $tokens[ $next ][0]
				? array( 'function', $tokens[ $next ][1] )
				: array( 'function', '{closure}' );
		} elseif ( 0 === $id && ';' === $token[1] && null !== $pending && 'function' === $pending[0] ) {
			$pending = null;
		}

		$bracket = xfacets_hook_contract_bracket( $token );
		if ( 1 === $bracket ) {
			++$depth;
			if ( null !== $pending && ( T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id || '{' === $token[1] ) ) {
				$stack[] = array( $pending[0], $pending[1], $depth );
				$pending = null;
			}
		} elseif ( -1 === $bracket ) {
			if ( ! empty( $stack ) && end( $stack )[2] === $depth ) {
				array_pop( $stack );
			}
			--$depth;
		}

		$symbol = '';
		$class  = '';
		foreach ( $stack as $scope ) {
			if ( 'class' === $scope[0] ) {
				$symbol = $scope[1];
				$class  = $scope[1];
			} elseif ( '{closure}' === $scope[1] ) {
				$symbol .= '{closure}';
			} else {
				$symbol .= ( '' !== $symbol && ! str_ends_with( $symbol, '}' ) ? '::' : '' ) . $scope[1];
			}
		}

		$symbols[] = $symbol;
		$classes[] = $class;
	}

	return array(
		'symbols' => $symbols,
		'classes' => $classes,
	);
}

/**
 * Short (unqualified) class name from a name token.
 */
function xfacets_hook_contract_short_name( string $name ): string {
	$parts = explode( '\\', $name );

	return (string) end( $parts );
}

/**
 * The docblock that documents the hook call whose name token is at `$index`, or null.
 *
 * Walks back within the same statement only: it stops at `;`, `{`, `}`, an open tag or another
 * hook call. A method or class docblock therefore never documents a hook inside the method body,
 * and in `array( 'a' => apply_filters( … ), 'b' => apply_filters( … ) )` each call only sees its
 * own docblock. A docblock that is not a hook contract (an inline `@var`, say) is returned too,
 * so the caller reports a missing contract instead of looking further back.
 *
 * @return array{text:string,line:int}|null
 */
function xfacets_hook_contract_call_doc( array $tokens, int $index ): ?array {
	for ( $i = $index - 1; $i >= 0; $i-- ) {
		$token = $tokens[ $i ];

		if ( T_DOC_COMMENT === $token[0] ) {
			return array(
				'text' => $token[1],
				'line' => $token[2],
			);
		}

		if ( in_array( $token[0], array( T_OPEN_TAG, T_CLOSE_TAG, T_OPEN_TAG_WITH_ECHO ), true ) ) {
			return null;
		}

		if ( 0 === $token[0] && in_array( $token[1], array( ';', '{', '}' ), true ) ) {
			return null;
		}

		if ( in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
			return null;
		}

		if ( xfacets_hook_contract_is_call( $tokens, $i ) ) {
			return null;
		}
	}

	return null;
}

/**
 * Hook API function name if the token at `$index` starts a hook call, else null.
 */
function xfacets_hook_contract_call_function( array $tokens, int $index ): ?string {
	$token = $tokens[ $index ];

	if ( T_STRING === $token[0] ) {
		$name = strtolower( $token[1] );
	} elseif ( T_NAME_FULLY_QUALIFIED === $token[0] ) {
		$name = strtolower( ltrim( $token[1], '\\' ) );
	} else {
		return null;
	}

	if ( ! isset( XFACETS_HOOK_CONTRACT_FUNCTIONS[ $name ] ) ) {
		return null;
	}

	$previous = xfacets_hook_contract_step( $tokens, $index, -1 );
	if ( -1 !== $previous && in_array( $tokens[ $previous ][0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST ), true ) ) {
		return null;
	}

	$next = xfacets_hook_contract_step( $tokens, $index, 1 );
	if ( -1 === $next || 0 !== $tokens[ $next ][0] || '(' !== $tokens[ $next ][1] ) {
		return null;
	}

	return $name;
}

/**
 * Whether the token at `$index` starts a hook call.
 */
function xfacets_hook_contract_is_call( array $tokens, int $index ): bool {
	return null !== xfacets_hook_contract_call_function( $tokens, $index );
}

/**
 * Extract hook calls, `new` expressions, constructor assignments and class docblocks from one
 * PHP file.
 *
 * @return array{calls:list<array>,news:list<array>,classes:array<string,array>}
 */
function xfacets_hook_contract_scan_php( string $file, string $code ): array {
	$tokens = xfacets_hook_contract_tokens( $code );
	$scopes = xfacets_hook_contract_scopes( $tokens );
	$result = array(
		'calls'   => array(),
		'news'    => array(),
		'classes' => array(),
	);

	foreach ( $tokens as $i => $token ) {
		$function = xfacets_hook_contract_call_function( $tokens, $i );

		if ( null !== $function ) {
			$open    = xfacets_hook_contract_step( $tokens, $i, 1 );
			$parsed  = xfacets_hook_contract_arguments( $tokens, $open );
			$args    = $parsed['args'];
			$name    = isset( $args[0] ) ? xfacets_hook_contract_literal( $tokens, $args[0] ) : null;
			$spread  = false;
			foreach ( $args as $arg ) {
				$spread = $spread || T_ELLIPSIS === $tokens[ $arg[0] ][0];
			}

			$result['calls'][] = array(
				'file'       => $file,
				'line'       => $token[2],
				'symbol'     => $scopes['symbols'][ $i ],
				'class'      => $scopes['classes'][ $i ],
				'function'   => $function,
				'type'       => XFACETS_HOOK_CONTRACT_FUNCTIONS[ $function ],
				'name'       => $name,
				'expression' => isset( $args[0] ) ? xfacets_hook_contract_expression( $tokens, $args[0] ) : '',
				'arguments'  => max( 0, count( $args ) - 1 ),
				'spread'     => $spread,
				'doc'        => xfacets_hook_contract_call_doc( $tokens, $i ),
			);
			continue;
		}

		if ( T_NEW === $token[0] ) {
			$class_index = xfacets_hook_contract_step( $tokens, $i, 1 );
			if ( -1 === $class_index || ! in_array( $tokens[ $class_index ][0], array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ), true ) ) {
				continue;
			}
			$open = xfacets_hook_contract_step( $tokens, $class_index, 1 );
			if ( -1 === $open || '(' !== $tokens[ $open ][1] ) {
				continue;
			}

			$parsed   = xfacets_hook_contract_arguments( $tokens, $open );
			$literals = array();
			foreach ( $parsed['args'] as $arg ) {
				$literals[] = xfacets_hook_contract_literal( $tokens, $arg );
			}

			$result['news'][] = array(
				'file'     => $file,
				'line'     => $token[2],
				'symbol'   => $scopes['symbols'][ $i ],
				'class'    => xfacets_hook_contract_short_name( $tokens[ $class_index ][1] ),
				'literals' => $literals,
			);
			continue;
		}

		if ( in_array( $token[0], array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true ) ) {
			$name_index = xfacets_hook_contract_step( $tokens, $i, 1 );
			$previous   = xfacets_hook_contract_step( $tokens, $i, -1 );
			if ( -1 === $name_index || T_STRING !== $tokens[ $name_index ][0] || ( -1 !== $previous && T_DOUBLE_COLON === $tokens[ $previous ][0] ) ) {
				continue;
			}

			$result['classes'][ $tokens[ $name_index ][1] ] = xfacets_hook_contract_scan_class( $file, $tokens, $scopes, $i, $tokens[ $name_index ][1] );
		}
	}

	return $result;
}

/**
 * Class docblock, `$object_type` default, constructor parameters and `$this->prop =`
 * assignments of one class.
 */
function xfacets_hook_contract_scan_class( string $file, array $tokens, array $scopes, int $class_index, string $name ): array {
	$doc = null;
	for ( $i = $class_index - 1; $i >= 0; $i-- ) {
		if ( T_DOC_COMMENT === $tokens[ $i ][0] ) {
			$doc = $tokens[ $i ][1];
			break;
		}
		if ( xfacets_hook_contract_significant( $tokens[ $i ] ) && ! in_array( $tokens[ $i ][0], array( T_ABSTRACT, T_FINAL, T_READONLY ), true ) ) {
			break;
		}
	}

	$class = array(
		'file'        => $file,
		'doc'         => $doc,
		'object_type' => null,
		'params'      => array(),
		'assignments' => array(),
	);

	for ( $i = $class_index; $i < count( $tokens ); $i++ ) {
		if ( $scopes['classes'][ $i ] !== $name ) {
			continue;
		}

		$token = $tokens[ $i ];

		// The property declaration in the class body, not an assignment inside a method.
		if ( T_VARIABLE === $token[0] && '$object_type' === $token[1] && $scopes['symbols'][ $i ] === $name ) {
			$equals = xfacets_hook_contract_step( $tokens, $i, 1 );
			$value  = -1 !== $equals && '=' === $tokens[ $equals ][1] ? xfacets_hook_contract_step( $tokens, $equals, 1 ) : -1;
			if ( -1 !== $value && T_CONSTANT_ENCAPSED_STRING === $tokens[ $value ][0] ) {
				$class['object_type'] = xfacets_hook_contract_literal( $tokens, array( $value ) );
			}
		}

		if ( T_FUNCTION === $token[0] ) {
			$fn_name = xfacets_hook_contract_step( $tokens, $i, 1 );
			if ( -1 !== $fn_name && '__construct' === strtolower( $tokens[ $fn_name ][1] ) ) {
				$open = xfacets_hook_contract_step( $tokens, $fn_name, 1 );
				foreach ( xfacets_hook_contract_arguments( $tokens, $open )['args'] as $param ) {
					$variable = '';
					foreach ( $param as $p ) {
						if ( T_VARIABLE === $tokens[ $p ][0] ) {
							$variable = $tokens[ $p ][1];
							break;
						}
					}
					$class['params'][] = $variable;
				}
			}
		}

		// `$this->prop = <expression>;` anywhere in the class: record the right-hand side.
		if ( T_VARIABLE === $token[0] && '$this' === $token[1] ) {
			$arrow = xfacets_hook_contract_step( $tokens, $i, 1 );
			$prop  = -1 !== $arrow && T_OBJECT_OPERATOR === $tokens[ $arrow ][0] ? xfacets_hook_contract_step( $tokens, $arrow, 1 ) : -1;
			$eq    = -1 !== $prop && T_STRING === $tokens[ $prop ][0] ? xfacets_hook_contract_step( $tokens, $prop, 1 ) : -1;
			if ( -1 === $eq || 0 !== $tokens[ $eq ][0] || '=' !== $tokens[ $eq ][1] ) {
				continue;
			}

			$expression = '';
			for ( $j = $eq + 1; $j < count( $tokens ) && ';' !== $tokens[ $j ][1]; $j++ ) {
				if ( xfacets_hook_contract_significant( $tokens[ $j ] ) ) {
					$expression .= (string) preg_replace( '/\s+/', '', $tokens[ $j ][1] );
				}
			}

			$class['assignments'][] = array(
				'property'   => $tokens[ $prop ][1],
				'symbol'     => $scopes['symbols'][ $i ],
				'expression' => $expression,
			);
		}
	}

	return $class;
}

/**
 * Parse a docblock into summary, description and tags.
 *
 * Lines that do not start with a tag continue the previous tag. Inside a `@param` whose value
 * has an open `{`, WordPress hash-notation `@type` lines are continuation lines too.
 *
 * @return array{summary:string,description:string,tags:list<array{0:string,1:string}>}
 */
function xfacets_hook_contract_parse_doc( string $doc ): array {
	$body       = preg_replace( array( '#^\s*/\*\*#', '#\*/\s*$#' ), '', $doc );
	$paragraphs = array( array() );
	$tags       = array();

	foreach ( preg_split( '/\R/', (string) $body ) as $raw ) {
		$line = trim( (string) preg_replace( '/^\s*\*?/', '', $raw ) );

		$open_hash = ! empty( $tags ) && '@param' === $tags[ count( $tags ) - 1 ][0]
			&& substr_count( $tags[ count( $tags ) - 1 ][1], '{' ) > substr_count( $tags[ count( $tags ) - 1 ][1], '}' );

		if ( str_starts_with( $line, '@' ) && ! $open_hash ) {
			$parts  = preg_split( '/\s+/', $line, 2 );
			$tags[] = array( $parts[0], trim( $parts[1] ?? '' ) );
			continue;
		}

		if ( ! empty( $tags ) ) {
			if ( '' !== $line ) {
				$last          = count( $tags ) - 1;
				$tags[ $last ][1] = trim( $tags[ $last ][1] . ' ' . $line );
			}
			continue;
		}

		if ( '' === $line ) {
			if ( ! empty( end( $paragraphs ) ) ) {
				$paragraphs[] = array();
			}
			continue;
		}

		$paragraphs[ count( $paragraphs ) - 1 ][] = $line;
	}

	$texts = array_values(
		array_filter(
			array_map( static fn( array $lines ): string => implode( ' ', $lines ), $paragraphs ),
			static fn( string $text ): bool => '' !== $text
		)
	);

	return array(
		'summary'     => $texts[0] ?? '',
		'description' => implode( "\n\n", array_slice( $texts, 1 ) ),
		'tags'        => $tags,
	);
}

/**
 * Values of one tag, in docblock order.
 *
 * @return list<string>
 */
function xfacets_hook_contract_tag_values( array $parsed, string $tag ): array {
	$values = array();
	foreach ( $parsed['tags'] as $entry ) {
		if ( $tag === $entry[0] ) {
			$values[] = $entry[1];
		}
	}

	return $values;
}

/**
 * Split `<type> $name description` (or `<type> description` for `@return`).
 *
 * The type may contain spaces inside brackets, as in `array{limit: int, window: int}`.
 *
 * @return array{type:string,name:string,description:string}
 */
function xfacets_hook_contract_parse_typed( string $value, bool $named ): array {
	$depth  = 0;
	$length = strlen( $value );
	$end    = $length;

	for ( $i = 0; $i < $length; $i++ ) {
		$char = $value[ $i ];
		if ( str_contains( '<{([', $char ) ) {
			++$depth;
		} elseif ( str_contains( '>})]', $char ) ) {
			--$depth;
		} elseif ( 0 === $depth && ctype_space( $char ) ) {
			$end = $i;
			break;
		}
	}

	$type = substr( $value, 0, $end );
	$rest = trim( substr( $value, $end ) );
	$name = '';

	if ( $named && preg_match( '/^(&?(?:\.\.\.)?\$\w+)\s*(.*)$/s', $rest, $match ) ) {
		$name = $match[1];
		$rest = trim( $match[2] );
	}

	return array(
		'type'        => $type,
		'name'        => $name,
		'description' => $rest,
	);
}

/**
 * Split a comma-separated tag value into trimmed, non-empty tokens.
 *
 * @return list<string>
 */
function xfacets_hook_contract_list( string $value ): array {
	return array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), static fn( string $item ): bool => '' !== $item ) );
}

/**
 * Whether a hook name belongs to this plugin.
 */
function xfacets_hook_contract_is_owned( string $name ): bool {
	foreach ( XFACETS_HOOK_CONTRACT_OWNED_PREFIXES as $prefix ) {
		if ( str_starts_with( $name, $prefix ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Classify a call docblock: a full contract, a reference to the contract elsewhere, or neither.
 *
 * @return array{kind:string,target:string,reference_type:string}
 */
function xfacets_hook_contract_doc_kind( ?array $doc ): array {
	if ( null === $doc ) {
		return array(
			'kind'           => 'none',
			'target'         => '',
			'reference_type' => '',
		);
	}

	if ( preg_match( '/This (filter|action) is documented in ([^\s*]+?)\.?\s*(?:\*\/|\n|$)/', $doc['text'], $match ) ) {
		return array(
			'kind'           => 'reference',
			'target'         => $match[2],
			'reference_type' => $match[1],
		);
	}

	return array(
		'kind'           => str_contains( $doc['text'], '@xfacets-stability' ) ? 'contract' : 'none',
		'target'         => '',
		'reference_type' => '',
	);
}

/**
 * Add one validation error.
 */
function xfacets_hook_contract_error( array &$errors, string $code, string $where, string $message ): void {
	$errors[] = array(
		'code'    => $code,
		'where'   => $where,
		'message' => $message,
	);
}

/**
 * The introducing `@since` value of a contract: a release version (with any note), the literal
 * `Unknown`, or null when the tag is missing, which is an error.
 *
 * `Unknown` is the WordPress inline-documentation value for an introduction version that cannot
 * be determined. It never establishes release availability: see
 * xfacets_hook_contract_release_version(). Later `@since` lines record changes and must be versions.
 */
function xfacets_hook_contract_since( array $parsed, string $where, array &$errors ): ?string {
	$values = xfacets_hook_contract_tag_values( $parsed, '@since' );

	if ( empty( $values ) ) {
		xfacets_hook_contract_error( $errors, 'missing-since', $where, 'A contract needs @since: the first release version, or "Unknown" when it cannot be established.' );

		return null;
	}

	foreach ( $values as $index => $value ) {
		if ( ( 0 !== $index || 'Unknown' !== $value ) && ! preg_match( '/^\d+\.\d+\.\d+(\s|$)/', $value ) ) {
			xfacets_hook_contract_error( $errors, 'invalid-since', $where, '@since must be an exact released version, or exactly "Unknown" for the introduction; found: ' . $value );
		}
	}

	return $values[0];
}

/**
 * Release version a manifest `since` value establishes; null for a missing or `Unknown` value.
 *
 * @param mixed $since Manifest `since` value.
 */
function xfacets_hook_contract_release_version( $since ): ?string {
	return is_string( $since ) && preg_match( '/^(\d+\.\d+\.\d+)(\s|$)/', $since, $match ) ? $match[1] : null;
}

/**
 * Validate and normalize the contract docblock of one emission site.
 *
 * In a docblock that documents several names (a dynamic site), `@xfacets-stability` and
 * `@xfacets-inactive` may start with one of those names to apply to that name only.
 *
 * @param array    $call   Extracted call.
 * @param string[] $names  Hook names the docblock documents (one, or the resolved dynamic set).
 * @param string   $for    The name whose contract is being built; '' to validate tags only.
 * @return array Contract fields for `$for`, plus per-name notes.
 */
function xfacets_hook_contract_parse_contract( array $call, array $names, array &$errors, string $for = '' ): array {
	$where  = $call['file'] . ':' . $call['line'];
	$parsed = xfacets_hook_contract_parse_doc( $call['doc']['text'] );

	foreach ( $parsed['tags'] as $entry ) {
		if ( str_starts_with( $entry[0], '@xfacets-' ) && ! in_array( $entry[0], XFACETS_HOOK_CONTRACT_PHP_TAGS, true ) ) {
			xfacets_hook_contract_error( $errors, 'unknown-tag', $where, 'Unknown tag ' . $entry[0] . '.' );
		}
	}

	if ( '' === $parsed['summary'] ) {
		xfacets_hook_contract_error( $errors, 'missing-summary', $where, 'The contract docblock has no summary line.' );
	}

	$per_name = static function ( string $tag ) use ( $parsed, $names ): array {
		$values = array(
			''    => array(),
			'by'  => array(),
		);
		foreach ( xfacets_hook_contract_tag_values( $parsed, $tag ) as $value ) {
			$parts = preg_split( '/\s+/', $value, 2 );
			if ( count( $names ) > 1 && in_array( $parts[0], $names, true ) ) {
				$values['by'][ $parts[0] ][] = trim( $parts[1] ?? '' );
			} else {
				$values[''][] = $value;
			}
		}

		return $values;
	};

	$stabilities = $per_name( '@xfacets-stability' );
	$valid       = 1 === count( $stabilities[''] ) && in_array( $stabilities[''][0], XFACETS_HOOK_CONTRACT_STABILITY, true );
	foreach ( $stabilities['by'] as $values ) {
		$valid = $valid && 1 === count( $values ) && in_array( $values[0], XFACETS_HOOK_CONTRACT_STABILITY, true );
	}
	if ( ! $valid ) {
		xfacets_hook_contract_error( $errors, 'invalid-stability', $where, 'Exactly one @xfacets-stability of ' . implode( '|', XFACETS_HOOK_CONTRACT_STABILITY ) . ' is required (plus at most one per documented name).' );
	}
	$stability = $stabilities['by'][ $for ][0] ?? $stabilities[''][0] ?? '';

	$is_internal = ! empty( xfacets_hook_contract_tag_values( $parsed, '@internal' ) );
	$all         = array_merge( $stabilities[''], ...array_values( $stabilities['by'] ) );
	if ( in_array( 'internal', $all, true ) !== $is_internal ) {
		xfacets_hook_contract_error( $errors, 'internal-tag', $where, '@internal is required with, and only with, @xfacets-stability internal.' );
	}

	$inactive_tags = $per_name( '@xfacets-inactive' );
	$inactive      = array_merge( $inactive_tags[''], $inactive_tags['by'][ $for ] ?? array() );

	$lists = array();
	foreach ( array(
		'@xfacets-backend' => XFACETS_HOOK_CONTRACT_BACKENDS,
		'@xfacets-surface' => XFACETS_HOOK_CONTRACT_SURFACES,
	) as $tag => $allowed ) {
		$values = xfacets_hook_contract_tag_values( $parsed, $tag );
		$list   = 1 === count( $values ) ? xfacets_hook_contract_list( $values[0] ) : array();
		if ( empty( $list ) || array_diff( $list, $allowed ) ) {
			xfacets_hook_contract_error( $errors, 'invalid-scope', $where, 'Exactly one ' . $tag . ' with a comma-separated list of ' . implode( '|', $allowed ) . ' is required.' );
		}
		if ( in_array( 'none', $list, true ) && count( $list ) > 1 || in_array( 'any', $list, true ) && count( $list ) > 1 ) {
			xfacets_hook_contract_error( $errors, 'invalid-scope', $where, $tag . ' cannot combine none/any with other values.' );
		}
		$lists[ $tag ] = $list;
	}

	$params = array();
	foreach ( xfacets_hook_contract_tag_values( $parsed, '@param' ) as $value ) {
		$param = xfacets_hook_contract_parse_typed( $value, true );
		if ( '' === $param['type'] || '' === $param['name'] ) {
			xfacets_hook_contract_error( $errors, 'invalid-param', $where, 'Malformed @param: ' . $value );
		}
		$params[] = $param;
	}

	if ( count( $params ) !== $call['arguments'] ) {
		xfacets_hook_contract_error(
			$errors,
			'signature-mismatch',
			$where,
			sprintf( 'The contract documents %d @param tags but the call passes %d arguments after the hook name.', count( $params ), $call['arguments'] )
		);
	}

	$returns = xfacets_hook_contract_tag_values( $parsed, '@return' );
	$return  = null;
	if ( 'filter' === $call['type'] ) {
		if ( 1 !== count( $returns ) ) {
			xfacets_hook_contract_error( $errors, 'invalid-return', $where, 'A filter contract needs exactly one @return.' );
		} else {
			$return = xfacets_hook_contract_parse_typed( $returns[0], false );
			unset( $return['name'] );
		}
	} elseif ( ! empty( $returns ) ) {
		xfacets_hook_contract_error( $errors, 'invalid-return', $where, 'An action contract has no @return.' );
	}

	$since = xfacets_hook_contract_since( $parsed, $where, $errors );

	$source_since = array();
	foreach ( xfacets_hook_contract_tag_values( $parsed, '@xfacets-source-since' ) as $value ) {
		if ( ! preg_match( '/^(\d+\.\d+\.\d+)\s+([0-9a-f]{8,40})(?:\s+(\S+))?$/', $value, $match ) ) {
			xfacets_hook_contract_error( $errors, 'invalid-source-since', $where, '@xfacets-source-since needs "<header version> <commit> [<hook name>]", found: ' . $value );
			continue;
		}
		$for = $match[3] ?? '';
		if ( '' === $for && 1 !== count( $names ) ) {
			xfacets_hook_contract_error( $errors, 'invalid-source-since', $where, '@xfacets-source-since must name the hook when a docblock documents several hooks.' );
			continue;
		}
		$for = '' === $for ? ( $names[0] ?? '' ) : $for;
		if ( ! in_array( $for, $names, true ) || isset( $source_since[ $for ] ) ) {
			xfacets_hook_contract_error( $errors, 'invalid-source-since', $where, '@xfacets-source-since names a hook this docblock does not document, or names it twice: ' . $for );
			continue;
		}
		$source_since[ $for ] = array(
			'version' => $match[1],
			'commit'  => $match[2],
		);
	}

	$notes = array();
	foreach ( xfacets_hook_contract_tag_values( $parsed, '@hook' ) as $value ) {
		$parts                = preg_split( '/\s+/', $value, 2 );
		$notes[ $parts[0] ] = trim( $parts[1] ?? '' );
	}

	$deprecated = xfacets_hook_contract_tag_values( $parsed, '@deprecated' );

	return array(
		'type'         => $call['type'],
		'stability'    => $stability,
		'backend'      => $lists['@xfacets-backend'],
		'surface'      => $lists['@xfacets-surface'],
		'summary'      => $parsed['summary'],
		'description'  => $parsed['description'],
		'params'       => $params,
		'return'       => $return,
		'since'        => $since,
		'deprecated'   => $deprecated[0] ?? null,
		'source_since' => $source_since,
		'notes'        => $notes,
		'dynamic'      => xfacets_hook_contract_tag_values( $parsed, '@xfacets-dynamic-source' ),
		'inactive'     => $inactive,
	);
}

/**
 * Resolve the hook names of a dynamic emission site from its `@xfacets-dynamic-source` tag.
 *
 * The tag `<Class>::__construct() $param` is verified, not trusted: the site must be inside that
 * class, its name expression must be `$this-><prop>`, `<prop>` must be assigned only once, in
 * the constructor, as `$param` or `(string) $param` (any other expression, such as a
 * concatenation or a function call, could change the emitted name and is rejected), and every
 * `new <Class>(…)` in production source must pass a string literal at that parameter's position.
 * The literals are then exactly the emitted names.
 *
 * @return array{names:list<string>,declared_at:list<array{name:string,file:string,symbol:string}>,source:string}|null
 */
function xfacets_hook_contract_resolve_dynamic( array $call, array $tags, array $scan, array &$errors ): ?array {
	$where = $call['file'] . ':' . $call['line'];

	if ( 1 !== count( $tags ) || ! preg_match( '/^(\w+)::__construct\(\)\s+(\$\w+)$/', $tags[0], $match ) ) {
		xfacets_hook_contract_error( $errors, 'unresolved-dynamic', $where, 'Dynamic hook name ' . $call['expression'] . ' needs one "@xfacets-dynamic-source <Class>::__construct() $param" tag.' );

		return null;
	}

	list( , $class_name, $param ) = $match;
	$class = $scan['classes'][ $class_name ] ?? null;

	if ( null === $class || $call['class'] !== $class_name ) {
		xfacets_hook_contract_error( $errors, 'unresolved-dynamic', $where, 'The emission site is not inside class ' . $class_name . '.' );

		return null;
	}

	if ( ! preg_match( '/^\$this->(\w+)$/', $call['expression'], $property ) ) {
		xfacets_hook_contract_error( $errors, 'unresolved-dynamic', $where, 'Only a $this-><property> hook name can be resolved, found ' . $call['expression'] . '.' );

		return null;
	}

	$assignments = array_values( array_filter( $class['assignments'], static fn( array $a ): bool => $a['property'] === $property[1] ) );
	if ( 1 !== count( $assignments ) || $class_name . '::__construct' !== $assignments[0]['symbol'] ) {
		xfacets_hook_contract_error( $errors, 'unresolved-dynamic', $where, '$this->' . $property[1] . ' must be assigned exactly once, in ' . $class_name . '::__construct().' );

		return null;
	}

	if ( ! in_array( $assignments[0]['expression'], array( $param, '(string)' . $param ), true ) ) {
		xfacets_hook_contract_error(
			$errors,
			'unresolved-dynamic',
			$where,
			'$this->' . $property[1] . ' is assigned from `' . $assignments[0]['expression'] . '`. Only a direct `' . $param . '` or `(string) ' . $param . '` assignment preserves the constructor literal as the emitted name; resolve other transformations by hand or restructure the declaration.'
		);

		return null;
	}

	$position = array_search( $param, $class['params'], true );
	if ( false === $position ) {
		xfacets_hook_contract_error( $errors, 'unresolved-dynamic', $where, $class_name . '::__construct() has no parameter ' . $param . '.' );

		return null;
	}

	$names       = array();
	$declared_at = array();
	foreach ( $scan['news'] as $new ) {
		if ( $new['class'] !== $class_name ) {
			continue;
		}
		$literal = $new['literals'][ $position ] ?? null;
		if ( null === $literal ) {
			xfacets_hook_contract_error( $errors, 'unresolved-dynamic', $new['file'] . ':' . $new['line'], 'new ' . $class_name . '() must pass a string literal for ' . $param . ' so the hook name can be resolved.' );
			continue;
		}
		$names[]       = $literal;
		$declared_at[] = array(
			'name'   => $literal,
			'file'   => $new['file'],
			'symbol' => $new['symbol'],
		);
	}

	if ( empty( $names ) ) {
		xfacets_hook_contract_error( $errors, 'unresolved-dynamic', $where, 'No new ' . $class_name . '() call resolves ' . $param . '.' );

		return null;
	}

	return array(
		'names'       => $names,
		'declared_at' => $declared_at,
		'source'      => $tags[0],
	);
}

/**
 * Merge per-file scans into one.
 */
function xfacets_hook_contract_scan_all( array $php_sources ): array {
	$scan = array(
		'calls'   => array(),
		'news'    => array(),
		'classes' => array(),
	);

	foreach ( $php_sources as $file => $code ) {
		$file_scan       = xfacets_hook_contract_scan_php( $file, $code );
		$scan['calls']   = array_merge( $scan['calls'], $file_scan['calls'] );
		$scan['news']    = array_merge( $scan['news'], $file_scan['news'] );
		$scan['classes'] = array_merge( $scan['classes'], $file_scan['classes'] );
	}

	return $scan;
}

/**
 * Analyse plugin sources: validate every contract and build the manifest.
 *
 * @param array{php:array<string,string>,js:array<string,string>} $sources Relative path => code.
 * @return array{manifest:array,errors:list<array{code:string,where:string,message:string}>,stats:array}
 */
function xfacets_hook_contract_analyse( array $sources, string $main_file = 'xfacets.php' ): array {
	// Output must not depend on the order files were read in.
	ksort( $sources['php'], SORT_STRING );
	ksort( $sources['js'], SORT_STRING );

	$errors = array();
	$scan   = xfacets_hook_contract_scan_all( $sources['php'] );
	$hooks  = array();
	$third  = array();
	$stats  = array(
		'php_files'             => count( $sources['php'] ),
		'owned_literal_sites'   => 0,
		'owned_literal_names'   => 0,
		'dynamic_sites'         => 0,
		'dynamic_names'         => 0,
		'owned_sites'           => 0,
		'owned_names'           => 0,
		'third_party_sites'     => 0,
	);

	$literal_names = array();

	// Pass 1: sites, grouped by resolved name.
	$sites_by_name = array();
	foreach ( $scan['calls'] as $call ) {
		$where = $call['file'] . ':' . $call['line'];
		$doc   = xfacets_hook_contract_doc_kind( $call['doc'] );

		if ( null !== $call['name'] && ! xfacets_hook_contract_is_owned( $call['name'] ) ) {
			$third[] = array(
				'name'   => $call['name'],
				'type'   => $call['type'],
				'file'   => $call['file'],
				'symbol' => $call['symbol'],
			);
			++$stats['third_party_sites'];
			continue;
		}

		if ( in_array( $call['function'], XFACETS_HOOK_CONTRACT_UNSUPPORTED_FUNCTIONS, true ) ) {
			xfacets_hook_contract_error( $errors, 'unsupported-call', $where, $call['function'] . '() is not supported by the hook contract extractor yet.' );
			continue;
		}

		if ( $call['spread'] ) {
			xfacets_hook_contract_error( $errors, 'unsupported-call', $where, 'A spread (...) argument hides the hook signature.' );
			continue;
		}

		$names   = array();
		$dynamic = null;
		$parsed  = null;

		if ( null !== $call['name'] ) {
			$names[] = $call['name'];
			++$stats['owned_literal_sites'];
			$literal_names[ $call['name'] ] = true;
		} else {
			++$stats['dynamic_sites'];
			if ( 'contract' !== $doc['kind'] ) {
				xfacets_hook_contract_error( $errors, 'unresolved-dynamic', $where, 'Dynamic hook name ' . $call['expression'] . ' has no contract docblock declaring the names it emits.' );
				continue;
			}
			// Validation findings are reported once, in pass 2; only the tags are needed here.
			$ignored = array();
			$parsed  = xfacets_hook_contract_parse_contract( $call, array(), $ignored );
			$dynamic = xfacets_hook_contract_resolve_dynamic( $call, $parsed['dynamic'], $scan, $errors );
			if ( null === $dynamic ) {
				continue;
			}
			$names    = $dynamic['names'];
			$declared = array_keys( $parsed['notes'] );
			$missing  = array_diff( $names, $declared );
			$extra    = array_diff( $declared, $names );
			if ( $missing || $extra ) {
				xfacets_hook_contract_error(
					$errors,
					'dynamic-declaration',
					$where,
					'The @hook tags must list exactly the resolved names.'
					. ( $missing ? ' Undeclared: ' . implode( ', ', $missing ) . '.' : '' )
					. ( $extra ? ' Not emitted: ' . implode( ', ', $extra ) . '.' : '' )
				);
			}
			$stats['dynamic_names'] += count( array_unique( $names ) );
		}

		foreach ( $names as $name ) {
			if ( ! xfacets_hook_contract_is_owned( $name ) ) {
				xfacets_hook_contract_error( $errors, 'unowned-dynamic', $where, 'Resolved dynamic name ' . $name . ' does not use an owned prefix.' );
			}
			$sites_by_name[ $name ][] = array(
				'call'    => $call,
				'doc'     => $doc,
				'dynamic' => $dynamic,
			);
		}
	}

	$stats['owned_literal_names'] = count( $literal_names );

	// Pass 2: one contract per name, references must point at it, signatures must agree.
	ksort( $sites_by_name, SORT_STRING );
	foreach ( $sites_by_name as $name => $entries ) {
		$contracts  = array_values( array_filter( $entries, static fn( array $e ): bool => 'contract' === $e['doc']['kind'] ) );
		$references = array_values( array_filter( $entries, static fn( array $e ): bool => 'reference' === $e['doc']['kind'] ) );

		foreach ( $entries as $entry ) {
			if ( 'none' === $entry['doc']['kind'] ) {
				xfacets_hook_contract_error(
					$errors,
					'missing-contract',
					$entry['call']['file'] . ':' . $entry['call']['line'],
					$name . ' has no contract docblock (@xfacets-stability …) or reference docblock ("This ' . $entry['call']['type'] . ' is documented in <file>.") at this site.'
				);
			}
		}

		if ( count( $contracts ) > 1 ) {
			xfacets_hook_contract_error(
				$errors,
				'duplicate-contract',
				$name,
				'Conflicting duplicate contract docblocks at ' . implode( ', ', array_map( static fn( array $e ): string => $e['call']['file'] . ':' . $e['call']['line'], $contracts ) ) . '. Keep one and make the others reference it.'
			);
			continue;
		}

		if ( empty( $contracts ) ) {
			if ( ! empty( $references ) ) {
				xfacets_hook_contract_error( $errors, 'orphan-reference', $name, 'Every site references a contract, but no site carries one.' );
			}
			continue;
		}

		$primary  = $contracts[0];
		$call     = $primary['call'];
		$contract = xfacets_hook_contract_parse_contract( $call, null !== $primary['dynamic'] ? $primary['dynamic']['names'] : array( $name ), $errors, $name );

		foreach ( $contract['notes'] as $hook_tag => $note ) {
			if ( null === $primary['dynamic'] && $hook_tag !== $name ) {
				xfacets_hook_contract_error( $errors, 'hook-tag-mismatch', $call['file'] . ':' . $call['line'], '@hook ' . $hook_tag . ' does not match the emitted name ' . $name . '.' );
			}
		}

		if ( null === $primary['dynamic'] && ! empty( $contract['dynamic'] ) ) {
			xfacets_hook_contract_error( $errors, 'hook-tag-mismatch', $call['file'] . ':' . $call['line'], '@xfacets-dynamic-source is only valid at a dynamic emission site.' );
		}

		$sites = array();
		foreach ( $entries as $entry ) {
			$site_call = $entry['call'];
			$where     = $site_call['file'] . ':' . $site_call['line'];

			if ( $site_call['type'] !== $call['type'] ) {
				xfacets_hook_contract_error( $errors, 'type-mismatch', $where, $name . ' is emitted as a ' . $site_call['type'] . ' here and as a ' . $call['type'] . ' at the contract site.' );
			}

			if ( $site_call['arguments'] !== count( $contract['params'] ) ) {
				xfacets_hook_contract_error(
					$errors,
					'signature-mismatch',
					$where,
					sprintf( '%s passes %d arguments here; its contract documents %d.', $name, $site_call['arguments'], count( $contract['params'] ) )
				);
			}

			$inactive = array();
			if ( 'reference' === $entry['doc']['kind'] ) {
				if ( $entry['doc']['target'] !== $call['file'] || $entry['doc']['reference_type'] !== $call['type'] ) {
					xfacets_hook_contract_error(
						$errors,
						'reference-target',
						$where,
						'The reference must read "This ' . $call['type'] . ' is documented in ' . $call['file'] . '."'
					);
				}
				$inactive = xfacets_hook_contract_tag_values( xfacets_hook_contract_parse_doc( $site_call['doc']['text'] ), '@xfacets-inactive' );
			} elseif ( 'contract' === $entry['doc']['kind'] ) {
				$inactive = $contract['inactive'];
			}

			$site = array(
				'file'          => $site_call['file'],
				'symbol'        => $site_call['symbol'],
				'arguments'     => $site_call['arguments'],
				'documentation' => $entry['doc']['kind'],
				'active'        => empty( $inactive ),
			);
			if ( ! empty( $inactive ) ) {
				$site['inactive_reason'] = implode( ' ', $inactive );
			}
			$sites[] = $site;
		}

		usort(
			$sites,
			static fn( array $a, array $b ): int => array( $a['file'], $a['symbol'] ) <=> array( $b['file'], $b['symbol'] )
		);

		$active = array_filter( $sites, static fn( array $s ): bool => $s['active'] );
		if ( 'legacy' === $contract['stability'] && ! empty( $active ) ) {
			xfacets_hook_contract_error( $errors, 'inactive-consistency', $name, 'A legacy hook must mark every emission site @xfacets-inactive.' );
		}
		if ( 'legacy' !== $contract['stability'] && empty( $active ) && '' !== $contract['stability'] ) {
			xfacets_hook_contract_error( $errors, 'inactive-consistency', $name, 'Every emission site is inactive, so the hook must be @xfacets-stability legacy.' );
		}

		$hook = array(
			'name'         => $name,
			'type'         => $contract['type'],
			'stability'    => $contract['stability'],
			'backend'      => $contract['backend'],
			'surface'      => $contract['surface'],
			'summary'      => $contract['summary'],
			'description'  => $contract['description'],
			'params'       => $contract['params'],
			'return'       => $contract['return'],
			'since'        => $contract['since'],
			'source_since' => $contract['source_since'][ $name ] ?? null,
			'deprecated'   => $contract['deprecated'],
		);

		if ( null !== $primary['dynamic'] ) {
			$declared = array_values(
				array_map(
					static fn( array $d ): array => array(
						'file'   => $d['file'],
						'symbol' => $d['symbol'],
					),
					array_filter( $primary['dynamic']['declared_at'], static fn( array $d ): bool => $d['name'] === $name )
				)
			);
			sort( $declared );
			$hook['dynamic'] = array(
				'source'      => $primary['dynamic']['source'],
				'note'        => $contract['notes'][ $name ] ?? '',
				'declared_at' => $declared,
			);
		}

		$hook['sites'] = $sites;
		$hooks[]       = $hook;
	}

	$stats['owned_names'] = count( $hooks );
	// A dynamic emission site counts once, however many names it resolves to.
	$stats['owned_sites'] = $stats['owned_literal_sites'] + $stats['dynamic_sites'];

	usort(
		$third,
		static fn( array $a, array $b ): int => array( $a['name'], $a['file'], $a['symbol'] ) <=> array( $b['name'], $b['file'], $b['symbol'] )
	);

	$manifest = array(
		'schema'                  => XFACETS_HOOK_CONTRACT_SCHEMA,
		'plugin'                  => array(
			'slug'    => 'xfacets',
			'version' => xfacets_hook_contract_plugin_version( $sources['php'], $main_file ),
		),
		'legend'                  => xfacets_hook_contract_legend(),
		'hooks'                   => $hooks,
		'inherited'               => xfacets_hook_contract_inherited( $scan, $errors ),
		'browser'                 => xfacets_hook_contract_browser( $sources['js'], $errors ),
		'third_party_invocations' => $third,
	);

	if ( '' === $manifest['plugin']['version'] ) {
		xfacets_hook_contract_error( $errors, 'missing-version', $main_file, 'No Version: header found in the main plugin file.' );
	}

	// A dynamic contract is validated once per resolved name; report each finding once.
	$errors = array_values( array_unique( $errors, SORT_REGULAR ) );
	usort(
		$errors,
		static fn( array $a, array $b ): int => array( $a['where'], $a['code'], $a['message'] ) <=> array( $b['where'], $b['code'], $b['message'] )
	);

	return array(
		'manifest' => $manifest,
		'errors'   => $errors,
		'stats'    => $stats,
	);
}

/**
 * Fixed explanation of the manifest fields, so the file is readable without this tool.
 */
function xfacets_hook_contract_legend(): array {
	return array(
		'source'       => 'Generated by tests/tools/hook-manifest.php from emission-site docblocks. Do not edit by hand.',
		'stability'    => 'public: supported integration point. advanced: works, but exposes engine-specific or mutable internals; read the caveats. internal: coordination, test seam or operator override, not an integration point. legacy: every emission site is inactive in current source.',
		'backend'      => 'managed: runs only when managed Elasticsearch serves. wordpress: runs only on the WordPress fallback. none: not tied to a search backend.',
		'surface'      => 'page: storefront page render. rest: public REST requests (product refinement, autosuggest, facet usage events). sync: product indexing (AJAX, WP-CLI or save hooks). admin: wp-admin requests. any: every request that reads the value.',
		'since'        => 'The @since of the contract: the first released package that contains the name, or "Unknown" (WordPress documentation standard) when that could not be established. Unknown never certifies release availability; release provenance is recorded separately at packaging time.',
		'source_since' => 'Plugin header version and commit of the first source revision that emits this name (from @xfacets-source-since). Source evidence only, not proof of a published package. Header versions 1.0.x predate the renumbering to 0.1.0 at commit ' . XFACETS_HOOK_CONTRACT_VERSION_RESET_COMMIT . '.',
		'inherited'    => 'Hook families WooCommerce WC_Data emits for XFacets models. Compatibility notes, not XFacets-declared contracts; behavior is unchanged and existing callbacks keep working.',
		'browser'      => 'Existing browser events and JavaScript filters, declared in source comments.',
	);
}

/**
 * Inherited WooCommerce `WC_Data` hook families, declared with `@xfacets-inherited` on the model
 * class and verified against the class's `$object_type`.
 *
 * Tag format: `@xfacets-inherited <filter|action> <pattern> <note>`, where the pattern names the
 * object type literally, for example `woocommerce_xfacets_facet_get_{prop}`.
 *
 * @return list<array>
 */
function xfacets_hook_contract_inherited( array $scan, array &$errors ): array {
	$families = array();

	foreach ( $scan['classes'] as $class_name => $class ) {
		if ( null === $class['doc'] ) {
			continue;
		}

		foreach ( xfacets_hook_contract_tag_values( xfacets_hook_contract_parse_doc( $class['doc'] ), '@xfacets-inherited' ) as $value ) {
			$parts = preg_split( '/\s+/', $value, 3 );
			$where = $class['file'] . ' ' . $class_name;

			if ( count( $parts ) < 3 || ! in_array( $parts[0], array( 'filter', 'action' ), true ) ) {
				xfacets_hook_contract_error( $errors, 'invalid-inherited', $where, '@xfacets-inherited needs "<filter|action> <pattern> <note>".' );
				continue;
			}

			if ( null === $class['object_type'] || ! str_contains( $parts[1], $class['object_type'] ) ) {
				xfacets_hook_contract_error( $errors, 'invalid-inherited', $where, 'Pattern ' . $parts[1] . ' does not contain the class $object_type ' . var_export( $class['object_type'], true ) . '.' );
				continue;
			}

			$families[] = array(
				'pattern'     => $parts[1],
				'type'        => $parts[0],
				'object_type' => $class['object_type'],
				'class'       => $class_name,
				'file'        => $class['file'],
				'note'        => $parts[2],
			);
		}
	}

	usort(
		$families,
		static fn( array $a, array $b ): int => array( $a['pattern'], $a['class'] ) <=> array( $b['pattern'], $b['class'] )
	);

	return $families;
}

/**
 * Replace JavaScript comments with spaces (keeping newlines and offsets) and return the comment
 * spans, so code patterns are never matched inside comments or string literals.
 *
 * Handles `//` and block comments, single/double-quoted strings, template literals and, by the
 * usual preceding-token heuristic, regular expression literals, which are blanked in `code`. For
 * `.vue` files only the `<script>` blocks are scanned; the rest is blanked.
 *
 * Deliberately not a JavaScript parser. Unsupported: a regex right after the `)` of `if`/`while`
 * (read as division), JSX, and string literals nested inside `${…}` of a template literal.
 *
 * @return array{code:string,comments:list<array{start:int,end:int}>,strings:list<array{start:int,end:int}>,regexes:list<array{start:int,end:int}>}
 */
function xfacets_hook_contract_js_lex( string $source, bool $vue = false ): array {
	if ( $vue ) {
		// Keep only the contents of <script> blocks; blank the rest, newlines included as-is.
		$blanked = (string) preg_replace( '/[^\n]/', ' ', $source );
		preg_match_all( '#<script\b[^>]*>(.*?)</script>#s', $source, $blocks, PREG_OFFSET_CAPTURE );
		foreach ( $blocks[1] as $block ) {
			$blanked = substr_replace( $blanked, $block[0], $block[1], strlen( $block[0] ) );
		}
		$source = $blanked;
	}

	$code     = $source;
	$comments = array();
	$strings  = array();
	$regexes  = array();
	$length   = strlen( $source );
	$last     = '';

	for ( $i = 0; $i < $length; $i++ ) {
		$char = $source[ $i ];
		$next = $i + 1 < $length ? $source[ $i + 1 ] : '';

		if ( '/' === $char && '/' === $next ) {
			$end = strpos( $source, "\n", $i );
			$end = false === $end ? $length : $end;
			$comments[] = array( 'start' => $i, 'end' => $end );
			for ( $j = $i; $j < $end; $j++ ) {
				$code[ $j ] = ' ';
			}
			$i = $end - 1;
			continue;
		}

		if ( '/' === $char && '*' === $next ) {
			$end = strpos( $source, '*/', $i + 2 );
			$end = false === $end ? $length : $end + 2;
			$comments[] = array( 'start' => $i, 'end' => $end );
			for ( $j = $i; $j < $end; $j++ ) {
				if ( "\n" !== $source[ $j ] ) {
					$code[ $j ] = ' ';
				}
			}
			$i = $end - 1;
			continue;
		}

		if ( '\'' === $char || '"' === $char || '`' === $char ) {
			$start = $i;
			for ( ++$i; $i < $length && $source[ $i ] !== $char; $i++ ) {
				if ( '\\' === $source[ $i ] ) {
					++$i;
				} elseif ( '`' === $char && '$' === $source[ $i ] && '{' === ( $source[ $i + 1 ] ?? '' ) ) {
					// Skip a template expression by brace depth.
					$depth = 0;
					for ( ++$i; $i < $length; $i++ ) {
						if ( '{' === $source[ $i ] ) {
							++$depth;
						} elseif ( '}' === $source[ $i ] && 0 === --$depth ) {
							break;
						}
					}
				}
			}
			$strings[] = array( 'start' => $start, 'end' => $i + 1 );
			$last      = 'value';
			continue;
		}

		if ( '/' === $char && ( '' === $last || str_contains( '(,=:[!&|?{};+-*%<>~^', $last ) ) ) {
			// Regular expression literal: blanked in `code`, so its text never reads as a call.
			$start    = $i;
			$in_class = false;
			for ( ++$i; $i < $length && "\n" !== $source[ $i ]; $i++ ) {
				if ( '\\' === $source[ $i ] ) {
					++$i;
				} elseif ( '[' === $source[ $i ] ) {
					$in_class = true;
				} elseif ( ']' === $source[ $i ] ) {
					$in_class = false;
				} elseif ( '/' === $source[ $i ] && ! $in_class ) {
					break;
				}
			}
			$regexes[] = array( 'start' => $start, 'end' => min( $i + 1, $length ) );
			for ( $j = $start; $j < min( $i + 1, $length ); $j++ ) {
				$code[ $j ] = ' ';
			}
			$last = 'value';
			continue;
		}

		if ( ! ctype_space( $char ) ) {
			$last = ctype_alnum( $char ) || '_' === $char || '$' === $char || ')' === $char || ']' === $char ? 'value' : $char;
			if ( 'value' === $last && preg_match( '/\G(?:return|typeof|case|do|else|in|of|new|delete|void|throw)\b/', $source, $m, 0, $i ) && ( 0 === $i || ! preg_match( '/[\w$.]/', $source[ $i - 1 ] ) ) ) {
				$i   += strlen( $m[0] ) - 1;
				$last = '(';
			}
		}
	}

	return array(
		'code'     => $code,
		'comments' => $comments,
		'strings'  => $strings,
		'regexes'  => $regexes,
	);
}

/**
 * Existing browser events and JavaScript filters, from `@xfacets-event` comment blocks.
 *
 * Each declaration is verified against the code that follows it (up to the next blank line or
 * comment): that code must contain the declared name as a string literal. Every
 * `new CustomEvent( 'xfacets…' )`, `.trigger( 'xfacets…' )`, `wp.hooks` `applyFilters`/`doAction`
 * with an `xfacets` literal (including native `xfacets:…` names), and every member value of the
 * enum modules in `XFACETS_HOOK_CONTRACT_JS_ENUMS` must be declared.
 *
 * @return list<array>
 */
function xfacets_hook_contract_browser( array $js_sources, array &$errors ): array {
	$declared = array();

	foreach ( $js_sources as $file => $source ) {
		$lexed = xfacets_hook_contract_js_lex( $source, str_ends_with( $file, '.vue' ) );

		foreach ( $lexed['comments'] as $index => $span ) {
			$comment = substr( $source, $span['start'], $span['end'] - $span['start'] );
			if ( ! str_starts_with( $comment, '/**' ) || ! str_contains( $comment, '@xfacets-event' ) ) {
				continue;
			}

			$line   = substr_count( substr( $source, 0, $span['start'] ), "\n" ) + 1;
			$where  = $file . ':' . $line;
			$parsed = xfacets_hook_contract_parse_doc( $comment );

			foreach ( $parsed['tags'] as $entry ) {
				if ( str_starts_with( $entry[0], '@xfacets-' ) && ! in_array( $entry[0], XFACETS_HOOK_CONTRACT_JS_TAGS, true ) ) {
					xfacets_hook_contract_error( $errors, 'unknown-tag', $where, 'Unknown tag ' . $entry[0] . '.' );
				}
			}

			$names     = xfacets_hook_contract_tag_values( $parsed, '@xfacets-event' );
			$kind      = xfacets_hook_contract_tag_values( $parsed, '@xfacets-kind' );
			$stability = xfacets_hook_contract_tag_values( $parsed, '@xfacets-stability' );

			if ( 1 !== count( $names ) || '' === $names[0] ) {
				xfacets_hook_contract_error( $errors, 'invalid-event', $where, 'Exactly one @xfacets-event name is required.' );
				continue;
			}
			if ( 1 !== count( $kind ) || ! in_array( $kind[0], XFACETS_HOOK_CONTRACT_JS_KINDS, true ) ) {
				xfacets_hook_contract_error( $errors, 'invalid-event', $where, 'Exactly one @xfacets-kind of ' . implode( '|', XFACETS_HOOK_CONTRACT_JS_KINDS ) . ' is required.' );
			}
			if ( 1 !== count( $stability ) || ! in_array( $stability[0], XFACETS_HOOK_CONTRACT_STABILITY, true ) ) {
				xfacets_hook_contract_error( $errors, 'invalid-stability', $where, 'Exactly one @xfacets-stability of ' . implode( '|', XFACETS_HOOK_CONTRACT_STABILITY ) . ' is required.' );
			}
			if ( '' === $parsed['summary'] ) {
				xfacets_hook_contract_error( $errors, 'missing-summary', $where, 'The browser contract has no summary line.' );
			}

			// The code that follows, up to the next blank line or comment.
			$following_end = $lexed['comments'][ $index + 1 ]['start'] ?? strlen( $source );
			$blank         = preg_match( '/\n[ \t]*\n/', $source, $m, PREG_OFFSET_CAPTURE, $span['end'] ) ? $m[0][1] : strlen( $source );
			$following     = substr( $source, $span['end'], min( $following_end, $blank ) - $span['end'] );
			$name          = $names[0];

			if ( ! preg_match( '/([\'"`])' . preg_quote( $name, '/' ) . '\1/', $following ) ) {
				xfacets_hook_contract_error( $errors, 'event-declaration-mismatch', $where, 'The code after this declaration does not contain the string literal \'' . $name . '\'.' );
			}

			if ( isset( $declared[ $name ] ) ) {
				xfacets_hook_contract_error( $errors, 'duplicate-contract', $where, 'Browser contract ' . $name . ' is already declared in ' . $declared[ $name ]['file'] . '.' );
				continue;
			}

			$since        = xfacets_hook_contract_since( $parsed, $where, $errors );
			$source_since = null;
			foreach ( xfacets_hook_contract_tag_values( $parsed, '@xfacets-source-since' ) as $value ) {
				if ( preg_match( '/^(\d+\.\d+\.\d+)\s+([0-9a-f]{8,40})$/', $value, $match ) ) {
					$source_since = array(
						'version' => $match[1],
						'commit'  => $match[2],
					);
				} else {
					xfacets_hook_contract_error( $errors, 'invalid-source-since', $where, '@xfacets-source-since needs "<header version> <commit>", found: ' . $value );
				}
			}

			// `@property {type} detail.<key> description` lines: the event's payload contract.
			$detail = array();
			foreach ( xfacets_hook_contract_tag_values( $parsed, '@property' ) as $value ) {
				if (
					! preg_match( '/^\{([^}]*)\}\s+detail\.(\w+)\s*(.*)$/s', $value, $match )
					|| '' === trim( $match[1] )
					|| ! preg_match( XFACETS_HOOK_CONTRACT_DETAIL_KEY, $match[2] )
					|| isset( $detail[ $match[2] ] )
				) {
					xfacets_hook_contract_error( $errors, 'invalid-event', $where, 'Malformed, untyped or repeated @property; use "{type} detail.<key> description": ' . $value );
					continue;
				}
				$detail[ $match[2] ] = array(
					'key'         => $match[2],
					'type'        => trim( $match[1] ),
					'description' => trim( $match[3] ),
				);
			}

			$declared[ $name ] = array(
				'name'         => $name,
				'kind'         => $kind[0] ?? '',
				'stability'    => $stability[0] ?? '',
				'summary'      => $parsed['summary'],
				'description'  => $parsed['description'],
				'limits'       => xfacets_hook_contract_tag_values( $parsed, '@xfacets-limit' ),
				'since'        => $since,
				'source_since' => $source_since,
				'file'         => $file,
			);
			// Only declarations that document a payload carry the key, so older entries are unchanged.
			if ( ! empty( $detail ) ) {
				$declared[ $name ]['detail'] = array_values( $detail );
			}
		}
	}

	// Every emitted or enumerated xfacets browser name must be declared.
	foreach ( $js_sources as $file => $source ) {
		$lexed    = xfacets_hook_contract_js_lex( $source, str_ends_with( $file, '.vue' ) );
		$code     = $lexed['code'];
		$name     = XFACETS_HOOK_CONTRACT_JS_NAME;
		$patterns = array(
			'/new\s+CustomEvent\s*\(\s*([\'"`])(' . $name . ')\1/',
			'/\.trigger\s*\(\s*([\'"`])(' . $name . ')\1/',
			'/\b(?:applyFilters|doAction)\s*\(\s*([\'"`])(' . $name . ')\1/',
		);
		// Enum modules: every `KEY: 'xfacets…'` member, wherever it sits in the object literal.
		if ( in_array( $file, XFACETS_HOOK_CONTRACT_JS_ENUMS, true ) ) {
			$patterns[] = '/(?<![\w$.])[A-Za-z_$][\w$]*\s*:\s*([\'"`])(' . $name . ')\1/';
		}
		$found = array();
		foreach ( $patterns as $pattern ) {
			preg_match_all( $pattern, $code, $matches, PREG_OFFSET_CAPTURE );
			foreach ( $matches[2] as $i => $match ) {
				// A call or member spelled inside a string or template literal is text, not code.
				$start  = $matches[0][ $i ][1];
				$quoted = false;
				foreach ( $lexed['strings'] as $span ) {
					$quoted = $quoted || ( $start >= $span['start'] && $start < $span['end'] );
				}
				if ( ! $quoted ) {
					$found[] = $match;
				}
			}
		}

		foreach ( $found as $match ) {
			if ( ! isset( $declared[ $match[0] ] ) ) {
				$line = substr_count( substr( $source, 0, $match[1] ), "\n" ) + 1;
				xfacets_hook_contract_error( $errors, 'event-undeclared', $file . ':' . $line, 'Browser name ' . $match[0] . ' has no @xfacets-event declaration.' );
			}
		}
	}

	ksort( $declared, SORT_STRING );

	return array_values( $declared );
}

/**
 * Encode the manifest deterministically: fixed key order, sorted lists, pretty-printed JSON
 * without escaped slashes or Unicode, and a trailing newline.
 */
function xfacets_hook_contract_encode( array $manifest ): string {
	return json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
}

/**
 * Human-readable differences between two manifests, by hook name and field.
 *
 * @return list<string>
 */
function xfacets_hook_contract_diff( array $expected, array $actual ): array {
	$lines = array();

	foreach ( array( 'schema', 'plugin', 'legend' ) as $key ) {
		if ( ( $expected[ $key ] ?? null ) !== ( $actual[ $key ] ?? null ) ) {
			$lines[] = $key . ' changed.';
		}
	}

	foreach ( array( 'hooks', 'browser' ) as $section ) {
		$old = array_column( $expected[ $section ] ?? array(), null, 'name' );
		$new = array_column( $actual[ $section ] ?? array(), null, 'name' );

		foreach ( array_diff_key( $old, $new ) as $name => $unused ) {
			$lines[] = $section . ': ' . $name . ' removed.';
		}
		foreach ( array_diff_key( $new, $old ) as $name => $unused ) {
			$lines[] = $section . ': ' . $name . ' added.';
		}
		foreach ( array_intersect_key( $new, $old ) as $name => $entry ) {
			foreach ( $entry as $field => $value ) {
				if ( ( $old[ $name ][ $field ] ?? null ) !== $value ) {
					$lines[] = $section . ': ' . $name . ' ' . $field . ' changed.';
				}
			}
		}
	}

	foreach ( array( 'inherited', 'third_party_invocations' ) as $section ) {
		if ( ( $expected[ $section ] ?? null ) !== ( $actual[ $section ] ?? null ) ) {
			$lines[] = $section . ' changed.';
		}
	}

	return $lines;
}

/**
 * Structural problems of a manifest supplied as the previous release baseline.
 *
 * It must be this tool's schema, for the xfacets plugin, with an exact version and well-formed
 * hook and browser entries; otherwise nothing can be concluded from comparing with it.
 *
 * @param mixed $manifest Decoded JSON.
 * @return list<string>
 */
function xfacets_hook_contract_validate_manifest( $manifest ): array {
	if ( ! is_array( $manifest ) ) {
		return array( 'it is not a JSON object.' );
	}

	$problems = array();
	if ( XFACETS_HOOK_CONTRACT_SCHEMA !== ( $manifest['schema'] ?? null ) ) {
		$problems[] = 'schema ' . json_encode( $manifest['schema'] ?? null ) . ' is not the supported schema ' . XFACETS_HOOK_CONTRACT_SCHEMA . '.';
	}
	if ( 'xfacets' !== ( $manifest['plugin']['slug'] ?? null ) ) {
		$problems[] = 'it is not a manifest of the xfacets plugin.';
	}
	if ( ! is_string( $manifest['plugin']['version'] ?? null ) || ! preg_match( '/^\d+\.\d+\.\d+$/', $manifest['plugin']['version'] ) ) {
		$problems[] = 'it has no exact plugin version.';
	}

	$sections = array(
		'hooks'   => static function ( array $entry ): bool {
			$lists_ok = true;
			foreach ( array( 'backend' => XFACETS_HOOK_CONTRACT_BACKENDS, 'surface' => XFACETS_HOOK_CONTRACT_SURFACES ) as $field => $allowed ) {
				$lists_ok = $lists_ok && is_array( $entry[ $field ] ?? null ) && ! empty( $entry[ $field ] ) && ! array_diff( $entry[ $field ], $allowed );
			}
			$params_ok = is_array( $entry['params'] ?? null ) && array_is_list( $entry['params'] );
			foreach ( $params_ok ? $entry['params'] : array() as $param ) {
				$params_ok = $params_ok && is_array( $param ) && is_string( $param['type'] ?? null ) && is_string( $param['name'] ?? null );
			}
			$type      = $entry['type'] ?? null;
			$return_ok = 'filter' === $type
				? is_array( $entry['return'] ?? null ) && is_string( $entry['return']['type'] ?? null )
				: 'action' === $type && null === ( $entry['return'] ?? null );

			return is_string( $entry['name'] ?? null ) && xfacets_hook_contract_is_owned( $entry['name'] )
				&& in_array( $entry['stability'] ?? null, XFACETS_HOOK_CONTRACT_STABILITY, true )
				&& $lists_ok && $params_ok && $return_ok;
		},
		'browser' => static function ( array $entry ): bool {
			// Absent for entries that document no payload; when present (even `null`), a typed list.
			$detail_ok = ! array_key_exists( 'detail', $entry ) || xfacets_hook_contract_valid_detail( $entry['detail'] );

			return is_string( $entry['name'] ?? null ) && '' !== $entry['name']
				&& in_array( $entry['kind'] ?? null, XFACETS_HOOK_CONTRACT_JS_KINDS, true )
				&& in_array( $entry['stability'] ?? null, XFACETS_HOOK_CONTRACT_STABILITY, true )
				&& $detail_ok;
		},
	);

	foreach ( $sections as $section => $valid ) {
		if ( ! is_array( $manifest[ $section ] ?? null ) || ! array_is_list( $manifest[ $section ] ) ) {
			$problems[] = 'it has no ' . $section . ' list.';
			continue;
		}

		$seen = array();
		foreach ( $manifest[ $section ] as $index => $entry ) {
			if ( ! is_array( $entry ) || ! $valid( $entry ) ) {
				$problems[] = sprintf( '%s entry %d is malformed.', $section, $index );
				continue;
			}
			if ( isset( $seen[ $entry['name'] ] ) ) {
				$problems[] = $section . ' entry ' . $entry['name'] . ' is duplicated.';
			}
			$seen[ $entry['name'] ] = true;
		}
	}

	return $problems;
}

/**
 * Whether a manifest `detail` value is a list of `{key, type[, description]}` entries with
 * well-formed unique keys and trimmed, nonempty types.
 *
 * @param mixed $detail Manifest `detail` value.
 */
function xfacets_hook_contract_valid_detail( $detail ): bool {
	if ( ! is_array( $detail ) || ! array_is_list( $detail ) ) {
		return false;
	}

	$keys = array();
	foreach ( $detail as $field ) {
		if (
			! is_array( $field )
			|| ! is_string( $field['key'] ?? null ) || ! preg_match( XFACETS_HOOK_CONTRACT_DETAIL_KEY, $field['key'] )
			|| ! is_string( $field['type'] ?? null ) || '' === $field['type'] || trim( $field['type'] ) !== $field['type']
			|| ( array_key_exists( 'description', $field ) && ! is_string( $field['description'] ) )
			|| isset( $keys[ $field['key'] ] )
		) {
			return false;
		}
		$keys[ $field['key'] ] = true;
	}

	return true;
}

/**
 * Compatibility of the current contracts with an explicit, verified previous release manifest.
 *
 * Conservative on purpose: every finding blocks release compatibility until it is reviewed, and
 * there is no automatic removal or deprecation-period policy yet. `@deprecated` exempts nothing.
 *
 * - The current source must have no contract errors, and the previous manifest must be valid.
 * - Public and advanced hooks of the previous release: removal, filter/action change, fewer
 *   parameters, a changed parameter or return type, a stability downgrade, or a backend or
 *   surface the hook no longer covers.
 * - Public and advanced browser entries: removal, a changed kind, a stability downgrade, or a
 *   documented `detail` key that was removed or changed type.
 * - Every hook or browser entry added since that release needs `@since` with a release version;
 *   `Unknown` cannot certify a new contract.
 *
 * @param array $previous       Decoded previous release manifest.
 * @param array $current        Current manifest.
 * @param array $current_errors Validation errors of the current source.
 * @return list<string>
 */
function xfacets_hook_contract_compat( array $previous, array $current, array $current_errors = array() ): array {
	if ( ! empty( $current_errors ) ) {
		return array( sprintf( 'The current source has %d contract error(s); fix them (see check) before comparing.', count( $current_errors ) ) );
	}

	$invalid = xfacets_hook_contract_validate_manifest( $previous );
	if ( ! empty( $invalid ) ) {
		return array_map( static fn( string $problem ): string => 'The previous manifest is invalid: ' . $problem, $invalid );
	}

	$rank     = array_flip( array( 'legacy', 'internal', 'advanced', 'public' ) );
	$version  = $previous['plugin']['version'];
	$problems = array();

	$downgraded = static function ( string $name, array $old, array $now ) use ( $rank ): array {
		return $rank[ $now['stability'] ] < $rank[ $old['stability'] ]
			? array( $name . ' stability was downgraded from ' . $old['stability'] . ' to ' . $now['stability'] . '.' )
			: array();
	};

	$old = array_column( $previous['hooks'], null, 'name' );
	$new = array_column( $current['hooks'] ?? array(), null, 'name' );

	foreach ( $old as $name => $hook ) {
		if ( ! in_array( $hook['stability'], array( 'public', 'advanced' ), true ) ) {
			continue;
		}

		if ( ! isset( $new[ $name ] ) ) {
			$problems[] = $name . ' was removed.';
			continue;
		}

		$now = $new[ $name ];
		if ( $hook['type'] !== $now['type'] ) {
			$problems[] = $name . ' changed from ' . $hook['type'] . ' to ' . $now['type'] . '.';
		}

		$problems = array_merge( $problems, $downgraded( $name, $hook, $now ) );

		foreach ( array( 'backend', 'surface' ) as $field ) {
			$lost = in_array( 'any', $now[ $field ], true ) ? array() : array_diff( $hook[ $field ], $now[ $field ] );
			if ( ! empty( $lost ) ) {
				$problems[] = $name . ' no longer covers ' . $field . ' ' . implode( ',', $lost ) . '.';
			}
		}

		if ( count( $now['params'] ) < count( $hook['params'] ) ) {
			$problems[] = $name . ' lost parameters (' . count( $hook['params'] ) . ' → ' . count( $now['params'] ) . ').';
		}
		foreach ( $hook['params'] as $position => $param ) {
			if ( isset( $now['params'][ $position ] ) && $now['params'][ $position ]['type'] !== $param['type'] ) {
				$problems[] = sprintf( '%s parameter %d changed type from %s to %s.', $name, $position + 1, $param['type'], $now['params'][ $position ]['type'] );
			}
		}

		$old_return = $hook['return']['type'] ?? null;
		$new_return = $now['return']['type'] ?? null;
		if ( $old_return !== $new_return ) {
			$problems[] = sprintf( '%s return type changed from %s to %s; review required.', $name, $old_return ?? 'none', $new_return ?? 'none' );
		}
	}

	$old_browser = array_column( $previous['browser'], null, 'name' );
	$new_browser = array_column( $current['browser'] ?? array(), null, 'name' );

	foreach ( $old_browser as $name => $event ) {
		if ( ! in_array( $event['stability'], array( 'public', 'advanced' ), true ) ) {
			continue;
		}

		if ( ! isset( $new_browser[ $name ] ) ) {
			$problems[] = 'Browser ' . $name . ' was removed.';
			continue;
		}

		if ( $event['kind'] !== $new_browser[ $name ]['kind'] ) {
			$problems[] = 'Browser ' . $name . ' changed kind from ' . $event['kind'] . ' to ' . $new_browser[ $name ]['kind'] . '.';
		}

		$problems = array_merge( $problems, $downgraded( 'Browser ' . $name, $event, $new_browser[ $name ] ) );

		$now_detail = array_column( $new_browser[ $name ]['detail'] ?? array(), 'type', 'key' );
		foreach ( $event['detail'] ?? array() as $field ) {
			if ( ! isset( $now_detail[ $field['key'] ] ) ) {
				$problems[] = 'Browser ' . $name . ' detail.' . $field['key'] . ' was removed.';
			} elseif ( $now_detail[ $field['key'] ] !== $field['type'] ) {
				$problems[] = 'Browser ' . $name . ' detail.' . $field['key'] . ' changed type from ' . $field['type'] . ' to ' . $now_detail[ $field['key'] ] . '.';
			}
		}
	}

	$added = array_merge(
		array_values( array_map( static fn( array $h ): array => array( $h['name'], $h['since'] ?? null ), array_diff_key( $new, $old ) ) ),
		array_values( array_map( static fn( array $e ): array => array( 'Browser ' . $e['name'], $e['since'] ?? null ), array_diff_key( $new_browser, $old_browser ) ) )
	);
	foreach ( $added as list( $name, $since ) ) {
		if ( null === xfacets_hook_contract_release_version( $since ) ) {
			$problems[] = sprintf( '%s is new since %s and needs @since with its release version (found: %s).', $name, $version, null === $since ? 'none' : $since );
		}
	}

	sort( $problems, SORT_STRING );

	return $problems;
}
