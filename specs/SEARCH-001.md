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

## Acceptance criteria

- [ ] A fragment exactly at the configured distance threshold is excluded.
- [ ] Two matching fragments for one post yield one hit ranked by its closest matching fragment.
- [ ] A pending or failed activation keeps searches on the previous adapter. After successful activation, new searches use the selected adapter.
- [ ] A backend receives the expected post-type filter and numeric limit.
- [ ] No semantic hits or a backend failure leave the original query in effect.
- [ ] Applying semantic ranking preserves the original query's restrictions and affects that query only.

## Test plan

Use the same controlled vectors with each backend. Check filter scope, threshold boundaries, unique posts, ordering, and the limit. Exercise each working mode, keyword fallback, and an original query with existing visibility and inclusion constraints.
