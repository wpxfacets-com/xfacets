<?php
/** Regression for all-language Sync and Settings totals under a selected admin language. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

function shortcode_atts( $defaults, $args ) {
	return array_merge( $defaults, array_intersect_key( (array) $args, $defaults ) );
}

final class WP_Query {
	public static string $adapter = 'polylang';
	public static string $language = 'en';
	public static array $last_args = array();
	public array $posts;
	public int $found_posts;

	public function __construct( array $args ) {
		self::$last_args = $args;
		$products = array( 103 => 'de', 102 => 'de', 101 => 'en' );
		// Model each provider's ambient-language constraint independently.
		$filtered = 'polylang' === self::$adapter
			? ! array_key_exists( 'lang', $args ) || '' !== $args['lang']
			: empty( $args['suppress_filters'] );
		if ( $filtered ) {
			$products = array_filter( $products, static fn( $language ) => self::$language === $language );
		}
		$this->found_posts = count( $products );
		$this->posts = array_slice(
			array_keys( $products ),
			(int) $args['offset'],
			$args['posts_per_page'] < 0 ? null : (int) $args['posts_per_page']
		);
	}
}

require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-abstract-indexable.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-indexable.php';

$indexable = new \XFacets\Indexables\XFacets_Product_Indexable();
foreach ( array( 'polylang', 'wpml' ) as $adapter ) {
	WP_Query::$adapter = $adapter;
	foreach ( array( 'en', 'de' ) as $language ) {
		WP_Query::$language = $language;
		if ( 3 !== $indexable->get_items_count_total() ) {
			throw new RuntimeException( "Catalogue total inherited {$adapter} admin language {$language}." );
		}
		if ( 1 !== WP_Query::$last_args['posts_per_page'] || false !== WP_Query::$last_args['no_found_rows'] ) {
			throw new RuntimeException( 'A count must retain the full total without loading every product ID.' );
		}
		if ( array( 'product' ) !== WP_Query::$last_args['post_type']
			|| 'publish' !== WP_Query::$last_args['post_status']
			|| false !== WP_Query::$last_args['has_password']
		) {
			throw new RuntimeException( 'Catalogue counting broadened the eligible product population.' );
		}
		$batch = $indexable->get_items_to_sync( array( 'limit' => 2, 'offset' => 1 ) );
		if ( 3 !== $batch['total'] || array( 102, 101 ) !== $batch['items'] ) {
			throw new RuntimeException( 'Full-catalogue pagination lost a language or changed its offset.' );
		}
		echo "PASS {$adapter} catalogue total and batch ignore admin {$language}\n";
	}
}
