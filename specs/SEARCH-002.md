---
id: SEARCH-002
type: search
relationships: ["STORE-001", "STORE-002", "SEARCH-001", "API-002"]
implements_with: {"files": ["includes/handle-search.php"]}
acceptance_criteria: ["The stock MySQL strategy scores candidates exactly in PHP.", "Post-type filters use prepared values.", "The backend returns the shared result format."]
---

# SEARCH-002. Stock MySQL and PHP scan retrieval

## Status

- Last updated: 2026-12-01
- Related [STORE-002 · Stock MySQL storage](STORE-002.md), [SEARCH-001 · Shared semantic search contract](SEARCH-001.md), [API-002 · Configurable embedding dimension](API-002.md)

## Server-side contract

The `mysql_scan` strategy takes an already-generated query embedding. It reads row IDs, post IDs, and JSON embeddings from the site-prefixed table in [STORE-002](STORE-002.md). A requested post-type filter restricts the SQL query by `source` using prepared values.

The strategy decodes and scores every eligible fragment in PHP using exact Euclidean distance. It keeps distances strictly below the threshold, orders them by ascending distance, deduplicates by post ID, and applies the distinct-post limit. It returns the shared hits defined in [SEARCH-001](SEARCH-001.md).

## Performance considerations

Each lookup reads and scores all eligible vectors and sorts matching fragments. Read volume and scoring work grow with the number of eligible fragments. This backend serves as the exact reference when evaluating approximate implementations.

## Current implementation and known gaps

The current code embeds the search term inside the same lookup, even when the candidate set is empty. It interpolates source values into the SQL `IN` list and uses strict equality against the configured limit without normalizing string limits. The current WordPress wrapper replaces any existing `post__in` restriction and installs a global one-shot `posts_search` filter that clears the entire search expression, including anonymous password restrictions. These behaviors are gaps against the shared contract.

## Acceptance criteria

- [ ] Search scores all eligible fragments exactly without generating another embedding.
- [ ] Post-type filters bind values through prepared SQL.
- [ ] Threshold, ordering, deduplication, and result limit match the shared contract.

## Test plan

Insert a small fixture with two post types and several fragments per post. Compare the returned IDs and distances with an independent Euclidean calculation, including cases exactly at the threshold and an empty candidate set.
