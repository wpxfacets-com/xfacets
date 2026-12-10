import { createApp } from 'vue/dist/vue.esm-bundler.js'

// Vue app mounted on the WooCommerce product edit screen (#vue-product-spec):
// lets an editor assign per-product "specifications" (arbitrary taxonomy-like
// term groups) on top of a set of "global" specs inherited from the product's
// categories, fetched via the `xfacets_get_global_product_specifications` AJAX action.
window.jQuery( document ).ready( function ( $ ) {
	const $mount = $( '#vue-product-spec' )
	if ( ! $mount.length ) {
		return
	}

	const state = $mount.data( 'state' ) || {}

	createApp( {
		data() {
			return {
				product_id: state.product_id,
				global_product_specs: {},
				product_specs: state.product_specs ?? {},

				show_add_new_spec: '',
				show_add_new_spec_term: '',
				new_term: '',
				new_spec: '',
			}
		},
		mounted() {
			this.fetch_global_product_specifications()
			$( '#product_catchecklist[data-wp-lists="list:product_cat"]' ).on( 'wpListAddEnd', () => {
				this.fetch_global_product_specifications()
			} )
		},
		methods: {
			get_spec_terms( taxSlug ) {
				let terms = this.product_specs?.[ taxSlug ]?.terms ?? {}
				if ( this.global_product_specs?.[ taxSlug ]?.terms ) {
					terms = Object.assign( {}, terms, this.global_product_specs[ taxSlug ].terms )
				}
				return terms
			},
			get_specs() {
				let specs = this.product_specs
				if ( this.global_product_specs ) {
					specs = Object.assign( {}, specs, this.global_product_specs )
				}
				return specs
			},
			fetch_global_product_specifications() {
				const $wrapper = $( '.global_product_specs-wrapper' )
				if ( window.XKIT_Utils?.blockUI ) {
					window.XKIT_Utils.blockUI( $wrapper )
				}

				const ajaxUrl = window.xkit_params?.ajax_url || window.ajaxurl || ''
				$.ajax( {
					type: 'POST',
					url: ajaxUrl,
					data: {
						action: 'xfacets_get_global_product_specifications',
						_xfacets_nonce: $( '#_xfacets_meta_nonce' ).val(),
						product_cats: $( 'input[name="tax_input[product_cat][]"]' )
							.map( function () {
								return $( this ).is( ':checked' ) ? this.value : null
							} )
							.get(),
					},
				} ).always( ( res ) => {
					if ( typeof $wrapper.unblock === 'function' ) {
						$wrapper.unblock()
					}
					if ( res?.data?.specs ) {
						this.global_product_specs = Object.assign( {}, res.data.specs )
					}
				} )
			},
			check_term( checked, specTax, spec ) {
				if ( checked ) {
					if ( ! Object.prototype.hasOwnProperty.call( this.product_specs, specTax.slug ) ) {
						this.product_specs[ specTax.slug ] = {
							terms: {},
							slug: specTax.slug,
							name: specTax.name,
						}
					}
					this.product_specs[ specTax.slug ].terms[ spec.slug ] = spec
				} else if ( this.product_specs[ specTax.slug ]?.terms ) {
					delete this.product_specs[ specTax.slug ].terms[ spec.slug ]
				}
			},
			add_new_term( taxSlug ) {
				if ( ! this.new_term.trim() ) {
					return
				}
				const termSlug = this.new_term + '-new'
				this.product_specs[ taxSlug ].terms[ termSlug ] = { slug: termSlug, name: this.new_term }
				this.new_term = ''
			},
			add_new_spec() {
				if ( ! this.new_spec.trim() ) {
					return
				}
				const taxSlug = this.new_spec + '-new'
				this.product_specs[ taxSlug ] = {
					terms: {},
					slug: taxSlug,
					name: this.new_spec,
				}
				this.new_spec = ''
			},
			add_global_spec( $event, specTax ) {
				if ( ! $event.target.checked ) {
					return
				}
				this.product_specs[ specTax.slug ] = {
					terms: {},
					slug: specTax.slug,
					name: specTax.name,
				}
			},
			has_product_spec( specSlug, specTermSlug ) {
				return Boolean(
					this.product_specs[ specSlug ]?.terms
					&& Object.prototype.hasOwnProperty.call( this.product_specs[ specSlug ].terms, specTermSlug )
				)
			},
		},
	} ).mount( '#vue-product-spec' )
} )
