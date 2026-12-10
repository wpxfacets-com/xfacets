# XFT-194 extension contracts — WordPress integration

The unit suites (`tests/test-hook-contract-*.php`, `tests/test-search-listing-hooks.php`) stub
WordPress, and the Batch C browser smoke (`../browser-events/`) answers every request from the
test process. This directory runs the new contracts in a real, disposable WordPress with
WooCommerce, MariaDB, a throwaway Elasticsearch node and the real `es-gateway`, over real HTTP and
in a real Chrome. It is not part of `tests/run.php`: it needs Docker, WP-CLI, Chrome and a few
minutes.

```sh
export XFT_INT_DIR=/tmp/xft194-int-$(date +%s)          # a NEW scratch path (see ../facet-usage/README.md)
export XFT_INT_WP_SOURCE=/path/to/a/wordpress/site       # core, WooCommerce and the theme are copied
export XFT_INT_SERVER_ROOT=/path/to/xfacets-server       # services/es-gateway is mounted read-only
export XFT194_EVIDENCE_DIR=/path/to/evidence             # optional: receipts, logs, screenshots
tests/integration/hook-contract/run.sh
```

Ports default to the facet-usage harness ones; set `XFT_INT_DB_PORT`, `XFT_INT_ES_PORT`,
`XFT_INT_GW_PORT` and `XFT_INT_WEB_PORT` to run beside another runtime.

## What runs

`run.sh` is a wrapper; `../facet-usage/runtime.sh` keeps sole ownership of the runtime. It
refuses an existing scratch path, a busy port or a missing image (it never pulls), runs
`runtime.sh up`, links `fixture-plugin.php` into the runtime's `mu-plugins`, starts
`runtime.sh serve`, runs `hook-contract.php` through `runtime.sh wp eval-file`, then
`hook-contract-browser.mjs` on managed search and on the WordPress engine. On every exit it stops
only the server process it started (and that process's own workers, after checking their command
line), calls `runtime.sh down` and records a resource inventory before and after.

- `fixture-plugin.php` — the only place callbacks are registered: ordinary `add_filter()` /
  `add_action()` calls on the contracts, selected per request by `state/xft194-scenario.json` and
  recording what the contracts deliver in `state/xft194-receipts.jsonl`. Inert outside the runtime's
  `php -S` server.
- `hook-contract.php` — synthetic catalogue (six `xft194-` products, a global colour attribute with
  swatches, a `gift_wrap` meta field, a category), a form with three refinement lists, a Search
  facet and a price range, saved through the facet CRUD path; a connected Main assignment and a
  real gateway sync. Then real HTTP requests to the Shop page, a results shortcode page, a
  filter-form + search-results block page and the REST refinement route, on both engines:
  - `xfacets_facet_values` runs once per refinement-list facet (never for range or Search), with the
    expected descriptor and context; page and REST rows agree on labels, order, re-appended
    selected/excluded rows and protected counts/slugs/swatches; unknown, duplicate and malformed
    rows are dropped; a non-array return keeps the rows and raises one captured `_doing_it_wrong`;
  - `xfacets_page_request`: a subclass return is executed; a wrong return keeps the in-place edits
    and raises one captured `_doing_it_wrong`;
  - `xfacets_after_product_search`: exactly one per successful listing query (zero matches
    included), exactly 11 scalar keys, no search text, selections, IDs or URL; effective page, page
    size and sort; `none`, `filter_mode`, `transport_error` and `force_wp`; nothing on a final error,
    a refused request, autosuggest or the facet-order visibility probe;
  - executed language/locale survive a legacy `xfacets_after_page_facets_query` listener that
    switches the ambient locale and rewrites the result's language; the published fixed-English
    label recipe runs unchanged.
- `hook-contract-browser.mjs` — the runtime page with two form apps and two results containers:
  WordPress's own jQuery and `wp-hooks`, a `wp.hooks` consent filter installed before the facets
  bundle executes, one page-load `xfacets:results-updated` per container, a refinement on the real
  REST route (grid replaced and Vue flushed before the event, legacy `search-done` first), zero
  matches, a 503 and a 429 produced by PHP that keep the grid, a superseded response that stays
  silent, and the published results-counter recipe. No request is intercepted.

## Real and simulated

| Layer | Here |
| --- | --- |
| WordPress, WooCommerce, MariaDB, theme, plugin bootstrap, routes, templates, blocks | real |
| Managed search: plugin gateway client, es-gateway, Elasticsearch 8.19.17 | real, synced through the real sync |
| WordPress fallback | real |
| Browser: Chrome, jQuery, `wp-hooks`, `facets.min.js`, REST requests | real, nothing intercepted |
| Control plane, DNS/TLS of the gateway host | simulated (`../facet-usage/network-boundary.php`) |
| Managed transport failure (`transport_error`) | simulated by the boundary's `gateway_fault` |
| 503, 429 and the response race | real PHP responses, caused by public filters in the fixture plugin |
| Facet-order visibility probe | called directly in the WP-CLI process (an admin computation) |
| Multilingual plugins (Polylang, WPML) | not exercised; the site adapter runs in `en_US` |
| Popular Facets consent decision | not exercised: collection is off, so the bundle never asks the filter; only load order is proven |

Each run takes about two minutes. `XFT194_PHP_ONLY=1` skips the browser. With
`XFT194_EVIDENCE_DIR`, the wrapper writes the PHP and browser receipts, screenshots, versions,
the inventories and a summary of the PHP diagnostics logged during the run.
