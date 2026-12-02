---
id: SEARCH-005
type: search
relationships: ["SEARCH-001", "SEARCH-002", "SEARCH-003", "SEARCH-004", "STORE-001", "STORE-005", "ADMIN-001", "API-002"]
implements_with: {}
acceptance_criteria: ["AC-01 Codes survive reopening the file", "AC-02 Bucket probe order", "AC-03 Completed-radius stop rule", "AC-04 Ranked distinct hits", "AC-05 Post-type eligibility", "AC-06 Strict cutoff", "AC-07 Query precision", "AC-08 Omitted and unlimited options", "AC-09 Candidate budget in an oversized bucket", "AC-10 Paging past duplicate memberships", "AC-11 Each candidate is read once in bounded batches", "AC-12 Indexed query plans", "AC-13 Selective filter", "AC-14 Empty results", "AC-15 Invalid embedding", "AC-16 Generation damaged after resolution", "AC-17 Corrupt candidate rows", "AC-18 Failed statements and lock timeout", "AC-19 Read-only search releases its lock", "AC-20 Consistent read across radii", "AC-21 Safe SQL values", "AC-22 Site and generation isolation", "AC-23 Explicit staging strategy", "AC-24 WordPress database untouched", "AC-25 WordPress ranking and fallback", "AC-26 Recall, latency and memory measurements"]
---

# SEARCH-005. SQLite bucket retrieval and PHP ranking

## Status

- Last updated: 2026-12-01
- Prerequisite: the `sqlite_buckets` backend from [STORE-005](STORE-005.md) must be implemented first, including the registered descriptor, per-site generations with persisted planes, bucket memberships written with every fragment, strategy resolution and the shared write operations. This spec adds retrieval only. Its fixtures are seeded through STORE-005's target lifecycle and `replace_post_fragments()`.
- Related:
  - [STORE-005 · SQLite storage for PHP vector buckets](STORE-005.md): generation files, file schema, planes, bucket memberships, the bucket-code bit rule, usable-generation checks, connections, locking and the error contract.
  - [SEARCH-001 · Shared semantic search contract](SEARCH-001.md): search input and output, entry points and keyword fallback.
  - [SEARCH-002 · Stock MySQL and PHP scan retrieval](SEARCH-002.md): the exact reference scan used to measure recall.
  - [SEARCH-003 · MySQL native vector retrieval](SEARCH-003.md) and [SEARCH-004 · MariaDB native vector index retrieval](SEARCH-004.md): the same option handling, query precision and failure reporting on the other backends.
  - [STORE-001 · Vector index contract and backend registry](STORE-001.md): strategy resolution, the shared index interface and the target lifecycle.
  - [ADMIN-001 · Settings and index administration](ADMIN-001.md): the saved strictness and results limit.
  - [API-002 · Configurable embedding dimension](API-002.md): D is the generation's dimension from the embedding dimension setting; this spec's fixtures stay at 1536.

---

## Summary

The `sqlite_buckets` strategy answers `search()` from the site's live SQLite generation. It hashes the query embedding with the generation's persisted random hyperplanes, looks up fragments in the same and nearby buckets through indexed equality lookups, reads the candidates' embeddings by primary key, and scores them by exact Euclidean distance in PHP. It then applies the strict threshold, keeps each post's closest fragment and returns the shared ranked hits from [SEARCH-001](SEARCH-001.md).

Candidate selection is approximate: a post that an exact scan would return can be missing, because its fragments lie in buckets more than two bits from the query's, because the candidate budget was reached first, or because probing stopped once enough posts qualified. Every returned post is still within the post-type filter and strictly within the distance threshold. Recall against the exact scan is measured, not enforced.

---

## Goals

- Select candidates only through indexed bucket lookups, probing the query's buckets and their one- and two-bit neighbors in a fixed order, and never sweep the fragments or memberships table.
- Bound each search: at most 4096 distinct candidate fragments scored, fragment reads in batches of at most 500, and probing that stops at the first completed radius with enough qualifying posts.
- Return only eligible posts strictly within the threshold, each once, ranked by its closest scored fragment, with the same option handling and query precision as the other backends.
- Report an unusable or damaged generation, corrupt candidate rows, invalid input and SQLite failures as operational errors that callers can tell apart from a successful search with zero hits.
- Measure recall against the exact scan, candidate counts, latency and memory, to validate the bucket parameters and candidate budget.

## Non-goals

- Storage, provisioning, plane generation, membership writes, export, the probe and backend switching ([STORE-005](STORE-005.md), [STORE-001](STORE-001.md)).
- Exact retrieval, a guaranteed recall level, probing beyond Hamming radius two, or falling back to a full scan when buckets yield too few candidates.
- Recomputing or verifying stored bucket codes at search time. STORE-005 guarantees that memberships follow the persisted planes.
- A pass/fail recall threshold, and tuning the plane counts, planes per set, probe radius, candidate budget or batch size. They are v1 constants; the measurements inform later changes.
- Cosine or dot-product distance.
- Changes to query embedding generation, search modes, the settings UI, or WordPress rendering and pagination.

---

## User-facing behavior

A visitor whose search is eligible for semantic ranking sees matching WordPress posts in ranked order, subject to the original query's restrictions. Normal keyword results remain in effect when semantic retrieval returns no usable IDs or fails. Because retrieval is approximate, a relevant post can occasionally be missing from semantic results; broad buckets and selective post-type filters make that more likely.

---

## Data model

- Search reads the site's live `sqlite_buckets` generation as defined by STORE-005: its metadata, its 48 planes (4 sets × 12 planes, each a little-endian float32 BLOB of 4 × D bytes), its bucket memberships (plane set, bucket code 0–4095, post type, fragment row key) and its fragments (row key, post ID, post type and a float32 embedding BLOB of 4 × D bytes at original magnitude). The only v1 model is `text-embedding-3-small`, so D = 1536 (`Data::EMBEDDING_MODEL`, `Data::EMBEDDING_DIMENSION` in `includes/data.php`). [File schema](STORE-005.md#file-schema)
- Search writes nothing. Query signatures, probe order, candidates, distances and hits are derived for each search and never persisted.
- Search uses fragments as written, including embeddings copied from another backend by the switching protocol in [STORE-001](STORE-001.md#switching-adapters). They are searched at their stored float32 precision.
- A saved results limit of zero means unlimited distinct posts, as on the other backends, and remains zero in the settings. This backend bounds it by the candidate budget. [Settings](../includes/settings.php)

---

## Server-side contract

### Entry points

- `Handle_Search::handle_search()` on `pre_get_posts` and `Handle_Search::get_results()` resolve the active strategy through the registry and call `search()` with the query embedding, the post-type restriction, saved `strictness` as a float threshold and saved `limit` as an integer. This behavior is unchanged and applies when `sqlite_buckets` is the active backend. [Search handler](../includes/handle-search.php) · [Registry](../includes/vector-index/registry.php)
- The retrieval entry point is `Index_Interface::search(embedding, options)` on the strategy that `sqlite_buckets` creates for the live generation. [Shared interface](../includes/vector-index/index-interface.php)
- A strategy explicitly obtained through the backend's target lifecycle (`get_target_index()`) searches its own staging generation under the same rules. WordPress requests resolve only the active strategy. [Target lifecycle](STORE-001.md#target-lifecycle)
- When strategy resolution finds the live generation unusable, `search()` returns STORE-005's unusable-generation `WP_Error` and runs no retrieval. [Strategy resolution](STORE-005.md#strategy-resolution)

### Input validation and options

- The embedding is already generated. On a usable strategy, validate it before any SQLite statement in `search()`. It must have exactly D coordinates, each an integer or float that is finite and within the finite float32 range. Anything else returns a `WP_Error`.
- Round every query coordinate to float32 (a PHP `pack('g')`/`unpack('g')` round trip) before hashing and scoring. A coordinate that rounds to zero, including a negative one, becomes zero.
- Supported options match [SEARCH-003](SEARCH-003.md#search-entry-points): `post_types` (a list of strings or `any`), `threshold` (a finite numeric distance) and `limit` (a nonnegative integer). An omitted threshold uses 0.7 and an omitted limit uses 10, the settings defaults.
- An omitted or empty post-type list, or the standalone `any` selector, applies no type filter. If `any` appears alongside named types, the named types determine the filter. With named types, only fragments whose stored post type exactly equals a requested type are eligible.

### Query signatures

- Read the metadata and the 48 planes inside the search's read transaction (below) and validate them as STORE-005's usable-generation checks 5 and 6 do: the metadata equals the current values, and exactly one plane exists per (set, index), each 4 × D bytes decoding to finite numbers. Any mismatch returns a `WP_Error`.
- Compute the query's code in each plane set once per search, with the bit rule in [STORE-005](STORE-005.md#file-schema): bit i is 1 when the dot product of the float32-rounded query with plane i of that set is greater than or equal to zero (so a zero dot product sets the bit), and plane 0 is the least significant bit. Dot products are binary64 sums over all D coordinates in vector order. A query equal to a stored fragment's float32 vector therefore has that fragment's stored codes.

### Candidate probing

- **Probe order.** Probe buckets by Hamming radius 0, then 1, then 2. Within a radius, probe set 0 first, then sets 1, 2 and 3. Within a set, probe the bucket codes at that Hamming distance from the query's code for that set in ascending numeric order. Radius 0 is the query's own code in each set (4 buckets). Radius 1 is the 12 codes differing in one bit per set (48 buckets). Radius 2 is the 66 codes differing in two bits per set (264 buckets). No code at radius 3 or more is probed.
- **Lookups.** Each bucket is read with indexed equality lookups on the membership table: plane set and bucket code, plus the requested post types bound as values when a type filter applies. Each lookup returns fragment row keys in ascending row-key order and is limited to the remaining candidate budget. When a page contains row keys already collected from an earlier bucket, continue the same bucket after the last row key returned, again limited to the remaining budget, until the budget is full or the bucket is exhausted.
- **Candidates.** Deduplicate row keys across all buckets and sets. Read each new candidate's post ID, post type and embedding once, by primary key, in batches of at most 500 row keys. Fragment titles, URLs and texts are never read.
- **Budget.** The candidate budget is 4096 distinct fragments per search. Once 4096 distinct candidates are collected, issue no further lookups, score them, and rank only what was scored.
- **Stop rule.** After all buckets of a radius are probed and their candidates scored, stop when the limit is positive and at least `limit` distinct posts qualify. Otherwise continue with the next radius. Searching also stops when radius 2 is exhausted or the budget is full, whichever comes first. A limit of zero never stops on the post count.
- The query path never reads the fragments or memberships table except through these lookups and primary-key reads.

### Scoring and ranking

- Decode each candidate's embedding once from float32 to PHP floats. A fragment's distance is the binary64 Euclidean distance between the float32-rounded query and the decoded vector: the square root of the sum of squared coordinate differences over all D coordinates in vector order. Stored magnitudes are used as they are.
- A post's distance is the smallest distance among its scored, eligible fragments. Include the post only when that distance is strictly below the threshold. A threshold of zero or less yields no hits. Order by ascending distance, then by ascending numeric post ID. A positive limit applies to distinct posts after ranking. A limit of zero returns every qualifying distinct post among the scored candidates.
- Return a list of hits with integer `post_id` and finite float `distance`.

### Read transaction and locking

- All statements of one search, from reading the metadata and planes to the last fragment batch, run in one read transaction on the strategy's own PDO SQLite connection, so they see one committed state of the bound generation. A replacement or clear committed while a search is running is visible only to later searches.
- The connection settings are STORE-005's, including the 5-second busy timeout. A search that cannot obtain its read lock within the busy timeout returns a `WP_Error` with STORE-005's lock-timeout code.
- The read transaction ends before `search()` returns, on success and on every failure. Search issues no write statement and runs nothing through `$wpdb`.

### Empty results and failures

- An empty generation, buckets that hold no eligible fragment, or scored candidates none of which qualifies return `[]`.
- These return a `WP_Error` and no hits:
  - An invalid query embedding.
  - A live generation that STORE-005 defines as unusable at resolution.
  - Metadata or planes that fail the checks above when read inside the search, including damage made after the strategy was resolved, or a missing membership or fragment table.
  - A failed SQLite statement at any point, including after earlier lookups or batches succeeded, and a read lock that cannot be obtained within the busy timeout.
  - A candidate whose fragment row is missing, whose post ID is not a positive integer, whose embedding is NULL, not exactly 4 × D bytes, or decodes to a non-finite number, or, when a type filter applies, whose stored post type is not one of the requested types.
- Searches never return partial hits. Search creates no table, file or option.
- A `WP_Error` message is safe to display. It contains no absolute path, file name, token, SQL text, raw SQLite error or query embedding. Its data holds the backend ID `sqlite_buckets`, the generation number and the raw SQLite error when there is one. [Storage error contract](STORE-005.md#errors)
- When `get_results()` receives `[]` or a `WP_Error`, the original keyword search stays in effect as defined in [SEARCH-001](SEARCH-001.md#wordpress-integration). A `WP_Error` fires `jet-ai-search/search-failed` once and is exposed through `get_last_error()`. An empty result fires no failure action and resets `get_last_error()` to null.

---

## Extensibility

- No new hooks. `jet-ai-search/search-failed` continues to receive search failures. The probe radius (2), candidate budget (4096) and batch size (500) are internal constants, not filters. Plane counts come from the generation's metadata as defined by STORE-005.

---

## Security considerations

- Search opens only the bound generation file of the current site, through STORE-005's validated paths. Bucket codes, plane-set numbers, post-type values, row keys and limits reach SQLite only as bound parameters. SQL identifiers are fixed by the schema. Post-type strings remain data even when they contain quotes or SQL punctuation.
- Existing search permissions and WordPress visibility rules apply, including password handling for anonymous visitors. The index can hold drafts and password-protected content (STORE-005), so only post IDs and distances leave the strategy; WordPress decides what is shown.

---

## Performance considerations

- A search issues at most 316 bucket lookups (4 + 48 + 264), plus continuation pages within a bucket when its rows repeat earlier candidates. Every lookup is an indexed equality search on the membership table; every fragment read uses the integer primary key.
- At most 4096 fragments are read per search, in at most 500 per statement: up to about 24 MB of vector data at D = 1536. Only post ID, post type and embedding are read.
- The query's four codes are computed once per search, from 48 dot products over D coordinates. Planes are read once per search.
- Retrieval keeps the planes, the set of collected row keys, at most one batch of decoded candidates and one best distance per post in memory.
- Candidates are decoded with `Planes::decode_unchecked()`: `unpack('g*')` keyed 1 … D, with no per-coordinate PHP loop. Non-finite coordinates are still rejected before scoring, by a byte-level scan for an all-ones float32 exponent, so a NaN or infinity anywhere in the vector returns the invalid-candidate error even when the distance loop would stop before reaching it. `Planes::decode()` is unchanged for planes, the query and other callers.
- Distances use `Vector_Index\Distance` (see [SEARCH-002](SEARCH-002.md#server-side-contract)): squared differences in coordinate order, checked every 64 coordinates against a bound slightly above threshold², with the square root taken only for candidates that can qualify. Returned distances and membership are identical to the full computation.
- The read transaction is held for the length of one search. A writer waiting to commit behind it waits at most STORE-005's busy timeout.

---

## Observability / debugging

- Operational failures reach operators through `jet-ai-search/search-failed` and `Handle_Search::get_last_error()`, with diagnostic details in error data. Lock timeouts are identifiable by STORE-005's lock-timeout code.
- The measurement run records, for each corpus size, post-level recall at 10 against the `mysql_scan` exact scan on the same embeddings and queries, separately for unfiltered and filtered searches. It also records per search the distinct candidates scored, the bucket lookups issued, the radius at which probing stopped and whether the budget was reached, p50 and p95 retrieval latency excluding query embedding time, and peak PHP memory during retrieval.

---

## Acceptance criteria

Fixture notes:

- All fixtures are written into a `sqlite_buckets` generation in a temporary private directory through STORE-005's prepare and `replace_post_fragments()`. Searches run on the live strategy unless stated. Vectors have D = 1536 coordinates, numbered from 0; unlisted coordinates are 0. `[x, y]` means coordinates 0 and 1 are x and y. The query is the zero vector unless stated.
- **Axis planes:** before any fragment is written, the fixture overwrites the generation's planes so that plane i of set s is the unit vector on coordinate 12s + i (as in STORE-005's AC-14). With axis planes, the zero query has code 4095 in every set, and a fragment's code in set s has bit i cleared exactly when its coordinate 12s + i is negative.
- **R(r, h, d)** is the vector whose coordinates 12s through 12s + r − 1 equal −h for each set s = 0…3, and whose coordinate 100 equals d. Under axis planes its code is r bits from 4095 in every set, and its distance from the zero query is √(4r·h² + d²). With u = 0.0625: R(0, 0, d) is at distance d, R(1, u, 0) at 0.125, R(2, u, u) at 0.1875 and R(3, u, 2u) at 0.25.
- **Shared fixture** (axis planes; every fragment is in bucket 4095 of every set): post 20 (type `post`) has fragments at `[0.375, 0]`, `[0.125, 0]` and `[0.1875, 0]`. Post 10 (`post`) is at `[0, 0.125]`, post 30 (`page`) at `[0.25, 0]`, post 40 (`post`) at `[0.5, 0]` and post 50 (`post`) at `[0.75, 0]`.
- **Probe fixture** (axis planes): post 10 (`post`) at R(3, u, 2u), post 20 (`post`) at R(2, u, u), post 30 (`page`) at R(1, u, 0), post 40 (`post`) at R(0, 0, 0.375) and post 50 (`post`) at R(0, 0, 0.75).
- A **lookup** is a membership-table statement; its bucket is the (plane set, bucket code) it binds. A **fragment read** is a fragment-table statement. Tests observe them through a statement log on the strategy's SQLite connection.

Criteria:

- [ ] **AC-01 Codes survive reopening the file:** Given a generation with the random planes from prepare (not overwritten) holding 50 posts, one fragment each with a deterministic pseudo-random vector of varying norm, when a new PHP process resolves the strategy and searches with each fragment's own vector as the query at threshold 2⁻²⁰ and limit 1, then each search returns exactly that fragment's post at distance 0, and its first four lookups bind, in set order, the bucket codes stored in that fragment's memberships.
- [ ] **AC-02 Bucket probe order:** Given the probe fixture, a search at threshold 0.5 and limit 0 issues exactly 316 lookups, one per bucket, in this order: (set s, 4095) for s = 0…3; then for each set s = 0…3 in turn, the 12 codes 4095 XOR 2ⁱ in ascending numeric order (2047, 3071, …, 4093, 4094); then for each set in turn, the 66 codes 4095 XOR (2ⁱ + 2ʲ), i < j, in ascending numeric order. It returns exactly `[(30, 0.125), (20, 0.1875), (40, 0.375)]`. Post 10 is absent, although an exact scan of the same vectors returns it at 0.25.
- [ ] **AC-03 Completed-radius stop rule:** Given the probe fixture at threshold 0.5, a search with limit 1 issues only the 4 radius-0 lookups and returns `[(40, 0.375)]`. With limit 2 it issues the 52 radius-0 and radius-1 lookups and returns `[(30, 0.125), (40, 0.375)]`. With limit 3 it issues all 316 lookups and returns `[(30, 0.125), (20, 0.1875), (40, 0.375)]`.
- [ ] **AC-04 Ranked distinct hits:** Given the shared fixture, a search with no type filter at threshold 0.5 and limit 3 returns exactly `[{post_id: 10, distance: 0.125}, {post_id: 20, distance: 0.125}, {post_id: 30, distance: 0.25}]`, with integer IDs and float distances, and issues only the 4 radius-0 lookups. At limit 2 it returns posts 10 and 20, in that order.
- [ ] **AC-05 Post-type eligibility:** Given the shared fixture at threshold 0.5 and limit 10, an omitted type list, an empty list and standalone `any` each return IDs `[10, 20, 30]`. `['page']` and `['any', 'page']` each return `[30]`, and every lookup binds `page`. `['page', 'post']` returns `[10, 20, 30]`. Given one post with a `page` fragment at `[0.125, 0]` and a `post` fragment at `[0.25, 0]` under axis planes, a `['post']` search returns that post at distance 0.25.
- [ ] **AC-06 Strict cutoff:** Given only post 40 of the shared fixture, a search returns `[]` at thresholds 0.5 and 0.4999999, and returns post 40 at distance 0.5 at threshold 0.5000001. Given a fragment identical to the query, thresholds 0 and −1 return `[]`.
- [ ] **AC-07 Query precision:** Given axis planes and one fragment at `[1, 0]`, the query `[1.00000001, 0]` at threshold 0.000000005 returns that post at distance 0. Given axis planes and one post at R(0, 0, 0.25), a query whose coordinates 0, 12, 24 and 36 are −1e-50 (zero after float32 rounding) at threshold 0.5 and limit 1 returns that post at distance 0.25, and issues only the four lookups (s, 4095).
- [ ] **AC-08 Omitted and unlimited options:** Given the shared fixture, a search with threshold omitted and limit 10 returns IDs `[10, 20, 30, 40]`. Given axis planes and 11 posts, one fragment each at `[k/32, 0]` for k = 1…11 in ascending post-ID order, a search at threshold 0.5 with limit omitted returns the first 10 IDs in order, and with limit 0 returns all 11 in order.
- [ ] **AC-09 Candidate budget in an oversized bucket:** Given axis planes and an empty generation into which posts 1001–6000 are written in ascending order (so row keys ascend with post ID), post 1000 + k having one `post` fragment at R(0, 0, (5001 − k)·2⁻¹⁴), when a search runs at threshold 0.5:
  - with limit 0, it returns exactly posts 1001–5096, ordered by descending post ID, at their fixture distances;
  - with limit 10, it returns posts 5096 down to 5087;
  - each issues exactly one lookup, (0, 4095), limited to 4096 rows, and the fragment reads together request exactly the 4096 row keys of posts 1001–5096.
- [ ] **AC-10 Paging past duplicate memberships:** Given axis planes and an empty generation into which posts 2001–5000 are written first, post 2000 + j with one fragment at R(0, 0, 0.25 + j·2⁻¹⁴), and then posts 6001–8000, post 6000 + k with one fragment whose only nonzero coordinate is coordinate 0 at −k·2⁻¹⁴ (bucket 4094 in set 0, 4095 in sets 1–3), a search at threshold 0.5 and limit 0 returns exactly posts 2001–5000 and 6001–7096. Every lookup's row limit is no greater than the budget remaining when it is issued, no lookup binds set 2 or 3, and no row key is requested by more than one fragment read.
- [ ] **AC-11 Each candidate is read once in bounded batches:** In AC-04, each of post 20's three fragments is requested by exactly one fragment read, although every fragment has a membership in all four probed buckets. In AC-09 and AC-10, every fragment read requests at most 500 row keys, and no fragment read selects the title, URL or text columns.
- [ ] **AC-12 Indexed query plans:** Given a generation of at least 1,000 fragments, for every distinct statement a search issues with no type filter, with one type and with two types, `EXPLAIN QUERY PLAN` on the same file reports the membership table searched through an index with equality on plane set and bucket code (and post type when filtered), and the fragment table searched through its integer primary key. No plan row reports a `SCAN` of the fragment or membership table.
- [ ] **AC-13 Selective filter:** Given axis planes, 40 `post` posts (IDs 101–140) with one fragment each at `[k/1024, 0]` for k = 1…40, and `page` post 200 at R(1, u, 0), a `['page']` search at threshold 0.5 and limit 1 returns exactly `[(200, 0.125)]`, and no fragment of posts 101–140 is requested by a fragment read. Given the same fixture without post 200, the same search returns `[]` and no `post` post.
- [ ] **AC-14 Empty results:** Given an empty live generation, a valid search returns exactly `[]`. Given a populated generation with no fragment of the requested type, or the probe fixture reduced to post 10 (radius 3 only), a valid search returns exactly `[]`, not a `WP_Error`, and issues no fragment read.
- [ ] **AC-15 Invalid embedding:** Given a usable live strategy, a `search()` with D − 1 or D + 1 coordinates, or with a coordinate of NaN, positive or negative infinity, `1e39`, a numeric string or another nonnumeric value, returns a `WP_Error` before issuing any SQLite statement from `search()`.
- [ ] **AC-16 Generation damaged after resolution:** Given a resolved live strategy on the shared fixture, when, before `search()` runs (one case per run), one plane row is deleted, one plane BLOB is truncated to 100 bytes, one plane BLOB is overwritten with float32 NaN values, the metadata dimension is changed to 1024 or its projection format version to 2, or the membership table is dropped, then `search()` returns a `WP_Error` with no hits, and the file holds no new table. Given STORE-005's unusable live generation cases before resolution, `search()` continues to return a `WP_Error`.
- [ ] **AC-17 Corrupt candidate rows:** Given the shared fixture, when post 20's `[0.125, 0]` fragment is changed by direct SQL (one case per run) to have an embedding of 6,140 bytes or one containing a float32 NaN or infinity, a NULL embedding or post ID 0 (these two skipped where the STORE-005 schema rejects the value, since such rows cannot exist), or its fragment row is deleted with foreign keys disabled so its memberships remain, then a search at threshold 0.5 and limit 10 returns a `WP_Error` with no hits, although other fragments qualify. Given a `post` fragment whose membership rows say `page`, a `['page']` search returns a `WP_Error`. Given a corrupt fragment that no probed bucket contains (at R(3, u, 2u)), the search returns its normal hits.
- [ ] **AC-18 Failed statements and lock timeout:** Given the probe fixture at threshold 0.5 and limit 0, when (one case per run) the read transaction cannot start, the plane read fails, the first lookup fails, the lookup of the first radius-1 bucket fails, the first fragment read fails, or the second fragment read fails (on the AC-09 fixture), then `search()` returns a `WP_Error` with no partial hits. Its message contains none of the absolute path, file name, token, SQL text, raw SQLite error or query embedding. Its data contains the backend ID `sqlite_buckets`, the generation number and the raw SQLite error. When the read lock cannot be obtained within the busy timeout, the `WP_Error` has STORE-005's lock-timeout code.
- [ ] **AC-19 Read-only search releases its lock:** After each successful search in AC-04 and each failed search in AC-17 and AC-18, the strategy's connection has no open transaction, and another process's `replace_post_fragments()` on the same file then succeeds without waiting. The statement log of every search contains only reads and transaction control, and no plugin option changes.
- [ ] **AC-20 Consistent read across radii:** Given the probe fixture at threshold 0.5 and limit 3, pause a search after radius 0. In another process, start replacing post 30 with one fragment at R(0, 0, 0.4375). Resume the search 1 second later. The paused search returns `[(30, 0.125), (20, 0.1875), (40, 0.375)]`, the other process's call returns `true`, and a search started after it returns `[(20, 0.1875), (40, 0.375), (30, 0.4375)]`.
- [ ] **AC-21 Safe SQL values:** Given axis planes and two posts with fragments at distance 0.125, of types `post` and `po'st) OR (1=1`, a search for `['po\'st) OR (1=1']` returns only the second post. The type value, bucket codes and row keys appear only as bound parameters in the statement log.
- [ ] **AC-22 Site and generation isolation:** Given sites A and B sharing one private directory, with distinct qualifying posts in site A's live, staging and retired `sqlite_buckets` generations and in site B's live generation, a search through site A's active strategy returns only the site A live post.
- [ ] **AC-23 Explicit staging strategy:** Given a live generation containing post 10 and a staging generation containing post 20, each with a qualifying fragment, `get_target_index()` followed by `search()` returns only post 20. A search through the active strategy returns only post 10.
- [ ] **AC-24 WordPress database untouched:** Given the shared fixture and a WordPress connection that has started a transaction and inserted a row into a scratch table, when the already resolved strategy runs a search, it returns the AC-04 hits and issues no query through `$wpdb`. After the caller rolls back, the scratch row is absent.
- [ ] **AC-25 WordPress ranking and fallback:** Given `sqlite_buckets` active, an AI-eligible WordPress search with a controlled query embedding, `post_type=post` and saved strictness 0.45 and limit 4, the `pre_get_posts` path continues to call the live strategy's `search()` with that embedding, `['post']`, float 0.45 and integer 4, and WordPress returns the hits in rank order. When retrieval returns `[]`, WordPress continues to return the original keyword results and no failure action fires. When retrieval returns a `WP_Error`, it continues to return the keyword results, fires `jet-ai-search/search-failed` once with that error and exposes it through `get_last_error()`.
- [ ] **AC-26 Recall, latency and memory measurements:** Given disposable `sqlite_buckets` generations of 1,000, 10,000 and 100,000 fragments, with random planes from prepare, built from one deterministic D-dimensional corpus with varying vector norms and at least two post types of unequal frequency, and the same embeddings indexed in `mysql_scan`, a measurement run over a fixed set of precomputed queries reports, for each size: post-level recall at 10 against `mysql_scan`, separately for unfiltered searches and searches filtered to the less frequent type; per search the distinct candidates scored, the lookups issued, the stopping radius and whether the budget was reached; p50 and p95 retrieval latency excluding query embedding time; and peak PHP memory during retrieval. The numbers are recorded and do not decide pass or fail.

---

## Test plan

Test levels:

- **PHP unit:** plugin code against real SQLite files in a temporary directory, with scripted WordPress functions, constants and options, as in STORE-005's test plan. Requires PDO SQLite in the test PHP. A statement log on the strategy's SQLite connection records each statement, its bound values and its plan. Failure cases inject a failing statement at the chosen point.
- **WordPress integration:** the WordPress test install on the disposable MySQL 9 server (13309, see [tests/README.md](../tests/README.md)), with the index in a temporary private directory outside the test checkout, for `pre_get_posts`, options, two sites and the `mysql_scan` comparison. A controlled embedding response is used where search runs.
- **Manual QA:** the slow benchmark, and a check on a local site the owner has authorized.

| Criteria | Level | Entry point | Fixtures and notes |
| --- | --- | --- | --- |
| AC-01 | PHP unit, two PHP processes | Prepare and write in one process; resolve and `search()` in another | Random planes. Read each fragment's stored codes from the membership table for the assertion. |
| AC-02, AC-03, AC-07, AC-13, AC-14 | PHP unit | `search()` on the live strategy | Axis planes and the stated fixtures. Compare the logged lookup buckets in order and the exact hits. |
| AC-04–AC-06, AC-08 | PHP unit | `search()` on the live strategy | Fixture distances are exactly representable, so hits are compared without tolerance. |
| AC-09, AC-10, AC-11 | PHP unit | `search()` on the live strategy | Write the fixtures in the stated order into a freshly prepared generation. Compare logged lookup limits with the remaining budget, and the row keys bound by fragment reads. |
| AC-12 | PHP unit | `search()`, then `EXPLAIN QUERY PLAN` | A generation of at least 1,000 fragments across several buckets and two types. Run the plan for each logged statement with its bound values. |
| AC-15 | PHP unit | `search()` on a usable strategy | Check that the statement log is empty for the call. |
| AC-16, AC-17 | PHP unit | Resolve, damage the file by direct SQL, then `search()` | Damage applied after resolution in AC-16. AC-17 disables foreign keys only on the fixture's own connection for the orphan case. |
| AC-18 | PHP unit, two PHP processes | `search()` | Inject a failure at each stated statement. For the lock timeout, either inject the busy failure on the transaction start or, in rollback-journal mode, hold an exclusive transaction in a second process for longer than the busy timeout. |
| AC-19 | PHP unit, two PHP processes | `search()`, then a write from another process | Measure that the write returns well within the busy timeout. Snapshot plugin options before and after. |
| AC-20 | PHP unit, two PHP processes | `search()` with a pause after radius 0; `replace_post_fragments()` in a second process | A test seam pauses the search after radius 0. The pause stays well under the 5-second busy timeout, so the writer succeeds in either journal mode. |
| AC-21 | PHP unit | Write and `search()` | Inspect the logged statements' text and bound values. |
| AC-22 | WordPress integration | Active strategy `search()` | Two sites sharing one private directory, with live, staging and retired generations from STORE-005. |
| AC-23 | WordPress integration | `get_target_index()` and active strategy `search()` | Live and staging generations from STORE-005's lifecycle. |
| AC-24 | WordPress integration | `search()` on a resolved strategy | Scratch table created before `START TRANSACTION`. Record `$wpdb` queries during the call. Assert after `ROLLBACK`. |
| AC-25 | WordPress integration | `pre_get_posts` | `sqlite_buckets` active, controlled embedding response, keyword-matching visible post. Inspect the arguments passed to `search()`, the returned posts, the failure action and `get_last_error()`. |
| AC-25 | Manual QA | Settings → AI Search and the site search | On an authorized local test site with PDO SQLite, an API key and `JET_AI_SEARCH_SQLITE_DIR`, start with a live `sqlite_buckets` generation prepared and selected through the adapter lifecycle. Fetch a test post type in settings. Search for a related phrase that shares no query terms with an indexed post’s searchable WordPress text and verify that the post appears. Set strictness to zero and verify that a separate literal keyword search returns its matching visible post. Restore settings and remove the fixture posts and their index entries. |
| AC-26 | Manual QA (slow benchmark) | Repeated `search()` on each backend | Seed each size into `sqlite_buckets` and `mysql_scan` on the disposable MySQL 9 server with the same corpus. Run the precomputed queries, filtered and unfiltered, after warmup. Record sizes, recall, candidates, lookups, stopping radius, budget hits, nearest-rank p50 and p95, and peak memory. |

---

## Open questions / TODO

- None.
