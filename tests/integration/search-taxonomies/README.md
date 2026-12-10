# Search Bar taxonomy destinations (XFT-277)

Run `scenario.php` once on a fresh, disposable WordPress + WooCommerce installation loading this
checkout. Its home URL must be `http://127.0.0.1:18277`. It creates synthetic products, categories,
a filter and Search Bar settings; never run it against a retained development/customer database.
Use a project-ignored `.tmp/xft277-local/` directory for the runtime and fixtures.

```sh
wp eval-file tests/integration/search-taxonomies/scenario.php --path="$XFT277_WP"
XFT277_SCRATCH="$XFT277_SCRATCH" wp eval-file tests/integration/search-taxonomies/export.php --path="$XFT277_WP"
XFT277_SCRATCH="$XFT277_SCRATCH" node tests/integration/search-taxonomies/browser.mjs
XFT277_SCRATCH="$XFT277_SCRATCH" node tests/integration/search-taxonomies/admin-browser.mjs
```

Build `search-bar` and `elastic-server-admin` first from `assets/vue/` with
`node build.mjs --entry=<name>`. Google Chrome and Node 22 are required. Chrome profiles are created
in the supplied scratch directory and removed on exit. JSON receipts stay there for review.

The PHP scenario uses real WordPress hooks, WooCommerce CRUD, group persistence, hierarchical
eligibility without counts, visibility/publication/stock policy, assignment invalidation, matching, limits, fresh
filtered destinations and availability. The language exclusion probe uses the existing product
language-attribution filter, and the custom-route probe checks the resolver's language argument.
`export.php` composes the real REST response with a synthetic successful product transport, and
exports two real shortcode bootstraps. Admin fixtures strip nonces before writing.

Chrome serves those public fixtures and the actual built bundles through CDP interception.
Storefront checks cover desktop/mobile, two independent bars, active descendants, pointer/Enter,
fresh destinations, Back, reload, ordinary Enter and completions. The admin checks cover add,
enable/disable, reorder, save payload, reload, discard and absence of a manual term mode. The
admin save response is simulated; real persistence is covered separately by PHP.

These tests do not certify a real gateway's availability, Polylang/WPML browser routes, a screen
reader's spoken output, Safari/Firefox, or large-catalogue candidate-query performance. Existing gateway,
language and availability contract suites remain required. Remove the owned database/container
and WordPress scratch runtime after preserving non-sensitive receipts.
