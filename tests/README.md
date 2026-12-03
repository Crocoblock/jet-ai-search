# Jet AI Search tests

PHPUnit runs against disposable database servers, started as plain local processes, and a separate WordPress checkout. It never touches the site the plugin is installed in. The bootstrap refuses to run unless the database name ends in `_tests`.

## One-time setup

1. Install the PHP dependencies from the plugin root: `composer install`.
2. Download a WordPress core checkout and the core PHPUnit library. Use the same WordPress version for both:

   ```sh
   T=~/wp-tests-jet-ai-search
   wp core download --path=$T/wordpress --skip-content
   V=$(php -r "include '$T/wordpress/wp-includes/version.php'; echo \$wp_version;")
   git clone --depth 1 --branch $V --filter=blob:none --sparse https://github.com/WordPress/wordpress-develop.git $T/develop
   git -C $T/develop sparse-checkout set tests/phpunit/includes tests/phpunit/data
   ```

3. Install the database servers. Homebrew's keg-only formulas do not touch your PATH or start services. Run `brew unlink mysql@9.7` if Homebrew links it anyway.

   ```sh
   brew install mysql@9.7 mariadb@10.11
   ```

   MySQL 8.0 defaults to the binary bundled with Local. Set `MYSQL9_BIN`, `MYSQL8_BIN` or `MARIADB_BIN` to use other binaries.

## Running

```sh
tests/bin/test-servers.sh start   # MySQL 9 on 13309 (WordPress test install),
                                  # MySQL 8.0 on 13307 and MariaDB on 13308 (probe checks)
vendor/bin/phpunit                # unit + integration (about 1.5 minutes)
vendor/bin/phpunit --group slow --exclude-group mariadb-vector
tests/bin/test-servers.sh stop
```

The servers ignore any global `my.cnf` (`--no-defaults`).

## WooCommerce acceptance

Point `JET_AI_SEARCH_TEST_WC_PLUGIN` at `woocommerce.php` in a disposable copy of WooCommerce with built-in brands. Set `WP_CORE_DIR` to a disposable WordPress copy and select a dedicated `JET_AI_SEARCH_TEST_DB_NAME` ending in `_tests` on the loopback MySQL 9 server. The bootstrap loads WooCommerce and creates its tables before WordPress initializes the catalog. Indexing cases use a loopback fake embedding provider.

```sh
vendor/bin/phpunit --do-not-cache-result --group woocommerce
```

Unset `JET_AI_SEARCH_TEST_WC_PLUGIN`, select a separate disposable database, and run `vendor/bin/phpunit --do-not-cache-result --group woocommerce-inactive` to check core flows without WooCommerce.

For the browser cases, install WordPress into a separate disposable document root, use a different `_tests` database, and serve it on `127.0.0.1`. Activate Jet AI Search and WooCommerce and install `tests/bin/woocommerce-admin-extension.php` as a must-use plugin on that fixture. Start with cleared AI Search fixture settings so the tests can observe the initial defaults. Set `JET_AI_SEARCH_TEST_BROWSER_URL`, `JET_AI_SEARCH_TEST_BROWSER_USER`, `JET_AI_SEARCH_TEST_BROWSER_PASSWORD`, and `JET_AI_SEARCH_TEST_CHROMIUM` to the fixture URL, credentials, and Chromium executable. Install `playwright-core` in a temporary directory and point `NODE_PATH` at its `node_modules` folder.

```sh
node tests/bin/woocommerce-admin.cjs
```

Deactivate WooCommerce on the fixture and run with `JET_AI_SEARCH_TEST_BROWSER_INACTIVE=1` for the inactive UI case. [Acceptance record](WOOCOMMERCE-acceptance.md)

## SQLite bucket storage verification

The standalone PHP 8 tests use PDO SQLite and scripted WordPress services. They need no MySQL server.

```sh
vendor/bin/phpunit --no-configuration --bootstrap tests/sqlite-unit/bootstrap.php tests/sqlite-unit
```

Start the disposable servers for the WordPress integration cases. Use a dedicated database ending in `_tests` and a writable test WordPress checkout. The tests create temporary directories, change fixture modes, and run child PHP processes against the same disposable database. Use a non-root account to exercise permission checks.

```sh
vendor/bin/phpunit --group sqlite-buckets --exclude-group slow
vendor/bin/phpunit --group slow --filter SqliteBucketsClearVolumeTest
```

After installing the disposable test database with PHPUnit, run the HTTP checks with the same database and checkout variables. The harness starts one server at a time on loopback with fresh configuration and a populated public-mode index. Apache defaults to `/usr/sbin/httpd` and `/usr/libexec/apache2` for modules. Override these with `JET_AI_SEARCH_TEST_APACHE_BIN` and `JET_AI_SEARCH_TEST_APACHE_MODULES` as needed. Nginx defaults to `nginx` on PATH and accepts `JET_AI_SEARCH_TEST_NGINX_BIN`. Both servers run as the test user.

```sh
php tests/bin/sqlite-http.php apache
php tests/bin/sqlite-http.php nginx
```

See the [storage acceptance record](STORE-005-acceptance.md) for baseline and final results.

## SQLite bucket retrieval verification

The standalone SQLite command above also runs the search fixtures. With the disposable MySQL 9 server running, use a dedicated database ending in `_tests` for the WordPress cases and another for the benchmark. The WordPress cases use a controlled embedding, including an actual multisite check. The benchmark requires PHP 8.2 or later and up to 2 GiB of PHP memory.

~~~sh
JET_AI_SEARCH_TEST_DB_NAME=jet_ai_search_005_ms_tests WP_MULTISITE=1 vendor/bin/phpunit --do-not-cache-result --group search-005 --exclude-group slow
JET_AI_SEARCH_TEST_DB_NAME=jet_ai_search_005_bench_tests vendor/bin/phpunit --do-not-cache-result --group slow --filter SqliteBucketsSearchBenchmarkTest
~~~

The benchmark seeds 1,000, 10,000, and 100,000 fragments in both strategies. It reports recall at 10 against `mysql_scan`, retrieval latency and peak PHP memory, plus candidate counts, bucket lookups, stopping radius and budget status. [Retrieval acceptance record](SEARCH-005-acceptance.md)

## MariaDB native vector verification

Install the keg-only `mariadb@11.8` formula or set `MARIADB_VECTOR_BIN` to the path of a MariaDB 11.8 or later `mariadbd` binary. Use unused loopback ports and a temporary server state directory. The MySQL 9 and MariaDB 10.11 processes provide unsupported-probe fixtures. Port `13310` hosts the disposable WordPress install and the native vector integration tests.

```sh
export JET_AI_SEARCH_TEST_STATE="$(mktemp -d /tmp/jet-ai-search.XXXXXX)"
tests/bin/test-servers.sh start
tests/bin/test-servers.sh start-mariadb-vector

export JET_AI_SEARCH_TEST_MARIADB_VECTOR=1
export JET_AI_SEARCH_TEST_DB_HOST=127.0.0.1:13310
export JET_AI_SEARCH_TEST_DB_NAME=jet_ai_search_mariadb_tests
vendor/bin/phpunit --group mariadb-vector --exclude-group slow
vendor/bin/phpunit --filter MariaDBVectorSearchTest
vendor/bin/phpunit --group slow --filter MariaDBVectorClearVolumeTest
vendor/bin/phpunit --group slow --filter MariaDBVectorSearchBenchmarkTest

tests/bin/test-servers.sh stop
```

The fixture administrator creates and removes temporary users, roles and prefixed tables. One probe and lifecycle case uses a separate account with only the documented effective privileges. Two worker processes race independent database connections, and the WordPress search case supplies a deterministic embedding in-process. The volume case creates 100,000 fragments with 1,536 coordinates each and can take several minutes. [Storage acceptance record](STORE-004-acceptance.md)

`MariaDBVectorSearchTest` scripts retrieval rows with `Fake_Wpdb` to check candidate windows, input validation and failures. The retrieval integration cases record every nearest-neighbor statement through `MariaDB_Search_Wpdb`. AC-19 commits a replacement on a second connection while a search is paused after its first round. The benchmark seeds 1,000, 10,000 and 100,000 clustered fragments into both `mariadb_vector` and `mysql_scan` on the same server. It prints recall at 10 against the exact scan, rounds, distinct candidate rows, rows fetched across rounds, and nearest-rank p50 and p95 retrieval latency, for unfiltered and filtered searches. The 100,000-fragment case takes tens of minutes. [Retrieval acceptance record](SEARCH-004-acceptance.md)

`DISTANCE()` exists only on MySQL HeatWave and MySQL AI. The Community suite exercises the PHP path and runs the ranking SQL with controlled native scores to verify the query's behavior. Unit tests also check prepared inputs, routing, and the PHP fallback after a failed ranking statement.

## Native retrieval verification

Use the following commands with the disposable Community servers running.

```sh
vendor/bin/phpunit --filter 'NativeVector(Search|Retrieval)Test|WordPressNativeSearchTest|CapabilityTest|LiveGenerationTest'
vendor/bin/phpunit --group slow --filter NativeVectorSearchBenchmarkTest
```

To verify real native scoring, set the main test database variables to an isolated MySQL AI or HeatWave server with a dedicated database name ending in `_tests`. The bootstrap installs WordPress and creates and drops tables there. Keep the test WordPress checkout separate from any installed site, and use a database instance reserved for this suite. Set `JET_AI_SEARCH_TEST_NATIVE_DISTANCE=1` and run the following commands.

```sh
vendor/bin/phpunit --filter 'NativeVectorRetrievalTest|WordPressNativeSearchTest|LiveGenerationTest'
vendor/bin/phpunit --group slow --filter NativeVectorSearchBenchmarkTest
```

The benchmark verifies ten ranked hits on every call and prints the server version, path, fragment count, p50 and p95 in milliseconds, and total fragment pages fetched during timing. It uses the same deterministic 1,536-dimensional corpus on either edition, with eleven qualifying posts and dense filler fragments. It cycles through four precomputed queries and measures 20 calls per size after warmup. It times retrieval only and uses nearest-rank percentiles.

## Embedding dimension verification

`EmbeddingDimensionTest` (group `api-002`) runs each scenario in a fresh WordPress request through `tests/bin/api-002-worker.php`. Embedding requests go through the plugin's real transport to a loopback fake provider (`tests/bin/fake-embeddings.php`, started by `Fake_Provider`), which records every request body and returns deterministic vectors of the requested `dimensions`. The scenarios reset the plugin's options, tables and posts on the disposable install. The MySQL 9 run covers `mysql_scan`, `mysql_vector` and `sqlite_buckets`; the MariaDB run covers `mariadb_vector`.

```sh
vendor/bin/phpunit --group api-002
JET_AI_SEARCH_TEST_MARIADB_VECTOR=1 JET_AI_SEARCH_TEST_DB_HOST=127.0.0.1:13310 JET_AI_SEARCH_TEST_DB_NAME=jet_ai_search_mariadb_tests vendor/bin/phpunit --group api-002
```

Suites written before API-002 run at D = 1536: the bootstraps resolve a missing settings option to 1536 instead of the 512 default. [Acceptance record](API-002-acceptance.md)

## Environment variables

| Variable | Default |
| --- | --- |
| `JET_AI_SEARCH_TEST_DB_HOST`, `_USER`, `_PASSWORD`, `_NAME` | `127.0.0.1:13309`, `root`, empty, `jet_ai_search_tests` |
| `JET_AI_SEARCH_TEST_MYSQL9_HOST`, `JET_AI_SEARCH_TEST_MYSQL8_HOST` | `127.0.0.1:13309`, `127.0.0.1:13307` |
| `JET_AI_SEARCH_TEST_MARIADB_HOST` | `127.0.0.1:13308` |
| `JET_AI_SEARCH_TEST_MARIADB_VECTOR` | Unset. Set to `1` when the main disposable database is MariaDB 11.8 or later. |
| `WP_CORE_DIR`, `WP_TESTS_DIR` | `~/wp-tests-jet-ai-search/wordpress`, `~/wp-tests-jet-ai-search/develop/tests/phpunit` |
| `JET_AI_SEARCH_TEST_STATE` | `~/wp-tests-jet-ai-search/servers` (server data and logs) |

## Layout

- `unit/`: plugin code with `Fake_Wpdb`, which scripts server answers and records every query.
- `integration/`: real MySQL 9 or MariaDB 11.8. Each test uses its own table prefix and drops its tables afterwards. The test base bypasses the transaction and temporary table behavior of `WP_UnitTestCase` so other connections can observe commits and DDL.
- `bin/race-worker.php`: second process for the concurrency tests.
- `bin/api-002-worker.php`, `bin/fake-embeddings.php`: API-002 scenario worker and loopback embeddings fake.
