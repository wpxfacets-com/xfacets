import { createApp } from 'vue'
import SearchBar from './SearchBar.vue'

// Every Search Bar owns its state, request controller and accessible option list. Multiple bars
// can coexist without sharing the facets Pinia store or a cross-bundle event bus.
document.querySelectorAll( '.xfacets-search-bar-app' ).forEach( ( element ) => {
  let state = {}

  try {
    state = JSON.parse( element.dataset.state || '{}' )
  } catch ( error ) {
    return
  }

  createApp( SearchBar, { state } ).mount( element )
} )
