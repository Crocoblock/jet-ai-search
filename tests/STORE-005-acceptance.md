# STORE-005 acceptance record

## Runs

PHP 8.5.7, PDO SQLite 3.53.2, and PHPUnit 9.6.39 ran the standalone cases. The WordPress cases used a temporary WordPress 7.1.5 checkout and the repository's disposable MySQL 9.7.4 process at `127.0.0.1:13309`. The integration database was `jet_ai_search_store005_tests`. The volume and HTTP checks used a separate disposable database in final verification. The WordPress search case supplies a deterministic embedding in-process.

```sh
vendor/bin/phpunit --no-configuration --bootstrap tests/sqlite-unit/bootstrap.php tests/sqlite-unit
vendor/bin/phpunit --group sqlite-buckets --exclude-group slow
vendor/bin/phpunit --group slow --filter SqliteBucketsClearVolumeTest
php tests/bin/sqlite-http.php apache
php tests/bin/sqlite-http.php nginx
```

The unchanged production baseline reported five standalone assertion failures, 99 WordPress assertion failures, and one volume assertion failure. The descriptor row was unimplemented. Every other PHP case stopped at the missing registered lifecycle. Both HTTP checks stopped at the same failure while building a populated public generation, before any HTTP request. The first sandboxed integration attempt could not connect to the disposable database. The baseline ran after approval for loopback access.

A focused run exposed two harness issues. PHPUnit lazily loaded assertions after `open_basedir` was tightened, and the second-site fixture reused a WordPress option cache. The harness now loads those assertions before restriction and flushes cache when switching fixture prefixes. The lifecycle case also checks readiness after 1,000 writes, and a staging protection case checks the three damage variants directly. The five affected cases were rerun with unchanged production code and failed at the missing lifecycle as expected.

```sh
vendor/bin/phpunit --group sqlite-buckets --exclude-group slow --filter 'with data set "(open-basedir-outside|open-basedir-inside|isolation|lifecycle|protection-staging)"'
```

## Criteria

| Criterion | Test and entry point | Expected baseline | Observed baseline | Final result |
| --- | --- | --- | --- | --- |
| AC-01 | Standalone `descriptor_from_registry_snapshot` with default and custom uploads paths | Row unimplemented | Row unimplemented | Pass |
| AC-02 | `probe-private` snapshots files and plugin options | Probe missing | Lifecycle not registered | Pass |
| AC-03 | `probe-public` checks no uploads creation or option writes | Probe missing | Lifecycle not registered | Pass |
| AC-04 | `probe-*` and standalone missing-driver and uploads error fixtures | Probe missing | Lifecycle not registered | Pass |
| AC-05 | `canonical-*` calls `probe()` with overlapping roots, aliases, and precedence ties | Probe missing | Lifecycle not registered | Pass |
| AC-06 | `damage-live-*` checks the probe, fresh strategy, and all six operations | Live strategy missing | Lifecycle not registered | Pass |
| AC-07 | `lifecycle` prepares two generations and inspects file mode, schema, metadata, planes, and the stock source | Prepare missing | Lifecycle not registered | Pass |
| AC-08 | `protected` prepares a public generation and refuses incompatible paths | Prepare missing | Lifecycle not registered | Pass |
| AC-09 | `lifecycle`, `damage-staging-*`, and `protection-staging` check readiness and failure ordering | Readiness missing | Lifecycle not registered | Pass |
| AC-10 | `failure-boundary`, `activation`, and standalone `prepare_faults` verify provisioning failure and retry | Prepare missing | Lifecycle not registered | Pass |
| AC-11 | `activation` and damaged staging fixtures check activation, state saves, and file retention | Activation missing | Lifecycle not registered | Pass |
| AC-12 | `protection-*` checks probe and fresh strategy behavior with missing or incompatible files | Probe and live binding missing | Lifecycle not registered | Pass |
| AC-13 | `operations` repeatedly replaces one post and checks row keys and memberships | Strategy missing | Lifecycle not registered | Pass |
| AC-14 | `operations` installs known planes and verifies stored codes and magnitudes | Strategy missing | Lifecycle not registered | Pass |
| AC-15 | `race` synchronizes two writers twenty times and inspects the winning set | Strategy missing | Lifecycle not registered | Pass |
| AC-16 | `validation` and standalone statement tracing check complete validation before write | Strategy missing | Lifecycle not registered | Pass |
| AC-17 | `rollback` rejects fragment and membership inserts with real SQLite triggers | Strategy missing | Lifecycle not registered | Pass |
| AC-18 | `locking` uses an independent writer. Standalone `full_disk_preserves_the_previous_rows` limits SQLite pages | Strategy missing | Lifecycle not registered | Pass |
| AC-19 | `operations` replaces with an empty set and deletes the same post twice | Strategy missing | Lifecycle not registered | Pass |
| AC-20 | `operations` and `rollback` check distinct counts, empty counts, and a failed count query | Strategy missing | Lifecycle not registered | Pass |
| AC-21 | `operations`, `rollback`, and the slow volume test check clear, rollback, reuse, and 100,000 fragments | Strategy missing | Lifecycle not registered | Pass |
| AC-22 | `export` compares each page and cursor, including exact float32 embeddings | Strategy missing | Lifecycle not registered | Pass |
| AC-23 | `corrupt-*` verifies the whole batch fails and identifies post 8 | Strategy missing | Lifecycle not registered | Pass |
| AC-24 | `snapshot` compares twenty complete pages with concurrent replacements and measured commits | Strategy missing | Lifecycle not registered | Pass |
| AC-25 | `isolation` compares two sites and an independent staging file | Live and staging strategies missing | Lifecycle not registered | Pass |
| AC-26 | `binding` round-trips arbitrary text bytes and rejects invalid path tokens | Adapter missing | Lifecycle not registered | Pass |
| AC-27 | Shared assertions verify safe messages and private error data in referenced failures | Diagnostics missing | Lifecycle not registered | Pass |
| AC-28 | `older-files` prepares a fresh target and checks hashes and states of earlier files | Prepare missing | Lifecycle not registered | Pass |
| AC-29 | `stock-copy` copies real `mysql_scan` batches and checks the activated index | SQLite target missing | Lifecycle not registered | Pass |
| AC-30 | Standalone statement tracing and `wp-search` verify the error and keyword fallback | Backend-specific search error missing | Lifecycle not registered | Pass |
| AC-31 | `wp-transaction` records WordPress SQL and confirms the caller can roll back | Strategy missing | Lifecycle not registered | Pass |
| AC-32 | Apache loopback HTTP harness requests the public generation file and folder | Fixture cannot provision | Lifecycle not registered before HTTP | Pass |
| AC-33 | `open-basedir-*` checks excluded, in-scope missing, and unrestricted missing paths | Probe missing | Lifecycle not registered | Pass |
| AC-34 | Nginx loopback HTTP harness checks the exposed control and then installs the descriptor rule | Fixture cannot provision | Lifecycle not registered before HTTP | Pass |
| AC-35 | `relocation-*` exercises a private copy, a private alias, and an uploads move | Probe and strategy missing | Lifecycle not registered | Pass |

## Summary

The adapter provisions and verifies site-specific WAL generations, writes fragments and memberships atomically, and exports complete post sets. WordPress retains keyword search while SQLite semantic retrieval is pending.

All 35 criteria passed on disposable fixtures.

| Verification | Result |
| --- | --- |
| Standalone SQLite | 6 tests, 337 assertions |
| Disposable WordPress integration | 100 tests, 400 assertions |
| Large clear | 100,000 fragments and 400,000 memberships removed |
| Public protection recheck | 13 tests, 52 assertions |
| Schema and transaction recheck | 8 tests, 32 assertions |
| Apache 2.4.62 | Generation file and folder both returned 403 |
| Nginx 1.26.1 | The generation returned SQLite bytes before installing the rule. All four URLs returned 403 afterward |
| MySQL 9 regression | 131 tests, 14,688 assertions |
| MariaDB 11.8 regression | 79 tests, 5,571 assertions |
| Diff and PHP syntax | `git diff --check` and `php -l` on every changed PHP file passed |

The Apache harness initially lacked `mod_unixd`. Loading it allowed the temporary server to start, and both HTTP checks passed on rerun. A supplemental schema test first failed because SQLite exposes view columns through `PRAGMA table_info`. The final validation requires actual tables, and the standalone suite, schema recheck, and both HTTP checks passed afterward.

The regression commands were `vendor/bin/phpunit --exclude-group slow,mariadb-vector,sqlite-buckets` on disposable MySQL and `vendor/bin/phpunit --group mariadb-vector --exclude-group slow` on disposable MariaDB at `127.0.0.1:13310`. The public and schema rechecks used named subsets of the same WordPress acceptance suite.

Installed-site smoke checks and the end-to-end Settings → AI Search switch were unrun. The latter belongs to the STORE-001 switching workflow.
