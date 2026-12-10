<?php
/**
 * Constants the plugin reads but never declares — they come from each site's wp-config.php.
 *
 * Every use is already behind a defined() guard, so these exist only to give PHPStan a type.
 * The values are placeholders; phpstan.neon lists them as dynamic so the guards are not folded.
 */

defined( 'XFACETS_API_BASE' )                 || define( 'XFACETS_API_BASE', '' );
defined( 'XFACETS_DISABLE_SYNC' )             || define( 'XFACETS_DISABLE_SYNC', false );
defined( 'XFACETS_DISABLE_SEARCH_ANALYTICS' ) || define( 'XFACETS_DISABLE_SEARCH_ANALYTICS', false );

// Declared by the plugin bootstrap before anything else loads.
defined( 'XFacets_ABSPATH' )         || define( 'XFacets_ABSPATH', dirname( __DIR__ ) . '/' );
defined( 'XFacets_VERSION' )         || define( 'XFacets_VERSION', '0.0.0' );
defined( 'XFacets_PLUGIN_BASENAME' ) || define( 'XFacets_PLUGIN_BASENAME', 'xfacets/xfacets.php' );

// Set by the companion theme kit, not by this plugin.
defined( 'XFACETS_CLIENT_SIDE_CACHE_VERSION' ) || define( 'XFACETS_CLIENT_SIDE_CACHE_VERSION', '' );

