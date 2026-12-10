<template>
	<div ref="root" :class="'xfacets-facet range ' + facet.slug + ' ' + facet_range_type" >
		<FacetTitle :facet="props.facet" />
		<FacetBody :facet="props.facet" >
			<div v-if="facet_range_type == 'inputs'" class="facet-range-inputs">
				<input type="text" class="min-value"
				       @keyup="input_changed = true"
				       v-model="min_value"
				/>
				<span class="range-inputs-divider">-</span>
				<input type="text" class="max-value"
				       @keyup="input_changed = true"
				       v-model="max_value"
				/>
			</div>
			<div v-else class="facet-range-wrap">
				<div class="facet-range"></div>
			</div>

			<span class="facet-range-label"></span>
			<div>
				<input type="button" class="facet-range-apply button"
				       v-if="input_changed"
				       :value="$t( 'Apply' )"
				       @click="apply_facet_inputs_values"
				/>
				<input type="button" class="facet-range-reset button button-secondary"
				       v-show="store.facets[facet.slug].selected_values.length"
				       :value="$t( 'Reset' )"
				       @click="reset_facet"
				/>
			</div>
		</FacetBody>
	</div>
</template>
<script setup>
// Numeric range facet: renders either two plain min/max inputs (`display_type ==
// 'single_range'`) or a noUiSlider bar, depending on `facet_range_type`. Slider setup/teardown
// is imperative jQuery/noUiSlider code (not reactive Vue bindings) because noUiSlider owns its
// own DOM once created.
import { nextTick, ref, onMounted } from 'vue'
import { useSearchStore } from '@/stores/search-store'
import { SOURCES } from '@/facet-usage/classifier.js'
import FacetBody from "./parts/FacetBody.vue";
import FacetTitle from "./parts/FacetTitle.vue";

const props = defineProps({
	facet: Object
})

let $ = jQuery

const store = useSearchStore()

let facet = props.facet
let facet_range_type = facet.display_type == 'single_range' ? 'inputs' : 'slider'
var facet_slug = facet.slug;

const root = ref(null)
let $el = null
let min_value = ref('')
let max_value = ref('')
let input_changed = ref(false )

onMounted(() => {
	// the DOM element will be assigned to the ref after initial render
	$el = root.value // this is your $el
})

/**
 * (Re-)initialize the range UI from the store's current facet state: syncs the input values,
 * and either builds the noUiSlider bar (once, guarded by a `slider-ready` class) or renders
 * the static label for the inputs variant. No-ops if the facet's value range is invalid
 * (null start, or min > max).
 */
let init_sliders = function () {
	var $wrapper = $($el);
	var store_facet = store.facets[facet_slug];
	min_value.value = store_facet.selected_values[0] ?? ''
	max_value.value = store_facet.selected_values[1] ?? ''

	// custom slider options
	var slider_opts =  {
		range: { min: store_facet.values[0] ?? 0, max:  store_facet.values[1] ?? 0 },
		step: 1,
		connect: true
	};
	slider_opts.start = [ store_facet.selected_values[0] ?? slider_opts.range.min, store_facet.selected_values[1] ?? slider_opts.range.max ]

	// fail if start values are null
	if (null === slider_opts.start[0]) {
		return;
	}

	// fail on invalid ranges
	if (parseFloat(slider_opts.range.min) > parseFloat(slider_opts.range.max)) {
		// maybe update label
		return;
	}

	if ( facet_range_type == 'inputs' ) {
		init_facet_inputs()
	} else {
		init_slider_bar()
	}

	function init_slider_bar(){
		var $slider = $wrapper.find( '.facet-range' )

		if ( $slider.hasClass('slider-ready') ) {
			return;
		}

		noUiSlider.create($slider[0], slider_opts);
		$slider.addClass('slider-ready')

		$slider[0].noUiSlider.on('update', function(values, handle) {
			set_slider_label( $wrapper, values[0], values[1], slider_opts )
		});
		// `set` fires once when the shopper releases a handle (or taps/keys it), never while
		// dragging; the programmatic re-sync in `update_sliders()` passes `fireSetEvent = false`.
		// It is therefore the slider's commit point and the only one that counts as manual.
		$slider[0].noUiSlider.on('set', function( values, handle) {
			if ( ! $slider.hasClass('slider-ready') ) {
				return;
			}
			store.set_facet_selected_value( facet_slug, [ values[0], values[1] ] )
			store.search_products( { source: SOURCES.MANUAL, facet: facet_slug } )
		});


	}
	function init_facet_inputs() {
		let $inputs = $wrapper.find( '.facet-range-inputs' )
		set_slider_label( $wrapper, slider_opts.range.min, slider_opts.range.max, slider_opts )
	}

	/**
	 * Format a numeric slider endpoint using standard `Intl.NumberFormat` and WooCommerce's
	 * configured decimal/thousands separators (supports `0,0`, `0,0.00`, and compact `a` suffix).
	 */
	function formatRangeNumber( input, format, opts ) {
		var numeric = Number( input );
		if ( ! Number.isFinite( numeric ) ) {
			numeric = 0;
		}
		var spec = String( format || '0,0' );
		var compact = spec.includes( 'a' );
		var useGrouping = spec.includes( ',' );
		var dotIndex = spec.indexOf( '.' );
		var decimals = dotIndex === -1 ? 0 : spec.slice( dotIndex + 1 ).replace( /[^0]/g, '' ).length;
		var decimalSep = opts && typeof opts.decimal_separator === 'string' ? opts.decimal_separator : '.';
		var thousandsSep = opts && typeof opts.thousands_separator === 'string' ? opts.thousands_separator : ',';

		var intlOptions = {
			useGrouping: useGrouping,
			minimumFractionDigits: decimals,
			maximumFractionDigits: decimals,
		};
		if ( compact ) {
			intlOptions.notation = 'compact';
			intlOptions.compactDisplay = 'short';
		}

		var parts = new Intl.NumberFormat( 'en-US', intlOptions ).formatToParts( numeric );
		return parts.map( function ( part ) {
			if ( part.type === 'decimal' ) {
				return decimalSep;
			}
			if ( part.type === 'group' ) {
				return thousandsSep;
			}
			return part.value;
		} ).join( '' );
	}

	/**
	 * Render the formatted "min — max" (or single value, if equal) price/number label
	 * using WooCommerce's configured locale separators.
	 */
	function set_slider_label($slider, min, max, opts ) {
		var format = xfacets_search_data.price_format;
		var default_opts = {
			decimal_separator: xfacets_search_data['decimal_separator'],
			thousands_separator: xfacets_search_data['thousands_separator']
		};

		opts = Object.assign( default_opts, opts )

		var prefix = ''//FWP.settings[facet_name]['prefix'];
		var suffix = ''//FWP.settings[facet_name]['suffix'];

		if ( min === max ) {
			var label = prefix + formatRangeNumber( min, format, opts ) + suffix;
		}
		else {
			var label = prefix + formatRangeNumber( min, format, opts ) + suffix + ' &mdash; ' +
			            prefix + formatRangeNumber( max, format, opts ) + suffix;
		}
		$slider.find('.facet-range-label').html(label);
	}
}
/**
 * Sync the min/max text inputs from the store after a search (inputs variant only).
 */
let update_inputs = function(){
	let store_facet = store.facets[facet_slug];

	min_value.value = store_facet.selected_values[0] ?? ''
	max_value.value = store_facet.selected_values[1] ?? ''
}
/**
 * Sync the noUiSlider's range/start options from the store after a search (slider variant
 * only) — if the facet was reset, rebuilds the range from the fresh server-provided min/max.
 */
let update_sliders = function(){
	let $slider = $('.facet-range', $el);
	let store_facet = store.facets[facet_slug];

	if ( ! $slider.hasClass('slider-ready')) {
		return;
	}

	let slider_opts = {
		range: $slider[0].noUiSlider.options.range
	}
	// If we reset the facet, we reset the range based on server results.
	if ( ! store_facet.selected_values.length ) {
		slider_opts.range= { min: store_facet.values[0] ?? 0, max: store_facet.values[1] ?? 0 }
	}
	slider_opts.start = [ store_facet.selected_values[0] ?? slider_opts.range.min, store_facet.selected_values[1] ?? slider_opts.range.max ]

	if ( facet_range_type != 'inputs' ) {
		$slider[0].noUiSlider.updateOptions(slider_opts, false);
	}
}
/**
 * Apply the typed min/max input values (inputs variant) as the facet's selected range and
 * re-search. Empty inputs fall back to the facet's server-provided min/max.
 */
let apply_facet_inputs_values = function (){
	if ( ! min_value.value ) {
		min_value.value = store.facets[facet_slug].values?.[0]
	}
	if ( ! max_value.value ) {
		max_value.value = store.facets[facet_slug].values?.[1]
	}

	store.set_facet_selected_value( facet_slug, [ min_value.value, max_value.value ] )
	// reset visibility.
	input_changed.value = false
	store.search_products( { source: SOURCES.MANUAL, facet: facet_slug } );
}
/**
 * Clear this facet's selected range and re-search. The slider itself is then rebuilt by
 * `update_sliders()` once the search's `$onAction` `after` hook runs.
 */
let reset_facet = function () {
	store.set_facet_selected_value( facet_slug, [] )
	min_value.value = ''
	max_value.value = ''

	store.search_products( { source: SOURCES.MANUAL, facet: facet_slug } );
}

// Rebuild the slider after the initial server data loads, and re-sync the inputs/slider
// after every subsequent search (values/range may have narrowed with other facet selections).
store.$onAction(
	({
		name, // name of the action
		store, // store instance, same as `someStore`
		args, // array of parameters passed to the action
		after, // hook after the action returns or resolves
		onError, // hook if the action throws or rejects
	}) => {
		if ( ['initial_load_data_from_server' ].includes( name ) ) {
			// this will trigger if the action succeeds and after it has fully run.
			// it waits for any returned promised
			after((result) => {
				init_sliders()
			})
		}
		if ( ['search_products' ].includes( name ) ) {
			after((result) => {
				if ( facet_range_type == 'inputs' ) {
					update_inputs()
				} else {
					update_sliders()
				}

			})
		}
	})


nextTick(function() {
	init_sliders()
})


</script>