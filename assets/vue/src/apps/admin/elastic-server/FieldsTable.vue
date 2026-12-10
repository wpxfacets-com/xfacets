<template>
	<div class="xkit-fields-table-wrap">
		<table class="xkit-fields-table">
			<thead>
				<tr>
					<th>{{ t( 'Field' ) }}</th>
					<th class="xkit-fields-table__optional">{{ t( 'Source' ) }}</th>
					<th>{{ t( 'Matching' ) }}</th>
					<th class="xkit-fields-table__optional">{{ t( 'Elasticsearch field' ) }}</th>
					<th>{{ t( 'Weight' ) }}</th>
					<th><span class="screen-reader-text">{{ t( 'Actions' ) }}</span></th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="( field, index ) in fields" :key="fieldKey( field )">
					<td>
						<div class="xkit-field-name">
							<span class="xkit-field-name__icon" aria-hidden="true">Aa</span>
							<div>
								<strong>{{ fieldLabel( field ) }}</strong>
								<span>{{ field.source_value }}</span>
							</div>
						</div>
					</td>
					<td class="xkit-fields-table__optional"><span class="xkit-source-chip">{{ sourceLabel( field.source ) }}</span></td>
					<td><span class="xkit-source-chip" :class="{ 'has-error': ! supportedMatches( field, config ).includes( field.match ) }">{{ matchLabel( field.match ) }}</span></td>
					<td class="xkit-fields-table__optional"><code class="xkit-es-path">{{ previewPath( field, config ) }}</code></td>
					<td>
						<div class="xkit-weight" :class="{ 'has-error': ! validWeight( field.weight ) }">
							<input
								type="number"
								:min="config.defaults.min_weight"
								:max="config.defaults.max_weight"
								step="0.1"
								:value="field.weight"
								:disabled="disabled"
								:aria-label="`${ t( 'Weight for' ) } ${ fieldLabel( field ) }`"
								@input="emit( 'update-weight', index, $event.target.value )"
							/>
							<span>×</span>
						</div>
					</td>
					<td>
						<div class="xkit-row-actions">
							<button
								type="button"
								class="xkit-btn xkit-btn--ghost xkit-btn--small"
								:disabled="disabled"
								:aria-label="`${ t( 'Edit' ) } ${ fieldLabel( field ) }`"
								@click="emit( 'edit', index, $event.currentTarget )"
							>{{ t( 'Edit' ) }}</button>
							<button type="button" class="xkit-btn xkit-btn--icon xkit-btn--danger xkit-btn--small" :disabled="disabled" :aria-label="`${ t( 'Delete' ) } ${ fieldLabel( field ) }`" @click="emit( 'delete', index )">×</button>
						</div>
					</td>
				</tr>
			</tbody>
		</table>
	</div>
</template>

<script setup>
import { fieldKey, previewPath, supportedMatches } from '@/apps/admin/search-fields'

const props = defineProps( {
	fields: { type: Array, required: true },
	config: { type: Object, required: true },
	disabled: { type: Boolean, default: false },
	t: { type: Function, required: true },
} )

const emit = defineEmits( [ 'update-weight', 'edit', 'delete' ] )

function sourceLabel( source ) {
	return props.config.field_sources.find( ( item ) => item.value === source )?.label || source
}

function matchLabel( match ) {
	return props.config.field_matches.find( ( item ) => item.value === match )?.label || match
}

function valueOption( field ) {
	return ( props.config.field_source_values[ field.source ] || [] ).find( ( item ) => item.value === field.source_value )
}

function fieldLabel( field ) {
	return valueOption( field )?.label || humanize( field.source_value )
}

function humanize( value ) {
	return String( value ).replace( /^_+/, '' ).replace( /[-_]+/g, ' ' ).replace( /\b\w/g, ( letter ) => letter.toUpperCase() )
}

function validWeight( weight ) {
	const value = Number( weight )
	return '' !== weight && Number.isFinite( value ) && value >= props.config.defaults.min_weight && value <= props.config.defaults.max_weight
}
</script>
