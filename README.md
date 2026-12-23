# XFacets (WPXFacets) - WooCommerce Product Filters & Faceted Search

**XFacets** (by [WPXFacets](https://www.wpxfacets.com/)) is a WooCommerce product filtering and faceted search plugin. It works free out of the box using native WordPress queries with zero external requests, and optionally connects to a dedicated managed Elasticsearch service (behind a scoped gateway) for catalogue-wide search, query-time synonyms, an autosuggest Search Bar, and opt-in hybrid AI search (BM25 + vector embeddings) with automatic WordPress-query fallback.

- **Official website:** [https://www.wpxfacets.com/](https://www.wpxfacets.com/)
- **WordPress.org plugin directory:** [https://wordpress.org/plugins/xfacets/](https://wordpress.org/plugins/xfacets/)
- **Interactive live demo:** [https://demo.wpxfacets.com/](https://demo.wpxfacets.com/)
- **Documentation:** [https://www.wpxfacets.com/docs/](https://www.wpxfacets.com/docs/)
- **License:** GNU General Public License v3.0 or later ([license.txt](license.txt))
- **Requirements:** WordPress 6.9+, WooCommerce, PHP 8.2+

## Repository Layout

- `xfacets.php`, `uninstall.php` — Plugin bootstrap and uninstall cleanup.
- `includes/` — PHP classes (admin screens, controllers, datastores, facet builders, gateway client, local WordPress query engine, i18n string tables under `includes/i18n/`).
- `templates/` — Frontend and admin PHP templates.
- `assets/` — Classic JS entries (`assets/js/`, `assets/admin/js/`) and SCSS stylesheets (`assets/css/`, `assets/admin/css/`), built with Vite + Dart Sass (`assets/build.mjs`).
- `assets/vue/` — Vue 3 storefront and admin applications (`assets/vue/src/` -> `assets/vue/dist/`), built with Vite (`assets/vue/build.mjs`).
- `assets/wp-blocks/` — Gutenberg blocks (`xfacets/filter-form`, `xfacets/search-bar`, `xfacets/search-results`), built with `@wordpress/scripts`.
- `hooks.json` — Machine-readable manifest of public and internal hooks/events.
- `tests/` — Automated PHP test suites.

## Building Assets from Source

Requirements: **Node.js 20.19+ or 22.12+** and **npm**.

```bash
# 1. Classic JS bundles and SCSS stylesheets (Vite + Dart Sass)
cd assets
npm ci
npm run build:prod

# 2. Vue 3 storefront and admin bundles (Vite)
cd ../assets/vue
npm ci
npm run build

# 3. Gutenberg blocks (@wordpress/scripts)
cd ../wp-blocks
npm ci
npm run build
```

## Bundled Third-Party Libraries & Fonts

Full third-party copyright and license notices are included in [THIRD-PARTY-NOTICES.txt](THIRD-PARTY-NOTICES.txt):

- **Vue 3, Pinia, vue-i18n, vuedraggable, SortableJS, Lodash, lz-string, uuid, vue-awesome-paginate** (bundled into `assets/vue/dist/*.min.js`) — MIT License.
- **noUiSlider** (`assets/vendor/noUiSlider/`) — MIT License (`assets/vendor/noUiSlider/licence.md`).
- **Inter font** (`assets/admin/fonts/inter-*.woff2`) — SIL Open Font License 1.1 (`assets/admin/fonts/OFL.txt`).
- **jQuery UI CSS** (`assets/admin/css/jquery-ui.css`, v1.13.2) — MIT License.

## Development & Quality Checks

Requirements: **PHP 8.2+** and **Composer**.

```bash
composer install

# Run the full PHP test suite
composer test

# Run PHPStan static analysis (Level 5)
composer analyse

# Verify hooks.json matches source annotations
composer hooks:check

# Run WordPress Coding Standards (WordPress.org review subset & full summary)
composer lint:wporg
composer lint:summary

# Run Vue unit tests
cd assets/vue && npm test
```
