# API-002 acceptance record

## Runs

PHP 8.5.7, PHPUnit 9.6.39, a separate WordPress 7.1.5 test checkout, the disposable MySQL 9.7.4 server at 127.0.0.1:13309 (WordPress install, `mysql_scan`, `mysql_vector`, `sqlite_buckets`) and MariaDB 11.8.10 at 127.0.0.1:13310 (`mariadb_vector`). Embedding requests went through the plugin's real `Open_AI` → `WP_Http_Curl` transport, redirected by the `http_api_curl` action to the loopback fake provider (`tests/bin/fake-embeddings.php`). It records each request body and answers with deterministic bag-of-words vectors of the requested `dimensions`, or with a scripted wrong length, failure or delay.

~~~sh
vendor/bin/phpunit --do-not-cache-result --group api-002
JET_AI_SEARCH_TEST_MARIADB_VECTOR=1 JET_AI_SEARCH_TEST_DB_HOST=127.0.0.1:13310 JET_AI_SEARCH_TEST_DB_NAME=jet_ai_search_mariadb_tests vendor/bin/phpunit --do-not-cache-result --group api-002
~~~

Against unchanged production code, the MySQL run reported 46 cases with 44 expected failures. The MariaDB run reported 11 cases with 11 expected failures. AC-06 passed, because the nonce and capability checks already existed. AC-30 passed on `mysql_scan`, which did not check vector lengths. Both stay as regression checks. The baseline ready `mysql_scan` search ran 1 query.

Two harness defects were fixed before the baseline: `$wpdb` error HTML leaked into dispatched JSON responses, and WordPress writing its nonce salts on first use tripped the AC-03 no-write check. After the baseline, five more were fixed:

- **Stop signal.** The test stop signal became an `Error`, so `dispatch_fetch`'s `catch ( Exception )` no longer sent a second response.
- **Fetchable pages.** Pages became fetchable in the worker. Stock WordPress registers pages as not publicly queryable, so `Data::get_fetchable_post_types()` omits them, but the spec's fixtures index pages.
- **Semantic queries.** Semantic checks query a post's own phrase ("banana smoothie recipe"), because `sqlite_buckets` retrieval is approximate (SEARCH-005) and can miss a one-word query at cosine 0.63.
- **Cached state.** `reset()` builds a fresh registry, and `fetch()` drops the cached post counts.
- **AC-22 step response.** AC-22 reads the failure from the step's `last_switch_error`, because STORE-001 step responses always succeed. I had misread the response shape.

None of these changes the outcome a criterion requires. Each case's recorded baseline failure comes before the corrected step, so those failure points stand. The original production files could not be restored separately from uncommitted work in progress, so the corrected tests were not rerun against unchanged code.

The browser checks used a disposable WordPress copy served by `php -S` on 127.0.0.1:18089, with the `jet_ai_search_ui_tests` database on the MySQL 9 server. A must-use fixture plugin set the fixture administrator's auth cookie on loopback and redirected embeddings to the fake provider. No other installation was touched.

Final runs: MySQL OK (48 tests, 192 assertions). MariaDB OK (11 tests, 44 assertions). The existing suites are listed under Regression checks.

## Review follow-up

A code review found ten gaps, all fixed. Each fix has a regression case, a browser check or both:

| Review comment | Fix | Check |
| --- | --- | --- |
| Record used the global connection | The `mysql_scan` record is read and written through the index's own `$wpdb`. The option cache is used only on the global connection. | `review-fixes`: bound prefix keeps its own record. `ScanCallerTransactionTest`, `NativeVectorRetrievalTest` pass. |
| Clear could interleave with a replacement | Per-table named lock around validation through commit, and around truncate and record delete | `review-fixes`: Clear waits while another connection holds the lock |
| A cleared switch target failed readiness | An unbound `mysql_scan` target is ready; only a different recorded D fails | `review-fixes` |
| Re-promotion after a crash | `activate_target()` succeeds for the job's own target once it is live and latest, in all three generation backends | `review-fixes` (`mysql_vector`); `MariaDBVectorLifecycleTest` |
| Settings save raced job creation | Pending check and save, and dimension read and job insert, share `Switch_Job::with_dimension_lock()` with fresh reads | `review-fixes`: a save waits for the lock |
| Stale re-index preselection | `data.dispatch_stats`; the selector refreshes counts and uses the last saved auto-fetch types | Browser: a type fetched and a type enabled on the same page are preselected |
| Corrupt first post offered recovery | Enable's preflight reports a post-specific read error as the copy error | `enable-copy`: corrupt lowest-ID post |
| Fetch while unavailable | `data.dispatch_fetch` refuses unless the status is `ready` | `fetch-unavailable` |
| Warning missing after the first fetch | Fetch completion refreshes counts and the snapshot | Browser: warning shown after the first fetch, without a reload |
| Loose scope validation | Every scope entry must be a fetchable post-type string before deduplication | `reindex-start`: `[ "post", true ]` rejected |

Existing tests changed with the contract:

- `LiveGenerationTest` now treats an unsupported D (300), not an allowed D other than the setting, as unusable.
- `MariaDBVectorLifecycleTest` expects re-activating a live latest target to succeed.
- Fixtures that bind `mysql_scan` to their own prefix (`ScanCallerTransactionTest`, `NativeVectorRetrievalTest`, the MariaDB copy fixture, the SQLite search benchmark) create that site's options table.
- The SQLite search spy forwards `get_dimension()` and `is_complete()`.

## Criteria

| Criterion | Test and entry point | Expected baseline | Observed baseline | Final result |
| --- | --- | --- | --- | --- |
| AC-01 | Browser: control options in order. `snapshot`: `JetAISearchData.embedding.options`. | Fail: no control, no `embedding` key | Snapshot case failed earlier, on 1536 stored vectors | Pass (PHPUnit, browser) |
| AC-02 | `settings-fresh`: resolver, page data, first fetch body. Browser: control shows 512. | Fail: no resolver, no `dimensions` | `Data::get_embedding_dimension()` missing | Pass |
| AC-03 | `settings-legacy`: resolves 1536, no writes, save stores 1536. `legacy` per backend: status `ready`, search sends 1536 and ranks. | Fail | Resolver missing. No `embedding` snapshot on every backend | Pass, 4 backends |
| AC-04 | `settings-validation`: each invalid value through `settings.dispatch_update`, then `"768"` and `768`. | Fail | Invalid value saved (no stored dimension) | Pass |
| AC-05 | `settings-pending`: pending switch and re-index states. | Fail | Dimension change accepted during a switch | Pass |
| AC-06 | `settings-unauthorized`: invalid nonce, subscriber. | Pass (existing checks) | Pass | Pass |
| AC-07 | Browser: warning directly under the control with the exact text, no request, hidden on revert, absent with an unbound `mysql_scan` index. | Fail: no control | Not run; no control existed | Pass (browser) |
| AC-08 | `mismatch` save response (`reindex_required`, 512, 1024). Browser: notice and button, disabled Fetch with explanation, both Update Settings buttons, after reload. | Fail | Every backend failed on 1536 stored vectors | Pass, 4 backends; browser pass |
| AC-09 | `mismatch-restore` per backend. Browser: notice removed, Fetch re-enabled. | Fail | Failed on 1536 stored vectors | Pass, 4 backends; browser pass |
| AC-10 | `transport-dimensions`: fetch, auto-fetch save, search bodies at each D. | Fail | `dimensions` omitted at 256 | Pass |
| AC-11 | `transport-wrong-length`: exact message, index unchanged, search fallback. | Fail | Wrong-length response accepted | Pass |
| AC-12 | `roundtrip-768` per backend: `dimensions: 768`, `search()` gets 768 numbers. | Fail | 1536 vectors stored | Pass, 4 backends |
| AC-13 | `mismatch-search` per backend: front-end and `is_ai`, no request, no `search()`, one `jet_ai_search_reindex_required`, keyword results. | Fail | Failed on 1536 stored vectors | Pass, 4 backends |
| AC-14 | `mismatch-fetch` per backend. | Fail | Failed on 1536 stored vectors | Pass, 4 backends |
| AC-15 | `mismatch-autofetch` per backend. | Fail | Failed on 1536 stored vectors | Pass, 4 backends |
| AC-16 | `mismatch-admin` per backend: probe, counts, 512 vectors, Clear, status after Clear. | Fail | Failed on 1536 stored vectors | Pass, 4 backends |
| AC-17 | `unreadable` (`mysql_vector`, live metadata row deleted). | Fail | Failed on 1536 stored vectors | Pass |
| AC-18 | `reindex-start`: rejections write no job; the valid job's fields; status `reindexing`. | Fail | Failed on 1536 stored vectors | Pass |
| AC-19 | `reindex` per backend: indexed set, 256 vectors, `get_dimension()`, status, active ID, search at 256, retired 512 generation present. | Fail | No `embedding` snapshot | Pass, 4 backends; browser completion pass |
| AC-20 | `reindex` per backend: search during the second batch. | Fail | No `embedding` snapshot | Pass, 4 backends |
| AC-21 | `reindex` per backend: edit, new page, trash, new post without auto-fetch, during the job. | Fail | No `embedding` snapshot | Pass, 4 backends |
| AC-22 | `reindex-failure` per backend: provider fails on batch 2, error kept, status, incomplete reason on `mysql_scan`, 512 generation live, retry completes. `reindex`: progress text. Browser: reload mid-job resumes "Re-indexing at 512 dimensions: 10 of 32 posts". | Fail | No `embedding` snapshot | Pass, 4 backends; browser pass |
| AC-23 | Browser: selector preselects Posts, Products (indexed) and Pages (auto-fetch); confirm disabled with none checked. | Fail: no button | Not run; no button existed | Pass (browser) |
| AC-24 | `enable-mismatch` (`mysql_scan` to `sqlite_buckets`). Browser: Enable opens the rebuild selector without a request. | Fail | Failed on 1536 stored vectors | Pass; browser pass |
| AC-25 | `enable-copy` to each generation backend: no request, generation at 512; a 511-number row fails with the copy error naming the post. | Fail | Failed on 1536 stored vectors | Pass, 3 backends |
| AC-26 | `scan-record`: record, rejected write before SQL, legacy 1536 without writes, Clear, two-process race. | Fail | No record written | Pass |
| AC-27 | `native-dimensions` (`mysql_vector`): DDL, metadata and round trip at each D; mismatched live generation; job readiness. | Fail | Metadata 1536 at 256 | Pass |
| AC-28 | `native-dimensions` (`mariadb_vector`), plus one Euclidean vector index. | Fail | Metadata 1536 at 256 | Pass |
| AC-29 | `sqlite-dimensions`: metadata, 48 planes of 4 × D bytes, BLOBs; mismatched generation usable; D 300 and short planes unusable. | Fail | Metadata 1536 at 256 | Pass |
| AC-30 | `ranking` on `mysql_scan` and `mysql_vector`, 256 compared with 1536. | Fail on `mysql_vector` | `mysql_vector` could not store 256; `mysql_scan` passed | Pass, both |
| AC-31 | `snapshot` (`mysql_vector`): keys and values in all four statuses; re-index `pending.kind`. | Fail | Failed on 1536 stored vectors | Pass |
| AC-32 | `cost`: queries for a ready `mysql_scan` search with its record, against the baseline 1; no request while `reindex_required`. | Baseline count; request in mismatch | 1 query; the mismatch search still embedded | Pass (at most 2) |

## Regression checks

| Check | Result |
| --- | --- |
| `vendor/bin/phpunit --exclude-group api-002` (MySQL 9) | 327 tests, 66 skipped. 7 failures in the full run. 6 were fixed and rerun individually; passing on rerun: `LiveGenerationTest`, `SqliteBucketsSearchWordPressTest`, `ScanCallerTransactionTest`, `NativeVectorRetrievalTest`, and `SqliteBucketsSearchBenchmarkTest` in the slow group. Still failing: `SqliteBucketsTest` `wp-transaction`, from uncommitted `Coordinated_Index` work. API-002 did not change it. The full suite was not rerun after these fixes. |
| `--group mariadb-vector --exclude-group slow` (MariaDB 11.8) | OK: 79 tests |
| `--filter MariaDBVectorSearchTest` | OK: 31 tests |
| SQLite standalone suite | OK: 46 tests, 2 skipped as in the SEARCH-005 record |
| `php tests/bin/switch-job-harness.php .` | All passed |
| `php -l` on every changed PHP file | Clean |
| `npx webpack --mode production` (assets) | Compiled |
