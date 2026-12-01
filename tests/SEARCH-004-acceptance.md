# SEARCH-004 acceptance-test record

`mariadb_vector` now answers `search()` from the bound generation's Euclidean vector index. Each search refuses a connection with an open transaction and starts one read-only snapshot. Inside the snapshot it confirms the vector key and runs up to eight rounds of nearest-neighbor retrieval. It validates every retrieved row, filters by post type and threshold in PHP, and ranks posts by their closest fragment.

## Runs

All runs used PHP 8.5.7, PHPUnit 9.6.39, WordPress 7.1.5 and disposable MariaDB 11.8.10 at `127.0.0.1:13310` with the `jet_ai_search_mariadb_tests` database, started by `tests/bin/test-servers.sh start-mariadb-vector`. The environment set `JET_AI_SEARCH_TEST_MARIADB_VECTOR=1`, `JET_AI_SEARCH_TEST_DB_HOST=127.0.0.1:13310` and `JET_AI_SEARCH_TEST_DB_NAME=jet_ai_search_mariadb_tests`. The WordPress cases supplied a controlled query embedding.

- **Baseline** on unchanged production code: `vendor/bin/phpunit --filter 'MariaDBVector(Search|Retrieval|WordPressSearch)Test'`. Of 54 tests, 47 failed and the 7 AC-12/AC-13 cases passed through STORE-004's resolution checks. Every failure came from the interim search error: no retrieval statements, missing `db_error`, or a missing hit.
  - The AC-10 and AC-15 cases first passed because the interim error satisfied a bare error check. A control was added before any production edit: the same strategy must return hits after one real round for a valid embedding or valid rows. Both then failed at the control.
  - The first implementation run showed that four cases used limit 10 while expecting a first window of 32. The spec's K₁ = max(32, 4 × limit) gives 40 for that limit. Those cases were changed to limit 8, which keeps the intended 32-row window. The AC-01 integration case used `assertMatchesRegularExpression` to capture a group, which it cannot do, and now uses `preg_match`. The corrected 24 cases were rerun on unchanged production code and all failed with the interim error.
- **Final** (before the review fixes): the same command passed **54 tests and 10,274 assertions**.
- **MariaDB regression**: `vendor/bin/phpunit --group mariadb-vector --exclude-group slow` passed **70 tests and 5,224 assertions**. The STORE-004 unit case that asserted the interim "not yet available" message was reduced to its AC-12 validation part, because STORE-004 no longer defines that error.
- **MySQL regression**: `vendor/bin/phpunit --exclude-group slow,mariadb-vector` on the default MySQL 9.7.4 `jet_ai_search_tests` database passed **121 tests and 14,675 assertions**. This run includes the scripted `MariaDBVectorSearchTest`.
- **Review fixes**: four code-review findings were confirmed on MariaDB 11.8.10 before any change:
  - `START TRANSACTION` committed a caller's open transaction (`@@in_transaction` reports it).
  - With the vector key dropped or recreated as COSINE after resolution, the retrieval statement ran as a full scan with filesort.
  - wpdb returns false for a `query`-filter cancellation without clearing the previous result.
  - The benchmark counted only the last round's rows.

  New cases were added: unit `test_open_caller_transaction_is_not_committed` and `test_missing_vector_key_in_snapshot`; integration `test_open_caller_transaction_is_left_uncommitted`, `test_vector_index_lost_after_resolution` (dropped, cosine) and `test_canceled_retrieval_statement` (rounds 1 and 2). On the pre-fix code, the same command ran 61 tests with **7 expected failures**: the transaction was committed, hits came from the scan, and the canceled rounds gave `[]` and the partial `[(10, 0.0009765625)]`. After the fix, the two AC-14 integration cases failed. Their failure-injection pattern also matched the new `EXPLAIN` key check, so the failure hit that check instead of the targeted round. The pattern was narrowed to exclude `EXPLAIN`, here and in the AC-20 fallback case that uses it. The interim code issued no `EXPLAIN`, so the original baseline for those cases is unchanged. Final: **61 tests and 10,406 assertions** passed. The MariaDB group passed **75 tests and 5,280 assertions**, and the MySQL regression passed **123 tests and 14,680 assertions**.
- Server observation: on a 1,000-row table, MariaDB's optimizer plans `LIMIT 4096` as a full scan with filesort even though the Euclidean key exists, because the window covers the whole table. The key check therefore uses `LIMIT 1`, which still selects the key on small tables. A wide round on a small generation can still scan, but its results are exact.
- **AC-21 baseline**: `vendor/bin/phpunit --group slow --filter 'MariaDBVectorSearchBenchmarkTest.*1k'` seeded the corpus and then failed at the first search with the interim error.
- **AC-21 measurement**: `vendor/bin/phpunit --group slow --filter MariaDBVectorSearchBenchmarkTest`. Results are below.

## Criteria

| Criterion | Test and entry point | Expected baseline | Observed baseline | Final result |
| --- | --- | --- | --- | --- |
| AC-01 | `MariaDBVectorRetrievalTest::test_ac01_native_indexed_retrieval` (1,000 fragments, `EXPLAIN` of every captured statement) and unit `test_ac01_statement_shape_and_bound_values` (template, bound JSON vector, integer LIMIT) | Fail: no retrieval statement | Interim error; no statement | Pass. `EXPLAIN` key `embedding_vector` |
| AC-02 | Integration `test_ac02_ranked_distinct_hits` | Fail | Interim error | Pass |
| AC-03 | Integration `test_ac03_shared_fixture_selectors`, `test_ac03_post_type_eligibility` | Fail | Interim error | Pass |
| AC-04 | Integration `test_ac04_strict_cutoff` | Fail | Interim error instead of `[]` | Pass |
| AC-05 | Integration `test_ac05_query_precision` | Fail | Interim error | Pass |
| AC-06 | Integration and unit `test_ac06_crowded_first_window` (LIMIT 32 then 64) | Fail | Interim error; no LIMITs | Pass |
| AC-07 | Integration and unit `test_ac07_selective_filter` | Fail | Interim error | Pass |
| AC-08 | Unit `test_ac08_candidate_rounds`, six scripted cases | Fail: no LIMITs | Empty LIMIT sequence | Pass |
| AC-09 | Integration `test_ac09_omitted_and_unlimited_options` | Fail | Interim error | Pass |
| AC-10 | Unit `test_ac10_invalid_embedding`, ten inputs, no statement during the call, plus a valid control | Invalid part passes; control fails | Control failed | Pass |
| AC-11 | Integration `test_ac11_empty_results` | Fail | Interim error instead of `[]` | Pass |
| AC-12 | Integration `test_ac12_ac13_unusable_live_generation` (metadata, schema, model, dimension, table) | Pass through STORE-004 | Pass | Pass. No retrieval statement and schema unchanged |
| AC-13 | Same test (dropped index, `DISTANCE=COSINE`); `test_vector_index_lost_after_resolution`; unit `test_missing_vector_key_in_snapshot` | Resolution cases pass through STORE-004; post-resolution cases fail | Resolution cases passed; post-resolution searches returned scanned hits | Pass. No candidate statement |
| AC-14 | Integration and unit `test_ac14_failed_retrieval_statement`, rounds 1 and 2; integration `test_canceled_retrieval_statement` | Fail: no `db_error`; canceled rounds return stale rows | `db_error` missing; canceled rounds gave `[]` and partial hits | Pass. Safe message, `db_error`, backend, generation, rollback |
| AC-15 | Unit `test_ac15_invalid_retrieved_row`, seven rows, plus a valid control | Fail at control | Control failed | Pass |
| AC-16 | Integration `test_ac16_safe_sql_values`; unit `test_ac16_post_types_stay_out_of_sql` | Fail | Interim error | Pass. The type never appears in SQL and the vector is a prepared literal |
| AC-17 | Integration `test_ac17_site_and_generation_isolation` | Fail | Interim error | Pass |
| AC-18 | Integration `test_ac18_explicit_staging_strategy` | Fail | Interim error | Pass |
| AC-19 | Integration `test_ac19_consistent_read_across_rounds` (second connection commits after round 1) | Fail | No round ran, so no replacement | Pass |
| AC-20 | `MariaDBVectorWordPressSearchTest::test_ac20_wordpress_ranking`, `test_ac20_wordpress_fallback` on the MariaDB WordPress install | Ranking fails; fallback lacks `db_error` | Keyword-only results; `db_error` missing | Pass. Manual QA on a real site pending |
| AC-21 | `MariaDBVectorSearchBenchmarkTest` (slow) | Recorded only | Interim error at first search | See measurements |
| AC-22 | Integration `test_open_caller_transaction_is_left_uncommitted` (search and export); unit `test_open_caller_transaction_is_not_committed` | Fail: the caller's transaction is committed | Transaction closed and the insert kept | Pass. Transaction still open; rollback removes the row |

## AC-21 measurements

Pending.
