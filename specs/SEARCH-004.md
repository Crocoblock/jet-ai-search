---
id: SEARCH-004
type: search
relationships: ["SEARCH-001", "SEARCH-002", "SEARCH-003", "STORE-001", "STORE-004", "ADMIN-001", "API-002"]
implements_with: {}
acceptance_criteria: ["AC-01 Native indexed retrieval", "AC-02 Ranked distinct hits", "AC-03 Post-type eligibility", "AC-04 Strict cutoff", "AC-05 Query precision", "AC-06 Crowded first window", "AC-07 Selective filter", "AC-08 Candidate rounds", "AC-09 Omitted and unlimited options", "AC-10 Invalid embedding", "AC-11 Empty results", "AC-12 Unavailable live generation", "AC-13 Lost or mismatched vector index", "AC-14 Failed retrieval statement", "AC-15 Invalid retrieved row", "AC-16 Safe SQL values", "AC-17 Site and generation isolation", "AC-18 Explicit staging strategy", "AC-19 Consistent read across rounds", "AC-20 WordPress ranking and fallback", "AC-21 Recall and latency measurements", "AC-22 Open caller transaction"]
---

# SEARCH-004. MariaDB native vector index retrieval

## Status

- Last updated: 2026-12-01
- Prerequisite: the `mariadb_vector` backend from [STORE-004](STORE-004.md) must be implemented first. That includes the registered descriptor, per-site live and staging generations with their metadata, the `VECTOR(D)` column and its Euclidean vector index, and the shared write operations. This spec adds retrieval only. Its fixtures are seeded through STORE-004's target lifecycle and `replace_post_fragments()`.
- Related
  - [SEARCH-001 · Shared semantic search contract](SEARCH-001.md) defines the search input and output, the search entry points and the keyword fallback.
  - [SEARCH-002 · Stock MySQL and PHP scan retrieval](SEARCH-002.md) defines the exact reference scan used to measure recall.
  - [SEARCH-003 · MySQL native vector retrieval](SEARCH-003.md) defines the same option handling and failure reporting for the `mysql_vector` backend.
  - [STORE-001 · Vector index contract and backend registry](STORE-001.md) defines strategy resolution, the shared index interface and the target lifecycle.
  - [STORE-004 · MariaDB native vector index storage](STORE-004.md) defines the generations, table schema, vector index, and how an unusable live generation is detected.
  - [ADMIN-001 · Settings and index administration](ADMIN-001.md) defines the saved strictness and results limit.
  - [API-002 · Configurable embedding dimension](API-002.md) makes D the generation's dimension from the embedding dimension setting. This spec's fixtures stay at 1536.

## Summary

The `mariadb_vector` strategy answers `search()` from the site's live MariaDB generation. It uses the native vector index for approximate nearest-neighbor candidate retrieval. MariaDB returns the nearest K fragments by Euclidean distance. The strategy filters them by post type, applies the strict threshold, keeps each post's closest fragment and returns the shared ranked hits from [SEARCH-001](SEARCH-001.md). When too few distinct posts qualify, it retrieves a larger candidate window, up to a fixed cap.

Candidate membership is approximate: a post that an exact scan would return can be missing. Every returned post is still within the post-type filter and strictly within the distance threshold. Recall against the exact scan is measured, not enforced.

## Goals

- Retrieve candidates through MariaDB's native vector index, using the same Euclidean metric the index was built with.
- Return only eligible posts strictly within the threshold, each once, ranked by its closest retrieved fragment, with the same option handling as the other backends.
- Retrieve more candidates when filtering, repeated fragments of one post or the threshold leave too few distinct posts, and stop within a fixed bound.
- Report index loss, unusable storage, invalid input and database failures as operational errors that callers can tell apart from a successful search with zero hits.
- Measure recall against the exact scan, together with candidate counts and retrieval latency, to validate the candidate defaults.

## Non-goals

- Storage, provisioning, the vector index definition, writes, export, the probe and backend switching ([STORE-004](STORE-004.md), [STORE-001](STORE-001.md)).
- Exact retrieval, a guaranteed recall level, or falling back to an exact scan when the index returns too few candidates.
- Changing MariaDB vector settings such as `mhnsw_ef_search` or `mhnsw_max_cache_size`, globally or per session. Retrieval uses the server's configured values. [MariaDB vector settings](https://mariadb.com/docs/server/reference/sql-structure/vectors/vector-system-variables)
- Cosine or dot-product distance.
- Changes to query embedding generation, search modes, the settings UI, or WordPress rendering and pagination.
- Tuning the candidate defaults. The measurements below inform later changes.

## User-facing behavior

A visitor whose search is eligible for semantic ranking sees matching WordPress posts in ranked order, subject to the original query's restrictions. Normal keyword results remain in effect when semantic retrieval returns no usable IDs or fails. Because retrieval is approximate, a relevant post can occasionally be missing from semantic results.

## Data model

- Search reads the site's live `mariadb_vector` generation as defined by STORE-004. Each fragment row has a fragment identity (STORE-004's row key), a post ID, a `source` post type and a native `VECTOR(D)` embedding of float32 coordinates, covered by one vector index with `DISTANCE=EUCLIDEAN`. The only v1 model is `text-embedding-3-small`, so D = 1536 (`Data::EMBEDDING_MODEL`, `Data::EMBEDDING_DIMENSION` in `includes/data.php`).
- Search writes nothing. Hits, distances and candidate windows are derived for each search and never persisted.
- Search uses rows already written in place, including embeddings copied from `mysql_scan` by the switching protocol in [STORE-001](STORE-001.md#switching-adapters). Those are searched at their stored float32 precision.
- A saved results limit of zero means unlimited distinct posts, as on the other backends, and remains zero in the settings. This backend bounds it by the candidate cap below. [Settings](../includes/settings.php)

## Server-side contract

### Entry points

- `Handle_Search::handle_search()` on `pre_get_posts` and `Handle_Search::get_results()` resolve the active strategy through the registry and call `search()` with the query embedding, the post-type restriction, saved `strictness` as a float threshold and saved `limit` as an integer. This behavior is unchanged and applies when `mariadb_vector` is the active backend. [Search handler](../includes/handle-search.php) · [Registry](../includes/vector-index/registry.php)
- The retrieval entry point is `Index_Interface::search(embedding, options)` on the strategy that `mariadb_vector` creates for the live generation. [Shared interface](../includes/vector-index/index-interface.php)
- A strategy explicitly obtained through the backend's target lifecycle (`get_target_index()`) searches its own staging generation under the same rules. WordPress requests resolve only the active strategy. [Target lifecycle](STORE-001.md#target-lifecycle)

### Input validation and options

- The embedding is already generated. On a usable strategy, validate it before any database statement in `search()`. It must have exactly D coordinates, each an integer or float that is finite and within the finite float32 range. Anything else returns a `WP_Error`.
- Supported options match [SEARCH-003](SEARCH-003.md#search-entry-points): `post_types` (a list of strings or `any`), `threshold` (a finite numeric distance) and `limit` (a nonnegative integer). An omitted threshold uses 0.7 and an omitted limit uses 10, the settings defaults.
- An omitted or empty post-type list, or the standalone `any` selector, applies no type filter. If `any` appears alongside named types, the named types determine the filter. With named types, only fragments whose stored `source` exactly equals a requested type are eligible.

### Candidate retrieval

- Each round issues one prepared statement against the bound generation's table. It returns the fragment identity, `source`, post ID and `VEC_DISTANCE_EUCLIDEAN(embedding, VEC_FromText(%s))` for the nearest K rows, ordered by that same expression ascending with `LIMIT K`. The query vector is bound as JSON array text of D numbers. K is a validated integer. The statement contains no post-type predicate, so that MariaDB selects the vector index for it. K counts rows before the post-type filter. [MariaDB vector index usage](https://mariadb.com/docs/server/reference/sql-structure/vectors/vector-overview)
- The first round uses K₁ = min(4096, max(32, 4 × limit)). For limit 0, K₁ = 32. Each later round uses Kₙ₊₁ = min(4096, 2 × Kₙ).
- After each round, merge the retrieved rows with earlier rounds by fragment identity, so a fragment returned by several rounds counts once. Apply the post-type filter and the strict threshold to the merged rows, then count the distinct qualifying posts. Stop after the first round in which any of these holds:
  1. The limit is positive and at least `limit` distinct posts qualify.
  2. The round returned fewer than K rows (the generation is exhausted).
  3. The round returned K rows and the largest distance among them is greater than or equal to the threshold, whatever the rows' post types.
  4. K = 4096.
- Otherwise, run the next round. A selective post type can therefore yield fewer than `limit` posts at the cap. An out-of-scope post is never returned to fill the limit.
- All rounds of one search read one committed view of the bound generation. A replacement or clear committed after the first round becomes visible to a later search.
- Inside that view and before the first round, confirm that the bound table still has a usable Euclidean vector key on `embedding`, so a key dropped or replaced after the strategy was resolved fails the search. The check holds the table's metadata lock until the search ends.
- The view must not be started on a connection with an open transaction, because starting it would commit that transaction.

### Ranking

- A fragment's distance is the numeric `VEC_DISTANCE_EUCLIDEAN` value MariaDB returns for that row, using the stored float32 coordinates and the query rounded to float32 by `VEC_FromText`. Return it as a PHP float.
- A post's distance is the smallest distance among its retrieved, eligible fragments. Include the post only when that distance is strictly below the threshold. A threshold of zero or less yields no hits. Order by ascending distance, then by ascending numeric post ID. A positive limit applies to distinct posts after ranking. A limit of zero returns every qualifying distinct post found within the cap.
- Return a list of hits with integer `post_id` and finite float `distance`.

### Empty results and failures

- An empty live generation, or retrieval that completes with no qualifying post, returns `[]`.
- These return a `WP_Error` and no hits:
  - An invalid query embedding.
  - A live generation that STORE-004 defines as unusable: missing or incompatible metadata, or a missing table. [Usable live generation](STORE-004.md#usable-live-generation)
  - A live table whose vector index is missing, is not on `embedding`, or uses a metric other than Euclidean, which STORE-004 also defines as unusable. Search never answers through a full-table scan in place of the index.
  - A vector index found missing or non-Euclidean by the check inside the search's view, including one dropped or replaced after the strategy was resolved.
  - A failed retrieval statement in any round, including after earlier rounds succeeded, and a statement canceled by a WordPress `query` filter.
  - A connection with an open transaction when the search starts. The caller's transaction stays open and uncommitted.
  - A retrieved row whose post ID is not a positive integer or whose distance is missing, nonnumeric or non-finite.
- Searches never return partial hits. Search performs no DDL, creates no table and changes no option.
- A `WP_Error` message is safe to display. It contains no SQL text, table names, credentials, raw database error or query embedding. Its data holds the backend ID `mariadb_vector`, the generation number when known and the raw database error when there is one. [Storage error contract](STORE-004.md#errors)
- When `get_results()` receives `[]` or a `WP_Error`, the original keyword search stays in effect as defined in [SEARCH-001](SEARCH-001.md#wordpress-integration). A `WP_Error` fires `jet-ai-search/search-failed` once and is exposed through `get_last_error()`. An empty result fires no failure action and resets `get_last_error()` to null.

## Extensibility

- No new hooks. `jet-ai-search/search-failed` continues to receive search failures. Candidate defaults (32, 4 × limit, doubling, 4096) are internal constants, not filters.

## Security considerations

- Search uses the WordPress database connection and the generation table identifier that STORE-004 derives from trusted site and generation metadata. Query vector text and post-type values are bound as prepared values. K is an integer the strategy computes. Post-type strings remain data even when they contain quotes or SQL punctuation.
- Existing search permissions and WordPress visibility rules apply, including password handling for anonymous visitors.

## Performance considerations

- Each round costs one indexed nearest-neighbor query. A search also issues one transaction-state query and one `EXPLAIN` key check, and at most 8 rounds (K = 32 to 4096) and reads at most 4096 distinct fragment rows. Only identity, post type, post ID and distance are fetched, never embeddings or fragment text.
- Retrieval keeps at most the merged candidate rows of the current search in memory.
- The candidate defaults are starting values to be validated with the measurements below.

## Observability / debugging

- Operational failures reach operators through `jet-ai-search/search-failed` and `Handle_Search::get_last_error()`, with diagnostic details in error data.
- The measurement run records, for each corpus size, post-level recall at 10 against the `mysql_scan` exact scan on the same embeddings and queries, separately for unfiltered and filtered searches. It also records the rounds, distinct candidate rows and rows fetched across all rounds per search, the server version, and p50 and p95 retrieval latency. Query embedding time is excluded.

## Acceptance criteria

Fixture notation: `[x, y]` is padded with zeros to D = 1536, and `[x, y, z]` likewise. The query is the zero vector unless stated. All fixtures are written into a live `mariadb_vector` generation through STORE-004.

Shared fixture: post 20 (type `post`) has fragments at `[0.375, 0]`, `[0.125, 0]` and `[0.1875, 0]`. Post 10 (`post`) is at `[0, 0.125]`, post 30 (`page`) at `[0.25, 0]`, post 40 (`post`) at `[0.5, 0]` and post 50 (`post`) at `[0.75, 0]`.

Crowded fixture: post 10 (`post`) has 40 fragments at `[k/1024, 0]` for k = 1…40. Post 20 (`post`) is at `[0.25, 0]`, post 30 (`post`) at `[0.3125, 0]` and post 40 (`post`) at `[0.375, 0]`.

- [ ] **AC-01 Native indexed retrieval:** Given a live generation with at least 1,000 fragments, when `search()` runs, each retrieval statement orders by `VEC_DISTANCE_EUCLIDEAN(embedding, VEC_FromText(?))` ascending with an integer `LIMIT`, binds a D-element numeric JSON array as the query, and selects fragment identity, `source`, post ID and that distance. `EXPLAIN` of the issued statement on the same table reports the generation's vector index as the key used.
- [ ] **AC-02 Ranked distinct hits:** Given the shared fixture, a search with no type filter at threshold 0.5 and limit 3 returns exactly `[{post_id: 10, distance: 0.125}, {post_id: 20, distance: 0.125}, {post_id: 30, distance: 0.25}]`, with integer IDs and float distances. At limit 2 it returns posts 10 and 20, in that order.
- [ ] **AC-03 Post-type eligibility:** Given the shared fixture at threshold 0.5, and limit 10, an omitted type list, an empty list and standalone `any` each return IDs `[10, 20, 30]`. `['page']` and `['any', 'page']` each return `[30]`. `['page', 'post']` returns `[10, 20, 30]`. Given one post with a `page` fragment at `[0.125, 0]` and a `post` fragment at `[0.25, 0]`, a `['post']` search returns that post at distance 0.25.
- [ ] **AC-04 Strict cutoff:** Given only post 40 of the shared fixture, a search returns `[]` at thresholds 0.5 and 0.4999999, and returns post 40 at distance 0.5 at threshold 0.5000001. Given a fragment identical to the query, thresholds 0 and −1 return `[]`.
- [ ] **AC-05 Query precision:** Given one fragment at `[1, 0]` and the query `[1.00000001, 0]`, a search at threshold 0.000000005 returns that post at distance 0.
- [ ] **AC-06 Crowded first window:** Given the crowded fixture, a search at threshold 0.5 and limit 3 returns exactly `[(10, 0.0009765625), (20, 0.25), (30, 0.3125)]`. It issues two retrieval statements, with `LIMIT 32` and then `LIMIT 64`, and post 10 appears once.
- [ ] **AC-07 Selective filter:** Given 40 `post` posts (IDs 101–140), one fragment each at `[k/1024, 0]` for k = 1…40, and `page` post 200 at `[0.25, 0]`, a `['page']` search at threshold 0.5 and limit 1 returns exactly `[(200, 0.25)]`. Given the same fixture without post 200, the same search returns `[]` and no `post` post.
- [ ] **AC-08 Candidate rounds:** Given a live strategy whose retrieval statements return scripted, nearest-first rows, the issued `LIMIT` values are:
  - `[32]` when the first round already yields `limit` qualifying distinct posts;
  - `[32]` when the first round returns fewer than 32 rows;
  - `[32]` when the first round returns 32 rows, none qualifying, and its largest distance equals the threshold;
  - `[2400, 4096]` for limit 600 when neither round satisfies a stop rule;
  - `[4096]` for limit 2000;
  - `[32, 64, 128, 256, 512, 1024, 2048, 4096]` for limit 0 when every round returns K rows strictly below the threshold.

  In each case the result contains only rows that satisfy the filter and threshold, deduplicated by post.
- [ ] **AC-09 Omitted and unlimited options:** Given the shared fixture, a search with threshold omitted and limit 10 returns IDs `[10, 20, 30, 40]`. Given 11 posts, one fragment each at distances `1/32` through `11/32` in ascending post-ID order, a search at threshold 0.5 with limit omitted returns the first 10 IDs in order, and with limit 0 returns all 11 in order.
- [ ] **AC-10 Invalid embedding:** Given a usable live strategy, a `search()` with D−1 or D+1 coordinates, or with a coordinate of NaN, positive or negative infinity, `1e39`, a numeric string or another nonnumeric value, returns `WP_Error` before issuing any database statement from `search()`.
- [ ] **AC-11 Empty results:** Given an empty live table, or a populated table with no rows of the requested type, a valid search returns exactly `[]`, not a `WP_Error`.
- [ ] **AC-12 Unavailable live generation:** Given `mariadb_vector` selected and live metadata missing, an incompatible schema version, model or dimension, or a missing live table, resolving the strategy and calling `search()` returns `WP_Error` and creates no table.
- [ ] **AC-13 Lost or mismatched vector index:** Given a populated live generation whose vector index has been dropped after provisioning, or replaced by a vector index with `DISTANCE=COSINE`, a search returns `WP_Error` and no hits. This also holds when the change happens after the strategy was resolved, and no candidate statement is issued.
- [ ] **AC-14 Failed retrieval statement:** Given the crowded fixture, when the first retrieval statement fails, and separately when the second fails after the first succeeded, `search()` returns `WP_Error` with no partial hits. Its message contains none of the SQL text, table name, credentials, raw database error or query embedding. Its data contains the raw database error, the backend ID `mariadb_vector` and the live generation number. When a `query` filter cancels the first or the second retrieval statement, `search()` also returns `WP_Error` with no partial hits.
- [ ] **AC-15 Invalid retrieved row:** Given scripted retrieval rows where one row's distance is NULL, nonnumeric, NaN or infinite, or its post ID is zero or nonnumeric, `search()` returns `WP_Error` with no hits, even if other rows qualify.
- [ ] **AC-16 Safe SQL values:** Given two fragments at distance 0.125 with types `post` and `po'st) OR (1=1`, a search for `['po\'st) OR (1=1']` returns only the second fragment's post. The query vector and post-type values reach SQL only as prepared values.
- [ ] **AC-17 Site and generation isolation:** Given distinct qualifying posts in site A's live, staging and retired `mariadb_vector` generations and in site B's live generation, a search through site A's active strategy returns only the site A live post.
- [ ] **AC-18 Explicit staging strategy:** Given a live generation containing post 10 and a staging generation containing post 20, each with a qualifying fragment, `get_target_index()` followed by `search()` returns only post 20. A search through the active strategy returns only post 10.
- [ ] **AC-19 Consistent read across rounds:** Given the crowded fixture at threshold 0.5 and limit 3, pause a search after its first round. On a separate connection, commit a replacement of post 20 with one fragment at `[0.4375, 0]`. The paused search returns `[(10, 0.0009765625), (20, 0.25), (30, 0.3125)]`, and a later search returns `[(10, 0.0009765625), (30, 0.3125), (40, 0.375)]`.
- [ ] **AC-20 WordPress ranking and fallback:** Given `mariadb_vector` active, an AI-eligible WordPress search with a controlled query embedding, `post_type=post` and saved strictness 0.45 and limit 4, the `pre_get_posts` path continues to call the live strategy's `search()` with that embedding, `['post']`, float 0.45 and integer 4, and WordPress returns the hits in rank order. When retrieval returns `[]`, WordPress continues to return the original keyword results and no failure action fires. When retrieval returns a `WP_Error`, it continues to return the keyword results, fires `jet-ai-search/search-failed` once with that error and exposes it through `get_last_error()`.
- [ ] **AC-21 Recall and latency measurements:** Given disposable live generations of 1,000, 10,000 and 100,000 fragments built from one deterministic D-dimensional corpus with at least two post types, and the same embeddings indexed in `mysql_scan`, a measurement run over a fixed set of precomputed queries reports, for each size: post-level recall at 10 against `mysql_scan`, separately for unfiltered and filtered searches; rounds, distinct candidate rows and rows fetched across rounds per search; and p50 and p95 retrieval latency excluding query embedding time. The numbers are recorded and do not decide pass or fail.
- [ ] **AC-22 Open caller transaction:** Given the shared fixture and a connection on which the caller has started a transaction and inserted a row, `search()` returns `WP_Error` and issues no retrieval statement. The caller's transaction is still open, and rolling it back removes the inserted row.

## Test plan

Environment: database integration needs the disposable MariaDB 11.8 or later server from STORE-004's test plan with vector support, started by the test harness, with a database name ending in `_tests`. The existing disposable MariaDB 10.11 server has no vector support and serves only unsupported-probe checks. Fixtures are written through STORE-004's target lifecycle and `replace_post_fragments()`. Scripted-response unit tests use the existing fake database approach. See [tests/README.md](../tests/README.md).

| Criteria | Level | Entry point and fixtures |
| --- | --- | --- |
| AC-01 | Database integration | Call `search()` on a live generation of at least 1,000 fragments and capture the issued statements. Run `EXPLAIN` on a captured statement and check the key. A PHP unit test with scripted responses checks the bound query text and integer limit. |
| AC-02–AC-05, AC-09, AC-11 | Database integration | Call `search()` on the stated fixtures and compare IDs, order and distances exactly. Fixture distances are exactly representable, so no tolerance is needed. |
| AC-06, AC-07 | PHP unit and database integration | Call `search()` on the crowded and selective fixtures on real MariaDB and compare results. Use scripted rows in the same nearest-first order to check the `LIMIT` sequence and deduplication. |
| AC-08, AC-15 | PHP unit | Call `search()` on a live strategy with scripted retrieval rows for each case. Record the issued `LIMIT` values and the result or error. |
| AC-10 | PHP unit | Call `search()` on a usable strategy with each invalid embedding and check that no statement was issued during the call. |
| AC-12, AC-13 | Database integration | Resolve the active strategy after removing or altering metadata, dropping the table, dropping the vector index, or recreating it with `DISTANCE=COSINE`. Call `search()` and compare the schema before and after. Repeat the index damage after resolving the strategy. A unit test scripts a key check without a key. |
| AC-14 | PHP unit and database integration | Inject a failure into the first and into the second retrieval statement. Inspect the error message and data, and check that no hits are returned. Cancel each statement through a `query` filter on real MariaDB. |
| AC-22 | PHP unit and database integration | Start a transaction and insert into a scratch table on the fixture connection, call `search()`, then roll back and count the rows. A unit test scripts an active transaction and checks that no transaction statement is issued. |
| AC-16 | Database integration | Seed the literal post-type values and search for the punctuation value. A unit test checks that the value appears only in bound parameters. |
| AC-17, AC-18 | Database integration | Use two table prefixes on the same server, with live, staging and retired generations from STORE-004. Search through the active and the target strategies. |
| AC-19 | Database integration | Run `search()` on one connection with a hook or test seam that pauses after the first round. Commit the replacement on a second connection, then finish the search and run a new one. |
| AC-20 | WordPress integration | Run through `pre_get_posts` on a WordPress test install whose database is the vector-capable MariaDB server, with a controlled embedding response. Inspect the arguments passed to `search()`, the returned posts, the failure action and `get_last_error()`. |
| AC-20 | Manual QA | On an authorized local WordPress site running MariaDB 11.8 or later with an API key and `mariadb_vector` active, fetch a test post type and search for an indexed post: it appears through semantic ranking. Set strictness to 0 and search for a literal keyword in a visible post: WordPress returns the keyword match. |
| AC-21 | Manual QA (slow benchmark) | On disposable MariaDB and MySQL servers, seed each size with the same corpus in `mariadb_vector` and `mysql_scan`. Run repeated `search()` calls with the precomputed queries, filtered and unfiltered, after warmup. Record the server version, sizes, recall, rounds, candidate and fetched rows and nearest-rank p50 and p95. |

## Open questions / TODO

- None.
