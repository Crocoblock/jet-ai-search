---
id: SEARCH-002
type: search
relationships: ["STORE-001", "STORE-002", "SEARCH-001", "API-002"]
implements_with: {"files": ["includes/handle-search.php"]}
acceptance_criteria: ["The stock MySQL strategy scores candidates exactly in PHP.", "Post-type filters use prepared values.", "The backend returns the shared result format."]
---

# SEARCH-002. Stock MySQL and PHP scan retrieval

## Status

- Last updated: 2026-12-02
- Related [STORE-002 · Stock MySQL storage](STORE-002.md), [SEARCH-001 · Shared semantic search contract](SEARCH-001.md), [API-002 · Configurable embedding dimension](API-002.md)

## Server-side contract

The `mysql_scan` strategy takes an already-generated query embedding. It reads row IDs, post IDs, and float32 embedding BLOBs from the site-prefixed table in [STORE-002](STORE-002.md). A requested post-type filter restricts the SQL query by `source` using prepared values.

The strategy decodes and scores every eligible fragment in PHP using exact Euclidean distance. It keeps distances strictly below the threshold, orders them by ascending distance, deduplicates by post ID, and applies the distinct-post limit. It returns the shared hits defined in [SEARCH-001](SEARCH-001.md).

The first read fetches up to 501 rows. If at most 500 are returned, that read supplies all candidates. For larger InnoDB scans the strategy restarts from the first row in a read-only, repeatable-read snapshot. It reads keyset pages of `Index::SEARCH_BATCH` (500): `WHERE ID > %d [AND source IN (...)] ORDER BY ID ASC LIMIT 500`, continuing after the last ID read until a short page. If the caller has a transaction open or the table uses another engine, one unpaged statement supplies all candidates.

Each BLOB is decoded with `Vector_Codec::decode_unchecked()` (`unpack('g*')`, keyed 1 … D, no per-coordinate PHP loop); the query is keyed the same way once per search and is not rounded. A database error on any page returns the `jet_ai_search_index_db_error` diagnostic. A stored BLOB that is not 4 × D bytes, or that holds a NaN or infinity anywhere (found by the codec's byte-level exponent scan, even past the distance cutoff), returns `jet_ai_search_malformed_vector` naming the post, with no partial result. During the scan the strategy keeps only each post's best qualifying distance and the row ID that produced it (the earliest row wins a tie), then sorts by distance and then row ID and applies the limit. This returns exactly the hits of the former single read and stable sort over the same stored values. Compared with the former JSON storage, stored values are float32-rounded, so distances can differ by float32 rounding error (about 1e-7 relative).

Distances are computed by `Vector_Index\Distance`, which sums squared differences in coordinate order and checks the partial sum every 64 coordinates against a bound slightly above threshold². A fragment stops being summed once that bound proves it cannot qualify; a qualifying fragment is always summed completely, so its distance is identical to `Index::distance()`, which stays available to other callers. A threshold of zero or less matches nothing.

## Performance considerations

Each lookup reads and scores all eligible vectors. Read volume and decoding work grow with the number of eligible fragments. A paged scan holds one page of rows plus one best distance per matching post, and only matching posts are sorted. The early cutoff skips most of the arithmetic for fragments far from the query, but every row is still read and unpacked: 4 × D bytes per row instead of roughly 10 to 20 JSON characters per number. This backend serves as the exact reference when evaluating approximate implementations.

## Current implementation and known gaps

The current code embeds the search term inside the same lookup, even when the candidate set is empty. It interpolates source values into the SQL `IN` list and uses strict equality against the configured limit without normalizing string limits. The current WordPress wrapper replaces any existing `post__in` restriction and installs a global one-shot `posts_search` filter that clears the entire search expression, including anonymous password restrictions. These behaviors are gaps against the shared contract.

## Acceptance criteria

- [ ] Search scores all eligible fragments exactly without generating another embedding.
- [ ] Post-type filters bind values through prepared SQL.
- [ ] Threshold, ordering, deduplication, and result limit match the shared contract.

## Test plan

Insert a small fixture with two post types and several fragments per post. Compare the returned IDs and distances with an independent Euclidean calculation, including cases exactly at the threshold and an empty candidate set.
