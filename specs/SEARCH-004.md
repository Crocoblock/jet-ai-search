---
id: SEARCH-004
type: search
relationships: ["SEARCH-001", "STORE-004", "SEARCH-002"]
implements_with: {}
acceptance_criteria: ["The populated integration fixture demonstrates native indexed candidate retrieval.", "Every returned post satisfies the filter and strict Euclidean threshold, including when one post occupies the first candidate window.", "Index/query failures are distinguishable from successful searches with zero hits."]
---

# SEARCH-004. MariaDB native vector index retrieval

## Candidate retrieval

The `mariadb_vector` adapter accepts the already-generated query vector and validates its coordinates against the active model dimension. Use the MariaDB connection and site generation in [STORE-004](STORE-004.md). Bind the query vector as validated JSON array text. Fetch fragment identity, source, post ID and numeric L2 distance with the native query shape `ORDER BY VEC_DISTANCE_EUCLIDEAN(embedding, VEC_FromText(%s)) ASC LIMIT K`. Supply K as a validated integer. Keep the inner ordering expression compatible with the vector index. On a populated fixture, EXPLAIN must show the native vector key selected for nearest-neighbor candidate retrieval. Use the same explicit distance metric as the index. [MariaDB vector index settings](https://mariadb.com/docs/server/reference/sql-structure/vectors/vector-system-variables)

Start with K = max(32, 4 × requested post limit). Filter retrieved rows by requested post types before ranking. Double K if filtering, repeated fragments or the strict threshold leave too few distinct posts. Stop at enough qualifying posts, exhaustion, or K = 4096 (cap the last round). Merge candidates across rounds by fragment ID. A selective type can produce fewer results at the cap. Never return an out-of-scope post to fill the limit. Index loss or a database failure follows the operational failure path in [SEARCH-001](SEARCH-001.md).

## Ranking and verification

Use the Euclidean distance of each retrieved fragment to the query in the stored precision. Keep the smallest qualifying distance per post, apply the strict maximum, order by distance then post ID and return the distinct-post limit. Candidate membership is approximate.

Exercise unfiltered, rare-type, duplicate-heavy, empty and exact-threshold fixtures. On the same corpus and queries, compare post-level recall at 10 against the [exact scan](SEARCH-002.md). Record recall separately for filtered searches, candidate counts and p50/p95 query latency at 1k, 10k and 100k fragments. Keep query embedding time outside retrieval measurements. The candidate defaults are starting parameters to validate on representative data.

## Acceptance criteria

- [ ] The populated integration fixture demonstrates native indexed candidate retrieval.
- [ ] Every returned post satisfies the filter and strict Euclidean threshold, including when one post occupies the first candidate window.
- [ ] Index/query failures are distinguishable from successful searches with zero hits.
