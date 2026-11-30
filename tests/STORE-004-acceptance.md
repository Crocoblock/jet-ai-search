# STORE-004 acceptance record

## Runs

The baseline ran against unchanged production code with PHP 8.5.7, PHPUnit 9.6.39, WordPress 7.1.5 and disposable MariaDB 11.8.10 at `127.0.0.1:13310` using `jet_ai_search_mariadb_tests`. Unsupported-server fixtures used MySQL 9.7.4 at port 13309 and MariaDB 10.11.20 at port 13308. The processes used a fresh data directory under `/private/tmp`. The WordPress test checkout used `example.org` and the search fixture used a controlled embedding.

With `JET_AI_SEARCH_TEST_MARIADB_VECTOR=1`, `JET_AI_SEARCH_TEST_DB_HOST=127.0.0.1:13310` and `JET_AI_SEARCH_TEST_DB_NAME=jet_ai_search_mariadb_tests`:

```sh
vendor/bin/phpunit --group mariadb-vector --exclude-group slow
vendor/bin/phpunit --group slow --filter MariaDBVectorClearVolumeTest
```

The regular baseline produced 45 expected assertion failures across 119 assertions. The volume baseline produced one expected assertion failure across three assertions. Each failed at the behavior's registration boundary. No cases failed during setup or errored after the servers and PHPUnit ran in the same session.

MariaDB quotes the `DISTANCE` name and value in `SHOW CREATE TABLE`. The DDL assertion was corrected for that syntax and both baselines were rerun before implementation.

A supplemental AC-07 case checks a rebuilt vector key that inherits its metric. `vendor/bin/phpunit --filter test_ac07_readiness_with_an_inherited_vector_index_metric` ran on the same server with a separate `jet_ai_search_mariadb_metric_tests` database. An unchanged production checkout failed at adapter registration. The first implementation failed at Euclidean readiness as expected for the explicit-only check. After adding metric verification for inherited defaults, the regular acceptance command passed on that database with **46 tests and 3,764 assertions**.

The lifecycle assertions were strengthened to compare all saved options, including non-autoloaded values, check that failed preparations retain tables already created, and refuse a second activation of a live target. `vendor/bin/phpunit --filter MariaDBVectorLifecycleTest` ran with the same metric test database. The unchanged production checkout had 19 expected registration failures. The final implementation passed **19 tests and 932 assertions**.

The MariaDB volume command passed **one test and 384 assertions** in 19 minutes and 7 seconds on `jet_ai_search_mariadb_tests`. The disposable server's InnoDB buffer pool was increased from 128 MiB to 512 MiB during fixture loading. Vector settings stayed at their defaults. The run verified the explicitly configured index and clear path. The regular run verified the subsequent addition for indexes that inherit their metric.

The MySQL regression run used the same PHP, PHPUnit and WordPress versions with the disposable `jet_ai_search_tests` database on MySQL 9.7.4. `vendor/bin/phpunit --exclude-group slow,mariadb-vector` passed **92 tests and 5,095 assertions**. `vendor/bin/phpunit --group slow --exclude-group mariadb-vector --filter ClearVolumeTest` passed **one test and 356 assertions** in a separate disposable `jet_ai_search_slow_tests` database.

## Criteria

| Criterion | Test and entry point | Expected baseline | Observed baseline | Final result |
| --- | --- | --- | --- | --- |
| AC-01 | Default registry admin snapshot | Row unimplemented | Row marked unimplemented | Pass |
| AC-02 | Fresh MariaDB `probe()` with minimum effective grants | Adapter missing | Registered lifecycle assertion failed | Pass |
| AC-03 | Ordered probe with real and scripted failures | Adapter missing | Probe registration assertions failed | Pass |
| AC-04 | Scripted server info through probe | Adapter missing | Probe registration assertions failed | Pass |
| AC-05 | Damaged live probe and strategy operations | Live backend missing | Registered lifecycle assertion failed | Pass |
| AC-06 | Prepare and inspect table, index, metadata and source | Lifecycle missing | Registered lifecycle assertion failed | Pass |
| AC-07 | Readiness after population and each damage case | Lifecycle missing | Registered lifecycle assertions failed | Pass |
| AC-08 | Prepare failure injection, state, and successful retry | Lifecycle missing | Registered lifecycle assertions failed | Pass |
| AC-09 | Refused and successful activation, rollback and fresh resolution | Lifecycle missing | Registered lifecycle assertions failed | Pass |
| AC-10 | Replace and export exact fragments with new row IDs | Strategy missing | Registered lifecycle assertion failed | Pass |
| AC-11 | 20 races between two writer processes | Strategy missing | Registered lifecycle assertion failed | Pass |
| AC-12 | Whole-replacement validation through strategy and SQL log | Strategy missing | Strategy and lifecycle registration assertions failed | Pass |
| AC-13 | Failure on second insert with exact rollback | Strategy missing | Registered lifecycle assertion failed | Pass |
| AC-14 | Empty replacement and repeated deletion | Strategy missing | Registered lifecycle assertion failed | Pass |
| AC-15 | Distinct counts, empty result and query failure | Strategy missing | Registered lifecycle assertion failed | Pass |
| AC-16 | Clear, reuse, query failure and 100,000 fragments | Strategy missing | Registered lifecycle assertions failed in both runs | Pass in regular and volume runs |
| AC-17 | Cursor export and exact float32 round trip | Strategy missing | Registered lifecycle assertion failed | Pass |
| AC-18 | NULL and malformed stored values fail whole batch | Strategy missing | Registered lifecycle assertion failed | Pass |
| AC-19 | Export during independent writer commits | Strategy missing | Registered lifecycle assertion failed | Pass |
| AC-20 | Live, staged, and second-site strategy isolation | Strategy missing | Registered lifecycle assertion failed | Pass |
| AC-21 | Prepared text byte round trip and rejected unsafe prefix | Strategy and probe missing | Probe and lifecycle registration assertions failed | Pass |
| AC-22 | Safe messages and private data in failure tests | MariaDB diagnostics missing | Probe, strategy and lifecycle registration assertions failed | Pass |
| AC-23 | Prepare while older populated generations exist | Lifecycle missing | Registered lifecycle assertion failed | Pass |
| AC-24 | Stock batch export copied through target and activated | Target lifecycle missing | Source seeded, then registered lifecycle assertion failed | Pass |
| AC-25 | Direct search and real WordPress keyword fallback | Backend-specific error missing | Strategy and lifecycle registration assertions failed | Pass |

## Summary

All 25 criteria passed. The MariaDB adapter provisions and verifies isolated Euclidean vector generations. It supports atomic replacement, consistent migration export and bounded clear through the shared strategy. WordPress keeps keyword results for this backend while native semantic retrieval is pending.

PHP syntax checks passed for all changed PHP files. Shell syntax and `git diff --check` passed. The disposable servers were stopped. Installed-site smoke checks and the optional native retrieval benchmark were unrun.
