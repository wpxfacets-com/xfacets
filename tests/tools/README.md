# Hook contract tooling

The contract of every action and filter XFacets emits lives in one place: the docblock at its
emission site. `hooks.json` at the plugin root is generated from those docblocks and committed.
Nothing else is canonical, and there is no runtime registry.

```sh
php tests/tools/hook-manifest.php check        # validate contracts, compare with hooks.json
php tests/tools/hook-manifest.php generate     # validate contracts, rewrite hooks.json
php tests/tools/hook-manifest.php summary      # counts and every owned emission site
php tests/tools/hook-manifest.php compat <previous-release-hooks.json>
php tests/tools/hook-manifest.php provenance [--suggest]
composer hooks:check / composer hooks:generate / composer test:contract
```

`composer test` runs the `contract` suite: `test-hook-contract-manifest.php` (source contracts
are valid and `hooks.json` is current) and `test-hook-contract-parser.php` (extractor parser
cases and intended failures). Changing a hook, its docblock or the plugin `Version:` header
requires `generate` in the same change.

## Docblock convention

A **contract docblock** sits directly before the call, within the same statement. A method or
class docblock never counts.

```php
/**
 * Filters the exact meta keys that are never indexed.
 *
 * Timing, defaults, validation after the filter and caveats, in a few sentences.
 *
 * @since Unknown
 * @xfacets-stability public
 * @xfacets-backend managed
 * @xfacets-surface sync,admin
 * @xfacets-source-since 0.1.0 b33a064a
 *
 * @param string[] $keys Exact meta keys to exclude. Default empty.
 * @return string[] Exact meta keys to exclude.
 */
$excluded = (array) apply_filters( 'xfacets_excluded_meta_keys', array() );
```

| Tag | Rule |
| --- | --- |
| summary | Required. "Filters …" or "Fires …". |
| `@xfacets-stability` | Required: `public`, `advanced`, `internal` (also needs `@internal`) or `legacy` (every site inactive). |
| `@xfacets-backend` | Required: comma list of `managed`, `wordpress`, or `none`. |
| `@xfacets-surface` | Required: comma list of `page`, `rest`, `sync`, `admin`, or `any`. |
| `@param` | One per argument after the hook name, in order. PHPStan's hook rule checks the types too. |
| `@return` | Required for filters, forbidden for actions. |
| `@xfacets-inactive <reason>` | The site is unreachable in current source. Allowed on reference docblocks too. |
| `@since` | Required. The first released package (`0.1.18`, optionally with a note), or exactly `Unknown` when it cannot be established, as the [WordPress PHP documentation standard](https://developer.wordpress.org/coding-standards/inline-documentation-standards/php/) prescribes. Later lines record changes and must be versions. No other placeholder is accepted. |
| `@xfacets-source-since <header version> <commit>` | First source revision emitting the name, verified by `provenance`. |
| `@deprecated <version> <replacement>` | When deprecated in a release. |
| `@hook <name> [note]` | Required at a dynamic site, one per resolved name. |
| `@xfacets-dynamic-source <Class>::__construct() $param` | Required at a dynamic site. |

Every other site of the same name carries a **reference docblock**:

```php
/** This filter is documented in includes/indexables/class-xfacets-product-indexable.php */
```

**Dynamic names.** `apply_filters( $this->rate_filter, … )` is resolved, not trusted: the site
must be in the named class, the property must be assigned once in its constructor as exactly
`$param` or `(string) $param`, and every `new <Class>( … )` must pass a string literal there. Any
other assignment (a concatenation, a function call, a fallback) could change the emitted name and
is reported as `unresolved-dynamic`. The `@hook` tags must
list exactly those literals. In a docblock with several names, `@xfacets-stability`,
`@xfacets-inactive` and `@xfacets-source-since` may name one hook to apply to it alone.

**Inherited WooCommerce hooks.** `@xfacets-inherited <filter|action> <pattern> <note>` on a
`WC_Data` model class records a family WooCommerce emits for it. The pattern must contain the
class's `$object_type`. These are compatibility notes, not XFacets contracts.

**Browser.** A JSDoc block with `@xfacets-event <name>`, `@xfacets-kind` (`jquery-event`,
`dom-event`, `wp-hooks-filter`, `dom-input-event`), `@since`, `@xfacets-stability` and optional
`@xfacets-limit` lines declares a browser event. Optional `@property {type} detail.<key>
description` lines (nonempty type, identifier key, no repeats) document its payload; they become
the entry's `detail` list, and `compat` reports a removed or retyped key and rejects a baseline
whose `detail` is present but not such a list. The code after the block (up to the
next blank line or comment) must contain the name as a string literal. Every
`new CustomEvent( 'xfacets…' )`, `.trigger( 'xfacets…' )`, `wp.hooks` call with an `xfacets`
name (legacy `xfacets-…`/`xfacets_…` or native `xfacets:…`) and every member value of
`enums/events.js` and `public-events.js` must be declared. Comments, strings, template literals
and regex literals are not code for this scan. The lexer is deliberately small: a regex right
after the `)` of `if`/`while`, JSX, and strings nested inside a template `${…}` are unsupported.

## Release provenance

`since` in `hooks.json` is the contract's `@since`. The four contracts introduced with 0.1.18
(`xfacets_facet_values`, `xfacets_after_product_search`, `xfacets:results-updated` and
`xfacets:search-failed`) carry `0.1.18`. Every older hook and event of the first audited baseline
is `Unknown`, because no release record establishes its first published package. `Unknown`
never certifies availability. The manifest holds no commit of its own, timestamps or machine
paths. `source_since` is source evidence only: the
plugin header in a commit is not proof that a package with that version was published, and
header versions `1.0.x` predate the renumbering to `0.1.0`. `provenance` re-derives every
`@xfacets-source-since` from local Git history (it never fetches) and fails on a mismatch; it
needs a full, non-shallow clone, so it is not part of `composer test`.

`compat` compares the current contracts with an explicit, verified `hooks.json` of a previous
release. No such file exists yet; the first committed manifest is the audited baseline. The
policy is conservative, and every finding needs review; there is no automatic removal or
deprecation-period rule yet:

- it refuses to compare while the current source has contract errors, and rejects a previous
  manifest with another schema, plugin or an inexact version, or with malformed entries;
- for public and advanced hooks it reports removal, a filter/action change, fewer parameters, a
  changed parameter or return type, a stability downgrade, and a backend or surface no longer
  covered. `@deprecated` exempts nothing;
- for public and advanced browser entries it reports removal, a changed kind and a downgrade;
- every hook or browser entry added since that release needs `@since` with its release version.
  `Unknown` cannot certify a new contract.

## Public reference candidate

`hook-reference.php` renders the Hooks and filters page from `hooks.json`: a Markdown candidate
and an offline HTML preview in the `xkit-docs` layout of the live Docs page.

```sh
php tests/tools/hook-reference.php render --md=<file.md> --html=<file.html>
php tests/tools/hook-reference.php check  --md=<file.md> --html=<file.html>
php tests/tools/hook-reference.php render --md=<file.md> --html=<file.html> --manifest=<frozen.json> --snapshot
node tests/tools/reference/preview-check.mjs <file.html> <screenshot-dir>
```

Without `--snapshot` it renders only this plugin's own `hooks.json`, after the same source check as
`hook-manifest.php check`. Public and advanced entries come from the manifest; internal, inactive,
inherited and third-party names appear only as boundaries. Introduction versions read from
`@since` only: `Unknown` is shown as unknown, and source history or the header version never reads
as a release.

`reference/curated.php` holds the only hand-written text: introduction, availability notice,
recipes and section introductions. Its `[[name]]` links must resolve to supported entries. Recipe
code lives in `reference/recipes/`; `test-hook-contract-reference.php` lints and executes each PHP
recipe and runs `reference/results-counter.test.mjs` for the JavaScript one (needs Node.js).
`reference/preview.css` is copied from the theme's compiled `xkit-docs` and callout rules.

## Packaging

The release build (`build-xfacets.sh` in the documentation repository) excludes `tests/`, so the
generator, the library and these tests never ship. `hooks.json` is not excluded: the package
carries the contract reference of the version it contains.
