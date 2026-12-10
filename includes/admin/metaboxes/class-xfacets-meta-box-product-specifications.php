<?php
/**
 * Product specifications metabox.
 *
 * @package XFacets/Admin/Metaboxes
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Specifications" tab to the WooCommerce product data metabox (a Vue-powered
 * hierarchical attribute editor, stored as both product meta `_product_specs` and the
 * `product_specifications` taxonomy, for use as a facet source).
 */
class XFacets_Meta_Box_Product_Specifications {

	/**
	 * Init hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'product_data_tabs' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'product_data_panels' ) );

		add_action( 'save_post', array( __CLASS__, 'save' ), 20, 2 );
	}

	/**
	 * Product data tabs filter
	 *
	 * Adds a new Extensions tab to the product data meta box.
	 *
	 * @param array $tabs Existing tabs.
	 *
	 * @return array
	 */
	public static function product_data_tabs( $tabs ) {
		$tabs['xfacets-ps'] = array(
			'label'    => _x( 'Specifications', 'xfacets', 'xfacets' ),
			'target'   => 'product_specifications_container',
			'class'    => array(),
			'priority' => 1000,
		);

		return $tabs;
	}

	/**
	 * Render additional panels in the product data metabox.
	 */
	public static function product_data_panels() {
		global $product_object, $post;

		// public static function output( $post ) {
		// $product_specifications = wc_get_object_terms( $post->ID, 'product_specifications' );
		$product_specs = get_post_meta( $post->ID, '_xfacets_product_specs', true );
		if ( ! empty( $product_specs ) ) {
			$product_specs = json_decode( $product_specs );
		} else {
			$product_specs = null;
		}
		/**
		Example structure:

		$product_specs = array(
			'ram' => array(
				'slug' => 'ram',
				'name' => 'RAM',
				'terms' =>
					array(
						'6-gb' => array(
							'slug' => '6-gb',
							'name' => '6 GB',
						)
					)
			) );
		*/
		$state = array(
			'product_id'    => $post->ID,
			'product_specs' => $product_specs,
		);
		?>
		<div id="product_specifications_container" class="panel hidden">
			<?php wp_nonce_field( 'xfacets-product-meta', '_xfacets_meta_nonce' ); ?>
			<div id="vue-product-spec" class="vue-app-not-initialised" data-state="<?php echo esc_attr( wp_json_encode( $state ) ); ?>">
				<input type="hidden" name="product_specs" :value="JSON.stringify(product_specs)"/>
				<div class="row">
					<div class="ps-categories float-start">
						<div class="ps-category"
							v-for="( spec_tax, tax_slug ) in product_specs" :id="'product_spec_tax_' + spec_tax.slug" :key="spec_tax.slug">
							<div class="ps-category-title">
								{{ spec_tax.name }}
							</div>
							<div class="ps-category-children">
								<template v-if="this.product_specs?.[spec_tax.slug]?.terms">
									<span v-for="( spec_term, spec_slug ) in this.product_specs?.[spec_tax.slug]?.terms"
											:id="'wrapper_term_' + tax_slug + '_' + spec_slug"
											:key="'wrapper_term_' + tax_slug + '_' + spec_slug.slug" >
										<label>
											{{ spec_term.name }}
											<a href="" :id="'term_' + spec_tax.slug + '_' + spec_slug"
												@click.prevent="check_term(false, spec_tax, spec_term)"
											><?php esc_html_e( 'Remove', 'xfacets' ); ?></a>
										</label>
									</span>
								</template>
							</div>
						</div>
					</div>

					<div class="ps-global-terms float-end">
						<div class="ps-global-term"
							v-for="(spec_tax, spec_slug) in get_specs()" :key="'global_' + spec_slug"
						>
							<div class="ps-global-term-title">{{ spec_tax.name }}</div>
							<div class="ps-global-term-items">
								<div v-for="( spec_term, spec_slug ) in get_spec_terms(spec_tax.slug)"
									:id="'ps-global-term-item-' + spec_tax.slug + '_' + spec_slug"
									:key="'ps-global-term-item-' + spec_tax.slug + '_' + spec_slug"
								>
									<label>
										<input type="checkbox" :id="'term_' + spec_tax.slug + '_' + spec_slug"
												:checked="has_product_spec(spec_tax.slug, spec_term.slug)"
												:value="spec_term.slug"
												@change="check_term($event.target.checked, spec_tax, spec_term)"
										>
										{{ spec_term.name }}
									</label>
								</div>
								<a href="" @click.prevent="show_add_new_spec_term = spec_tax.slug"><?php esc_html_e( 'Add new', 'xfacets' ); ?> {{ spec_tax.name }}</a>
							</div>

							<div class="ps-global-term-add-new"
								v-if="show_add_new_spec_term == spec_tax.slug"
							>
								<?php esc_html_e( 'Add new', 'xfacets' ); ?> {{ spec_tax.name }} value
								<input type="text" v-model="new_term" :placeholder="'New ' + spec_tax.name + ' value' " />
								<button class="button button-primary" href="" @click.prevent="show_add_new_spec_term = false"><?php esc_html_e( 'Cancel', 'xfacets' ); ?></button>
								<button class="button button-primary" href="" @click.prevent="add_new_term(spec_tax.slug)"><?php esc_html_e( 'Add', 'xfacets' ); ?></button>
							</div>

						</div>

						<a href="" @click.prevent="show_add_new_spec = true"><?php esc_html_e( 'Add new Product Specification', 'xfacets' ); ?></a>
						<div class="ps-global-spec-add-new"
							v-if="show_add_new_spec"
						>
							<?php esc_html_e( 'Add new Product Specification', 'xfacets' ); ?>
							<input type="text" v-model="new_spec" placeholder="<?php esc_attr_e( 'New spec', 'xfacets' ); ?>" />
							<button class="button button-primary" href="" @click.prevent="show_add_new_spec = false"><?php esc_html_e( 'Cancel', 'xfacets' ); ?></button>
							<button class="button button-primary" href="" @click.prevent="add_new_spec()"><?php esc_html_e( 'Add', 'xfacets' ); ?></button>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Save meta box data.
	 *
	 * @param int     $post_id
	 * @param WP_Post $post
	 */
	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['_xfacets_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_meta_nonce'] ) ), 'xfacets-product-meta' ) ) {
			return;
		}
		$product_specs = isset( $_POST['product_specs'] ) ? json_decode( sanitize_textarea_field( wp_unslash( $_POST['product_specs'] ) ), true ) : array();
		if ( ! is_array( $product_specs ) ) {
			$product_specs = array();
		}
		$product_cats        = isset( $_POST['tax_input']['product_cat'] )
			? array_map( 'absint', (array) wp_unslash( $_POST['tax_input']['product_cat'] ) )
			: array();
		$parent_product_cats = array();

		foreach ( $product_cats as $product_cat_id ) {
			$product_cat = get_term( $product_cat_id, 'product_cat' );
			if ( is_wp_error( $product_cat ) || $product_cat->parent ) {
				continue;
			}
			$parent_product_cats[] = $product_cat;
		}

		foreach ( $product_specs as $key => $ps ) {
			if ( empty( $ps['terms'] ) ) {
				unset( $product_specs[ $key ] );
			}
		}

		foreach ( $parent_product_cats as $product_cat ) {
			self::add_product_specs_to_product_cat( $product_specs, $product_cat );
		}

		if ( empty( $product_specs ) ) {
			$product_specs = null;
		} else {
			self::add_product_specs_tax( $post_id, $product_specs );
		}

		update_post_meta( $post_id, '_xfacets_product_specs', wp_json_encode( $product_specs ) );
	}

	/**
	 * When saving the product, save the product specifications as a product taxonomy for better search.
	 *
	 * @param $product_specs
	 * @param $product_cat
	 *
	 * @return void
	 */
	private static function add_product_specs_to_product_cat( &$product_specs, $product_cat ) {
		foreach ( $product_specs as $tax_slug => &$spec ) {

			$spec = (object) $spec;

			$spec_term = self::insert_product_spec_term( $spec, $product_cat );

			if ( stripos( $tax_slug, '-new' ) !== false ) {
				unset( $product_specs[ $tax_slug ] );
				$product_specs[ $spec->slug ] = $spec;
			}

			$spec->terms = (array) $spec->terms;
			foreach ( $spec->terms as $term_slug => &$term ) {

				$term = (object) $term;

				$spec_value_term = self::insert_product_spec_term( $term, $spec_term );

				// This happens when new terms are added
				if ( stripos( $term_slug, '-new' ) !== false ) {
					unset( $spec->terms[ $term_slug ] );
					$spec->terms[ $term->slug ] = $term;
				}
			}
		}
	}

	/**
	 * Create/Update the Product Specifications Taxonomy term.
	 *
	 * @param \stdClass|WP_Term     $term   Specification data or an existing taxonomy term.
	 * @param WP_Error|WP_Term|null $parent Parent taxonomy term, if any.
	 *
	 * @return WP_Error|WP_Term
	 */
	private static function insert_product_spec_term( $term, $parent = null ) {
		// if ( ! is_object( $term ) ) {
		// $term = (object) $term;
		// }
		if ( stripos( $term->slug, '-new' ) !== false ) {
			$term->slug = sanitize_title( trim( $term->slug, '-new' ) );
		}

		if ( $parent ) {
			$parent = self::insert_product_spec_term( $parent, $parent->parent ? get_term( $parent->parent, 'product_specifications' ) : null );
		}
		if ( is_wp_error( $parent ) ) {
			$parent = null;
		}

		$spec_term = term_exists( $term->slug, 'product_specifications', $parent ? $parent->term_id : null );
		if ( ! $spec_term ) {
			$spec_term = wp_insert_term(
				$term->name,
				'product_specifications',
				array(
					'slug'   => $term->slug,
					'parent' => $parent ? $parent->term_id : null,
				)
			);
		}
		if ( $spec_term && ! is_wp_error( $spec_term ) ) {
			update_term_meta( $spec_term['term_id'], '_xfacets_ps_slug', $term->slug );
			$spec_term     = get_term( $spec_term['term_id'], 'product_specifications' );
			$term->term_id = $spec_term->term_id;
		}
		return $spec_term;
	}

	/**
	 * Save the product specifications to the product taxonomy.
	 *
	 * @param $post_id
	 * @param $product_specs
	 *
	 * @return void
	 */
	private static function add_product_specs_tax( $post_id, $product_specs ) {
		if ( empty( $product_specs ) ) {
			return;
		}
		$specs = array();
		foreach ( $product_specs as $spec ) {
			foreach ( $spec->terms as $term ) {
				$specs[] = $term->term_id;
			}
		}
		wp_set_object_terms( $post_id, $specs, 'product_specifications' );
	}
}

XFacets_Meta_Box_Product_Specifications::init();