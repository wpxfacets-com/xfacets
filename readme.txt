=== XFacets – WooCommerce Product Filters & Faceted Search ===
Contributors: wpxfacets
Tags: woocommerce, product filters, faceted search, elasticsearch, ajax filter
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.2.3
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Fast WooCommerce product filters, faceted search, and swatches. Works locally on WordPress, with optional managed Elasticsearch acceleration.

== Description ==

XFacets adds fast, accurate faceted product filtering and search to your WooCommerce store. It works immediately on WordPress using native WooCommerce queries — no account, license key, or external server is required.

When your catalogue grows and you want sub-second managed search, synonym deployment, instant Search Bar suggestions, zero-result search analytics, or opt-in Semantic Search, you can optionally connect a managed Elasticsearch subscription from [WPXFacets](https://www.wpxfacets.com/#pricing).

### Included free (local WordPress engine)

* **Full faceted filtering for WooCommerce** — Build facets from product categories, tags, custom taxonomies, WooCommerce attributes, custom meta fields, price, rating, stock status, on-sale status, and search input.
* **Flexible display styles** — Checkboxes, radio lists, dropdowns, range sliders and min/max inputs, compact button layouts, color and image swatches (with a shared swatch library), "Show more" lists with optional search-within-values, and optional per-value exclusion controls.
* **One shared Filters configuration** — Manage a single set of filters for your Shop page, category archives, shortcodes (`[xfacets_filter_form]`, `[xfacets_search_results]`), and Gutenberg blocks (`xfacets/filter-form`, `xfacets/search-results`), including a local Search facet inside your filter form.
* **Contextual subcategory filtering** — Automatically show child terms of the active category or taxonomy context.
* **Local Popular Facets insights & per-category filter ordering** — Optionally collect first-party filter usage in your own WordPress database (off by default, with WP Consent API support) and order or pin filters per category.
* **Optional read-only local MCP tools** — Integrates with the separately installed WordPress MCP Adapter plugin (opt-in under Settings → General) to expose local configuration, filter ordering, synonym state, and Popular Facets insights; Elasticsearch-backed index inspection tools report unavailable until a managed environment is connected.
* **JSON export & import** — Back up or migrate your Filters configuration and shared swatch library between sites.
* **Mobile filter drawer & URL state** — Accessible mobile drawer, bookmarkable filter URLs, and native WooCommerce sorting and pagination.
* **Multilingual ready** — Works with Polylang / Polylang for WooCommerce.
* **Zero external requests by default** — In Free mode, all filtering runs locally inside WordPress and the plugin makes no outbound HTTP requests.

### Optional Managed Elasticsearch service (paid add-on at wpxfacets.com)

Connecting an optional [WPXFacets Managed Elasticsearch](https://www.wpxfacets.com/#pricing) subscription unlocks:

* **Dedicated managed Elasticsearch acceleration** — Fast full-catalogue indexing and Query DSL filtering with automatic WordPress fallback if the managed service is unreachable or disconnected.
* **Instant Search Bar (`[xfacets_search_bar]` / `xfacets/search-bar`)** — Live product previews, query completions, typo correction candidates, trending queries, and category/brand destination groups. *(Requires Managed Elasticsearch; in Free mode, use the Search facet inside your filter form.)*
* **Elasticsearch synonym deployment & analyzers** — Deploy per-language synonym rules to your managed Elasticsearch analyzers.
* **Zero-result Search Analytics** — Privacy-minimized daily aggregates of zero-result searches (off by default, requires explicit DPA acceptance and fails closed without explicit visitor consent via the WP Consent API `statistics` category or the `xfacets_search_analytics_visitor_consent` hook, and runs only on the Main environment).
* **Opt-in Semantic Search (AI Search)** — Hybrid lexical + vector ranking for submitted storefront searches with automatic lexical fallback.

== Installation ==

1. Make sure **WooCommerce** is installed and active (WordPress 6.9+ and PHP 8.2+ required).
2. Upload the `xfacets` folder to `/wp-content/plugins/` or install the plugin directly from **Plugins → Add New**.
3. Activate **XFacets**.
4. Open **XFacets → Filters** in wp-admin to review or customize the 6 starter product facets.
5. Click **Create draft filter page** in the Quick Start card to generate a private 2-column draft page with the **XFacets Filter Form** and **XFacets Search Results** blocks ready to preview, or insert both blocks (or `[xfacets_filter_form]` / `[xfacets_search_results]` shortcodes) into your Shop page or template. Filtering works immediately using the local WordPress engine.
6. *(Optional)* To enable Managed Elasticsearch, enter your subscription credentials under **XFacets → Settings → License**, claim an environment under **XFacets → Elastic Server → Connection**, and run your initial product sync under **XFacets → Sync**.

== Frequently Asked Questions ==

= Does XFacets work without a paid subscription or external server? =

Yes. All core WooCommerce product filters (including the Search facet inside your filter form), swatches, button layouts, contextual subterm filters, per-category filter ordering, Popular Facets reporting, `[xfacets_filter_form]` / `[xfacets_search_results]` shortcodes, and their Gutenberg blocks work locally using WordPress and WooCommerce with no subscription and no external API calls. Instant Search Bar suggestions (`[xfacets_search_bar]` / `xfacets/search-bar`), synonyms, Zero-Result Search Analytics, and Semantic Search require an optional Managed Elasticsearch subscription.

= Do I need to install or host Elasticsearch myself? =

No. If you choose to upgrade for large catalogues, instant Search Bar suggestions, synonyms, or Semantic Search, WPXFacets provides a managed Elasticsearch service through `wpxfacets.com`. You do not manage Elasticsearch servers or credentials directly.

= What happens if the managed Elasticsearch service is disconnected or unreachable? =

Storefront product filtering automatically falls back to the local WordPress/WooCommerce engine so shoppers can continue browsing and filtering products without downtime.

= Does the plugin send data to external servers in Free mode? =

No. Without saved license credentials, XFacets makes zero outbound HTTP requests.

= How does Popular Facets handle visitor privacy? =

Popular Facets is turned off by default. When enabled, it stores aggregated filter counts locally in your own WordPress database tables using a first-party session cookie and respects WP Consent API statistics consent as well as custom site consent hooks.

= Can I customize facet labels, queries, or react to filter updates in code? =

Yes. XFacets provides documented PHP filters/actions (`xfacets_facet_values`, `xfacets_page_request`, `xfacets_after_product_search`, and more) and browser DOM events (`xfacets:results-updated`, `xfacets:search-failed`). A machine-readable `hooks.json` manifest is included in the plugin.

== External Services ==

In **Free mode** (the default upon installation, when no license credentials are stored), XFacets runs completely locally on your WordPress database and **does not contact any external service**.

If a site administrator enters and saves WPXFacets subscription credentials under **XFacets → Settings → License**, this plugin communicates with two external services operated by WPXFacets:

1. **WPXFacets Control Plane (`https://www.wpxfacets.com/wp-json/xfacets/v1.0/*`)**
   * **Purpose:** Verify subscription status and product-indexing quota, manage environment/index slot assignments (list, claim, switch, reconnect database copy, disconnect), check Data Processing Agreement (DPA) status, manage opt-in Semantic Search consent state, and issue short-lived signed gateway entitlement tokens.
   * **When data is sent:** Only when license credentials are saved in XFacets Settings: when an administrator saves or checks credentials, opens **XFacets → Settings** or **XFacets → Elastic Server** (including before an environment slot is assigned), manages environments or Semantic Search consent, checks DPA status, or when the plugin refreshes an expiring short-lived gateway entitlement token.
   * **Data sent:** Your site URL (`home_url`), installation identifier, license key and HMAC-SHA256 request signature in HTTP headers, environment slot/revision identifiers, Semantic Search consent state transitions, and plugin version.

2. **WPXFacets Managed Search Gateway (`https://<node>.wpxfacets.com/api/v1/*`)**
   * **Purpose:** Check gateway health/status, prepare index partitions and analyzer mappings, index and delete published non-password-protected WooCommerce product documents, execute managed product filtering and search queries, serve Search Bar autocomplete suggestions, deploy per-language synonym rules, and (only when explicitly enabled on Main after DPA acceptance) record, read, and delete aggregated Search Analytics (which secondary environments on the same subscription can also read).
   * **When data is sent:** Once an administrator has saved valid credentials and assigned an environment slot — including during initial sync before the slot is marked fully connected/synced — for status checks, partition/sync preparation, product sync/deletion, synonym deployment, and Search Analytics lifecycle/reports (including read-only analytics reports on secondary environments), or when shoppers run storefront filtering, search, or Search Bar suggestion requests against a connected environment.
   * **Data sent:** Short-lived bearer entitlement token; during sync and partition preparation, catalogue languages, product-indexing quota metadata, analyzer settings, facet definitions, and published non-password-protected product data (product ID, title, excerpt, content, SKU, price, stock/sale status, taxonomies, attributes, author ID and display name, non-protected product meta fields, variation data, and URLs); during storefront queries, search query text, active facet selections, sort/pagination, and catalogue language; synonym rules; and — only when Search Analytics is explicitly activated on Main after DPA acceptance and explicit visitor consent is granted (failing closed by default unless the WP Consent API grants `statistics` consent or a site consent integration returns strict `true` from `xfacets_search_analytics_visitor_consent`) — per-search deltas containing normalized search query text and aggregate daily result counts (covering both zero-result and successful searches, with common sensitive patterns rejected and no IP addresses, user IDs, or visitor identifiers stored).

* **Service provider:** WPXFacets (`https://wpxfacets.com/`)
* **Terms of Service:** [https://wpxfacets.com/terms/](https://wpxfacets.com/terms/)
* **Privacy Policy:** [https://wpxfacets.com/privacy/](https://wpxfacets.com/privacy/)

== Source Code ==

In accordance with WordPress.org guidelines, all human-readable source code (Vue 3 components, classic JavaScript, SCSS stylesheets, Gutenberg block sources, and build scripts) is publicly available under the GNU General Public License v3.0 or later:

* **Public GitHub repository:** [https://github.com/wpxfacets-com/xfacets](https://github.com/wpxfacets-com/xfacets)

### Rebuilding production assets from source

Requirements: **Node.js 20.19+ or 22.12+** and **npm**.

1. **Classic JS & SCSS stylesheets** (`assets/js/*.min.js`, `assets/admin/js/*.min.js`, `assets/css/style.css`, `assets/admin/css/*.css`):
   `cd assets && npm ci && npm run build:prod`
2. **Vue 3 storefront & admin apps** (`assets/vue/dist/*.min.js`):
   `cd assets/vue && npm ci && npm run build`
3. **Gutenberg blocks** (`assets/wp-blocks/build/*`):
   `cd assets/wp-blocks && npm ci && npm run build`

### Bundled third-party libraries & fonts

Full third-party license notices are shipped in `THIRD-PARTY-NOTICES.txt`, including:

* **Vue 3, Pinia, vue-i18n, vuedraggable, SortableJS, Lodash, lz-string, uuid, vue-awesome-paginate** (bundled into `assets/vue/dist/*.min.js`) — MIT License (`THIRD-PARTY-NOTICES.txt`).
* **noUiSlider** (`assets/vendor/noUiSlider/`) — MIT License (`assets/vendor/noUiSlider/licence.md`).
* **Inter font** (`assets/admin/fonts/inter-*.woff2`) — SIL Open Font License 1.1 (`assets/admin/fonts/OFL.txt`).

== Screenshots ==

1. Filter editor in wp-admin (`XFacets → Filters`) with drag-and-drop facet ordering, display types, and per-category ordering.
2. Storefront WooCommerce product filtering with checkboxes, color swatches, button layouts, and price range slider.
3. Shared swatch library (`XFacets → Filters → Swatches`) for mapping color and image swatches across attributes and custom fields.
4. Popular Facets local usage report (`XFacets → Filters → Popular Facets`) showing filter engagement and order suggestions.
5. Optional Managed Elasticsearch connection, Search Bar, and Synonyms settings (`XFacets → Elastic Server`).

== Changelog ==

= 0.2.3 =
* Fix Managed Elasticsearch date sorting so `published` and `latest` sort keys map to the indexed `post_date` field rather than an unmapped field name.
* Add deterministic product ID tie-breaking (`p.ID`) to local WordPress fallback `price` and `date`/`published`/`latest` sorting so paginated pages remain stable when products share identical prices or timestamps.

= 0.2.2 =
* Add opt-in variation-level product attribute and stock matching (**XFacets → Settings → General → Match variation attributes and stock**, off by default): requires a single visible, purchasable variation to satisfy selected product attributes and stock status together across both Managed Elasticsearch and the free WordPress fallback, with accurate disjunctive sidebar counts, wildcard ("Any value") support without double-counting, and non-variation parent attribute support — with no reindex required.
* Speed up storefront filtering and indexing: batch facet term lookups per taxonomy, prime post/meta/term/thumbnail caches in bulk before rendering the WooCommerce grid, remove redundant JOINs and reuse base ID queries in the local WordPress fallback (with accurate WooCommerce price-range filtering), and prime product, variation, and taxonomy caches in batches during sync.
* Automatically reconcile managed-environment endpoint and entitlement changes without manual reconnect, and reflect Search Analytics availability cleanly for shared trial plans.

= 0.2.1 =
* Replace the plain Gutenberg placeholders for `xfacets/filter-form` and `xfacets/search-results` with schematic editor previews, custom block icons, and read-only Inspector panels reflecting the site's configured filters and WooCommerce grid settings (without running live product queries in the editor).
* Add a dismissible Quick Start card on **XFacets → Filters** for fresh installs with a one-click **Create draft filter page** action that creates a private 2-column Draft page with both Gutenberg blocks pre-arranged.
* Add **Block Editor** as the first card in **XFacets → Filters → How to use** alongside the Shortcode and PHP function snippets.
* Add **Filters** and **Settings** quick action links plus a **Docs** meta link on the **Plugins** screen.

= 0.2.0 =
* Prepare plugin for WordPress.org release: remove private updater and external CDN scripts, harden Free-mode local WordPress sorting/hooks/uninstall, unlock local site MCP tools without requiring a paid environment, add WP Consent API `statistics` support to optional Search Analytics, upgrade noUiSlider, align GPLv3+ licensing, and complete WPCS security and escaping audit.
* Add opt-in Semantic Search (AI Search) for paid managed Elasticsearch environments under Elastic Server → Search Bar, combining exact SKU protection, lexical matching, and managed vector similarity with automatic lexical fallback.
* Show live Semantic Search embedding coverage (X / Y products, percentage progress bar, and per-language status) next to the enable toggle.
* Add a notice on the Sync screen and Full Re-index confirmation when Semantic Search is enabled explaining cached embedding reuse.
* Fix cleared search input array selections and harden range facet request parsing.

= 0.1.30 =
* Add optional search within long checkbox and radio filter lists ("Search within values" alongside the visible-value limit).
* Suggest a relevant category in the Search Bar when a shopper types an exact SKU or complete product model.

= 0.1.29 =
* Improve automatic taxonomy suggestion presentation with icons, localized browse captions, and group separators.
* Use the plugin release version consistently for frontend and admin asset caching.
* Keep facet text, borders, and controls visible when themes do not define expected CSS custom properties.

= 0.1.28 =
* Show automatic category and brand suggestions as names and fresh destination links without full-catalogue count rebuilding.

= 0.1.27 =
* Add automatic taxonomy destination groups (Categories/Brands) to the Search Bar.

= 0.1.26 =
* Improve German compound matching for managed Elasticsearch analyzers.

= 0.1.25 =
* Add optional compact button layout ("Show values as buttons") for checkbox and radio filters.
* Fix Search Bar suggestions on multilingual catalogues by sending the catalogue provider's language slug.

= 0.1.24 =
* Add optional read-only MCP tools for the separately installed WordPress MCP Adapter plugin (opt-in under Settings → General).

= 0.1.23 =
* Improve contextual subcategory filtering and query-budget handling.

= 0.1.22 =
* Remove obsolete direct-Elasticsearch connection keys during upgrade and standardize language-partition assignment contracts.

= 0.1.21 =
* Consolidate on one shared Filters configuration across Shop, shortcodes, blocks, and PHP helpers.
* Add the opt-in storefront Query Debugger for authorized developers.

= 0.1.20 =
* Require language partitions for managed product indexing, deletion, search, and suggestions.

= 0.1.19 =
* Add explicit Disconnect environment workflow with safe WordPress fallback and retry recovery.

= 0.1.18 =
* Add documented extension contracts (`xfacets_facet_values`, `xfacets_after_product_search`, `xfacets:results-updated`, `xfacets:search-failed`) and machine-readable `hooks.json` manifest.

= 0.1.17 =
* Refine swatch row transparency and expose `data-value` for child-theme styling.

= 0.1.16 =
* Add shared color and image swatch library with per-facet opt-in.

= 0.1.15 =
* Add optional per-value exclusion controls to checkbox facets, with full WordPress fallback parity.

= 0.1.14 =
* Extend Popular Facets order suggestions to "No cat" store pages and support transactional default-order updates.

= 0.1.13 =
* Simplify Popular Facets activation with optional consent vetoes and add per-category filter ordering in the Filters editor.

= 0.1.11 =
* Move Popular Facets to 100% local WordPress database storage available on every plan.

= 0.1.0 =
* Initial release under the XFacets brand (`xfacets`).
