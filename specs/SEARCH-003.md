---
id: SEARCH-003
type: search
relationships: ["SEARCH-001", "STORE-003", "SEARCH-002"]
implements_with: {}
acceptance_criteria: ["The saved capability selects SQL ranking with DISTANCE() or exact PHP ranking.", "Both paths return the same hits as the exact scan, with the strict threshold, post-type filter, deduplication and limit.", "Query and storage failures are distinguishable from zero hits, and a failing DISTANCE() query clears the saved capability."]
---

# SEARCH-003. MySQL native vector retrieval

## Status

- Last updated: 2026-11-30
- Related [STORE-003 · MySQL native vector storage](STORE-003.md), [SEARCH-001 · Shared semantic search contract](SEARCH-001.md), [SEARCH-002 · Stock MySQL and PHP scan retrieval](SEARCH-002.md)

## Summary

The `mysql_vector` strategy ranks the live generation from [STORE-003](STORE-003.md) by exact Euclidean distance. MySQL has no vector index, so both paths read every eligible fragment. The saved distance capability decides where the distance is computed: in SQL with `DISTANCE()` on MySQL HeatWave or MySQL AI, otherwise in PHP over the native `VECTOR` bytes. Both paths return the shared hits from [SEARCH-001](SEARCH-001.md).

## Server-side contract

- The input query embedding must have exactly D finite numbers within single-precision range. Otherwise `search()` returns a `WP_Error` without a query. The query vector is rounded to float32, so distances are computed in the stored precision.
- An empty post-type filter or `any` applies no filter. Otherwise `source IN (…)` is bound with prepared values.
- **SQL path** (saved capability `distance: true`): one prepared query computes `MIN(DISTANCE(embedding, STRING_TO_VECTOR(%s), 'EUCLIDEAN'))` per post ID, keeps posts whose distance is strictly below the threshold, orders by distance then post ID, and applies the limit. The query vector is bound as JSON array text.
- **PHP path** (`distance: false` or no saved record): read `post_id` and `HEX(embedding)` in primary-key order, in batches of at most 500 rows with a keyset cursor. Decode each embedding as little-endian float32, compute exact Euclidean distance, and keep each post's smallest distance. Then keep distances strictly below the threshold, order by distance then post ID, and apply the limit. Memory holds one distance per post, never the whole generation.
- A row whose embedding does not decode to D numbers makes the search return a `WP_Error`. It is never skipped silently.
- An empty generation or no qualifying post returns `[]`.
- A failed query returns a `WP_Error` that follows [SEARCH-001](SEARCH-001.md), so the keyword search stays in effect. When a SQL-path query fails, the strategy also deletes the saved capability, so the next resolution detects it again.

## Performance considerations

Both paths are linear in the number of eligible fragments. The SQL path moves only one row per post to PHP. The PHP path transfers 6,144 bytes per fragment at D = 1536 and computes 1,536 differences per fragment. Record p50 and p95 latency for both paths at 1k, 10k and 100k fragments, with query embedding time excluded. Above about 10k fragments, sites without `DISTANCE()` should expect search latency similar to `mysql_scan`, without its JSON decoding cost.

## Acceptance criteria

- [ ] With a saved capability of `distance: false` (or none), no query contains `DISTANCE(`, and the hits for an unfiltered, a filtered and a duplicate-heavy fixture equal the exact scan in [SEARCH-002](SEARCH-002.md) on the same vectors, within float32 precision.
- [ ] With `distance: true`, the search issues one query that uses `DISTANCE(…, 'EUCLIDEAN')` with the query vector, filter, threshold and limit bound as values, and returns its rows as hits.
- [ ] A fragment exactly at the threshold is excluded on both paths. Two fragments of one post yield one hit at the smaller distance. Ties order by post ID. The limit applies after deduplication.
- [ ] A query vector of the wrong length or with a non-finite value returns a `WP_Error` and sends no query.
- [ ] An empty generation returns `[]`. A failing read returns a `WP_Error`. A failing `DISTANCE()` query returns a `WP_Error` and deletes the saved capability.

## Test plan

Unit tests script the capability and server answers for the SQL path, because MySQL Community has no `DISTANCE()`. Integration tests run the PHP path on a disposable MySQL Community 9.x server and compare its hits with an independent PHP calculation and with `mysql_scan` on the same fixture. Run the SQL path on MySQL HeatWave or MySQL AI before relying on it; until then it is verified only against scripted answers.
