<template>
	<section class="xkit-fieldset">
		<h3>{{ t( 'Facet data settings' ) }}</h3>
		<div class="xkit-field">
			<label for="xf-facet-source">
				<span>{{ t( 'Facet source' ) }}</span>
				<select v-model="facet.source" id="xf-facet-source">
					<option value="">{{ t( 'Select facet source' ) }}</option>
					<option v-for="source in config.sources" :key="source.id" :value="source.id">
						{{ source.name }}
					</option>
				</select>
			</label>

		</div>

		<div v-show="facet.source !== '' && facet.source !== enums.search_fields" class="xkit-field">
			<div>
					<span class="xkit-field__label">{{ t( 'Facet value' ) }}</span>

					<!-- Taxonomy -->
					<select
						v-show="facet.source === enums.taxonomy"
						v-model="facet.source_value.taxonomy"
					>
						<option value="">{{ t( 'Select facet value' ) }}</option>
						<option v-for="opt in taxonomyOptions" :key="opt.value" :value="opt.value">
							{{ opt.label }}
						</option>
					</select>

					<!-- Meta field (free text) -->
					<input
						v-show="facet.source === enums.meta_field"
						v-model="facet.source_value.meta_field"
						type="text"
					/>

					<!-- WooCommerce -->
					<select
						v-show="facet.source === enums.woocommerce"
						v-model="facet.source_value.woocommerce"
					>
						<option value="">{{ t( 'Select facet value' ) }}</option>
						<option v-for="opt in woocommerceOptions" :key="opt.value" :value="opt.value">
							{{ opt.label }}
						</option>
					</select>

					<!-- Product attributes -->
					<select
						v-show="facet.source === enums.product_attribute"
						v-model="facet.source_value.product_attribute"
					>
						<option value="">{{ t( 'Select facet value' ) }}</option>
						<option v-for="opt in productAttributeOptions" :key="opt.value" :value="opt.value">
							{{ opt.label }}
						</option>
					</select>
			</div>
		</div>

		<div v-if="facet.source === enums.search_fields" class="xkit-field">
			<span class="xkit-field__label">{{ t( 'Search fields' ) }}</span>
			<p class="xkit-field__hint">{{ t( 'These fields apply only to this Search facet. The Search Bar and other Search facets keep their own fields.' ) }}</p>
			<SearchFieldsEditor
				v-model="facet.search_fields"
				:config="config.search_fields"
				id-prefix="xf-facet-search-fields"
				:t="t"
				@update:editing="emit( 'field-draft', $event )"
			/>
		</div>
	</section>
</template>

<script setup>
// The facet's "data settings": the Source dropdown plus the source-value control that swaps
// shape depending on the chosen filtering source (select or free text). A Search facet instead
// edits its own field list with the shared SearchFieldsEditor; FacetModal saves it.
import { computed, watch } from 'vue'
import { useAdminConfig } from '@/composables/useAdminConfig'
import SearchFieldsEditor from '@/apps/admin/elastic-server/SearchFieldsEditor.vue'

const props = defineProps( {
	facet: { type: Object, required: true },
} )

// Whether a search-field draft is open; FacetModal must not save while it is.
const emit = defineEmits( [ 'field-draft' ] )

const { config, t } = useAdminConfig()
const enums = config.enums
const facet = props.facet

const taxonomyOptions = computed( () => config.source_values?.taxonomy ?? [] )
const woocommerceOptions = computed( () => config.source_values?.woocommerce ?? [] )
const productAttributeOptions = computed( () => config.source_values?.product_attribute ?? [] )
// Search Fields has one valid presentation. Select it immediately and let the display-type
// allowlist clear Search automatically if the user later chooses a different source. A new
// Search facet starts from the editable default fields; an existing facet saved before it owned
// fields keeps an empty list until the administrator configures it explicitly.
watch( () => facet.source, ( source ) => {
	if ( source === enums.search_fields ) {
		facet.source_value.search_fields = ''
		facet.display_type = 'search'
		if ( ! facet.id && ! facet.search_fields?.length ) {
			facet.search_fields = JSON.parse( JSON.stringify( config.search_fields.defaults.fields ) )
		}
	}
} )
</script>
