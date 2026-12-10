<?php
/**
 * Admin Sync page and global sync runner translation strings.
 *
 * @package XFacets/I18n
 */

defined( 'ABSPATH' ) || exit;

return array(
	'XFacets navigation'                               => __( 'XFacets navigation', 'xfacets' ),
	'Filters'                                          => __( 'Filters', 'xfacets' ),
	'Settings'                                         => __( 'Settings', 'xfacets' ),
	'Elastic Server'                                   => __( 'Elastic Server', 'xfacets' ),
	'Sync'                                             => __( 'Sync', 'xfacets' ),
	'Elasticsearch'                                    => __( 'Elasticsearch', 'xfacets' ),
	'Products index'                                   => __( 'Products index', 'xfacets' ),
	'Keep the search index in sync with your catalog.' => __( 'Keep the search index in sync with your catalog.', 'xfacets' ),
	'Last full re-index:'                              => __( 'Last full re-index:', 'xfacets' ),
	'Managed gateway connected'                        => __( 'Managed gateway connected', 'xfacets' ),
	'LIVE'                                             => __( 'LIVE', 'xfacets' ),
	'Elastic Server is not connected'                  => __( 'Elastic Server is not connected', 'xfacets' ),
	'Checking the Elastic Server connection…'          => __( 'Checking the Elastic Server connection…', 'xfacets' ),
	'Recheck status'                                   => __( 'Recheck status', 'xfacets' ),
	'Checking…'                                        => __( 'Checking…', 'xfacets' ),
	'Connect the server before starting a product re-index.' => __( 'Connect the server before starting a product re-index.', 'xfacets' ),
	'Open Elastic Server settings'                     => __( 'Open Elastic Server settings', 'xfacets' ),
	'Newly indexed products'                           => __( 'Newly indexed products', 'xfacets' ),
	'Failed products'                                  => __( 'Failed products', 'xfacets' ),
	'Items on Elastic Server'                          => __( 'Items on Elastic Server', 'xfacets' ),
	'Total indexed items'                              => __( 'Total indexed items', 'xfacets' ),
	'Max allowed sync items'                           => __( 'Max allowed sync items', 'xfacets' ),
	'Unlimited'                                        => __( 'Unlimited', 'xfacets' ),
	'Indexing products…'                               => __( 'Indexing products…', 'xfacets' ),
	/* translators: %s: number of products per indexing batch (replaced client-side). */
	'Do not close wp-admin — indexing runs in batches of %s.' => __( 'Do not close wp-admin — indexing runs in batches of %s.', 'xfacets' ),
	'products'                                         => __( 'products', 'xfacets' ),
	'estimating…'                                      => __( 'estimating…', 'xfacets' ),
	'remaining'                                        => __( 'remaining', 'xfacets' ),
	'Full Re-index'                                    => __( 'Full Re-index', 'xfacets' ),
	'Stop Indexing'                                    => __( 'Stop Indexing', 'xfacets' ),
	'Are you sure you want to rebuild the products index? Filtering may be incomplete until indexing finishes.' => __( 'Are you sure you want to rebuild the products index? Filtering may be incomplete until indexing finishes.', 'xfacets' ),
	'Are you sure you want to rebuild the products index? Filtering may be incomplete until indexing finishes. With Semantic Search enabled, cached embeddings are reused for unchanged products and new or modified products are generated in the background while search temporarily uses lexical mode.' => __( 'Are you sure you want to rebuild the products index? Filtering may be incomplete until indexing finishes. With Semantic Search enabled, cached embeddings are reused for unchanged products and new or modified products are generated in the background while search temporarily uses lexical mode.', 'xfacets' ),
	'Semantic Search is enabled'                       => __( 'Semantic Search is enabled', 'xfacets' ),
	'Full Re-index reuses cached embeddings for unchanged products. New or modified products are generated in the background while search stays lexical until the new index reaches full coverage.' => __( 'Full Re-index reuses cached embeddings for unchanged products. New or modified products are generated in the background while search stays lexical until the new index reaches full coverage.', 'xfacets' ),
	'View Semantic Search progress'                    => __( 'View Semantic Search progress', 'xfacets' ),
	'Re-index complete'                                => __( 'Re-index complete', 'xfacets' ),
	'Indexing stopped'                                 => __( 'Indexing stopped', 'xfacets' ),
	'No products were found to index.'                 => __( 'No products were found to index.', 'xfacets' ),
	'View Sync'                                        => __( 'View Sync', 'xfacets' ),
	'Toggle sync details'                              => __( 'Toggle sync details', 'xfacets' ),
	'Dismiss'                                          => __( 'Dismiss', 'xfacets' ),
	'Indexed'                                          => __( 'Indexed', 'xfacets' ),
	'Failed'                                           => __( 'Failed', 'xfacets' ),
	'Batch size'                                       => __( 'Batch size', 'xfacets' ),
	'Stop indexing'                                    => __( 'Stop indexing', 'xfacets' ),
	'Sync is running in the background while wp-admin remains open.' => __( 'Sync is running in the background while wp-admin remains open.', 'xfacets' ),
	'No indexing needed in Free mode'                  => __( 'No indexing needed in Free mode', 'xfacets' ),
	'Local WordPress filtering queries your WooCommerce products directly. Connect a Managed Elasticsearch plan if you want a dedicated search index.' => __( 'Local WordPress filtering queries your WooCommerce products directly. Connect a Managed Elasticsearch plan if you want a dedicated search index.', 'xfacets' ),
);
