<script setup>
import { computed, ref } from 'vue'
import Card from '@/components/admin/Card.vue'
import Message from '@/components/admin/Message.vue'
import { taxonomyGroupErrors } from './taxonomy-groups.js'

const props = defineProps( {
  groups: { type: Array, required: true },
  config: { type: Object, required: true },
  storefrontUrl: { type: String, default: '' },
  t: { type: Function, required: true },
} )
const emit = defineEmits( [ 'update:groups', 'change' ] )
const expanded = ref( props.groups[1] || props.groups[0] || null )
const identities = new WeakMap()
let sequence = 0
function keyFor( group ) {
  if ( ! identities.has( group ) ) identities.set( group, `taxonomy-group-${ ++sequence }` )
  return identities.get( group )
}
const errors = computed( () => taxonomyGroupErrors( props.groups, props.config, props.t ) )
const invalid = computed( () => props.groups.length > 6 || errors.value.some( row => Object.keys( row ).length ) )
function update( groups ) { emit( 'update:groups', groups ); emit( 'change' ) }
function add() {
  const group = { title: props.t( 'New group' ), taxonomy: props.config.taxonomies?.[0]?.name || '', enabled: true, limit: 3, destination: 'archive', facet_id: 0, show_on_focus: false }
  expanded.value = group
  update( [ ...props.groups, group ] )
}
function move( index, direction ) {
  const groups = [ ...props.groups ]
  const target = index + direction
  ;[ groups[index], groups[target] ] = [ groups[target], groups[index] ]
  update( groups )
}
function summary( group ) {
  const taxonomy = props.config.taxonomies?.find( tax => tax.name === group.taxonomy )
  return `${ taxonomy?.label || group.taxonomy } · ${ props.t( 'Automatic terms' ) } · ${ props.t( 'Maximum suggestions' ) }: ${ group.limit || '—' }${ group.enabled ? '' : ` · ${ props.t( 'Off' ) }` }`
}
function errorId( group, field ) { return `${ keyFor( group ) }-${ field }-error` }
</script>

<template>
  <Card id="taxonomy-suggestions" class="xkit-searchbar-card" :title="t( 'Taxonomy suggestions' )" :description="t( 'Help shoppers browse a category or brand directly from the search dropdown. Terms come automatically from each group’s taxonomy.' )">
    <template #actions><button type="button" class="xkit-btn xkit-btn--primary xkit-btn--small" :disabled="groups.length >= 6" @click="add">+ {{ t( 'Add group' ) }}</button></template>
    <div class="xkit-sg-groups">
      <div>
        <article v-for="(group, index) in groups" :key="keyFor(group)" class="xkit-sg-group" :class="{ 'has-errors': Object.keys(errors[index]).length }">
          <div class="xkit-sg-group__head">
            <label class="xkit-switch"><input v-model="group.enabled" type="checkbox" :aria-label="`${t('Enable group')}: ${group.title}`" @change="emit('change')" /><i aria-hidden="true"></i></label>
            <button type="button" class="xkit-sg-group__toggle" :aria-expanded="expanded === group" :aria-controls="`${keyFor(group)}-body`" @click="expanded = expanded === group ? null : group">
              <strong>{{ group.title || t( 'Untitled group' ) }} <span aria-hidden="true">{{ expanded === group ? '⌃' : '⌄' }}</span></strong>
              <small>{{ summary(group) }}</small>
              <small v-if="Object.keys(errors[index]).length" class="xkit-sg-error">{{ t( 'Review this group’s settings.' ) }}</small>
            </button>
            <div class="xkit-sg-group__actions">
              <button type="button" :disabled="index === 0" :aria-label="`${t('Move group up')}: ${group.title}`" @click="move(index, -1)">↑</button>
              <button type="button" :disabled="index === groups.length - 1" :aria-label="`${t('Move group down')}: ${group.title}`" @click="move(index, 1)">↓</button>
              <button type="button" :aria-label="`${t('Remove group')}: ${group.title}`" @click="update(groups.filter((_, i) => i !== index))">×</button>
            </div>
          </div>
          <div v-show="expanded === group" :id="`${keyFor(group)}-body`" class="xkit-sg-group__body" @input="emit('change')" @change="emit('change')">
            <fieldset :disabled="!group.enabled">
              <legend class="screen-reader-text">{{ group.title }} {{ t( 'settings' ) }}</legend>
              <div class="xkit-sg-grid">
                <label class="xkit-field"><span>{{ t( 'Group heading' ) }}</span><input v-model="group.title" type="text" maxlength="80" :aria-invalid="!!errors[index].title" :aria-describedby="errors[index].title ? errorId(group, 'title') : undefined" /><small class="xkit-field__hint">{{ t( 'The heading shoppers see in the dropdown.' ) }}</small><small v-if="errors[index].title" :id="errorId(group, 'title')" class="xkit-sg-error">{{ errors[index].title }}</small></label>
                <label class="xkit-field"><span>{{ t( 'Taxonomy source' ) }}</span><select v-model="group.taxonomy" :aria-invalid="!!errors[index].taxonomy" :aria-describedby="errors[index].taxonomy ? errorId(group, 'taxonomy') : undefined" @change="group.facet_id = 0"><option v-for="tax in config.taxonomies" :key="tax.name" :value="tax.name">{{ tax.label }}</option></select><small class="xkit-field__hint">{{ t( 'Use the taxonomy that holds these names.' ) }}</small><small v-if="errors[index].taxonomy" :id="errorId(group, 'taxonomy')" class="xkit-sg-error">{{ errors[index].taxonomy }}</small></label>
                <label class="xkit-field"><span>{{ t( 'Maximum suggestions' ) }}</span><input v-model.number="group.limit" type="number" min="1" max="6" :aria-invalid="!!errors[index].limit" :aria-describedby="errors[index].limit ? errorId(group, 'limit') : undefined" /><small class="xkit-field__hint">{{ t( 'Per group, from 1 to 6.' ) }}</small><small v-if="errors[index].limit" :id="errorId(group, 'limit')" class="xkit-sg-error">{{ errors[index].limit }}</small></label>
              </div>
              <p v-if="group.taxonomy === 'product_tag'" class="xkit-sg-caption">{{ t( 'Every eligible product tag can appear here. Choose a taxonomy whose names suit this group heading.' ) }}</p>
              <label class="xkit-field"><span>{{ t( 'When a shopper selects a term' ) }}</span><select v-model="group.destination"><option value="archive">{{ t( 'Taxonomy archive' ) }}</option><option value="filtered">{{ t( 'Search results with a filter' ) }}</option></select></label>
              <label v-if="group.destination === 'filtered'" class="xkit-field"><span>{{ t( 'Apply this filter' ) }}</span><select v-model.number="group.facet_id" :aria-invalid="!!errors[index].facet_id" :aria-describedby="errors[index].facet_id ? errorId(group, 'facet_id') : undefined"><option :value="0">{{ t( 'Choose a matching filter' ) }}</option><option v-for="facet in (config.taxonomy_facets || []).filter(f => f.taxonomy === group.taxonomy)" :key="facet.id" :value="facet.id">{{ facet.title }}</option></select><small class="xkit-field__hint">{{ t( 'Uses the Search results page selected below. The typed query is cleared.' ) }}</small><small v-if="errors[index].facet_id" :id="errorId(group, 'facet_id')" class="xkit-sg-error">{{ errors[index].facet_id }}</small></label>
              <label class="xkit-sg-checkbox"><input v-model="group.show_on_focus" type="checkbox" /><span>{{ t( 'Also show before typing' ) }}<small>{{ t( 'Show eligible terms when the search field is empty.' ) }}</small></span></label>
              <p class="xkit-sg-caption">{{ t( 'Terms are suggested automatically from the selected taxonomy. New terms appear when they have eligible products. Counts refer to the destination, not the partially typed search.' ) }}</p>
            </fieldset>
          </div>
        </article>
        <p v-if="!groups.length" class="xkit-sg-caption">{{ t( 'Add a group to suggest categories, brands or other product taxonomies.' ) }}</p>
        <p class="xkit-sg-caption">{{ groups.length }}/6 · {{ t( 'Use the arrows to set group order in the dropdown.' ) }}</p>
        <p v-if="invalid" class="xkit-sg-error" role="alert">{{ t( 'Review the highlighted group settings before saving.' ) }}</p>
      </div>
    </div>
    <p class="xkit-sg-test"><a v-if="storefrontUrl" class="xkit-btn xkit-btn--small" :href="storefrontUrl" target="_blank" rel="noopener noreferrer">{{ t( 'Test search on storefront' ) }} ↗</a><span class="xkit-sg-caption">{{ t( 'Save changes before testing the dropdown on your storefront.' ) }}</span></p>
    <Message class="xkit-sg-note" tone="info" :title="t( 'Browsing and searching are separate actions.' )" :detail="t( 'Selecting a category or brand opens that destination without the typed query or previous filters. Suggested searches continue to run a text search.' )" />
  </Card>
</template>
