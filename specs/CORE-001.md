---
id: CORE-001
type: general
relationships: ["ADMIN-001", "INDEX-001", "SEARCH-001", "STORE-001"]
implements_with: {"files": ["jet-ai-search.php", "includes/plugin.php", "includes/autoloader.php", "includes/dispatcher.php"]}
acceptance_criteria: ["Repeated Plugin::instance() calls return the same object.", "An unrecognized AJAX route calls no service method."]
---

# CORE-001. Plugin bootstrap and request dispatch

## Status

- Last updated: 2026-11-30
- Related: [ADMIN-001 · Settings and index administration](ADMIN-001.md), [INDEX-001 · Bulk indexing, statistics and post lifecycle](INDEX-001.md), [SEARCH-001 · Shared semantic search contract](SEARCH-001.md), [STORE-001 · Vector index contract and backend registry](STORE-001.md)

## Summary

WordPress loads the services that manage the index and apply it to searches. The dispatcher connects authenticated admin AJAX requests to service methods.

## Goals

Initialize services once per normal plugin load and route supported operations.

## Non-goals

Remote ingestion and fine-tuning have no registered workflow.

## Server-side contract

On plugins_loaded, jet_ai_search() defines version (0.1.0), file, base, path and URL constants and loads Plugin. Its singleton registers the namespace autoloader, constructs the admin, settings, indexing, dispatch, and search services, registers the settings page, and defers Auto_Fetch construction to init. The plugin owns the backend registry. Services use the same active vector index strategy resolved from the saved setting as described in [STORE-001](STORE-001.md).

The singleton instantiates the WooCommerce module. The module owns its activation gate and hooks under `includes/modules/woocommerce/`. It registers integrations only after WooCommerce has fired `woocommerce_loaded`.

wp_ajax_jet_ai_search_dispatch accepts object.method from request parameters, falling back to a decoded JSON body. The router requires two dot-separated components, a method containing dispatch_, an existing service and a callable method. Invalid routes return without a plugin response.

## Extensibility

Classes under JET_AI_Search map to lowercase files in includes, with underscores converted to hyphens and namespace separators to directories.

## Performance considerations

Hook registration happens on each request. Indexing on save is enabled selectively at init.

## Security considerations

The router delegates authorization to each handler. The three admin mutations require manage_options and the jet-ai-search nonce from GET.

## Observability / debugging

Inspect registered hooks and the WordPress AJAX success/data envelope.

## Acceptance criteria

- [ ] Repeated Plugin::instance() calls return the same object.
- [ ] An unrecognized AJAX route calls no service method.

## Test plan

Inspect hooks after plugins_loaded and init. Submit valid JSON via authenticated admin AJAX and compare with a malformed route.

## Open questions / Known issues

The constructor also dispatches a nonempty GET dispatch before the singleton assignment finishes. A syntactically valid service route re-enters Plugin::instance() during construction. Legacy helpers reference absent Embeddings or Remote_Data classes and instantiate Open_AI without its required key.
