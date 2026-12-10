# Facet usage — WordPress integration harness

The standalone `usage` suite (`tests/test-facet-usage-*.php`) stubs WordPress and the scheduler.
This harness does not. It runs local Popular Facets in a real, disposable WordPress with
WooCommerce, its Action Scheduler and a throwaway MariaDB. The real `es-gateway` application and
a throwaway Elasticsearch node are there only for the managed half of the per-category order
scenario; Popular Facets itself never contacts them. It is not part of `tests/run.php`: it needs
Docker, WP-CLI and a few minutes.

```sh
export XFT_INT_DIR=/tmp/xft141-int-$(date +%s)   # a NEW (or empty) scratch path you own
export XFT_INT_WP_SOURCE=/path/to/a/wordpress/site      # core + wp-content/plugins/woocommerce are copied
export XFT_INT_SERVER_ROOT=/path/to/xfacets-server      # its services/es-gateway (with vendor/) is mounted read-only
tests/integration/facet-usage/runtime.sh up        # ~30 s
tests/integration/facet-usage/runtime.sh popular   # local Popular Facets on real MariaDB, ~40 s
tests/integration/facet-usage/runtime.sh shared-form  # XFT-165 one form, two categories, two orders, ~15 s
tests/integration/facet-usage/runtime.sh order     # XFT-144 per-category order (after popular), ~20 s
tests/integration/facet-usage/runtime.sh search-fields  # XFT-169 search fields and matching modes, on a fresh runtime, ~60 s
tests/integration/facet-usage/runtime.sh serve &   # HTTP on 127.0.0.1:19243 (XFT_INT_WEB_PORT)
node tests/integration/facet-usage/order-browser.mjs [dir]    # storefront order, keyboard, mobile drawer and admin (after order)
node tests/integration/facet-usage/shared-form-browser.mjs [dir]  # the jackets/trousers acceptance on the storefront and in the editor (after shared-form)
node tests/integration/facet-usage/popular-browser.mjs [dir]  # consent, session cookie, withdrawal and the admin switch (after order-browser)
node tests/integration/facet-usage/search-fields-browser.mjs [dir]  # XFT-169 Search Bar / facet field editor (after search-fields)
tests/integration/facet-usage/runtime.sh down      # removes exactly what up created (stop serve first)
```

`popular` runs `popular.php`: the additive schema migration (three InnoDB tables, and the repair
of a non-transactional one), the public events endpoint with signed tokens, idempotent retries,
a storage failure answered with 503 and rolled back, overlapping database clients including the
midnight case (`popular-worker.php` is the second client), isolation by category, form, revision
and language, a 3,900-event volume run with its query count and index use, coverage, retention,
deletion, rate limit and daily budget. The site has no managed assignment or license during the
run, and the run asserts that it made no HTTP request. It ends with collection on and a busy
category that has a suggestion.

`shared-form` runs `shared-form.php`, the XFT-165 acceptance fixture: one form with a hidden
category facet, Preț, Umplutură, Material, Greutate umplutură, Mărime and Culoare; Upper → Geci
iarnă with every attribute and Lower → Pantaloni without the two filling attributes. It proves on
the WordPress engine that empty facets are not rendered, that the editor counts positions over
the facets shoppers see, manual ordering with collection off, pins, Apply for one category, form
and language only, no parent inheritance, appended and deleted facets, and Restore. For the run
its form is the site's Filters (the default form, XFT-146); the previous default is restored when
it ends. It ends with Pantaloni ordered Preț, Mărime, Material, Culoare; `shared-form-browser.mjs` then deletes the
synthetic usage, asserts that there is none and that collection is off, and repeats the
acceptance in Chrome.

`order` reuses that data for Apply, connects the runtime to managed Main for its own purpose
(comparing managed and WordPress filtering), makes the synthetic form the default one (the
site's one set of Filters: every page and REST refinement resolves only it, XFT-146) and leaves one category's order applied for
`order-browser.mjs`. Wait for Elasticsearch to be green before `order`; if the gateway answers
503 on a reused runtime, start a fresh one.

`popular-browser.mjs` drives real Chrome visitors, each in its own cookie jar: the merchant
switch on with no consent tool counts a visitor; a refusing site integration creates no cookie,
storage or request. It covers the `xfacets_pf_session` cookie and its attributes, a second tab,
replayed batches, the cached-page bootstrap, withdrawal in another tab, a deleted cookie,
collection switched off under an open page, automation and shop managers, and the concise
Settings → Popular Facets panel. Set `XFT_INT_CONSENT_API` to an unpacked copy of WP Consent API
to verify its native statistics policy in browser and endpoint: no configured consent type
allows; opt-in without a choice refuses; allow starts a fresh session and deny ends it. The
plugin copy is placed in the scratch runtime and removed again. Integrations remain optional
vetoes; no site-wide visitor consent is asserted by enabling collection.

The browser scripts need Google Chrome (`XFT_INT_CHROME`) and Node 22 (built-in WebSocket).

## Ownership, refusal and recovery

`runtime.sh` deletes only what it can prove it created.

- **Scratch path.** `XFT_INT_DIR` must be absolute, and its parent must exist. The last
  component must not be a symlink; the parent is resolved to its canonical path, so equivalent
  spellings of the same directory are one runtime. The script refuses:
  - system directories (`/`, `/tmp`, `/var`, `/home`, …) and anything directly under `/`;
  - the home directory or anything containing it;
  - anything equal to, inside or containing this plugin checkout, `XFT_INT_WP_SOURCE` or
    `XFT_INT_SERVER_ROOT`;
  - anything inside a Git working tree.
- **Claiming.** `up` accepts only a path that does not exist yet, or an empty directory you own.
  It never claims a directory with data and never suggests `down` for one. Its first write is
  the marker `.xft141-int-runtime`.
- **The marker.** It is plain data, validated line by line and never sourced. It holds the
  canonical path, a random 128-bit runtime ID, whether `up` created the directory, and
  `container=<role>:<full ID>` for each container. Containers are made with `docker create`,
  labelled `xft141.int.runtime=<runtime ID>`, and recorded before they are started. Names include
  the runtime ID only for readability; ownership never depends on them.
- **`down`.** It refuses, before any Docker call or file removal, when:
  - the marker is missing, malformed, oversized, a symlink or owned by another user;
  - the marker names another path.

  Otherwise it removes each recorded container by ID, and only if Docker confirms the label
  matches. It then removes the directory contents, then the marker, and finally the directory
  if `up` created it. A container recorded in the marker but labelled for another runtime is
  never removed. Unrecorded containers, including ones with the same name prefix, are never
  considered.
- **Failure and recovery.** If Docker is unavailable, a container cannot be inspected or
  removed, or a file cannot be deleted, `down` exits non-zero. The marker is kept, so running
  the same `down` again completes the cleanup; containers that are already gone count as
  removed. If `up` fails partway, it runs the same cleanup for the resources this execution
  recorded, and keeps the marker if that cleanup fails. `down` on a path with nothing there is
  a no-op. If a foreign directory later appears at that path, it has no valid marker and is
  refused.
- `popular`, `order`, `serve` and `wp` also require a valid marker.

`tests/test-facet-usage-harness-cleanup.php` (suite `usage`, part of `tests/run.php`) checks
these guards. It runs a copy of `runtime.sh` in a disposable sandbox with a fake Docker, so no
real container or user directory can be reached.

## Isolation

- A dedicated MariaDB and Elasticsearch, both on tmpfs or container storage, published on
  `127.0.0.1` only and removed by `down` (see above). No existing site, database or cluster is touched.
- WordPress core and WooCommerce are copied from `XFT_INT_WP_SOURCE` (core files only, never its
  configuration or data). The plugin is this checkout, linked into the runtime; the harness
  writes nothing under it.
- A fresh Ed25519 signing key is generated per runtime. The gateway trusts only its public half.
- `network-boundary.php` (must-use plugin in the runtime only) refuses every outbound request
  except the local gateway and the simulated control plane, and refuses all email.

## What is real and what is simulated

| Layer | In this harness |
| --- | --- |
| WordPress, options, transients, hooks registered by the plugin bootstrap | real |
| Action Scheduler tables, store, queue runner, recurring re-queue, retry delivery | real |
| Popular Facets store (three InnoDB tables), endpoint, lifecycle, state, report | real, unchanged, on MariaDB 11.4 |
| Plugin gateway client (product sync and search for the order scenario) | real, unchanged |
| `es-gateway` application, entitlement verification, product routes, Elasticsearch | real, unchanged; ES 8.19.17 with security disabled |
| DNS/TLS for `es-example.wpxfacets.com` | replaced: the request is forwarded to the loopback gateway |
| Managed product search (order scenario) | real: the catalogue is synced through the gateway and answered by Elasticsearch |
| WPXFacets control plane | simulated; entitlements are signed by the real `XFS_Gateway_Entitlement_Issuer` |

The HTTP status of an admin AJAX response is not observable under WP-CLI; the scenarios assert
its JSON body.

`search-fields` runs `search-fields.php` (XFT-169) on a fresh runtime: thirteen synthetic
`xft169-` products with code-like SKUs, a SKU-only Exact Search facet, a descriptive Text facet
and a facet without its own fields, all saved through the facet CRUD path, and a mixed Search Bar.
After a real gateway sync it checks Exact/Prefix/Text eligibility (case, hyphens, dots, typos,
shared numbers), AND across inputs, CRUD isolation, Search Bar results and suggestions (the
suggestion request carries each field's `match`, and a configuration change is a cache miss), and
then the same strict checks on the WordPress fallback. A second `search-fields` run on the same
runtime is refused by the gateway's sync session; start a new runtime instead.
`search-fields-browser.mjs` resets its own preconditions, so it can be repeated: the obsolete
`tab=fields` URL, the inline editor's focus and Escape handling inside the facet modal, one Save
per screen, reload persistence and no horizontal overflow in the modal.
