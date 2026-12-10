# Contextual child terms — WordPress integration scenario

XFT-213 checks of a hidden pin with Include descendants and a visible facet linked to it. They reuse
the disposable runtime of [`../facet-usage/`](../facet-usage/README.md) unchanged (ownership marker,
refusal rules, network boundary, `down` cleanup) and add only `scenario.php`, `managed.php` and `perf.php`.

```sh
export XFT_INT_DIR=/tmp/xft213-int-$(date +%s)          # a NEW scratch path you own
export XFT_INT_WP_SOURCE=/path/to/a/wordpress/site       # core and WooCommerce are copied
export XFT_INT_SERVER_ROOT=/path/to/xfacets-server       # its services/es-gateway is mounted read-only
tests/integration/facet-usage/runtime.sh up
tests/integration/facet-usage/runtime.sh wp eval-file tests/integration/contextual-facets/scenario.php wp
tests/integration/facet-usage/runtime.sh down
```

The scenario builds the tree `P → {A → {A1 → A1a}, B, C (empty)}, Q` on `product_cat`,
`product_brand` and `xft213_collection` (a hierarchical custom taxonomy registered by a runtime-only
must-use plugin, `xft213-collection.php`), seven visible products, one hidden product and a colour
attribute. One form holds a pin/linked pair per taxonomy and the colour facet.

Each matrix row is checked on a real page render and a real REST refinement: product set, total,
the contextual and colour rows, and that every selection is echoed back unchanged. Rows: legacy
configuration, descendant pin, child selection, OR, AND with an attribute, branch exclusion (URL),
grandchild/out-of-branch/unknown values, pin with two/no/unknown values, broken links (deleted,
self, other taxonomy, chain, flat attribute, visible source), `xfacets_facet_values` hide/relabel,
and a hierarchy move without reindex. A final check runs `force_wp` on a managed-configured site.

Mode `wp` runs on the WordPress engine. Mode `managed` (`managed.php`) runs the same rows with the
same expectations on the runtime's real es-gateway and Elasticsearch after one full sync, and asserts
that `xfacets_after_product_search` reports every listing as served by `managed`. It adds:

- reserved child slugs (`script`, `index`, `aggs`, `terms`, `size`, `filters`, `xfs-x`, `_id`) under
  a separate root, on both engines;
- an over-budget pin (700 children): served by WordPress with `query_budget`, nothing transmitted,
  no circuit failure, one local `XFacets_Query_Budget_Log` record, and the same body POSTed straight
  to the gateway answered 400;
- preflight tightness at each bound (nodes 2000/2001, aggregations 100/101, depth 32/33, envelope
  bytes 262144/262145): at the limit the gateway answers 200, one over the preflight refuses and
  the gateway itself answers 400;
- the catalogue-language partition (the runtime has one language; a second cannot be checked).

```sh
tests/integration/facet-usage/runtime.sh wp eval-file tests/integration/contextual-facets/scenario.php managed
```

Set `XFT213_EVIDENCE_DIR` to an existing directory to keep the per-row results as JSON
(`harness-<mode>.json`, plus `harness-managed-budget.json`). The run raises the refinement route's
per-visitor budget for itself and restores the site's Filters and filter mode on exit; the fixtures
stay in the runtime until `down`. The managed mode syncs once per runtime.

## Performance gate

`perf.php` needs a fresh runtime (it refuses to run next to the scenario's fixture): 1500 branch
terms under one pin, 5000 products, a search query active. It measures REST refinements over budget
(WordPress with `query_budget`) against the same queries in WordPress mode, a plain WordPress search,
and a just-under-budget pin on both engines, and fails when the over-budget p95 reaches 1.0 s or the
engines disagree.

```sh
tests/integration/facet-usage/runtime.sh up
tests/integration/facet-usage/runtime.sh wp eval-file tests/integration/contextual-facets/perf.php
```
