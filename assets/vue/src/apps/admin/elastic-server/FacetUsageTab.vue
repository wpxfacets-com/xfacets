<template>
	<Card
		class="xkit-facet-usage"
		:title="t( 'Popular Facets' )"
		:description="t( 'See which filters shoppers use in each category and preview a suggested order.' )"
	>
		<template #actions>
			<div v-if="state.readable" class="xkit-facet-usage__actions">
				<a
					v-if="canExport"
					class="xkit-btn xkit-btn--small"
					:href="csvUrl"
					download
				>{{ t( 'Export CSV' ) }}</a>
				<button v-else type="button" class="xkit-btn xkit-btn--small" disabled>{{ t( 'Export CSV' ) }}</button>
			</div>
		</template>

		<section class="xkit-facet-usage__section xkit-facet-usage__activation" aria-labelledby="xfacets-fu-activation">
			<h3 id="xfacets-fu-activation">{{ t( 'Collection' ) }}</h3>
			<label class="xkit-facet-usage__switch" for="xfacets-fu-enabled">
				<input
					id="xfacets-fu-enabled"
					type="checkbox"
					:checked="state.enabled"
					:disabled="Boolean( lifecycleBusy )"
					aria-describedby="xfacets-fu-enabled-hint"
					@change="toggle( $event )"
				/>
				<span>{{ t( 'Collect Popular Facets statistics on this site' ) }}</span>
			</label>
			<p id="xfacets-fu-enabled-hint" class="xkit-facet-usage__hint">{{ t( 'Collect filter usage statistics locally. You manage cookie consent on your site.' ) }}</p>
			<XkitMessage
				v-if="state.foreign_origin"
				tone="warning"
				:title="t( 'Collection was enabled for another site address' )"
				:detail="t( 'This database looks like a copy of another site. Collection stays off here until you enable it for this address.' )"
			/>
			<XkitMessage v-if="lifecycleNotice" :tone="lifecycleNotice.tone" :title="t( lifecycleNotice.title )" />
			<div class="xkit-facet-usage__order-actions">
				<button
					type="button"
					class="xkit-btn"
					data-action="delete-usage"
					:disabled="Boolean( lifecycleBusy ) || ! state.readable"
					@click="deleteData"
				>{{ t( 'Delete collected data' ) }}</button>
				<span v-if="state.enabled_at_gmt" class="xkit-facet-usage__hint">
					{{ t( state.enabled ? 'Collecting since' : 'Last enabled' ) }} {{ stamp( state.enabled_at_gmt ) }}
					<template v-if="! state.enabled && state.disabled_at_gmt"> · {{ t( 'Stopped' ) }} {{ stamp( state.disabled_at_gmt ) }}</template>
				</span>
			</div>
		</section>

		<XkitMessage
			v-if="! state.readable"
			tone="info"
			:title="t( 'No report yet' )"
			:detail="t( 'Reports appear here after collection has been enabled. Category order can be set by hand in the filter form editor at any time.' )"
		/>

		<template v-else>
			<XkitMessage
				v-if="! config.form_id"
				tone="info"
				:title="t( 'No default filter form' )"
				:detail="t( 'Popular Facets reports the site’s default filter form.' )"
			/>
			<XkitMessage
				v-else-if="! selected"
				tone="error"
				:title="t( 'Report unavailable' )"
				:detail="t( 'The catalogue language of this site could not be determined.' )"
			/>
			<XkitMessage
				v-if="selected && config.form_id && urlRejected"
				tone="info"
				:title="t( 'The link named a report that is not available here. A default is shown instead.' )"
			/>
			<div v-if="selected && config.form_id" class="xkit-facet-usage__filters">
				<label class="xkit-field">
					<span>{{ t( 'Category' ) }}</span>
					<select id="xfacets-fu-category" :value="selected.category_id" :disabled="Boolean( orderBusy )" @change="pickCategory">
						<option :value="0">{{ t( 'No cat' ) }}</option>
						<option v-for="item in options" :key="item.category_id" :value="item.category_id">{{ item.category }}</option>
						<option v-if="categories?.more" value="more">{{ t( 'More categories…' ) }}</option>
					</select>
				</label>
				<label v-if="manyCategories" class="xkit-field">
					<span>{{ t( 'Search categories' ) }}</span>
					<input id="xfacets-fu-category-search" v-model="search" type="search" maxlength="100" :disabled="Boolean( orderBusy )" @change="loadCategories( 1 )" />
				</label>
				<label class="xkit-field">
					<span>{{ t( 'Language' ) }}</span>
					<select id="xfacets-fu-language" :value="selected.lang" :disabled="Boolean( orderBusy )" @change="pickLanguage">
						<option v-for="item in config.languages" :key="item.language" :value="item.language">{{ item.language }}{{ item.locale ? ` (${ item.locale })` : '' }}</option>
					</select>
				</label>
				<div class="xkit-field">
					<span id="xfacets-fu-period">{{ t( 'Period' ) }}</span>
					<div class="xkit-facet-usage__period" role="group" aria-labelledby="xfacets-fu-period">
						<button
							v-for="days in config.ranges"
							:key="days"
							type="button"
							:aria-pressed="range === days ? 'true' : 'false'"
							:disabled="Boolean( orderBusy )"
							@click="setRange( days )"
						>{{ t( 'Last' ) }} {{ days }} {{ t( 'days' ) }}</button>
					</div>
				</div>
				<p v-if="categoriesError" class="xkit-facet-usage__hint">{{ t( 'Categories could not be loaded.' ) }}</p>
			</div>

			<section v-if="selected && config.form_id" class="xkit-facet-usage__section" aria-labelledby="xfacets-fu-report" aria-live="polite">
				<h3 id="xfacets-fu-report">{{ categoryLabel( selected ) }} · <code>{{ selected.lang }}</code></h3>

				<XkitMessage v-if="reportError" tone="error" :title="t( reportError.title )" :detail="t( reportError.detail )">
					<template #action>
						<button type="button" class="xkit-btn xkit-btn--small" :disabled="reportLoading" @click="loadReport">{{ t( 'Try again' ) }}</button>
					</template>
				</XkitMessage>
				<p v-else-if="reportLoading && ! result" class="xkit-facet-usage__loading">{{ t( 'Loading…' ) }}</p>

				<template v-if="result && ! reportError">
					<XkitMessage
						v-if="result.state === 'form_missing'"
						tone="warning"
						:title="t( 'The filter form no longer exists' )"
						:detail="t( 'The site’s default filter form could not be found.' )"
					/>
					<XkitMessage
						v-else-if="result.state === 'no_facets'"
						tone="info"
						:title="t( 'No measurable facets' )"
						:detail="t( 'This filter form has no facets that are rendered outside search and can be measured.' )"
					/>

					<template v-else-if="report">
						<p class="xkit-facet-usage__scope">
							<strong>{{ t( 'Window' ) }}</strong> {{ report.window.start }} – {{ report.window.end }} UTC
							<span aria-hidden="true">·</span>
							<strong>{{ t( 'Data through' ) }}</strong> {{ report.through ? `${ report.through } UTC` : t( 'none' ) }}
							<span aria-hidden="true">·</span>
							{{ report.missing_days }} {{ t( 'missing days' ) }}
							<span aria-hidden="true">·</span>
							<strong>{{ t( 'Form revision' ) }}</strong> <code>{{ report.revision }}</code>
						</p>

						<XkitMessage :tone="status.tone" :title="t( status.title )" :detail="status.detail ? t( status.detail ) : ''" />

						<XkitMessage
							v-if="exportable && provisional"
							tone="info"
							:title="t( 'These counts are provisional' )"
							:detail="coverageDetail"
						/>
						<XkitMessage
							v-if="exportable && report.missing_days > 0"
							tone="info"
							:detail="t( 'Days in this window on which collection was off are not counted as zero; they are simply not in these counts.' )"
						/>

						<XkitMessage
							v-if="report.revisions > 1"
							tone="info"
							:detail="t( 'This period spans more than one form revision. Each facet is measured only over the sessions in which it was available; revisions are not merged into one denominator.' )"
						/>

						<template v-if="exportable">
							<div class="xkit-facet-usage__metrics">
								<div>
									<span>{{ t( 'Eligible category sessions' ) }}</span>
									<strong>{{ formatNumber( report.eligible_sessions ) }}</strong>
									<small>{{ t( 'Includes visits with no filter use.' ) }}</small>
								</div>
								<div>
									<span>{{ t( 'Data coverage' ) }}</span>
									<strong>{{ report.coverage.complete_days }}/{{ report.range }}</strong>
									<small>{{ t( 'Complete UTC days in this window.' ) }}</small>
								</div>
								<div>
									<span>{{ t( 'Form revisions' ) }}</span>
									<strong>{{ formatNumber( report.revisions ) }}</strong>
									<small>{{ t( 'Configurations measured in this window.' ) }}</small>
								</div>
							</div>

							<h4>{{ t( 'Facet report' ) }}</h4>
							<p class="xkit-facet-usage__hint">{{ t( 'The share of eligible sessions that used each facet at least once.' ) }}</p>
							<div class="xkit-facet-usage__tablewrap">
								<table class="xkit-facet-usage__table">
									<thead><tr>
										<th scope="col">{{ t( 'Facet' ) }}</th>
										<th scope="col" class="is-number">{{ t( 'Used' ) }}</th>
										<th scope="col" class="is-number">{{ t( 'Eligible' ) }}</th>
										<th scope="col">{{ t( 'Usage rate' ) }}</th>
										<th scope="col" class="is-number">{{ t( 'Current' ) }}</th>
										<th scope="col" class="is-number">{{ t( 'Suggested' ) }}</th>
									</tr></thead>
									<tbody>
										<tr v-for="row in report.rows" :key="row.facet_id" :class="{ 'is-inconsistent': row.status === 'inconsistent' }">
											<td class="xkit-facet-usage__facet">
												{{ facetTitle( row ) }}
												<small v-if="row.status === 'insufficient'">{{ t( 'Below 100 eligible sessions' ) }}</small>
												<small v-if="row.partial">{{ t( 'Measured over part of the period' ) }}</small>
												<small v-if="row.hidden">{{ t( 'Not shown in this category' ) }}</small>
											</td>
											<td class="is-number">{{ formatNumber( row.used_sessions ) }}</td>
											<td class="is-number">{{ formatNumber( row.eligible_sessions ) }}</td>
											<td class="xkit-facet-usage__rate">
												<template v-if="rateCell( row ).rate">
													<strong>{{ rateCell( row ).rate }}</strong>
													<span class="xkit-facet-usage__track" aria-hidden="true"><span :style="{ width: `${ rateCell( row ).width }%` }"></span></span>
												</template>
												<em v-else>{{ t( rateCell( row ).label ) }}</em>
											</td>
											<td class="is-number">{{ row.current_position ?? '—' }}</td>
											<td class="is-number">{{ suggestedLabel( row ) }}</td>
										</tr>
									</tbody>
								</table>
							</div>
							<p class="xkit-facet-usage__note">{{ t( 'Eligible means the facet was configured and displayable in that form revision, not that a shopper saw it on screen. A true zero is shown as 0; missing data is shown as a separate state.' ) }}</p>

							<template v-if="order">
								<h4>{{ t( order.no_category ? 'Default order' : 'Category order' ) }}</h4>
								<p v-if="order.no_category" class="xkit-facet-usage__hint" data-note="no-category">{{ t( 'Pages without a fixed category. Categories without their own order use this order. Saved category orders are kept. The default order is shared by all languages.' ) }}</p>
								<p v-else class="xkit-facet-usage__hint">{{ t( 'The suggestion is a preview until you apply it. Applying changes only this category and language; the shared filter form and product results stay unchanged.' ) }}</p>
								<XkitMessage v-if="orderNotice" :tone="orderNotice.tone" :title="t( orderNotice.title )" />
								<XkitMessage
									v-if="! order.editable && ! order.no_category"
									tone="info"
									:detail="t( 'This category cannot have its own order: its filter form needs exactly one hidden category facet.' )"
								/>
								<div class="xkit-facet-usage__preview">
									<div>
										<div class="xkit-facet-usage__preview-label"><span>{{ t( 'Current order' ) }}</span><span>{{ t( 'manual' === order?.source ? 'Applied' : 'Configured' ) }}</span></div>
										<ol class="xkit-facet-usage__order" :data-order="order.no_category ? 'default-current' : 'current'">
											<li v-for="( id, index ) in shownCurrent" :key="id" :data-facet-id="id">
												<span>{{ facetName( id ) }}</span>
												<small v-if="undefined !== pins[ id ]" class="is-pinned">{{ t( 'Pinned' ) }} {{ index + 1 }}</small>
												<button
													v-if="order?.editable"
													type="button"
													class="xkit-btn xkit-btn--small"
													:aria-label="`${ t( undefined !== pins[ id ] ? 'Unpin' : 'Pin at this position' ) }: ${ facetName( id ) }`"
													:disabled="reportLoading || Boolean( orderBusy )"
													@click="undefined !== pins[ id ] ? runOrder( 'unpin', { facet_id: id } ) : runOrder( 'pin', { facet_id: id, position: index + 1 } )"
												>{{ t( undefined !== pins[ id ] ? 'Unpin' : 'Pin' ) }}</button>
											</li>
										</ol>
									</div>
									<div>
										<div class="xkit-facet-usage__preview-label"><span>{{ t( 'Suggested order' ) }}</span><span>{{ t( 'Last' ) }} {{ report.range }} {{ t( 'days' ) }}<template v-if="provisional"> · {{ t( 'provisional' ) }}</template></span></div>
										<ol v-if="report.suggested_order" class="xkit-facet-usage__order xkit-facet-usage__order--proposed" :data-order="order.no_category ? 'default-suggested' : 'suggested'">
											<li v-for="id in shownSuggested" :key="id" :data-facet-id="id">
												<span>{{ facetName( id ) }}</span>
												<small v-if="undefined !== pins[ id ]" class="is-pinned">{{ t( 'Pinned' ) }}</small>
												<small v-else-if="isFixed( id )">{{ t( 'Fixed' ) }}</small>
												<small v-else :class="moveClass( id )">{{ moveLabel( id ) }}</small>
											</li>
										</ol>
										<p v-else class="xkit-facet-usage__loading">{{ t( 'No suggestion for this report.' ) }}</p>
									</div>
								</div>
								<p v-if="hiddenFacets.length" class="xkit-facet-usage__hint" data-list="hidden">
									{{ t( 'Not shown in this category, because no product in it has a value for them:' ) }} <strong>{{ hiddenFacets.map( facetName ).join( ', ' ) }}</strong>. {{ t( 'Positions count only the filters shoppers see here.' ) }}
								</p>
								<p v-else-if="order?.editable && false === order.hidden_known" class="xkit-facet-usage__hint" data-list="hidden-unknown">
									{{ t( 'Which filters have values in this category could not be checked, so every filter of the form is listed. A filter without values is not shown to shoppers.' ) }}
								</p>
								<div v-if="order?.editable" class="xkit-facet-usage__order-actions">
									<button
										v-if="report.suggested_order"
										type="button"
										class="xkit-btn xkit-btn--primary"
										:disabled="reportLoading || Boolean( orderBusy ) || sameOrder( shownSuggested, shownCurrent )"
										@click="runOrder( 'apply', {}, provisional ? 'Apply the suggested order to this category? It is based on provisional counts that include today or partly covered days. Only this category and language change; product results and the shared filter form stay unchanged. You can restore the configured order later.' : 'Apply the suggested order to this category? Only this category and language change; product results and the shared filter form stay unchanged. You can restore the configured order later.' )"
									>{{ t( sameOrder( shownSuggested, shownCurrent ) ? 'Suggested order applied' : 'Apply suggested order' ) }}</button>
									<button
										v-if="'manual' === order.mode"
										type="button"
										class="xkit-btn"
										:disabled="reportLoading || Boolean( orderBusy )"
										@click="runOrder( 'restore', {}, 'Restore the configured order for this category? Its pins are removed.' )"
									>{{ t( 'Restore configured order' ) }}</button>
								</div>
								<div v-if="order?.no_category && order.default_applicable && report.suggested_order" class="xkit-facet-usage__order-actions">
									<button
										type="button"
										class="xkit-btn xkit-btn--primary"
										data-action="apply-default-order"
										:disabled="reportLoading || Boolean( orderBusy ) || sameOrder( shownSuggested, shownCurrent )"
										@click="runOrder( 'apply_default', { version: order.default_version }, provisional ? 'Apply the suggested order to the default order? It is based on provisional counts that include today or partly covered days. Categories without their own order and pages without a category use it, in every language. Saved category orders are kept.' : 'Apply the suggested order to the default order? Categories without their own order and pages without a category use it, in every language. Saved category orders are kept.' )"
									>{{ t( sameOrder( shownSuggested, shownCurrent ) ? 'Suggested order applied' : 'Apply to default order' ) }}</button>
								</div>
								<div class="xkit-facet-usage__disclosure">
									<strong>{{ t( 'How this is ranked' ) }}</strong>
									<span>{{ t( 'Search facets keep their configured position. Other facets need at least 100 eligible sessions and are ranked by whole-percent usage; ties keep the configured order. Facets shown lower in the list may be used less simply because shoppers see them later, so usage reflects the current presentation and is not proof of an optimal order.' ) }}</span>
								</div>
							</template>
						</template>
					</template>
				</template>
			</section>
		</template>

		<section class="xkit-facet-usage__section" aria-labelledby="xfacets-fu-overrides">
			<h3 id="xfacets-fu-overrides">{{ t( 'Category order overrides' ) }}</h3>
			<p class="xkit-facet-usage__hint">{{ t( 'Categories with their own filter order. It applies on every plan, with or without usage collection; restoring returns a category to the shared form order.' ) }}</p>
			<XkitMessage v-if="overridesError" tone="error" :title="t( 'The overrides could not be loaded.' )">
				<template #action>
					<button type="button" class="xkit-btn xkit-btn--small" :disabled="overridesLoading" @click="loadOverrides( overridesPage )">{{ t( 'Try again' ) }}</button>
				</template>
			</XkitMessage>
			<p v-else-if="overridesLoading && ! overrides" class="xkit-facet-usage__loading">{{ t( 'Loading…' ) }}</p>
			<template v-if="overrides && ! overridesError">
				<p v-if="! overrides.items.length" class="xkit-facet-usage__loading">{{ t( 'No category has its own order.' ) }}</p>
				<div v-else class="xkit-facet-usage__tablewrap">
					<table class="xkit-facet-usage__table" data-table="overrides">
						<thead><tr>
							<th scope="col">{{ t( 'Category' ) }}</th>
							<th scope="col">{{ t( 'Language' ) }}</th>
							<th scope="col">{{ t( 'Filter form' ) }}</th>
							<th scope="col">{{ t( 'State' ) }}</th>
							<th scope="col" class="is-number">{{ t( 'Pins' ) }}</th>
							<th scope="col">{{ t( 'Updated' ) }}</th>
							<th scope="col"><span class="screen-reader-text">{{ t( 'Restore configured order' ) }}</span></th>
						</tr></thead>
						<tbody>
							<tr v-for="item in overrides.items" :key="`${ item.category_id }:${ item.form_id }`">
								<td><strong>{{ categoryLabel( item ) }}</strong></td>
								<td><code>{{ item.lang || '—' }}</code></td>
								<td>{{ formLabel( item ) }}</td>
								<td>{{ t( 'manual' === item.mode ? 'Applied' : 'Restored' ) }}</td>
								<td class="is-number">{{ item.pins }}</td>
								<td>{{ item.updated_at.replace( 'T', ' ' ).replace( 'Z', ' UTC' ) }}</td>
								<td class="is-action">
									<button
										v-if="'manual' === item.mode && item.lang && item.form"
										type="button"
										class="xkit-btn xkit-btn--small"
										:disabled="Boolean( orderBusy )"
										@click="restoreOverride( item )"
									>{{ t( 'Restore' ) }}</button>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
				<div v-if="overrides.total > overrides.page_size" class="xkit-facet-usage__footer">
					<p></p>
					<nav :aria-label="t( 'Override pagination' )">
						<button type="button" class="xkit-btn xkit-btn--small" :disabled="overridesLoading || overridesPage <= 1" @click="loadOverrides( overridesPage - 1 )">{{ t( 'Previous' ) }}</button>
						<span>{{ t( 'Page' ) }} {{ overridesPage }} {{ t( 'of' ) }} {{ Math.ceil( overrides.total / overrides.page_size ) }}</span>
						<button type="button" class="xkit-btn xkit-btn--small" :disabled="overridesLoading || overridesPage * overrides.page_size >= overrides.total" @click="loadOverrides( overridesPage + 1 )">{{ t( 'Next' ) }}</button>
					</nav>
				</div>
			</template>
		</section>
	</Card>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { postAction } from '@/api/admin-api'
import Card from '@/components/admin/Card.vue'
import XkitMessage from '@/components/admin/Message.vue'
import { replaceUrlParams } from '../url-state'
import { useCategoryPicker } from '@/composables/useCategoryPicker'
import { EXPORTABLE_STATES, categoryOptions, contextKey, exportUrl, initialSelection, selectionParams, movement, orderErrorTitle, pinsMap, rateCell, reportStatus, sameOrder } from './facet-usage-report'

const props = defineProps( {
	initial: { type: Object, required: true },
	adminConfig: { type: Object, required: true },
	config: { type: Object, required: true },
	t: { type: Function, required: true },
} )

// `order-changed` reports every order this tab stored — `{ action, scope, result }`, where scope
// names the language, form and category (0 for the default order) — so the facet editor on the
// same page can show it instead of keeping the order it loaded.
const emit = defineEmits( [ 'order-changed' ] )

// Server state of the tab: enabled (collecting), readable (stored data may be reported),
// foreign_origin (activation belongs to another site address) and the lifecycle timestamps.
const state = ref( { ...props.initial } )
const lifecycleBusy = ref( '' )
const lifecycleNotice = ref( null )
const range = ref( props.config.selection?.range || 30 )
// The report always covers the default filter form. It opens on "No cat" in the catalogue's
// default language, whatever was measured; null when that language cannot be determined.
const selected = ref( initialSelection( props.config, props.t( 'No cat' ) ) )
// Categories of the selected language, one bounded page at a time from the category picker.
const { categories, failed: categoriesError, many: manyCategories, search, load: loadCategories, reset: resetCategories } = useCategoryPicker( props.adminConfig, () => selected.value.lang )
// The page URL named a language, category or period that does not exist here.
const urlRejected = ref( !! props.config.selection?.rejected )
const result = ref( null )
const reportLoading = ref( false )
const reportError = ref( null )
// Only the latest request of each kind may update the view. Reads never lock the selectors;
// a pending order write does, so its result is always shown under the scope it changed.
let reportSequence = 0

const options = computed( () => categoryOptions( categories.value?.items, selected.value ) )
const report = computed( () => ( 'ready' === result.value?.state ? result.value.report : null ) )
const order = computed( () => ( 'ready' === result.value?.state ? result.value.order : null ) )
const pins = computed( () => pinsMap( order.value?.pins ) )
// Facets without values in the selected category take no position: shoppers do not see them.
const hiddenFacets = computed( () => report.value?.hidden || [] )
const shownCurrent = computed( () => ( report.value?.current_order || [] ).filter( ( id ) => ! hiddenFacets.value.includes( id ) ) )
const shownSuggested = computed( () => ( report.value?.suggested_order || [] ).filter( ( id ) => ! hiddenFacets.value.includes( id ) ) )
const orderBusy = ref( '' )
const orderNotice = ref( null )
const overrides = ref( null )
const overridesPage = ref( 1 )
const overridesLoading = ref( false )
const overridesError = ref( false )
const ORDER_MESSAGES = {
	apply: 'The suggested order is applied to this category.',
	apply_default: 'The suggested order is applied to the default order.',
	pin: 'The facet is pinned for this category.',
	unpin: 'The facet is unpinned for this category.',
	restore: 'The configured order is restored for this category.',
}
const status = computed( () => reportStatus( report.value || {}, !! order.value?.no_category ) )
const exportable = computed( () => !! report.value && EXPORTABLE_STATES.includes( report.value.state ) )
const canExport = computed( () => exportable.value && ! reportLoading.value && ! reportError.value )
const csvUrl = computed( () => ( canExport.value ? exportUrl( props.config.export_url, props.adminConfig.nonce, report.value.range, result.value.context ) : '' ) )

function formatNumber( value ) {
	return new Intl.NumberFormat().format( value )
}

function categoryLabel( context ) {
	return context.category || `${ props.t( 'Deleted category' ) } #${ context.category_id }`
}

function formLabel( context ) {
	return context.form || `${ props.t( 'Deleted form' ) } #${ context.form_id }`
}

function facetTitle( row ) {
	return row.title || `#${ row.facet_id }`
}

function facetName( id ) {
	const facet = report.value.facets.find( ( item ) => item.facet_id === id )
	return facet?.title || `#${ id }`
}

function isFixed( id ) {
	return !! report.value.facets.find( ( item ) => item.facet_id === id )?.fixed
}

function moveLabel( id ) {
	const delta = movement( shownCurrent.value, shownSuggested.value, id )
	return delta > 0 ? `↑ ${ delta }` : ( delta < 0 ? `↓ ${ -delta }` : '—' )
}

function moveClass( id ) {
	const delta = movement( shownCurrent.value, shownSuggested.value, id )
	return delta > 0 ? 'is-up' : ( delta < 0 ? 'is-down' : '' )
}

function suggestedLabel( row ) {
	if ( null === row.suggested_position ) return '—'
	const delta = row.current_position - row.suggested_position
	return `${ row.suggested_position }${ delta > 0 ? ' ↑' : ( delta < 0 ? ' ↓' : '' ) }`
}

function requestError() {
	return { title: 'Report unavailable', detail: 'The report could not be read from this site’s database. No counts are inferred.' }
}

function stamp( value ) {
	return String( value ).replace( 'T', ' ' ).replace( 'Z', ' UTC' )
}

// Counts are provisional while they include today, which is still counting, or a day that was
// only partly covered (collection switched on or off, or events dropped).
const provisional = computed( () => !! report.value?.coverage && ( report.value.coverage.provisional_today || report.value.coverage.partial_days > 0 ) )
const coverageDetail = computed( () => {
	const coverage = report.value?.coverage
	if ( ! coverage ) return ''
	const parts = [ `${ coverage.complete_days } ${ props.t( 'complete days' ) }` ]
	if ( coverage.partial_days > 0 ) parts.push( `${ coverage.partial_days } ${ props.t( 'partly covered days' ) }` )
	if ( coverage.provisional_today ) parts.push( props.t( 'today, which is still counting' ) )
	const suggestion = ` ${ props.t( 'A suggestion made from them can change as the days complete.' ) }`
	return `${ props.t( 'They include' ) } ${ parts.join( ', ' ) }.${ suggestion }`
} )

const LIFECYCLE_MESSAGES = {
	enable: 'Popular Facets collection is on.',
	disable: 'Popular Facets collection is off. Stored data is kept until it expires or you delete it.',
	delete: 'The collected Popular Facets data is deleted.',
}

async function runLifecycle( action, payload = {} ) {
	if ( lifecycleBusy.value ) return
	lifecycleBusy.value = action
	lifecycleNotice.value = null
	try {
		const data = await postAction( props.adminConfig, `xfacets_facet_usage_${ action }`, payload )
		state.value = { ...data.state }
		lifecycleNotice.value = { tone: 'success', title: LIFECYCLE_MESSAGES[ action ] }
		result.value = null
		start()
	} catch ( error ) {
		if ( error?.data?.state ) state.value = { ...error.data.state }
		lifecycleNotice.value = { tone: 'error', title: 'The Popular Facets setting could not be changed.' }
	} finally {
		lifecycleBusy.value = ''
	}
}

function toggle( event ) {
	const on = event.target.checked
	// The checkbox shows the stored state only; it changes after the server confirms.
	event.target.checked = state.value.enabled
	if ( on ) {
		if ( ! window.confirm( props.t( 'Enable Popular Facets collection? Visitors get the first-party cookie xfacets_pf_session and filter usage is counted in this site’s database. You manage cookie consent on your site.' ) ) ) return
		runLifecycle( 'enable', { confirmation: props.config.confirmation } )
	} else {
		runLifecycle( 'disable' )
	}
}

function deleteData() {
	if ( ! window.confirm( props.t( 'Delete all collected Popular Facets data? Reports start again from zero. Category orders you applied stay in place.' ) ) ) return
	runLifecycle( 'delete' )
}

async function loadReport() {
	if ( ! selected.value ) return
	const sequence = ++reportSequence
	reportLoading.value = true
	reportError.value = null
	try {
		const { lang, form_id, category_id } = selected.value
		const data = await postAction( props.adminConfig, 'xfacets_facet_usage_report', { range: range.value, lang, form_id, category_id } )
		if ( sequence !== reportSequence ) return
		if ( 'disabled' === data.state ) {
			state.value = { ...state.value, readable: false }
			return
		}
		result.value = data
	} catch ( error ) {
		if ( sequence === reportSequence ) {
			result.value = null
			reportError.value = requestError( error )
		}
	} finally {
		if ( sequence === reportSequence ) reportLoading.value = false
	}
}

/**
 * Apply, pin, unpin or restore for the selected scope, then reload the report so every position
 * shown is the stored one. The server recomputes the suggestion itself; the browser only names
 * the scope and the version it saw.
 */
async function runOrder( action, extra = {}, confirmation = '' ) {
	if ( ! selected.value || ! order.value || orderBusy.value ) return
	if ( confirmation && ! window.confirm( props.t( confirmation ) ) ) return
	const { lang, form_id, category_id } = selected.value
	orderBusy.value = action
	orderNotice.value = null
	try {
		const data = await postAction( props.adminConfig, `xfacets_facet_order_${ action }`, { lang, form_id, category_id, range: range.value, version: order.value.version, ...extra } )
		orderNotice.value = { tone: 'success', title: ORDER_MESSAGES[ action ] }
		emit( 'order-changed', { action, scope: { lang, form_id, category_id }, result: data } )
	} catch ( error ) {
		orderNotice.value = { tone: 'error', title: orderErrorTitle( error ) }
	} finally {
		orderBusy.value = ''
	}
	await loadReport()
	loadOverrides( overridesPage.value )
}

async function restoreOverride( item ) {
	if ( orderBusy.value || ! window.confirm( props.t( 'Restore the configured order for this category? Its pins are removed.' ) ) ) return
	orderBusy.value = 'restore'
	try {
		const data = await postAction( props.adminConfig, 'xfacets_facet_order_restore', { lang: item.lang, form_id: item.form_id, category_id: item.category_id, version: item.version } )
		orderNotice.value = { tone: 'success', title: ORDER_MESSAGES.restore }
		emit( 'order-changed', { action: 'restore', scope: { lang: item.lang, form_id: item.form_id, category_id: item.category_id }, result: data } )
	} catch ( error ) {
		orderNotice.value = { tone: 'error', title: orderErrorTitle( error ) }
	} finally {
		orderBusy.value = ''
	}
	loadOverrides( overridesPage.value )
	if ( selected.value && contextKey( selected.value ) === contextKey( item ) ) loadReport()
}

async function loadOverrides( page = 1 ) {
	overridesLoading.value = true
	overridesError.value = false
	try {
		overrides.value = await postAction( props.adminConfig, 'xfacets_facet_order_list', { page } )
		overridesPage.value = page
	} catch ( error ) {
		overridesError.value = true
	} finally {
		overridesLoading.value = false
	}
}

/** Show a category, or "No cat" (0), of a language at once; the form stays the default one. */
function select( lang, categoryId, category ) {
	selected.value = { lang, form_id: props.config.form_id, category_id: categoryId, category }
	result.value = null
	orderNotice.value = null
	urlRejected.value = false
	remember()
	loadReport()
}

// Keep the view in the page URL, without a history entry, for a refresh or a copied link.
function remember() {
	if ( selected.value ) replaceUrlParams( selectionParams( props.config, selected.value, range.value ) )
}

function pickCategory( event ) {
	if ( 'more' === event.target.value ) {
		event.target.value = String( selected.value.category_id )
		loadCategories( categories.value.page + 1 )
		return
	}
	const id = Number( event.target.value )
	const item = options.value.find( ( option ) => option.category_id === id )
	select( selected.value.lang, item ? id : 0, item ? item.category : props.t( 'No cat' ) )
}

// A term ID belongs to one language, so another language starts again at "No cat".
function pickLanguage( event ) {
	resetCategories()
	select( event.target.value, 0, props.t( 'No cat' ) )
	loadCategories( 1 )
}

function setRange( days ) {
	if ( range.value === days ) return
	range.value = days
	remember()
	loadReport()
}

/** Load the selected report, and the category list once, when stored data may be read. */
function start() {
	if ( ! state.value.readable || ! selected.value || ! props.config.form_id ) return
	loadReport()
	if ( ! categories.value ) loadCategories( 1 )
}

/** Read the selected report and the category orders again, after another tab changed them. */
function reload() {
	start()
	loadOverrides( overridesPage.value )
}

defineExpose( { reload } )

onMounted( () => {
	if ( urlRejected.value ) remember()
	start()
	loadOverrides( 1 )
} )
</script>
