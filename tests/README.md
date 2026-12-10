# XFacets tests

```sh
composer test              # everything
composer test:search       # one area while working on it
php tests/run.php search   # identical — the runner needs no Composer install
```

Every selected check runs even when an earlier one fails, so one run shows the full picture. The
command exits `0` only when everything passed; a failure or a skipped check exits non-zero. The run
ends with a `passed / failed / skipped` summary and a list of everything that was not green.

## Suites

Suites are derived from the file name, not from a hand-kept list. `tests/test-<prefix>-*.php` maps
to a suite through `XF_SUITE_PREFIXES` in `run.php`:

| Suite | Covers |
|---|---|
| `php` | `php -l` over every project-owned file |
| `lib` | The shared assertions and the runner test themselves — see below |
| `admin` | Admin UI contracts — that every string the Vue apps render through `t()` is registered for translation server-side, and that every Filters editor handler acts only on the site's Filters (XFT-146) |
| `analytics` | Search Analytics: contract, lifecycle, event flow, admin report, legal gate, disconnect |
| `analyzer` | Language analyzers and the profile/mapping chain |
| `cli` | WP-CLI index command |
| `contract` | Hook contracts: `hooks.json` matches the emission-site docblocks, and the extractor's parser and failure cases — see `tests/tools/README.md` |
| `diagnostics` | Query Monitor integration, and the storefront Query Debugger: capture at the builder and HTTP seams, receipts, the action route, Run and product diagnostics (XFT-81) |
| `gateway` | Managed gateway client, transport selection, fallback, settings |
| `index` | Index guard, managed slots, indexer isolation and mapping order |
| `mcp` | Site MCP server (XFT-229): the dependency gate and canonical adapter provenance, server and ability registration, permission callbacks, the agent role migration and uninstall cleanup, the WordPress-local tools — schemas, fixed error codes, truncation, cached gateway status, per-user budget, leak scan and write audit — and the Elasticsearch tools (facet counts, candidates, inspect product): engine/fallback mapping, the gateway failure matrix through the client's transport seam, the candidate body's Query DSL budget, and the facet-counts budget-log opt-out |
| `search` | REST contracts, search fields, facet sources, meta fields, suggestions, the page bootstrap, the WordPress fallback's language restriction, and one set of Filters for page, shortcode, helper and REST (XFT-146) |
| `sync` | Batch results, queue safety, session ownership |
| `synonyms` | CSV, datastore, mapping, rules |
| `updater` | wpxfacets.com update API consumer: offered and unavailable releases, entitlement kept without a release, explicit plugin-information errors |
| `usage` | Category facet usage: gateway consumer contract, form revision, state and lifecycle, category scope, collection context and token, the public events endpoint and dispatcher, the merchant report and suggested-order preview (R01–R06) with its admin endpoints, manual per-category order with pins and restore (O01–O09, K01–K09) with its admin endpoints, and the ownership guards of the integration harness |

**A test file whose name matches no prefix is a failure, not a silent omission** — otherwise a
new test could sit in the repository for months without ever running. It is reported as
`[FAIL] discovery <file>` in every run, whether you run everything or name one suite, and the run
exits non-zero. It never stops the registered suites: they all run and report as usual, so one
unregistered file cannot silence everyone else's tests. The runner never executes such a file or
guesses its suite — register it yourself. If you add an area, add its prefix to
`XF_SUITE_PREFIXES` and a `test:<name>` script to `composer.json`.

An unknown suite name on the command line is still a usage error that runs nothing.

## Shared assertions

`tests/lib/assertions.php` holds every assertion the suite uses:

```
xfacets_same / xfacets_not_same / xfacets_true / xfacets_false
xfacets_contains / xfacets_not_contains / xfacets_count / xfacets_error / xfacets_fail
xfacets_run( $tests, 'label' )   // runs a file's tests and reports all of them
```

They replaced 36 copy-pasted helpers under 36 different names (`xfacets_gateway_same`,
`xfacets_phase_c_same`, `xfacets_lifecycle_same`, …) which had drifted apart — some printed the
expected and actual values, some only the message, and one used single quotes so its `\nActual:`
appeared literally in the output.

`xfacets_run()` also fixes fail-fast *within* a file: the loops it replaced mostly stopped at the
first failing test, so a file with three broken tests only ever showed one.

Add an assertion here rather than in a test file. Fixture builders stay local to the test that
needs them — this file must never touch a WordPress function or declare a WordPress class, because
every test stubs those differently.

**`test-lib-assertions.php` (suite `lib`) tests the assertions themselves.** That is not
ceremony: an assertion that silently accepts everything would turn the whole suite green while
proving nothing. Each one is exercised with input it must accept and input it must reject. If you
add an assertion, add both cases there.

**`test-lib-runner-discovery.php` (suite `lib`) tests `run.php` itself.** It copies the real runner
into a disposable temporary plugin tree holding only synthetic tests — two registered suites, one
failing test and one unregistered file — and checks by marker files which of them actually ran.
The tree never contains the regression test, so the copied runner cannot recurse into it. It takes
about two seconds because it starts the runner several times.

## Files still on their own loops

15 files use `xfacets_run()`. The rest keep their own bottom loop because their structure is not
the standard `$tests` array of closures — several wrap everything in a closure, and
`test-sync-batch-result.php` uses a `$check` counter instead. They work as they are; convert them
by hand when you next touch them, not in a sweep.

## Frontend tests (Node)

`run.php` runs PHP only. The Vue store and the browser facet-usage modules have their own Node
tests next to the sources, using the built-in `node:test` runner and no extra dependency:

```sh
cd assets/vue && npm test     # node --test *.test.mjs
```

`facet-usage.test.mjs` replays the shared client fixtures C01–C13 against the real
session/classifier/transport modules; `search-store.test.mjs` covers request sequencing, explicit
sources and identical filtering with facet usage on and off, and that the Query Debugger bridge
sees only the newest refinement. `query-debugger.test.mjs` covers the dialog state: stale and failed
searches, action results bound to their generation, and exact JSON display.

## Why one process per file

Each test file runs in its own PHP process. That is deliberate, not a leftover: the files stub
WordPress functions differently from one another — `get_option` alone has several incompatible
implementations over different globals — so a shared process would fatal on redeclaration and let
one test leak state into the next. The test files take a few seconds together — the
`php -l` pass over every project file is most of a full run — so there is no performance argument
for merging them.

The consequence: **do not add a shared bootstrap without first unifying those stubs.**

## Not in the default run

`composer test:canary` prints how to run `tests/manual/test-search-analytics-gateway-canary.php`.
It needs WP-CLI, a live managed gateway and a real slot assignment, so it is an explicit
pre-release check rather than a unit suite. It reports as skipped, which exits non-zero on purpose:
a check that could not run must never read as green.

`tests/integration/browser-events/results-events-browser.mjs` checks the native
`xfacets:results-updated` / `xfacets:search-failed` events of the built `facets.min.js` in a real
headless Chrome, with synthetic page and REST answers served through CDP (no WordPress, no
network). Run it with `node` after `node build.mjs --entry=facets`.

`tests/integration/facet-usage/` runs the facet-usage lifecycle, the storefront instrumentation
and a real Chrome against a disposable WordPress + WooCommerce/Action Scheduler runtime, the real
gateway and a throwaway Elasticsearch node. It needs Docker, WP-CLI and (for the browser part)
Google Chrome, and is started explicitly; see its README. It lives outside
`tests/test-*.php` on purpose, so it never shares a process with the stubbed suites.

`tests/integration/query-debugger/` runs the Query Debugger against the same disposable runtime,
the real gateway and Elasticsearch, and a real Chrome (XFT-81); see its README.

`tests/live/` holds read-only Elasticsearch analyzer fixtures. The offline suite proves the mapping
declares the filters we think it declares, in the order we think they are in; it cannot prove what
a filter does to a word. See `tests/live/README.md`.

## Tests that read frontend sources

Several tests assert on `assets/vue/src/**` by reading the files as text. They will fail on a
checkout without that tree, and a rename in Vue breaks them with a message that does not say why.
Keep that in mind before moving Vue files.

`test-admin-i18n-coverage.php` is the most important of them. `t()` falls back to the English key
when a string was not localized server-side, so an unregistered string looks perfectly correct in
English and can never be translated. That is how the whole Data Processing Agreement gate and the
managed-environment switcher shipped English-only. The test extracts every `t( '…' )` literal from
the Vue tree and requires it to appear somewhere under `includes/`.

Two traps if you ever touch that test: PHP escapes apostrophes in single-quoted strings
(`'installation\'s'`), so the haystack must be unescaped before comparing or you get false
positives that look exactly like real findings; and it proves a string is registered *somewhere*,
not in the provider that actually serves the component.

## Inactive submitted-search client contract

The controlled gateway-client tests include explicit injected v2 negotiation and strict result-window
validation. Ordinary production composition remains v1. `test-search-field-matching-modes.php` also
checks the real builder and final hook are preserved without rewriting them into the synthetic
hybrid profile.

For cross-repository interoperability, use the exact local gateway source root with its existing
Composer dependencies:

```sh
php tests/tools/submitted-provider-contract.php /absolute/path/to/services/es-gateway
```

This tool runs the client fixtures plus actual provider Slim authentication, status/search controllers
and strict request parser over fixed synthetic ports. Actual provider readiness remains false; only
a clearly labeled controlled status fixture supplies true to exercise v2. It opens no socket and
runs no WordPress bootstrap, Elasticsearch, model or service process. It does not qualify storefront
integration or a complete end-to-end deadline. The hybrid JSON fixture comes from the provider's
`HybridResultPolicy` and `SubmittedSearchOutcome`; it retains an empty JSON aggregation object.

## AI consent lifecycle candidate

The isolated candidate stores one typed local record in `xfacets_ai_search_settings`, using the
existing named slot lock and raw fenced CAS. Legacy bare boolean records are read as off. A
confirmed enabled record is scoped to authority fingerprint, home URL, installation hash, node
and slot. `XFacets_AI_Search_Settings::token()` freshly reads SQL and the protected assignment
barrier; normal request composition captures its operation UUID, and the search client rechecks
it before dispatch/publication. CP authorization and gateway readiness remain independent.

`XFacets_AI_Search_Lifecycle::request(bool)` prepares local off plus a durable compensating
withdrawal before CP I/O. Explicit enable requires admitted compensation scheduling, CP confirmation
and final local scope/fence checks. Unknown enable acknowledgement never opens the local gate.
`retry(operation, attempt)` can only withdraw, with three admitted automatic stages at 60, 300 and
1800 seconds; stale operation/stage callbacks do nothing. Withdrawal is revisioned even after an
off read, except terminal disabled revision 2147483647. Pending recovery is never reported remote
complete and never automatically enables. Definite failures before any enable attempt can clear
new compensation only when no prior local enable/pending decision needed withdrawal.

The AJAX action `xfacets_semantic_search_consent` requires `manage_options`, the scoped
`xfacets-semantic-search-consent` nonce and a strict `enabled` string `0` or `1`. No checkbox or
production availability projection is exposed. The normal CP/gateway/worker composition and
truthful eligibility/progress remain separate release work.

The slot coordinator reuses its existing CP copy/origin rule, reads a fresh shared registry revision
for consent without rewriting the local assignment, and settles only positively acknowledged old
ownership removal. Confirmed copy reconnection discards only inherited local state. License writes
hold the same slot fence from local-off through the settings CAS. Healthy deactivation attempts
withdrawal; missing dependencies still close local state without network access. Uninstall keeps
unresolved off/pending recovery for a later reinstall or operator. It does not promise remote
withdrawal while the plugin or credentials are absent; CP owner recovery remains a release gate.

`test-gateway-ai-consent-lifecycle.php` runs 21 focused cases through the actual local SQL/CAS store,
coordinator, signed-client contract and normal admin/scheduler composition with synthetic HTTP and
scheduler ports. Existing index, gateway and MCP removal checks cover the surrounding contracts.
The search observer's additive `sent.query_contract_version` records negotiated dispatch: v1 and
pre-dispatch failures retain native fallback; actual uncertain v2 outcomes never trigger retries.
