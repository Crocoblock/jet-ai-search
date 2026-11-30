# SEARCH-003 acceptance-test record

Native vector search now ranks the bound generation in one read-only snapshot. PHP scores bounded fragment pages. SQL uses native scores when its independent bounds certify the result and uses the PHP scan when a ranking decision remains uncertain. WordPress coverage exercises the existing ranking, visibility and keyword fallback behavior.

## Runs

The baseline and local verification used PHP 8.5.7, PHPUnit 9.6.39, WordPress 7.1.5 and MySQL Community 9.7.4 with the isolated `jet_search003_tests` database. The regular suite also used disposable MySQL 8.0.35 and MariaDB 10.11.20 for existing probes. The WordPress search cases supplied a controlled query embedding.

- Baseline and final regular run used `vendor/bin/phpunit --do-not-cache-result --filter 'Search|Retrieval|Capability|LiveGeneration'`. The filter matched all 91 regular tests through their namespaces. The baseline had 29 expected failures and 2,032 assertions. Each failure reflected the unavailable search stub, a missing read, or fallback behavior caused by that stub. All 91 regular tests passed after implementation, with 5,275 assertions.
- Benchmark baseline used `vendor/bin/phpunit --do-not-cache-result --group slow --filter NativeVectorSearchBenchmarkTest`. All three corpus sizes seeded successfully. Each warmup reached the unavailable search error, leaving zero timing samples.
- Focused verification used `vendor/bin/phpunit --do-not-cache-result --filter 'NativeVector(Search|Retrieval)Test|WordPressNativeSearchTest|CapabilityTest|LiveGenerationTest'`. All 43 tests passed with 3,643 assertions.
- Final slow run used `vendor/bin/phpunit --do-not-cache-result --group slow`. All four tests passed with 537 assertions, including the retrieval benchmark and the existing large-generation clear test.
- All 11 changed PHP files passed `php -l`. `git diff --check` passed.

**PHP** denotes an actual MySQL Community fixture. **SQL** denotes the ranking statement executed on Community with only the native distance expression replaced by controlled scores, plus scripted unit cases for the database boundary. Real native scoring is pending on a disposable MySQL AI or HeatWave server.

## Criteria

| Criterion | Test and entry point | Expected baseline | Observed baseline | Result |
| --- | --- | --- | --- | --- |
| AC-01 | Resolved search with prepared arguments observed and the shared `page` fixture | No ranking statement or hit | No `DISTANCE()` statement issued and the fixture search errored | SQL passed. One prepared ranking statement yielded post 30 and zero fragment reads |
| AC-02 | Direct search with false or absent capability | No byte reads or hits | No fragment read issued | Passed. Both capability states used byte reads without detection |
| AC-03 | Search the shared generation at limits three and two | Unavailable error | Both paths returned the stub error | PHP and SQL passed with exact typed hits and stable ID ties |
| AC-04 | Search selector matrix and an excluded closer fragment | Unavailable error | Both fixture searches returned the stub error | PHP and SQL passed, including duplicate fragments with different source types |
| AC-05 | Search below, at and above the distance threshold and with zero | Unavailable error | Threshold cases stopped at the stub error | PHP and SQL passed |
| AC-06 | Search with a query coordinate that rounds to the stored value and compare copied rows with the stock scan | Unavailable error | Precision fixture could not reach scoring. Stock scan returned the expected reference hits | PHP and SQL passed |
| AC-07 | Direct search with invalid embedding matrix, query spy and valid control | Invalid calls error without SQL. Valid control also errors | Invalid calls returned errors with no SQL. Valid control returned the stub error | Passed in both routing states |
| AC-08 | Search an empty live table and an empty eligibility set | Empty result absent | Empty table returned the stub error | PHP and SQL passed. Capability record was preserved |
| AC-09 | Search the 502-fragment fixture while tracing page keys | No pages or hits | No hits. First search returned the stub error | PHP passed. Pages held 500 and 2 keys in order. Code review confirmed one retained fragment page and one best score per post |
| AC-10 | Fresh active registry resolution with live, staging, retired and second-site fixtures | No live hits | Site A resolved generation 2 but returned the stub error | PHP and SQL passed |
| AC-11 | Resolve unavailable live generations and compare tables before and after search | Error with no DDL | All five fixtures returned an error and preserved the table inventory | Passed |
| AC-12 | Search a real short vector and inject malformed or non-finite bytes | Generic error, including when corrupt data is excluded | Direct unit cases reached no byte reads. Filtered real-row case also errored | PHP and SQL passed with no partial hits |
| AC-13 | Inject failure on the second PHP page after a qualifying first page | No pages. Capability retained | First search returned the stub error before the injected failure could run | PHP passed. No partial hits and capability retained |
| AC-14 | Fail the ranking statement on fake and disposable connections | Ranking absent. Capability retained | No ranking statement reached either injector | Needs re-run: the failure now falls back to PHP and saves `distance: false` with `ranking_failed: true`. Earlier run passed the old contract |
| AC-15 | Search with a literal type containing SQL punctuation and resolve with an unsafe prefix | Prefix rejected. Literal retrieval absent | Prefix guard passed with no SQL. Real-row search stopped at the stub | PHP and SQL passed |
| AC-16 | Anonymous `WP_Query` through JetSearch with inclusion and password restrictions and an interleaved keyword query | No ranked results | Ranked call returned no posts | Passed. Results were `[20, 10]` and the separate query matched its own keyword |
| AC-17 | Real WordPress queries for failed, empty and disjoint retrieval | Error fallback works. Empty and disjoint outcomes absent | Keyword match survived. Second query still emitted a failure | Passed for all three outcomes |
| AC-18 | Timed `search()` calls at three corpus sizes | No successful samples | Three seeded generations reached the stub error in warmup | PHP measured below. Native SQL measurements pending |
| AC-19 | Separate searches with omitted threshold and omitted limit | Unavailable error | Both default fixtures stopped at the stub error | PHP and SQL passed |
| AC-20 | Seed compatible native bytes and copy a stock export, then compare hits and rows | Rows available. Hits absent | Stock scan returned both expected hits. Native search returned the stub error | PHP and SQL passed. Live rows stayed byte-for-byte unchanged |
| AC-21 | Fail ranking, resolve afresh and exercise current and stale records | Existing reuse and redetection pass. Failure-triggered refresh absent | Current and stale tests passed. Failure-triggered test issued no ranking statement | Needs re-run: a fresh resolution now reuses the disabled record without detection. Earlier run passed the old contract |
| AC-22 | Inject PHP and SQL retrieval failures and inspect errors | Raw failure injection never reached | Stub handled calls before either injected statement | Passed. The display message was safe and diagnostics stayed in error data |
| AC-23 | Capture live strategy inputs from regular and JetSearch `pre_get_posts` calls | Arguments correct | Both calls supplied the expected embedding, types, threshold and limit | Passed |
| AC-24 | Observe the failure action and last error across failed and successful WordPress calls | First failure recorded. Second call also errors | Error was exposed and action fired. The next call fired it again | Passed. Successful empty retrieval cleared the error without a new action |
| AC-25 | Search live and explicit staging strategies | Both searches unavailable | Active live search stopped at the stub | Passed. Active selection returned the live hit and the explicit target returned the staging hit |
| AC-26 | WordPress search with saved zero and an eleven-post page | Setting persisted. Ranked hits absent | Both queries returned no ranked posts | PHP and SQL passed with all eleven posts. Saved limit remained zero |
| AC-27 | Commit a replacement or clear between real PHP search pages | No first page or snapshot result | Search errored before the observer could run | PHP passed with pre-commit in-flight hits and post-commit later results |
| AC-28 | Search the boundary vectors at both thresholds and limits, including forced native ties | Exact hits absent | Both paths stopped at the stub error | PHP and controlled SQL passed. Actual native scores and ranking verification pending |

## Retrieval latency

The benchmark timed successful calls with four precomputed vectors, twenty samples per size and path, a threshold of 0.5, and a limit of ten. It reports nearest-rank percentiles. Query embedding and fixture setup were outside the timed interval.

| Eligible fragments | MySQL Community PHP p50 / p95 | Native SQL p50 / p95 |
| ---: | ---: | ---: |
| 1,000 | 125.25 / 254.77 ms | Pending |
| 10,000 | 1,584.29 / 2,163.19 ms | Pending |
| 100,000 | 21,151.25 / 22,920.22 ms | Pending |

The PHP scan fetched 60, 420 and 4,020 fragment pages across the 20 measured calls at the three sizes. The 100,000-fragment p95 was 22.92 seconds in this environment.

## Pending verification

- Run the native integration cases and benchmark through a disposable MySQL AI or HeatWave instance using the opt-in in [the test guide](README.md#native-retrieval-verification). This will verify actual `DISTANCE()` behavior on ordinary generation tables, record native boundary scores, and produce SQL p50 and p95.
- Installed-site smoke check remains unrun. On an explicitly authorized WordPress site with a configured API key and an active native generation, fetch a fixture post type and verify semantic ranking. Temporarily set strictness to zero and verify a visible keyword match. This sends fixture text and queries to the configured embedding provider and writes test embeddings and the temporary setting. Restore strictness and remove the fixture posts and their indexed fragments after the check.
