# Query Debugger — WordPress, gateway and browser integration

XFT-81 end-to-end checks of the storefront Query Debugger: capture, Run, Check product, access,
failure paths and side effects. They reuse the disposable runtime of
[`../facet-usage/`](../facet-usage/README.md) unchanged — its ownership marker, refusal rules,
network boundary and `down` cleanup — and add only a scenario file and a browser driver.

```sh
export XFT_INT_DIR=/tmp/xft81-int-$(date +%s)          # a NEW scratch path you own
export XFT_INT_WP_SOURCE=/path/to/a/wordpress/site       # core, WooCommerce and the GeneratePress theme are copied
export XFT_INT_SERVER_ROOT=/path/to/xfacets-server       # its services/es-gateway (with vendor/) is mounted read-only
tests/integration/facet-usage/runtime.sh up
tests/integration/facet-usage/runtime.sh wp eval-file tests/integration/query-debugger/scenario.php
tests/integration/facet-usage/runtime.sh serve &
node tests/integration/query-debugger/browser.mjs [screenshot-dir]
tests/integration/facet-usage/runtime.sh down             # stop serve first
```

`scenario.php` builds a synthetic `xft81-` catalogue (14 blue Zeta shirts, a red and a blue Acme
shirt, a draft, a product hidden after the sync, a variable shirt with a published and an
unpublished variation), the site's Filters with Colour and Brand facets, a listing page and the
Shop page, a shop manager and a subscriber. It connects managed Main through the simulated control
plane, runs the real full sync, and checks through real `rest_do_request()` calls:

- an enabled refinement captures the exact body the gateway received, the slot, the catalogue
  language, the request ID and the rendered products;
- anonymous, shop-manager and subscriber refinements carry no debugger data and the action route
  refuses them;
- Run transmits the edited body exactly once, without the runtime's `xfacets_search_query_dsl`
  fixture, and returns the gateway's hits and custom aggregation;
- Check product reports two simultaneous failures, an exclude clause, index absence, a later page,
  a returned but unrendered product, a variation inside its parent, an unpublished variation, a
  missing SKU and the executed-experiment context;
- a customized body is captured after the hook and the hook clause is attributed as custom;
- a gateway transport failure is labeled as a WordPress fallback and makes probes unknown, a
  WordPress-configured listing shows a generated-only body, and expired negotiated evidence is
  reported without contacting status or the control plane;
- the per-user action limit, a forged experiment receipt, an invalid nonce and another
  administrator's receipt are refused;
- Run and Check change no option, Filters configuration, post or plugin table and use only
  `POST /api/v1/search`.

The scenario writes one runtime-only must-use plugin, `xft81-dsl-hook.php`, inside the runtime's
own `wp-content/mu-plugins`; `down` removes it with the runtime. Set `XFT81_EVIDENCE_DIR` to an
existing directory to keep the synthetic captures and diagnoses as JSON.

`browser.mjs` drives headless Chrome. Every check uses the real storefront, gateway and
Elasticsearch of the runtime:

- access: an anonymous visitor gets nothing with the flag; with the debugger off nothing is mounted
  and the page keeps its own inline styles; the toolbar link enables and opens the panel on a private
  (no-store) page and the opening fragment is removed from the URL;
- the docked panel at 1440×900: capture strip (capture, path, assignment label and language,
  request ID, timing, products), Final/Generated viewer, Copy of the exact sent text and of the full
  request ID (clipboard), roving tabs (arrows, Home, End), keyboard and pointer resize, expand,
  minimise and restore, with the page's bottom padding always equal to the panel height;
- Playground: Edit in Playground, Ctrl+Enter, one send for two shortcuts and a click while busy,
  focus kept on Run, the hits table from `_source`, Reset, and an `aria-disabled` Reset that does
  nothing on click;
- with the runtime-only final filter switched on (`xft81_dsl_hook=custom`, restored afterwards):
  Copy of the exact generated body, Edit in Playground loading the generated body (without the
  filter's price range), and loading the final body over an edited draft only after the explicit
  *Replace draft* answer (*Keep draft* keeps it; Run sends nothing while the question is open);
- Check product: the experiment context, then the capture (verdict first, failing conditions before
  collapsed passing ones), an ambiguous SKU with Check #ID candidates (two SKUs are duplicated in the
  runtime database for this step and restored), a variation, a WordPress rendering exclusion, and a
  partial result when probes cannot reach the gateway, never green and with the probe error shown;
- 1266×714: the plugin's filters pressed with real pointer clicks above the dock
  (`elementFromPoint` must hit the filter), the Playground draft kept with its first origin across
  two refinements, Run on the newest capture with the grid unchanged, Load current capture, the last
  products scrolling clear of the dock, and a sticky filter column (a theme style injected by the
  test) limited above the dock and restored exactly on close;
- two refinements answered out of order (held with the DevTools `Fetch` domain), a WordPress
  fallback refinement and a later check labelled as fresh managed probes, the Shop archive capture;
- 1024 and 768 px docked without horizontal overflow, with the plugin's filter drawer at 768 px;
  390 px full-screen dialog (focus trap, Escape, focus return, page scroll locked), Shift+Tab and Tab
  wrapping at the selected tab for each of the three tabs, focus on the page behind brought back,
  and a breakpoint change while open that moves storefront focus into the dialog, after which the
  page has no inline style left.

`layout-browser.mjs` needs no runtime: it loads the actual `query-debugger-layout.mjs` into a blank
headless Chrome page whose body and sticky filter column carry inline overflow longhands,
shorthands and `!important` priorities, runs docked/modal/closed sequences and checks that every
longhand comes back with its priority, an absent `style` attribute stays absent and a change made
by other code in the meantime is kept. `XFT81_LAYOUT_MODULE` points it at another copy of the
module.

Before each step that runs actions the driver resets the per-minute action budget and negotiates
the gateway entitlement and capability afresh (runtime-only shortcuts): the debugger itself never
renegotiates, and both last five minutes.

`browser.mjs --german` runs the German checks on a runtime whose site language is `de_DE`: German
labels, a `de` capture and a German Check product conclusion. Before the scenario, copy the public
WordPress `de_DE` core translation (`de_DE.mo`, `de_DE.l10n.php`) into the runtime's
`wp-content/languages`, run `runtime.sh wp option update WPLANG de_DE`, and copy the provisioning
role's `analysis/de_DR.xml` and `analysis/de_words.txt` into `/usr/share/elasticsearch/config/analysis`
of this runtime's own Elasticsearch container (the German analyzer needs them; the throwaway image
does not ship them).

## Limits

- One full sync per runtime: a second `xfacets index rebuild` on the same runtime is refused by the
  gateway's earlier sync session (the harness limit documented in `../facet-usage/README.md`), so
  the English and German runs use separate runtimes.
- DNS/TLS and the control plane are simulated by `network-boundary.php`; the transport failure is
  the boundary's `gateway_fault`.
- The per-minute action budget is reset between scenario and browser steps with a runtime-only
  shortcut. An interrupted browser run can leave the simulated gateway link cut; the next run
  restores it first.
