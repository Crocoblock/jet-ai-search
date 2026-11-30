---
id: SEARCH-005
type: search
relationships: ["SEARCH-001", "STORE-005", "SEARCH-002"]
implements_with: {}
acceptance_criteria: ["Indexing and querying a persisted fixture produce the same bucket codes after reopening the file.", "Query plans use bucket indexes and BLOB reads are limited to the candidate budget.", "Only eligible, distinct posts strictly inside the Euclidean threshold are returned."]
---

# SEARCH-005. SQLite bucket retrieval and PHP ranking

## Building and probing buckets

Use random-hyperplane locality-sensitive hashing for candidate selection. For each generation create four independent sets of 12 isotropic random unit planes of dimension D (normalize independently sampled standard-normal coordinates). Persist the float32 planes, their order and the format version. Hash each stored float32 vector and query with the same persisted planes. For each plane set bit i when the dot product with plane i is nonnegative, using plane zero as the least significant bit. Insert one membership per set and fragment. Hashes group by direction. Final scoring uses original magnitudes.

Compute query signatures once. Probe matching codes across all four sets first, then codes differing by one bit, then two, ordered by Hamming distance, set number and numeric code. Use indexed equality lookups within one consistent read transaction. Bind optional source values in the lookup. Read candidate IDs in fragment-ID order, deduplicate across sets, then fetch BLOBs by primary key in bounded batches. Bound each membership query by the remaining candidate budget and page past duplicate IDs as needed. Stop after a completed radius yields the requested number of qualifying posts, at exhaustion of radius two, or after scoring 4096 distinct eligible fragments. Broad buckets and selective filters can reduce recall. The query path never sweeps the fragments table. [SQLite query planning](https://www.sqlite.org/queryplanner.html)

## Scoring and verification

Decode each candidate once. Compute Euclidean distance in PHP using float accumulation over all D coordinates. Apply the strict threshold, retain the minimum distance per post, order by distance then post ID and limit distinct posts as in [SEARCH-001](SEARCH-001.md). Invalid BLOB length, nonfinite values, query failure or inconsistent projection metadata are operational errors. A valid empty bucket set yields zero hits.

Use fixed planes and known signatures to exercise exact buckets, one- and two-bit neighbors, duplicate memberships, type filters, ties and the strict threshold. Test restart, an oversized bucket and an empty file with a valid schema. Compare recall at 10 to [stock exact retrieval](SEARCH-002.md) on identical embeddings at 1k, 10k and 100k fragments. Include varying vector norms and type frequencies. Record per-query candidate count, filtered and unfiltered recall, p50/p95 retrieval latency and peak PHP memory. The bucket parameters and candidate budget are v1 defaults to validate against this corpus.

## Acceptance criteria

- [ ] Indexing and querying a persisted fixture produce the same bucket codes after reopening the file.
- [ ] Query plans use bucket indexes and BLOB reads are limited to the candidate budget.
- [ ] Only eligible, distinct posts strictly inside the Euclidean threshold are returned.
