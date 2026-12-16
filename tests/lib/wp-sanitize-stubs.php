<?php
/**
 * Shared faithful WordPress sanitization and escaping stubs for offline tests.
 *
 * Mirrors WordPress core behavior closely enough that missing sanitization,
 * unescaped HTML/attributes, or unsafe URL protocols can actually fail tests.
 * Every helper is guarded with function_exists() so existing per-file tests can
 * adopt this module incrementally without redeclaration fatals.
 *
 * @package XFacets\Tests
 */

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ): string {
		if ( is_object( $str ) || is_array( $str ) ) {
			return '';
		}

		$filtered = (string) $str;
		// Strip script/style blocks like wp_strip_all_tags( $str, true ).
		$filtered = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $filtered );
		$filtered = strip_tags( $filtered );
		// Collapse line breaks, tabs, and repeated whitespace to a single space.
		$filtered = (string) preg_replace( '/[\r\n\t ]+/', ' ', $filtered );
		$filtered = trim( $filtered );
		// Strip octets (%xx) and control characters as WordPress core does.
		$filtered = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $filtered );

		return $filtered;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ): string {
		if ( ! is_scalar( $key ) ) {
			return '';
		}

		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

if ( ! function_exists( 'sanitize_html_class' ) ) {
	function sanitize_html_class( $classname, $fallback = '' ): string {
		$sanitized = (string) preg_replace( '|%[a-fA-F0-9][a-fA-F0-9]|', '', (string) $classname );
		$sanitized = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $sanitized );
		if ( '' === $sanitized && '' !== (string) $fallback ) {
			return sanitize_html_class( $fallback );
		}

		return $sanitized;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ): string {
		return esc_html( $text );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( $text, $domain = 'default' ): string {
		return esc_attr( $text );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url, $protocols = null ): string {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}

		$url = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $url );
		$allowed = is_array( $protocols ) ? $protocols : array( 'http', 'https', 'mailto', 'tel' );

		if ( preg_match( '/^([a-zA-Z][a-zA-Z0-9+\-.]*):/', $url, $matches ) ) {
			$scheme = strtolower( $matches[1] );
			if ( ! in_array( $scheme, $allowed, true ) ) {
				return '';
			}
		}

		return $url;
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url, $protocols = null ): string {
		$clean = esc_url_raw( $url, $protocols );
		if ( '' === $clean ) {
			return '';
		}

		return htmlspecialchars( $clean, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
