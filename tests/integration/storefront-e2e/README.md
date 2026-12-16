# Storefront E2E browser suite (headless Chrome + CDP)

Runs 5 critical storefront journeys against the real built `assets/vue/dist/facets.min.js` bundle in
headless Google Chrome with zero extra npm dependencies:

1. Checkbox filter click → URL sync, hidden category preset preserved, grid swapped, `Clear all` rendered
2. Checkbox exclusion toggle → exclusion URL param + exclusion chip + single-chip removal
3. Real `window.history.back()` / `history.forward()` (`popstate`) sync
4. `Clear all` on a pre-filtered page preserves hidden category preset while clearing visitor filters
5. REST 503 failure keeps existing grid, emits `xfacets:search-failed`, and recovers on next click

## Run

```sh
node tests/integration/storefront-e2e/storefront-flow-browser.mjs
```

Set `XFT_INT_CHROME=/path/to/chrome` if `google-chrome` is not on `PATH`.

## Scope limit

REST requests are intercepted via CDP with synthetic responses; this proves real Vue/Pinia/DOM/URL/
History runtime behavior in Chrome, not WordPress PHP, WooCommerce HPOS, or a live Elasticsearch gateway.
