<?php
/**
 * Minimal stubs for Polylang's optional public API.
 *
 * Only unguarded calls need declarations here. Runtime code still detects Polylang through
 * function_exists() before selecting its catalogue-language adapter.
 */

/**
 * @param  array{fields?: string, hide_empty?: bool|int} $args
 * @return list<string>
 */
function pll_languages_list( $args = array() ) {}

/**
 * @param  int    $post_id
 * @param  string $field
 * @return string|false
 */
function pll_get_post_language( $post_id, $field = 'slug' ) {}

/**
 * Register one translatable string with Polylang.
 *
 * @param string      $name      Stable string name.
 * @param string      $string    Source string.
 * @param string      $group     Translation group.
 * @param bool|string $multiline Whether multiline editing is allowed.
 * @return void
 */
function pll_register_string( $name, $string, $group = 'polylang', $multiline = false ) {}

/**
 * Translate a registered string in the current language.
 *
 * @param  string $string Source string.
 * @return string
 */
function pll__( $string ) {}

/**
 * Translate a registered string into a given language.
 *
 * @param  string $string Source string.
 * @param  string $lang   Language slug.
 * @return string
 */
function pll_translate_string( $string, $lang ) {}
