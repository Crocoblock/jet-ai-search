# SEARCH-005 acceptance record

## Runs

The standalone suite used PHP 8.5.7, PDO SQLite 3.53.2, and PHPUnit 9.6.39. WordPress ran with a separate 7.1.5 test checkout, fixture URLs, and the disposable MySQL 9.7.4 server at 127.0.0.1:13309. The integration and benchmark databases were jet_ai_search_005_ms_tests and jet_ai_search_005_bench_tests, respectively. The fixtures used private temporary SQLite directories and precomputed embeddings.

Commands below use the repository's disposable connection defaults. Set JET_AI_SEARCH_TEST_DB_NAME to the indicated test database for each WordPress command.

~~~sh
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap tests/sqlite-unit/bootstrap.php tests/sqlite-unit
WP_MULTISITE=1 vendor/bin/phpunit --do-not-cache-result --group search-005 --exclude-group slow
vendor/bin/phpunit --do-not-cache-result --group slow --filter SqliteBucketsSearchBenchmarkTest
~~~

Against unchanged production, the standalone run reported 43 tests, 12,470 assertions, 34 expected failures, and two cases skipped because the SQLite schema rejects the corrupt value. WordPress reported one pass and four expected failures across five cases. The benchmark preflight failed on the interim error in all three datasets. The first sandboxed WordPress and benchmark attempts could not connect to the verified loopback server. Both ran after approval for loopback access.

The second-fragment-read fault now uses the full 5,000-fragment AC-09 fixture. The benchmark clears the stock connection’s retained query result before measuring SQLite memory. The affected tests were rerun against an isolated copy of the original production code. The second-read fault was still unreachable and all three benchmark preflights still returned the interim error.

A diff review added storage-class cases for a numeric BLOB post ID, a BLOB post type, and a TEXT embedding. The original production snapshot reached no candidate reads. The first retrieval implementation returned hits for all three. The accepted implementation checks the SQLite storage classes during the primary-key read.

The 100,000-fragment run applied a post ID index to its disposable stock table during seeding to speed per-post replacement. The harness now builds this fixture index before seeding. The 1,000-fragment setup recheck passed. The index is dropped with the scratch table.

## Criteria

| Criterion | Test and entry point | Expected baseline | Observed baseline | Final result |
| --- | --- | --- | --- | --- |
| AC-01 | Standalone worker resolves the live strategy in a fresh process and searches 50 persisted self-queries. | Interim error | First self-query returned the interim error. | Pass |
| AC-02 | Standalone search compares 316 ordered bucket bindings and exact hits. The WordPress stock control uses the same probe fixture. | Interim error on SQLite. Exact scan includes post 10. | SQLite returned the interim error. The exact scan returned post 10 at distance 0.25. | Pass |
| AC-03 | Standalone search checks full-radius completion at limits 1, 2, and 3. | Interim error | The prescribed hit lists were absent. | Pass |
| AC-04 | Standalone search checks closest distinct fragments, typed hits, numeric ties, and radius-zero completion. | Interim error | The shared fixture returned the interim error. | Pass |
| AC-05 | Standalone search exercises omitted, empty, any, named, and mixed types. | Interim error | The eligibility fixture returned the interim error. | Pass |
| AC-06 | Standalone search exercises equality, neighboring thresholds, zero, and negative thresholds. | Interim error | The cutoff fixture returned an error where an empty success was expected. | Pass |
| AC-07 | Standalone search exercises float32 rounding and negative underflow. | Interim error | The precision fixture returned the interim error. | Pass |
| AC-08 | Standalone search uses omitted threshold, omitted limit, and unlimited results. | Interim error | The defaults fixture returned the interim error. | Pass |
| AC-09 | Standalone search probes the oversized bucket at limits 0 and 10 and asserts the exact 4,096-key prefix. | Interim error before probing | No ranked candidate prefix was returned. | Pass |
| AC-10 | Standalone search pages overlapping memberships and checks the remaining budget and selected keys. | Interim error before paging | No ranked candidate set was returned. | Pass |
| AC-11 | Shared, oversized, and duplicate-membership cases inspect executed fragment reads. | No fragment reads | The interim error preceded the reads. | Pass |
| AC-12 | Standalone search explains the actual SQL on 1,000 rows with zero, one, and two types. | No retrieval statements | The search returned the interim error before any statement could be explained. | Pass |
| AC-13 | Standalone search checks a selective type filter with and without the eligible page. | Interim error | The selective filter fixture returned an error where an empty success was expected. | Pass |
| AC-14 | Standalone search checks an empty generation, a type with no eligible rows, and unprobed radius-three rows. | Interim error | The empty generation returned the interim error. | Pass |
| AC-15 | Standalone search submits each invalid embedding and checks the statement log. | Error with zero statements | All invalid inputs returned an error and the log stayed empty. | Pass |
| AC-16 | Standalone search damages already resolved generations. The storage suite also covers unusable generations before resolution. | Interim error without revalidation | All post-resolution mutations returned the interim error with an empty statement log. | Pass |
| AC-17 | Standalone search seeds corrupt and unprobed fragments. | Interim error before validation | No corrupt candidate was read and the unprobed control returned the interim error. | Pass. SQLite prevented the NULL embedding and zero ID variants. |
| AC-18 | Standalone search injects each statement failure and a busy code on BEGIN. | Injected faults remain unreachable | No injected execution point was reached. | Pass |
| AC-19 | Standalone ranking and failure cases check the transaction, options, SQL, and an independent write. | Dependent retrieval and fault cases fail | The success and injected-failure paths could not reach their release checks. | Pass |
| AC-20 | Standalone search pauses after radius zero for a second-process replacement or clear and compares snapshots. | Interim error before the writer barrier | Both scenarios returned the interim error. | Pass |
| AC-21 | Standalone search checks a punctuation-bearing type and typed parameters. | Interim error before lookup | The search returned the interim error. | Pass |
| AC-22 | Disposable multisite search resolves live strategies across two sites with retired and staging controls. | Interim error | Site A’s live strategy returned the interim error. | Pass |
| AC-23 | Disposable WordPress searches the explicit staging strategy and active index. | Interim error on both strategies | The staging result was the interim error. | Pass |
| AC-24 | Disposable WordPress calls the resolved strategy inside a caller-owned transaction. | WordPress SQL remains isolated. Ranked hits are absent. | WordPress captured zero queries and rolled back its scratch row. SQLite returned the interim error. | Pass |
| AC-25 | Disposable WP_Query exercises ranking, empty results, and failure with a forwarding strategy spy. | Options and error fallback work. Semantic ranking is unavailable. | The forwarded options and error fallback matched. The ranking query returned only the keyword match. | Automated checks pass. Installed-site smoke check pending by request. |
| AC-26 | Disposable benchmark runs both real strategies on the same corpus at all three sizes. | Interim error during valid SQLite preflight | All three preflights stopped at the interim error. | Pass. All three sizes and both filter modes recorded below. |

## Summary

SQLite search now selects candidates through indexed membership lookups and scores them in PHP from a single read snapshot. It caps candidate selection at 4,096 distinct fragments, reads up to 500 keys per batch, and applies the strict threshold and post limit to the ranked distinct hits. WordPress integration verifies active and staging isolation, keyword fallback, and operational error reporting.

| Verification | Result |
| --- | --- |
| Standalone SQLite | 46 tests, 48,226 assertions, two schema-rejected cases skipped |
| Disposable WordPress multisite | 5 tests, 20 assertions |
| SQLite retrieval benchmark | 3 cases, 18 assertions, 120 measured searches |
| SQLite storage regression | 100 tests, 400 assertions |
| MySQL 9 regression | 131 tests, 14,834 assertions |
| PHP syntax and diff review | All 17 changed or new PHP files passed php -l. git diff --check passed. |
| Installed-site AC-25 smoke check | Unrun by request |

The regression runs used the separate jet_ai_search_005_regression_tests database on the same disposable server.

~~~sh
vendor/bin/phpunit --do-not-cache-result --group sqlite-buckets --exclude-group slow
vendor/bin/phpunit --do-not-cache-result --exclude-group slow,mariadb-vector,sqlite-buckets,search-005
~~~

## Benchmark measurements

Each row uses five fixed queries, warmed once and measured four times per query. The exact reference uses the stock mysql_scan strategy on the same vectors. Filtered searches use the less common page type. Latencies cover traced SQLite retrieval, including SQLite statements and PHP ranking. Peak PHP memory includes the running WordPress fixture. Recall is informational.

| Fragments | Filter | Recall at 10 | p50 ms | p95 ms | Peak MiB | Searches at budget |
| ---: | --- | ---: | ---: | ---: | ---: | ---: |
| 1,000 | unfiltered | 0.820 | 8.30 | 14.06 | 47.62 | 0/20 |
| 1,000 | filtered | 0.360 | 19.05 | 99.82 | 47.63 | 0/20 |
| 10,000 | unfiltered | 0.420 | 13.18 | 25.70 | 47.71 | 0/20 |
| 10,000 | filtered | 0.640 | 5.81 | 6.35 | 47.72 | 0/20 |
| 100,000 | unfiltered | 0.400 | 793.56 | 2813.63 | 48.59 | 0/20 |
| 100,000 | filtered | 0.380 | 38.51 | 105.25 | 48.60 | 0/20 |

Each row below records four searches with identical candidate counts, lookup counts, stopping radius, and budget status.

| Fragments | Filter | Query | Searches | Candidates per search | Lookups per search | Stop radius | Budget reached |
| ---: | --- | ---: | ---: | ---: | ---: | ---: | --- |
| 1,000 | unfiltered | 1 | 4 | 46 | 52 | 1 | No |
| 1,000 | unfiltered | 2 | 4 | 27 | 52 | 1 | No |
| 1,000 | unfiltered | 3 | 4 | 37 | 52 | 1 | No |
| 1,000 | unfiltered | 4 | 4 | 38 | 52 | 1 | No |
| 1,000 | unfiltered | 5 | 4 | 40 | 52 | 1 | No |
| 1,000 | filtered | 1 | 4 | 24 | 316 | 2 | No |
| 1,000 | filtered | 2 | 4 | 15 | 316 | 2 | No |
| 1,000 | filtered | 3 | 4 | 30 | 316 | 2 | No |
| 1,000 | filtered | 4 | 4 | 21 | 316 | 2 | No |
| 1,000 | filtered | 5 | 4 | 26 | 316 | 2 | No |
| 10,000 | unfiltered | 1 | 4 | 91 | 4 | 0 | No |
| 10,000 | unfiltered | 2 | 4 | 108 | 4 | 0 | No |
| 10,000 | unfiltered | 3 | 4 | 128 | 4 | 0 | No |
| 10,000 | unfiltered | 4 | 4 | 77 | 4 | 0 | No |
| 10,000 | unfiltered | 5 | 4 | 108 | 4 | 0 | No |
| 10,000 | filtered | 1 | 4 | 22 | 4 | 0 | No |
| 10,000 | filtered | 2 | 4 | 27 | 4 | 0 | No |
| 10,000 | filtered | 3 | 4 | 29 | 4 | 0 | No |
| 10,000 | filtered | 4 | 4 | 15 | 4 | 0 | No |
| 10,000 | filtered | 5 | 4 | 33 | 4 | 0 | No |
| 100,000 | unfiltered | 1 | 4 | 1,711 | 4 | 0 | No |
| 100,000 | unfiltered | 2 | 4 | 1,118 | 4 | 0 | No |
| 100,000 | unfiltered | 3 | 4 | 1,216 | 4 | 0 | No |
| 100,000 | unfiltered | 4 | 4 | 1,263 | 4 | 0 | No |
| 100,000 | unfiltered | 5 | 4 | 2,671 | 4 | 0 | No |
| 100,000 | filtered | 1 | 4 | 419 | 4 | 0 | No |
| 100,000 | filtered | 2 | 4 | 259 | 4 | 0 | No |
| 100,000 | filtered | 3 | 4 | 292 | 4 | 0 | No |
| 100,000 | filtered | 4 | 4 | 318 | 4 | 0 | No |
| 100,000 | filtered | 5 | 4 | 665 | 4 | 0 | No |
