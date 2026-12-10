<?php
/**
 * Hook contract extractor and validator: parser cases and intended failures.
 *
 * Every case is a small in-memory plugin tree with hand-written expectations. Nothing here is
 * compared with the extractor's own output of the real plugin; that is
 * test-hook-contract-manifest.php's job.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/assertions.php';
require_once __DIR__ . '/lib/hook-contract.php';

/**
 * Analyse PHP (and optional browser) sources, with a main plugin file supplied.
 *
 * @param array<string,string> $php File => code; code without an opening tag gets one.
 * @param array<string,string> $js  File => code.
 */
function xfacets_hc_analyse( array $php, array $js = array() ): array {
	$sources = array(
		'php' => array( 'xfacets.php' => "<?php\n/**\n * Plugin Name: Fixture\n * Version: 9.8.7\n */\n" ),
		'js'  => $js,
	);
	foreach ( $php as $file => $code ) {
		$sources['php'][ $file ] = str_starts_with( $code, '<?php' ) ? $code : "<?php\n" . $code;
	}

	return xfacets_hook_contract_analyse( $sources );
}

/**
 * Error codes of an analysis, sorted and de-duplicated.
 *
 * @return list<string>
 */
function xfacets_hc_codes( array $result ): array {
	$codes = array_values( array_unique( array_column( $result['errors'], 'code' ) ) );
	sort( $codes );

	return $codes;
}

/**
 * A valid contract docblock, with `@since Unknown` unless `$extra` brings its own `@since`.
 *
 * @param string[] $params `type $name` per argument after the hook name.
 * @param string   $extra  Additional tag lines.
 */
function xfacets_hc_doc( array $params, bool $filter = true, string $extra = '', string $stability = 'public' ): string {
	$lines = array(
		'/**',
		' * Filters a fixture value.',
		' *',
	);
	if ( ! str_contains( $extra, '@since' ) ) {
		$lines[] = ' * @since Unknown';
	}
	array_push(
		$lines,
		' * @xfacets-stability ' . $stability,
		' * @xfacets-backend managed',
		' * @xfacets-surface page'
	);
	if ( 'internal' === $stability ) {
		$lines[] = ' * @internal Fixture.';
	}
	foreach ( array_filter( explode( "\n", $extra ) ) as $line ) {
		$lines[] = ' * ' . $line;
	}
	$lines[] = ' *';
	foreach ( $params as $param ) {
		$lines[] = ' * @param ' . $param . ' Fixture argument.';
	}
	if ( $filter ) {
		$lines[] = ' * @return mixed Fixture value.';
	}
	$lines[] = ' */';

	return implode( "\n", $lines ) . "\n";
}

/**
 * The manifest entry of one hook, or null.
 */
function xfacets_hc_hook( array $result, string $name ): ?array {
	foreach ( $result['manifest']['hooks'] as $hook ) {
		if ( $name === $hook['name'] ) {
			return $hook;
		}
	}

	return null;
}

$tests = array();

$tests['nested_arguments_strings_and_comments_do_not_split_arguments'] = static function (): void {
	$code = "function f( \$arr ) {\n"
		. xfacets_hc_doc( array( 'array $a', 'int $b', 'string $c', 'string $d' ) )
		. "\treturn apply_filters( 'xfacets_nested', array( 'x', array( 'y', 'z' ) ), foo( 1, bar( 2, 3 ) ), \$arr['k,)'], \"s, ( \" . '\\')' /* , ) */ );\n}\n";
	$result = xfacets_hc_analyse( array( 'a.php' => $code ) );
	$hook   = xfacets_hc_hook( $result, 'xfacets_nested' );

	xfacets_same( array(), $result['errors'], 'A valid nested-argument contract reported errors.' );
	xfacets_same( 4, $hook['sites'][0]['arguments'], 'Nested arrays, calls, keys, strings or comments split an argument.' );
	xfacets_same( 'f', $hook['sites'][0]['symbol'], 'The enclosing function was not recorded.' );
};

$tests['trailing_comma_and_line_comments_inside_the_argument_list'] = static function (): void {
	$code = xfacets_hc_doc( array( 'int $a', 'int $b' ) )
		. "\$x = apply_filters(\n\t'xfacets_trailing', // a, comment ( with parens\n\t\$a,\n\t/** doc, */ \$b,\n);\n";
	$result = xfacets_hc_analyse( array( 'a.php' => $code ) );

	xfacets_same( array(), $result['errors'], 'Comments or a trailing comma broke the argument count.' );
	xfacets_same( 2, xfacets_hc_hook( $result, 'xfacets_trailing' )['sites'][0]['arguments'], 'Wrong argument count.' );
};

$tests['calls_inside_strings_comments_heredocs_and_methods_are_not_emissions'] = static function (): void {
	$code = "\$s = \"apply_filters( 'xfacets_in_double', 1 )\";\n"
		. "\$t = 'do_action( \"xfacets_in_single\" )';\n"
		. "// do_action( 'xfacets_line_comment' );\n"
		. "/* apply_filters( 'xfacets_block_comment', 1 ); */\n"
		. "\$h = <<<EOT\napply_filters( 'xfacets_heredoc', 1 )\nEOT;\n"
		. "\$obj->apply_filters( 'xfacets_method', 1 );\n"
		. "Foo::do_action( 'xfacets_static' );\n"
		. "\$obj?->do_action( 'xfacets_nullsafe' );\n"
		. "function apply_filters_local( \$a ) { return \$a; }\n"
		. "apply_filters_local( 'xfacets_lookalike' );\n";
	$result = xfacets_hc_analyse( array( 'a.php' => $code ) );

	xfacets_same( array(), $result['manifest']['hooks'], 'A string, comment, heredoc, method or look-alike call was taken as an emission.' );
	xfacets_same( array(), $result['errors'], 'Non-emissions produced errors.' );
};

$tests['fully_qualified_call_and_third_party_names'] = static function (): void {
	$code = xfacets_hc_doc( array( 'int $a' ) ) . "\$x = \\apply_filters( 'xfacets_fq', 1 );\n"
		. "do_action( 'woocommerce_before_shop_loop' );\n";
	$result = xfacets_hc_analyse( array( 'a.php' => $code ) );

	xfacets_true( null !== xfacets_hc_hook( $result, 'xfacets_fq' ), 'A fully qualified \\apply_filters() call was missed.' );
	xfacets_same(
		array( array( 'name' => 'woocommerce_before_shop_loop', 'type' => 'action', 'file' => 'a.php', 'symbol' => '' ) ),
		$result['manifest']['third_party_invocations'],
		'A third-party invocation was not listed separately.'
	);
};

$tests['missing_contract_fails'] = static function (): void {
	$result = xfacets_hc_analyse( array( 'a.php' => "\$x = apply_filters( 'xfacets_bare', 1 );\n" ) );

	xfacets_same( array( 'missing-contract' ), xfacets_hc_codes( $result ), 'An undocumented owned hook passed.' );
	xfacets_contains( 'a.php:2', $result['errors'][0]['where'], 'The error does not point at the call.' );
};

$tests['method_docblock_and_inline_var_never_count_as_the_contract'] = static function (): void {
	$code = "class C {\n"
		. xfacets_hc_doc( array( 'int $a' ) )
		. "\tpublic function m() {\n\t\treturn apply_filters( 'xfacets_in_method', 1 );\n\t}\n}\n"
		. "/** @var int \$y */\n\$y = apply_filters( 'xfacets_after_var', 1 );\n";
	$result = xfacets_hc_analyse( array( 'a.php' => $code ) );

	xfacets_count( 2, array_filter( $result['errors'], static fn( $e ) => 'missing-contract' === $e['code'] ), 'A method docblock or an inline @var docblock was accepted as a hook contract.' );
};

$tests['docblock_belongs_to_the_nearest_call_only'] = static function (): void {
	$code = "\$a = array(\n"
		. xfacets_hc_doc( array( 'int $a' ) )
		. "\t'one' => apply_filters( 'xfacets_first', 1 ),\n"
		. "\t'two' => apply_filters( 'xfacets_second', 2 ),\n);\n";
	$result = xfacets_hc_analyse( array( 'a.php' => $code ) );

	xfacets_same( array( 'missing-contract' ), xfacets_hc_codes( $result ), 'A docblock documented two calls.' );
	xfacets_contains( 'xfacets_second', $result['errors'][0]['message'], 'The wrong call was reported.' );
};

$tests['changed_argument_signature_fails_at_the_contract_and_at_other_sites'] = static function (): void {
	$contract  = xfacets_hc_doc( array( 'int $a', 'int $b' ) ) . "\$x = apply_filters( 'xfacets_sig', 1, 2, 3 );\n";
	$result    = xfacets_hc_analyse( array( 'a.php' => $contract ) );
	xfacets_same( array( 'signature-mismatch' ), xfacets_hc_codes( $result ), 'An extra argument at the contract site passed.' );

	$primary   = xfacets_hc_doc( array( 'int $a' ) ) . "\$x = apply_filters( 'xfacets_sig', 1 );\n";
	$reference = "/** This filter is documented in a.php */\n\$y = apply_filters( 'xfacets_sig', 1, 2 );\n";
	$result    = xfacets_hc_analyse( array( 'a.php' => $primary, 'b.php' => $reference ) );
	xfacets_same( array( 'signature-mismatch' ), xfacets_hc_codes( $result ), 'A second site with a different argument count passed.' );
	xfacets_contains( 'b.php:3', $result['errors'][0]['where'], 'The mismatching site was not named.' );
};

$tests['conflicting_duplicate_contracts_fail'] = static function (): void {
	$one    = xfacets_hc_doc( array( 'int $a' ) ) . "\$x = apply_filters( 'xfacets_dup', 1 );\n";
	$two    = xfacets_hc_doc( array( 'string $other' ), true, '', 'advanced' ) . "\$x = apply_filters( 'xfacets_dup', 'v' );\n";
	$result = xfacets_hc_analyse( array( 'a.php' => $one, 'b.php' => $two ) );

	xfacets_same( array( 'duplicate-contract' ), xfacets_hc_codes( $result ), 'Two contracts for one name passed.' );
	xfacets_contains( 'a.php:', $result['errors'][0]['message'], 'The first duplicate is not named.' );
	xfacets_contains( 'b.php:', $result['errors'][0]['message'], 'The second duplicate is not named.' );
	xfacets_same( null, xfacets_hc_hook( $result, 'xfacets_dup' ), 'A conflicting hook still produced a manifest entry.' );
};

$tests['references_must_point_at_the_contract_and_need_one'] = static function (): void {
	$primary = xfacets_hc_doc( array( 'int $a' ) ) . "\$x = apply_filters( 'xfacets_ref', 1 );\n";
	$wrong   = "/** This filter is documented in elsewhere.php */\n\$y = apply_filters( 'xfacets_ref', 1 );\n";
	$result  = xfacets_hc_analyse( array( 'a.php' => $primary, 'b.php' => $wrong ) );
	xfacets_same( array( 'reference-target' ), xfacets_hc_codes( $result ), 'A reference to the wrong file passed.' );

	$action = "/** This action is documented in a.php */\n\$y = apply_filters( 'xfacets_ref', 1 );\n";
	$result = xfacets_hc_analyse( array( 'a.php' => $primary, 'b.php' => $action ) );
	xfacets_same( array( 'reference-target' ), xfacets_hc_codes( $result ), 'A reference with the wrong hook type passed.' );

	$result = xfacets_hc_analyse( array( 'b.php' => "/** This filter is documented in a.php */\n\$y = apply_filters( 'xfacets_orphan', 1 );\n" ) );
	xfacets_same( array( 'orphan-reference' ), xfacets_hc_codes( $result ), 'References without any contract passed.' );
};

$tests['filter_and_action_sites_of_one_name_conflict'] = static function (): void {
	$primary = xfacets_hc_doc( array( 'int $a' ) ) . "\$x = apply_filters( 'xfacets_kind', 1 );\n";
	$action  = "/** This filter is documented in a.php */\ndo_action( 'xfacets_kind', 1 );\n";
	$result  = xfacets_hc_analyse( array( 'a.php' => $primary, 'b.php' => $action ) );

	xfacets_true( in_array( 'type-mismatch', xfacets_hc_codes( $result ), true ), 'A name emitted as filter and action passed.' );
};

$tests['contract_tag_rules'] = static function (): void {
	$cases = array(
		'missing @return on a filter'        => array( xfacets_hc_doc( array( 'int $a' ), false ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'invalid-return' ),
		'@return on an action'               => array( xfacets_hc_doc( array( 'int $a' ), true ) . "do_action( 'xfacets_t', 1 );\n", 'invalid-return' ),
		'TODO @since'                        => array( xfacets_hc_doc( array( 'int $a' ), true, '@since TODO-since' ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'invalid-since' ),
		'lower-case unknown @since'          => array( xfacets_hc_doc( array( 'int $a' ), true, '@since unknown' ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'invalid-since' ),
		'Unknown as a change line'           => array( xfacets_hc_doc( array( 'int $a' ), true, "@since 0.1.18\n@since Unknown Added \$b." ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'invalid-since' ),
		'missing @since'                     => array( str_replace( " * @since Unknown\n", '', xfacets_hc_doc( array( 'int $a' ) ) ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'missing-since' ),
		'typo in an xfacets tag'             => array( xfacets_hc_doc( array( 'int $a' ), true, '@xfacets-stabilty public' ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'unknown-tag' ),
		'unknown stability'                  => array( xfacets_hc_doc( array( 'int $a' ), true, '', 'stable' ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'invalid-stability' ),
		'internal without @internal'         => array( str_replace( '@xfacets-stability public', '@xfacets-stability internal', xfacets_hc_doc( array( 'int $a' ) ) ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'internal-tag' ),
		'unknown backend'                    => array( str_replace( '@xfacets-backend managed', '@xfacets-backend elastic', xfacets_hc_doc( array( 'int $a' ) ) ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'invalid-scope' ),
		'@hook naming another hook'          => array( xfacets_hc_doc( array( 'int $a' ), true, '@hook xfacets_other' ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'hook-tag-mismatch' ),
		'malformed source provenance'        => array( xfacets_hc_doc( array( 'int $a' ), true, '@xfacets-source-since 0.1 abc' ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'invalid-source-since' ),
		'legacy hook with an active site'    => array( xfacets_hc_doc( array( 'int $a' ), true, '', 'legacy' ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'inactive-consistency' ),
		'all sites inactive but not legacy'  => array( xfacets_hc_doc( array( 'int $a' ), true, '@xfacets-inactive Dead path.' ) . "\$x = apply_filters( 'xfacets_t', 1 );\n", 'inactive-consistency' ),
	);

	foreach ( $cases as $label => list( $code, $expected ) ) {
		xfacets_true( in_array( $expected, xfacets_hc_codes( xfacets_hc_analyse( array( 'a.php' => $code ) ) ), true ), $label . ' did not report ' . $expected . '.' );
	}
};

$tests['valid_legacy_since_and_provenance_are_recorded'] = static function (): void {
	$code   = xfacets_hc_doc( array( 'int $a' ), true, "@since 0.1.18 Added.\n@xfacets-source-since 0.1.17 0123abcd\n@xfacets-inactive Only reached from dead code.", 'legacy' )
		. "\$x = apply_filters( 'xfacets_old', 1 );\n";
	$result = xfacets_hc_analyse( array( 'a.php' => $code ) );
	$hook   = xfacets_hc_hook( $result, 'xfacets_old' );

	xfacets_same( array(), $result['errors'], 'A valid legacy contract reported errors.' );
	xfacets_same( '0.1.18 Added.', $hook['since'], '@since was not recorded.' );
	xfacets_same( array( 'version' => '0.1.17', 'commit' => '0123abcd' ), $hook['source_since'], 'Source provenance was not recorded.' );
	xfacets_same( false, $hook['sites'][0]['active'], 'The inactive site is marked active.' );
	xfacets_same( 'Only reached from dead code.', $hook['sites'][0]['inactive_reason'], 'The inactive reason was lost.' );

	xfacets_same( '0.1.18', xfacets_hook_contract_release_version( $hook['since'] ), 'A versioned @since does not establish its release.' );

	$plain = xfacets_hc_hook( xfacets_hc_analyse( array( 'a.php' => xfacets_hc_doc( array( 'int $a' ) ) . "\$x = apply_filters( 'xfacets_new', 1 );\n" ) ), 'xfacets_new' );
	xfacets_same( 'Unknown', $plain['since'], 'An explicit @since Unknown was not recorded as such.' );
	xfacets_same( null, xfacets_hook_contract_release_version( $plain['since'] ), '@since Unknown claims a release.' );
	xfacets_same( null, $plain['source_since'], 'A hook without source provenance claims one.' );

	$missing = xfacets_hc_analyse( array( 'a.php' => str_replace( " * @since Unknown\n", '', xfacets_hc_doc( array( 'int $a' ) ) ) . "\$x = apply_filters( 'xfacets_none', 1 );\n" ) );
	xfacets_same( array( 'missing-since' ), xfacets_hc_codes( $missing ), 'A missing @since is not told apart from an explicit Unknown.' );
	xfacets_same( null, xfacets_hc_hook( $missing, 'xfacets_none' )['since'], 'A missing @since was recorded as a value.' );
};

/**
 * A guard class whose hook name comes from its constructor, plus the given constructions.
 */
function xfacets_hc_dynamic_fixture( string $doc, string $constructions, string $assign = "\$this->name = (string) \$name;" ): array {
	return array(
		'guard.php'   => "class Guard {\n\tprivate \$name;\n\tpublic function __construct( \$group, \$name, array \$defaults = array() ) {\n\t\t{$assign}\n\t}\n\tpublic function policy( \$request ) {\n{$doc}\t\treturn (array) apply_filters( \$this->name, array(), \$request );\n\t}\n}\n",
		'callers.php' => $constructions,
	);
}

$tests['dynamic_names_resolve_only_through_a_verified_declaration'] = static function (): void {
	$doc  = xfacets_hc_doc( array( 'array $policy', 'mixed $request' ), true, "@hook xfacets_one_limit First route.\n@hook xfacets_two_limit Second route.\n@xfacets-dynamic-source Guard::__construct() \$name\n@xfacets-source-since 0.1.2 aaaabbbb xfacets_two_limit" );
	$new  = "function one() { return new Guard( 'g1', 'xfacets_one_limit' ); }\nfunction two() { return new \\Guard( 'g2', 'xfacets_two_limit', array( 'limit' => 5 ) ); }\n";
	$result = xfacets_hc_analyse( xfacets_hc_dynamic_fixture( $doc, $new ) );

	xfacets_same( array(), $result['errors'], 'A verified dynamic declaration reported errors.' );
	$two = xfacets_hc_hook( $result, 'xfacets_two_limit' );
	xfacets_same( 'Second route.', $two['dynamic']['note'], 'The per-name note was lost.' );
	xfacets_same( array( array( 'file' => 'callers.php', 'symbol' => 'two' ) ), $two['dynamic']['declared_at'], 'The constructing call was not recorded.' );
	xfacets_same( 'Guard::policy', $two['sites'][0]['symbol'], 'The shared emission site was not recorded.' );
	xfacets_same( array( 'version' => '0.1.2', 'commit' => 'aaaabbbb' ), $two['source_since'], 'Per-name provenance was not applied.' );
	xfacets_same( null, xfacets_hc_hook( $result, 'xfacets_one_limit' )['source_since'], 'Per-name provenance leaked to another name.' );
	xfacets_same( 2, $result['stats']['dynamic_names'], 'Resolved dynamic names were not counted.' );
	xfacets_same( 1, $result['stats']['owned_sites'], 'A dynamic site was counted once per name.' );
};

$tests['unresolved_dynamic_hooks_fail'] = static function (): void {
	$tags = "@hook xfacets_one_limit First.\n@xfacets-dynamic-source Guard::__construct() \$name";
	$doc  = xfacets_hc_doc( array( 'array $policy', 'mixed $request' ), true, $tags );
	$new  = "new Guard( 'g', 'xfacets_one_limit' );\n";

	$cases = array(
		'no contract at all'           => xfacets_hc_dynamic_fixture( '', $new ),
		'no dynamic-source tag'        => xfacets_hc_dynamic_fixture( xfacets_hc_doc( array( 'array $policy', 'mixed $request' ), true, '@hook xfacets_one_limit First.' ), $new ),
		'non-literal constructor name' => xfacets_hc_dynamic_fixture( $doc, "new Guard( 'g', \$computed );\n" ),
		'concatenated name'            => xfacets_hc_dynamic_fixture( $doc, "new Guard( 'g', 'xfacets_' . 'one_limit' );\n" ),
		'property assigned twice'      => xfacets_hc_dynamic_fixture( $doc, $new, "\$this->name = \$name;\n\t\t\$this->name = 'other';" ),
		'property from another source' => xfacets_hc_dynamic_fixture( $doc, $new, "\$this->name = \$group;" ),
		'wrong declaring class'        => xfacets_hc_dynamic_fixture( str_replace( 'Guard::__construct', 'Other::__construct', $doc ), $new ),
		'no construction at all'       => xfacets_hc_dynamic_fixture( $doc, "\$unused = 1;\n" ),
	);

	foreach ( $cases as $label => $files ) {
		xfacets_true( in_array( 'unresolved-dynamic', xfacets_hc_codes( xfacets_hc_analyse( $files ) ), true ), $label . ' did not report unresolved-dynamic.' );
	}

	$undeclared = xfacets_hc_dynamic_fixture( $doc, $new . "new Guard( 'g', 'xfacets_two_limit' );\n" );
	xfacets_same( array( 'dynamic-declaration' ), xfacets_hc_codes( xfacets_hc_analyse( $undeclared ) ), 'A resolved but undeclared dynamic name passed.' );

	$stale = xfacets_hc_dynamic_fixture( str_replace( 'First.', "First.\n * @hook xfacets_gone_limit Removed.", $doc ), $new );
	xfacets_same( array( 'dynamic-declaration' ), xfacets_hc_codes( xfacets_hc_analyse( $stale ) ), 'A declared name that is no longer emitted passed.' );
};

$tests['per_name_legacy_inside_a_dynamic_contract'] = static function (): void {
	$doc    = xfacets_hc_doc(
		array( 'array $policy', 'mixed $request' ),
		true,
		"@hook xfacets_one_limit First.\n@hook xfacets_two_limit Second.\n@xfacets-dynamic-source Guard::__construct() \$name\n@xfacets-stability xfacets_two_limit legacy\n@xfacets-inactive xfacets_two_limit Never read."
	);
	$result = xfacets_hc_analyse( xfacets_hc_dynamic_fixture( $doc, "new Guard( 'g', 'xfacets_one_limit' );\nnew Guard( 'g', 'xfacets_two_limit' );\n" ) );

	xfacets_same( array(), $result['errors'], 'A per-name legacy override reported errors.' );
	xfacets_same( 'public', xfacets_hc_hook( $result, 'xfacets_one_limit' )['stability'], 'The shared stability was overridden for the wrong name.' );
	xfacets_same( 'legacy', xfacets_hc_hook( $result, 'xfacets_two_limit' )['stability'], 'The per-name stability was ignored.' );
	xfacets_same( true, xfacets_hc_hook( $result, 'xfacets_one_limit' )['sites'][0]['active'], 'The active name was marked inactive.' );
	xfacets_same( false, xfacets_hc_hook( $result, 'xfacets_two_limit' )['sites'][0]['active'], 'The inactive name was marked active.' );
};

$tests['browser_declarations_are_verified_against_code'] = static function (): void {
	$declared = "const E = {\n\t/**\n\t * Fired after something.\n\t *\n\t * @xfacets-event xfacets-thing.done\n\t * @xfacets-kind jquery-event\n\t * @since Unknown\n\t * @xfacets-stability public\n\t * @xfacets-limit No payload.\n\t */\n\tDONE: 'xfacets-thing.done',\n}\n";
	$result   = xfacets_hc_analyse( array(), array( 'assets/vue/src/enums/events.js' => $declared ) );
	xfacets_same( array(), $result['errors'], 'A valid browser declaration reported errors.' );
	xfacets_same( array( 'No payload.' ), $result['manifest']['browser'][0]['limits'], 'Limits were not recorded.' );
	xfacets_same( 'Unknown', $result['manifest']['browser'][0]['since'], 'Browser @since Unknown was not recorded.' );
	$missing = str_replace( "\t * @since Unknown\n", '', $declared );
	xfacets_same( array( 'missing-since' ), xfacets_hc_codes( xfacets_hc_analyse( array(), array( 'assets/vue/src/enums/events.js' => $missing ) ) ), 'A browser declaration without @since passed.' );

	$mismatch = str_replace( "DONE: 'xfacets-thing.done'", "DONE: 'xfacets-thing.renamed'", $declared );
	$codes    = xfacets_hc_codes( xfacets_hc_analyse( array(), array( 'assets/vue/src/enums/events.js' => $mismatch ) ) );
	xfacets_same( array( 'event-declaration-mismatch', 'event-undeclared' ), $codes, 'A declaration that does not match its code passed.' );

	$code = "// new CustomEvent( 'xfacets-commented' )\n"
		. "const r = /it's \\/ \"quoted\"/g\n"
		. "const s = \"new CustomEvent( 'xfacets-in-string' )\"\n"
		. "const t = `jQuery( x ).trigger( 'xfacets-in-template' ) \${ a }`\n"
		. "document.dispatchEvent( new CustomEvent( 'xfacets-undeclared', { detail: 1 } ) )\n"
		. "wp.hooks.applyFilters( 'xfacets_undeclared_filter', true )\n";
	$errors = xfacets_hc_analyse( array(), array( 'assets/js/x.js' => $code ) )['errors'];
	xfacets_same(
		array( 'assets/js/x.js:5', 'assets/js/x.js:6' ),
		array_column( $errors, 'where' ),
		'Comments, strings, templates or a regex literal produced events, or a real dispatch was missed.'
	);

	$vue = "<template><p>Don't new CustomEvent( 'xfacets-template-text' )</p></template>\n<script>\njQuery( el ).trigger( 'xfacets-vue-event' )\n</script>\n";
	$errors = xfacets_hc_analyse( array(), array( 'assets/vue/src/apps/X.vue' => $vue ) )['errors'];
	xfacets_same( array( 'assets/vue/src/apps/X.vue:3' ), array_column( $errors, 'where' ), 'Vue template text was scanned, or the script block was not.' );
};

$tests['browser_detail_properties_are_extracted_and_validated'] = static function (): void {
	$block  = static fn( string $properties ): string => "export const E = {\n\t/**\n\t * Fired after a refresh.\n\t *\n\t * @xfacets-event xfacets:refreshed\n\t * @xfacets-kind dom-event\n\t * @since Unknown\n\t * @xfacets-stability public\n{$properties}\t */\n\tREFRESHED: 'xfacets:refreshed',\n}\n";
	$result = xfacets_hc_analyse( array(), array( 'assets/vue/src/public-events.js' => $block( "\t * @property {number} detail.count Matching products.\n\t * @property {string} detail.sort Requested sort.\n" ) ) );

	xfacets_same( array(), $result['errors'], 'Valid detail properties reported errors.' );
	xfacets_same(
		array(
			array( 'key' => 'count', 'type' => 'number', 'description' => 'Matching products.' ),
			array( 'key' => 'sort', 'type' => 'string', 'description' => 'Requested sort.' ),
		),
		$result['manifest']['browser'][0]['detail'],
		'The payload contract was not extracted.'
	);

	$plain = xfacets_hc_analyse( array(), array( 'assets/vue/src/public-events.js' => $block( '' ) ) );
	xfacets_false( array_key_exists( 'detail', $plain['manifest']['browser'][0] ), 'An entry without properties gained a detail key.' );

	foreach ( array( "\t * @property count Untyped.\n", "\t * @property {number} count No detail prefix.\n", "\t * @property {number} detail.count A.\n\t * @property {string} detail.count B.\n" ) as $bad ) {
		xfacets_same( array( 'invalid-event' ), xfacets_hc_codes( xfacets_hc_analyse( array(), array( 'assets/vue/src/public-events.js' => $block( $bad ) ) ) ), 'A malformed property passed: ' . trim( $bad ) );
	}

	$event    = static fn( array $detail ): array => array( 'name' => 'xfacets:refreshed', 'kind' => 'dom-event', 'stability' => 'public', 'since' => 'Unknown', 'detail' => $detail );
	$previous = xfacets_hc_release( array(), array( $event( array( array( 'key' => 'count', 'type' => 'number' ), array( 'key' => 'sort', 'type' => 'string' ) ) ) ) );
	$current  = xfacets_hc_release( array(), array( $event( array( array( 'key' => 'count', 'type' => 'string' ) ) ) ) );
	xfacets_same(
		array( 'Browser xfacets:refreshed detail.count changed type from number to string.', 'Browser xfacets:refreshed detail.sort was removed.' ),
		xfacets_hook_contract_compat( $previous, $current ),
		'Payload contract changes were not reported.'
	);
};

$tests['native_colon_names_and_the_public_enum_are_inventoried'] = static function (): void {
	$module = (string) file_get_contents( dirname( __DIR__ ) . '/assets/vue/src/public-events.js' );
	$file   = 'assets/vue/src/public-events.js';

	xfacets_same( array(), xfacets_hc_analyse( array(), array( $file => $module ) )['errors'], 'The real public-events module does not validate.' );

	// Remove each declaration in turn from an in-memory copy of the real module.
	foreach ( array( 'RESULTS_UPDATED' => 'xfacets:results-updated', 'SEARCH_FAILED' => 'xfacets:search-failed' ) as $member => $event ) {
		$stripped = preg_replace( '#\t/\*\*(?:(?!\*/).)*?@xfacets-event ' . preg_quote( $event, '#' ) . '\b.*?\*/\n(?=\t' . $member . ':)#s', '', $module, 1, $removed );
		xfacets_same( 1, $removed, 'The fixture did not remove the ' . $event . ' declaration.' );
		$errors = xfacets_hc_analyse( array(), array( $file => $stripped ) )['errors'];
		xfacets_same( array( 'event-undeclared' ), array_values( array_unique( array_column( $errors, 'code' ) ) ), $event . ': an undocumented public enum member passed.' );
		xfacets_contains( $event, $errors[0]['message'], $event . ': the wrong name was reported.' );
	}

	// A one-line enum and direct native literals, against the legacy underscore control.
	$errors = xfacets_hc_analyse( array(), array( $file => "export const E = { UPDATED: 'xfacets:undocumented' }\n" ) )['errors'];
	xfacets_same( array( 'assets/vue/src/public-events.js:1' ), array_column( $errors, 'where' ), 'A one-line native enum member passed.' );

	$code = "el.dispatchEvent( new CustomEvent( 'xfacets:direct', { bubbles: true } ) )\n"
		. "jQuery( el ).trigger( 'xfacets:jq' )\n"
		. "wp.hooks.applyFilters( 'xfacets:filter', true )\n"
		. "el.dispatchEvent( new CustomEvent( 'xfacets_control' ) )\n"
		// Not emissions: comment, strings, template, regex, and a non-enum object member.
		. "// new CustomEvent( 'xfacets:in-comment' )\n"
		. "const s = \"new CustomEvent( 'xfacets:in-string' )\"\n"
		. "const t = `jQuery( x ).trigger( 'xfacets:in-template' ) \${ a }`\n"
		. "const r = /new CustomEvent\\( 'xfacets:in-regex' \\)/\n"
		. "const o = { label: 'xfacets:not-an-enum' }\n";
	$errors = xfacets_hc_analyse( array(), array( 'assets/js/native.js' => $code ) )['errors'];
	xfacets_same(
		array( 'assets/js/native.js:1', 'assets/js/native.js:2', 'assets/js/native.js:3', 'assets/js/native.js:4' ),
		array_column( $errors, 'where' ),
		'Native or legacy emissions were missed, or text that is not code was reported.'
	);
};

$tests['malformed_detail_contracts_fail_closed'] = static function (): void {
	$block = static fn( string $properties ): string => "export const E = {\n\t/**\n\t * Fired after a refresh.\n\t *\n\t * @xfacets-event xfacets:refreshed\n\t * @xfacets-kind dom-event\n\t * @since Unknown\n\t * @xfacets-stability public\n{$properties}\t */\n\tREFRESHED: 'xfacets:refreshed',\n}\n";
	foreach ( array(
		'blank type'       => "\t * @property { } detail.count Matching products.\n",
		'empty braces'     => "\t * @property {} detail.count Matching products.\n",
		'numeric key'      => "\t * @property {number} detail.1count Matching products.\n",
	) as $label => $property ) {
		$codes = xfacets_hc_codes( xfacets_hc_analyse( array(), array( 'assets/vue/src/public-events.js' => $block( $property ) ) ) );
		xfacets_same( array( 'invalid-event' ), $codes, $label . ' was accepted in source.' );
	}

	$valid = array( array( 'key' => 'count', 'type' => 'number', 'description' => 'Matching.' ), array( 'key' => 'sort', 'type' => 'string' ) );
	$event = static fn( array $extra ): array => array_merge( array( 'name' => 'xfacets:refreshed', 'kind' => 'dom-event', 'stability' => 'public', 'since' => 'Unknown' ), $extra );
	$cases = array(
		'explicit null'        => array( 'detail' => null ),
		'not a list'           => array( 'detail' => array( 'count' => array( 'key' => 'count', 'type' => 'number' ) ) ),
		'duplicate key'        => array( 'detail' => array( $valid[0], $valid[0] ) ),
		'empty key'            => array( 'detail' => array( array( 'key' => '', 'type' => 'number' ) ) ),
		'malformed key'        => array( 'detail' => array( array( 'key' => 'detail.count', 'type' => 'number' ) ) ),
		'empty type'           => array( 'detail' => array( array( 'key' => 'count', 'type' => '' ) ) ),
		'untrimmed type'       => array( 'detail' => array( array( 'key' => 'count', 'type' => ' number ' ) ) ),
		'missing type'         => array( 'detail' => array( array( 'key' => 'count' ) ) ),
		'null entry'           => array( 'detail' => array( null ) ),
		'non-string description' => array( 'detail' => array( array( 'key' => 'count', 'type' => 'number', 'description' => 1 ) ) ),
	);
	foreach ( $cases as $label => $extra ) {
		$problems = xfacets_hook_contract_validate_manifest( xfacets_hc_release( array(), array( $event( $extra ) ) ) );
		xfacets_same( array( 'browser entry 0 is malformed.' ), $problems, $label . ' was accepted in a baseline.' );
	}

	foreach ( array( 'absent' => array(), 'typed list' => array( 'detail' => $valid ), 'empty list' => array( 'detail' => array() ) ) as $label => $extra ) {
		xfacets_same( array(), xfacets_hook_contract_validate_manifest( xfacets_hc_release( array(), array( $event( $extra ) ) ) ), $label . ' detail was rejected.' );
	}

	$real = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/hooks.json' ), true );
	xfacets_same( array(), xfacets_hook_contract_compat( $real, $real ), 'The committed manifest is not compatible with itself.' );
	$changed = $real;
	foreach ( $changed['browser'] as &$entry ) {
		if ( 'xfacets:results-updated' === $entry['name'] ) {
			$entry['detail'] = array_values( array_filter( $entry['detail'], static fn( $f ) => 'sort' !== $f['key'] ) );
			$entry['detail'][0]['type'] = 'string';
		}
	}
	unset( $entry );
	xfacets_same(
		array( 'Browser xfacets:results-updated detail.contract changed type from number to string.', 'Browser xfacets:results-updated detail.sort was removed.' ),
		xfacets_hook_contract_compat( $real, $changed ),
		'Payload key removal or type change against the committed manifest was not reported.'
	);
};

$tests['inherited_families_must_name_the_object_type'] = static function (): void {
	$ok     = "/**\n * Model.\n *\n * @xfacets-inherited filter woocommerce_fixture_get_{prop} Every view read.\n */\nclass M extends WC_Data {\n\tprotected \$object_type = 'fixture';\n}\n";
	$result = xfacets_hc_analyse( array( 'm.php' => $ok ) );
	xfacets_same( array(), $result['errors'], 'A valid inherited family reported errors.' );
	xfacets_same( 'fixture', $result['manifest']['inherited'][0]['object_type'], 'The object type was not recorded.' );

	$wrong = str_replace( 'woocommerce_fixture_get_', 'woocommerce_other_get_', $ok );
	xfacets_same( array( 'invalid-inherited' ), xfacets_hc_codes( xfacets_hc_analyse( array( 'm.php' => $wrong ) ) ), 'A family naming another object type passed.' );
};

$tests['output_is_deterministic_and_order_independent'] = static function (): void {
	$files = array(
		'b.php' => xfacets_hc_doc( array( 'int $a' ) ) . "\$x = apply_filters( 'xfacets_b', 1 );\ndo_action( 'zz_third' );\n",
		'a.php' => xfacets_hc_doc( array( 'int $a' ) ) . "\$x = apply_filters( 'xfacets_a', 1 );\ndo_action( 'aa_third' );\n",
	);
	$first  = xfacets_hook_contract_encode( xfacets_hc_analyse( $files )['manifest'] );
	$second = xfacets_hook_contract_encode( xfacets_hc_analyse( array_reverse( $files, true ) )['manifest'] );

	xfacets_same( $first, $second, 'File order changed the manifest.' );
	xfacets_same( 1, preg_match( '/"name": "xfacets_a"[\s\S]*"name": "xfacets_b"/', $first ), 'Hooks are not sorted by name.' );
	xfacets_not_contains( sys_get_temp_dir(), $first, 'The manifest contains a machine path.' );
	xfacets_same( "\n", substr( $first, -1 ), 'The manifest does not end with a newline.' );
};

$tests['manifest_diff_names_the_changed_hook_and_field'] = static function (): void {
	$before = xfacets_hc_analyse( array( 'a.php' => xfacets_hc_doc( array( 'int $a' ) ) . "\$x = apply_filters( 'xfacets_d', 1 );\n" ) )['manifest'];
	$after  = xfacets_hc_analyse( array( 'a.php' => xfacets_hc_doc( array( 'int $a', 'string $b' ) ) . "\$x = apply_filters( 'xfacets_d', 1, 'b' );\n" ) )['manifest'];

	xfacets_true( in_array( 'hooks: xfacets_d params changed.', xfacets_hook_contract_diff( $before, $after ), true ), 'A changed signature is not reported as drift.' );
};

$tests['dynamic_names_resolve_only_through_name_preserving_assignments'] = static function (): void {
	$doc = xfacets_hc_doc( array( 'array $policy', 'mixed $request' ), true, "@hook xfacets_limit Route.\n@xfacets-dynamic-source Guard::__construct() \$name" );
	$new = "new Guard( 'g', 'xfacets_limit' );\n";

	foreach ( array( "\$this->name = \$name;", "\$this->name = (string) \$name;", "\$this->name = ( string ) \$name;" ) as $assign ) {
		$result = xfacets_hc_analyse( xfacets_hc_dynamic_fixture( $doc, $new, $assign ) );
		xfacets_same( array(), $result['errors'], $assign . ' should resolve.' );
		xfacets_same( array( 'xfacets_limit' ), array_column( $result['manifest']['hooks'], 'name' ), $assign . ' resolved to the wrong name.' );
	}

	foreach ( array(
		"\$this->name = 'prefix_' . \$name;",
		"\$this->name = \$name . '_suffix';",
		"\$this->name = strtolower( \$name );",
		"\$this->name = sprintf( '%s', \$name );",
		"\$this->name = \$name ?: 'xfacets_default';",
		"\$this->name = (int) \$name;",
	) as $assign ) {
		$result = xfacets_hc_analyse( xfacets_hc_dynamic_fixture( $doc, $new, $assign ) );
		xfacets_same( array( 'unresolved-dynamic' ), xfacets_hc_codes( $result ), $assign . ' was accepted although it can change the emitted name.' );
		xfacets_contains( 'Only a direct `$name` or `(string) $name` assignment', $result['errors'][0]['message'], $assign . ' error is not actionable.' );
		xfacets_same( array(), $result['manifest']['hooks'], $assign . ' still reported the constructor literal as the emitted name.' );
	}
};

$tests['regex_text_is_not_an_event_emission'] = static function (): void {
	$code = "const p = /new CustomEvent( 'xfacets_fake' )/;\n"
		. "const q = x.replace( /\\.trigger\\( 'xfacets-also-fake' \\)/g, '' )\n"
		. "const r = 10 / 2 / 5\n"
		. "if ( ok ) { document.dispatchEvent( new CustomEvent( 'xfacets-real' ) ) }\n";
	$errors = xfacets_hc_analyse( array(), array( 'assets/js/r.js' => $code ) )['errors'];

	xfacets_same( array( 'assets/js/r.js:4' ), array_column( $errors, 'where' ), 'Regex text was taken as a dispatch, or division hid a real one.' );
	xfacets_contains( 'xfacets-real', $errors[0]['message'], 'The real dispatch was not the one reported.' );
};

/**
 * A minimal valid manifest hook entry for compatibility fixtures.
 */
function xfacets_hc_entry( string $name, array $types, array $overrides = array() ): array {
	return array_merge(
		array(
			'name'       => $name,
			'type'       => 'filter',
			'stability'  => 'public',
			'backend'    => array( 'managed', 'wordpress' ),
			'surface'    => array( 'page', 'rest' ),
			'params'     => array_map( static fn( string $t ): array => array( 'type' => $t, 'name' => '$x', 'description' => '' ), $types ),
			'return'     => array( 'type' => $types[0] ?? 'mixed', 'description' => '' ),
			'since'      => 'Unknown',
			'deprecated' => null,
		),
		$overrides
	);
}

/**
 * A minimal valid previous-release manifest.
 */
function xfacets_hc_release( array $hooks, array $browser = array() ): array {
	return array(
		'schema'  => XFACETS_HOOK_CONTRACT_SCHEMA,
		'plugin'  => array( 'slug' => 'xfacets', 'version' => '0.1.17' ),
		'hooks'   => $hooks,
		'browser' => $browser,
	);
}

$tests['compatibility_reports_breaking_hook_changes_without_deprecation_bypass'] = static function (): void {
	$previous = xfacets_hc_release(
		array(
			xfacets_hc_entry( 'xfacets_kept', array( 'array', 'int' ) ),
			xfacets_hc_entry( 'xfacets_shrunk_deprecated', array( 'array', 'int' ) ),
			xfacets_hc_entry( 'xfacets_retyped', array( 'array' ), array( 'stability' => 'advanced' ) ),
			xfacets_hc_entry( 'xfacets_return_narrowed', array( 'array' ) ),
			xfacets_hc_entry( 'xfacets_removed_deprecated', array( 'array' ) ),
			xfacets_hc_entry( 'xfacets_downgraded', array( 'array' ) ),
			xfacets_hc_entry( 'xfacets_backend_narrowed', array( 'array' ) ),
			xfacets_hc_entry( 'xfacets_surface_narrowed', array( 'array' ) ),
			xfacets_hc_entry( 'xfacets_surface_any', array( 'array' ) ),
			xfacets_hc_entry( 'xfacets_to_action', array( 'array' ) ),
			xfacets_hc_entry( 'xfacets_internal_removed', array( 'array' ), array( 'stability' => 'internal' ) ),
		)
	);
	$current  = xfacets_hc_release(
		array(
			xfacets_hc_entry( 'xfacets_kept', array( 'array', 'int', 'string' ), array( 'stability' => 'public' ) ),
			xfacets_hc_entry( 'xfacets_shrunk_deprecated', array( 'array' ), array( 'deprecated' => '0.1.18 Use xfacets_kept.' ) ),
			xfacets_hc_entry( 'xfacets_retyped', array( 'string' ), array( 'stability' => 'advanced', 'return' => array( 'type' => 'array' ) ) ),
			xfacets_hc_entry( 'xfacets_return_narrowed', array( 'array' ), array( 'return' => array( 'type' => 'string[]' ) ) ),
			xfacets_hc_entry( 'xfacets_downgraded', array( 'array' ), array( 'stability' => 'internal' ) ),
			xfacets_hc_entry( 'xfacets_backend_narrowed', array( 'array' ), array( 'backend' => array( 'managed' ) ) ),
			xfacets_hc_entry( 'xfacets_surface_narrowed', array( 'array' ), array( 'surface' => array( 'rest', 'admin' ) ) ),
			xfacets_hc_entry( 'xfacets_surface_any', array( 'array' ), array( 'surface' => array( 'any' ) ) ),
			xfacets_hc_entry( 'xfacets_to_action', array( 'array' ), array( 'type' => 'action', 'return' => null ) ),
			xfacets_hc_entry( 'xfacets_added_unknown', array( 'array' ) ),
			xfacets_hc_entry( 'xfacets_added_missing', array( 'array' ), array( 'since' => null ) ),
			xfacets_hc_entry( 'xfacets_added_released', array( 'array' ), array( 'since' => '0.1.18' ) ),
		)
	);

	xfacets_same(
		array(
			'xfacets_added_missing is new since 0.1.17 and needs @since with its release version (found: none).',
			'xfacets_added_unknown is new since 0.1.17 and needs @since with its release version (found: Unknown).',
			'xfacets_backend_narrowed no longer covers backend wordpress.',
			'xfacets_downgraded stability was downgraded from public to internal.',
			'xfacets_removed_deprecated was removed.',
			'xfacets_return_narrowed return type changed from array to string[]; review required.',
			'xfacets_retyped parameter 1 changed type from array to string.',
			'xfacets_shrunk_deprecated lost parameters (2 → 1).',
			'xfacets_surface_narrowed no longer covers surface page.',
			'xfacets_to_action changed from filter to action.',
			'xfacets_to_action return type changed from array to none; review required.',
		),
		xfacets_hook_contract_compat( $previous, $current ),
		'Compatibility findings differ from the hand-written expectation.'
	);
};

$tests['compatibility_compares_browser_contracts'] = static function (): void {
	$event    = static fn( string $name, string $kind, string $stability, ?string $since = 'Unknown' ): array => array(
		'name'      => $name,
		'kind'      => $kind,
		'stability' => $stability,
		'since'     => $since,
	);
	$previous = xfacets_hc_release(
		array(),
		array(
			$event( 'xfacets-kept', 'jquery-event', 'public' ),
			$event( 'xfacets-removed', 'jquery-event', 'public' ),
			$event( 'xfacets-rekinded', 'jquery-event', 'advanced' ),
			$event( 'xfacets-downgraded', 'dom-event', 'public' ),
			$event( 'xfacets-internal-removed', 'dom-event', 'internal' ),
		)
	);
	$current  = xfacets_hc_release(
		array(),
		array(
			$event( 'xfacets-kept', 'jquery-event', 'public' ),
			$event( 'xfacets-rekinded', 'dom-event', 'advanced' ),
			$event( 'xfacets-downgraded', 'dom-event', 'legacy' ),
			$event( 'xfacets-added', 'dom-event', 'public' ),
			$event( 'xfacets-added-released', 'dom-event', 'public', '0.1.18' ),
		)
	);

	xfacets_same(
		array(
			'Browser xfacets-added is new since 0.1.17 and needs @since with its release version (found: Unknown).',
			'Browser xfacets-downgraded stability was downgraded from public to legacy.',
			'Browser xfacets-rekinded changed kind from jquery-event to dom-event.',
			'Browser xfacets-removed was removed.',
		),
		xfacets_hook_contract_compat( $previous, $current ),
		'Browser compatibility findings differ from the hand-written expectation.'
	);
	xfacets_count( 4, xfacets_hook_contract_compat( $previous, xfacets_hc_release( array(), array() ) ), 'Deleting every public/advanced browser contract was not reported once each.' );
};

$tests['compatibility_rejects_invalid_inputs_before_comparing'] = static function (): void {
	$valid = xfacets_hc_release( array( xfacets_hc_entry( 'xfacets_a', array( 'array' ) ) ) );

	xfacets_same(
		array( 'The current source has 1 contract error(s); fix them (see check) before comparing.' ),
		xfacets_hook_contract_compat( $valid, $valid, array( array( 'code' => 'missing-contract', 'where' => 'a.php:2', 'message' => 'x' ) ) ),
		'Current contract errors did not stop the comparison.'
	);

	$cases = array(
		'wrong schema'        => array_merge( $valid, array( 'schema' => 99 ) ),
		'string schema'       => array_merge( $valid, array( 'schema' => '1' ) ),
		'other plugin'        => array_merge( $valid, array( 'plugin' => array( 'slug' => 'xfacets-server', 'version' => '0.1.17' ) ) ),
		'inexact version'     => array_merge( $valid, array( 'plugin' => array( 'slug' => 'xfacets', 'version' => '0.1.x' ) ) ),
		'no hooks list'       => array_diff_key( $valid, array( 'hooks' => true ) ),
		'no browser list'     => array_diff_key( $valid, array( 'browser' => true ) ),
		'hook without params' => xfacets_hc_release( array( array_diff_key( xfacets_hc_entry( 'xfacets_a', array( 'array' ) ), array( 'params' => true ) ) ) ),
		'unknown stability'   => xfacets_hc_release( array( xfacets_hc_entry( 'xfacets_a', array( 'array' ), array( 'stability' => 'stable' ) ) ) ),
		'filter w/o return'   => xfacets_hc_release( array( xfacets_hc_entry( 'xfacets_a', array( 'array' ), array( 'return' => null ) ) ) ),
		'foreign hook name'   => xfacets_hc_release( array( xfacets_hc_entry( 'woocommerce_a', array( 'array' ) ) ) ),
		'duplicate hook'      => xfacets_hc_release( array( xfacets_hc_entry( 'xfacets_a', array( 'array' ) ), xfacets_hc_entry( 'xfacets_a', array( 'array' ) ) ) ),
		'bad browser kind'    => xfacets_hc_release( array(), array( array( 'name' => 'xfacets-x', 'kind' => 'event', 'stability' => 'public' ) ) ),
		'not a manifest'      => array( 'hello' => 'world' ),
	);

	foreach ( $cases as $label => $previous ) {
		$problems = xfacets_hook_contract_compat( $previous, $valid );
		xfacets_true( ! empty( $problems ), $label . ' was accepted as a previous manifest.' );
		foreach ( $problems as $problem ) {
			xfacets_contains( 'The previous manifest is invalid:', $problem, $label . ' produced a comparison instead of a rejection.' );
		}
	}

	xfacets_same( array(), xfacets_hook_contract_compat( $valid, $valid ), 'An identical valid manifest is not compatible with itself.' );
};

xfacets_run( $tests, 'hook contract parser tests' );
