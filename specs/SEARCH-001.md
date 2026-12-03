---
id: SEARCH-001
type: search
relationships: ["ADMIN-001", "API-001", "STORE-001", "SEARCH-002", "SEARCH-003", "SEARCH-004", "SEARCH-005", "API-002"]
implements_with: {"files": ["includes/handle-search.php"]}
acceptance_criteria: ["A fragment exactly at the threshold is excluded.", "Several matching fragments yield one hit for the post.", "No semantic hits leave the original WordPress search in effect."]
---

# SEARCH-001. Shared semantic search contract

## Status

- Last updated: 2026-12-01
- Related [STORE-001 · Vector index contract and backend registry](STORE-001.md), [SEARCH-002 · Stock MySQL search](SEARCH-002.md), [API-001 · Embedding provider transport](API-001.md), [API-002 · Configurable embedding dimension](API-002.md)

## Summary

The search handler checks whether semantic search applies, embeds the query, and calls the active vector index strategy. WordPress loads and renders the ranked posts. [STORE-001](STORE-001.md) defines the four allowed backends, the registry, and how the site selects a strategy.

Search resolves the active adapter from the server-side registry. The admin snapshot and client-supplied adapter IDs have no role in query routing. During a switch, searches continue on the active index. Requests resolving the strategy after successful activation use the newly enabled adapter.

Adapter retrieval specifications cover [stock MySQL](SEARCH-002.md), [MySQL native vectors](SEARCH-003.md), [MariaDB vector](SEARCH-004.md) and [SQLite buckets](SEARCH-005.md).

## Shared search contract

- The input is a query embedding plus an optional post-type filter, a maximum Euclidean distance, and a limit on distinct posts. An empty filter or `any` means the backend receives no explicit post-type filter.
- The output is a ranked list of post IDs and Euclidean distances in ascending order. Each post appears once, ranked by its best matching fragment among the candidates retrieved. A fragment qualifies only when its distance is strictly below the threshold. Apply the result limit after deduplication.
- Backend implementations may use exact or approximate retrieval as defined in their own specifications. A backend may choose between equivalent ranking paths from server capabilities it detected and saved (for example SQL or PHP distance in [SEARCH-003](SEARCH-003.md)); every path must return the same contract. Any native score must be converted to the common distance before applying the threshold or returning the score. An empty result is a normal outcome. Operational failure is reported separately to the caller.

## WordPress integration

- The search handler runs from `pre_get_posts` for search queries. All mode admits searches, None mode requires the `is_ai` query flag set by the JetSearch integration, and By request mode requires an `is_ai` request parameter. These entry points choose when to use semantic search independently of backend selection.
- When there are usable semantic hits, pass ranked post IDs to the original query and order by that ID list. Apply the change to that query only, preserving its existing restrictions and WordPress post visibility, including password handling. WordPress controls pagination and rendering.
- A missing credential, an empty query, an embedding failure, an unavailable index, or an empty result leaves the original keyword search in effect. Backend diagnostics are available to operators.

### Runtime hooks

- `jet-ai-search/search-candidate-limit` receives the positive configured limit and the eligible `WP_Query`. An integration may return a larger integer limit for the adapter lookup. A configured limit of zero goes directly to the adapter with its existing unlimited-result semantics and retrieval bounds.
- `jet-ai-search/search-result-ids` receives ranked candidate IDs after application of `post__in` and `post__not_in`, the `WP_Query`, and the configured limit. A zero-only inclusion list leaves no semantic candidates. Return an ordered subset of integer candidate IDs. Core drops invented IDs and duplicates, then applies the configured maximum. An empty selection keeps the keyword query. A `WP_Error` keeps the keyword query and fires `jet-ai-search/search-failed`.
- Direct calls to `Handle_Search::get_results()` use the configured limit and have no `WP_Query` context.

### WooCommerce stock policy

The active module applies stock policy only to semantic searches explicitly requesting `product` as a scalar or as the only array entry. Default uses the ordinary adapter window and makes no stock lookup. Hide and Show at end make one adapter call with the ordinary threshold and a finite window of up to twice the configured limit. Core applies the query’s inclusion and exclusion restrictions within that window before selection. On storefront product searches, the module preserves the caller’s inclusion list alongside the WooCommerce catalog inclusion list. The module reads current parent product stock from WooCommerce in batches, skips candidates with missing stock status, and groups backorders with available products. [WooCommerce search contract](WC-001.md#product-search)

Hide keeps only available candidates. Show at end puts available candidates first and fills any remaining slots with out-of-stock candidates. Each group keeps adapter order. Native visibility and pagination apply to the selected IDs. A short nonempty semantic selection receives no keyword results. When no semantic IDs remain, WordPress runs its original keyword query with its original ordering and visibility rules, including its ordinary handling of unavailable products.

## Query embedding cache

- `Handle_Search::get_results()` gets the query vector from `Data::get_query_embedding()`, which looks in a per-request memo, then in a transient, and only then calls `Data::get_embeddings()` for that one query. Indexing never uses this cache.
- The transient name is `jet_ai_search_qe_` plus the MD5 of the model (`Data::EMBEDDING_MODEL`), the requested D and the normalized query: trimmed, whitespace runs collapsed to one space, lowercased with `mb_strtolower`. A change of model or D never reuses a vector. The provider still receives the query as typed; the first spelling seen fills the entry for its normalized form.
- Only a list of exactly D finite numbers is stored, and a cached value is used only if it is still exactly that; anything else is ignored and the provider is asked again, which replaces it. A `WP_Error` is never stored or memoized.
- The lifetime defaults to one day (`Data::QUERY_EMBEDDING_CACHE_TTL`) and is filtered by `jet-ai-search/query-embedding-cache-ttl` (`$ttl`, `$dimension`); zero or less keeps only the per-request memo. With a persistent object cache the transient costs no database query. Without one, a repeated query costs one option read instead of an embeddings request, and a new query adds that read plus the transient writes These cache queries are outside API-002 AC-32's search budget, which excludes them ([API-002](API-002.md#snapshot-and-cost)).

## Acceptance criteria

- [ ] A fragment exactly at the configured distance threshold is excluded.
- [ ] Two matching fragments for one post yield one hit ranked by its closest matching fragment.
- [ ] A pending or failed activation keeps searches on the previous adapter. After successful activation, new searches use the selected adapter.
- [ ] A backend receives the expected post-type filter and numeric limit.
- [ ] No semantic hits or a backend failure leave the original query in effect.
- [ ] A repeated query with the same model and D is embedded once; another D or an invalid cached value sends a new request, and failures are not cached.
- [ ] Applying semantic ranking preserves the original query's restrictions and affects that query only.

## Test plan

Use the same controlled vectors with each backend. Check filter scope, threshold boundaries, unique posts, ordering, and the limit. Exercise each working mode, keyword fallback, and an original query with existing visibility and inclusion constraints.
