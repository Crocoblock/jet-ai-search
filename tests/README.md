# Jet AI Search tests

PHPUnit runs against disposable database servers and a separate WordPress checkout. It never touches the site the plugin is installed in. The bootstrap refuses to run unless the database name ends in `_tests`.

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

3. Install [TiUP](https://docs.pingcap.com/tidb/stable/tiup-overview/) into `~/.tiup/bin`. `tests/bin/test-servers.sh` also needs a MySQL 8.0 `mysqld` binary. It defaults to the one bundled with Local; set `MYSQLD_BIN` to use another.

## Running

```sh
tests/bin/test-servers.sh start   # TiDB v8.5.1 + TiFlash on 14000, TiDB v8.3 on 14001,
                                  # TiDB without TiFlash on 14002, MySQL 8.0 on 13307
vendor/bin/phpunit                # unit + integration (about 2.5 minutes)
vendor/bin/phpunit --group slow   # 100,000-fragment clear test (about 4 minutes)
tests/bin/test-servers.sh stop
```

The first start downloads the TiDB components. TiFlash can take a minute to come up after its port opens.

## Environment variables

| Variable | Default |
| --- | --- |
| `JET_AI_SEARCH_TEST_DB_HOST`, `_USER`, `_PASSWORD`, `_NAME` | `127.0.0.1:14000`, `root`, empty, `jet_ai_search_tests` |
| `JET_AI_SEARCH_TEST_MYSQL8_HOST` | `127.0.0.1:13307` |
| `JET_AI_SEARCH_TEST_TIDB83_HOST` | `127.0.0.1:14001` |
| `JET_AI_SEARCH_TEST_TIDB_NO_TIFLASH_HOST` | `127.0.0.1:14002` |
| `WP_CORE_DIR`, `WP_TESTS_DIR` | `~/wp-tests-jet-ai-search/wordpress`, `~/wp-tests-jet-ai-search/develop/tests/phpunit` |
| `JET_AI_SEARCH_TEST_STATE` | `~/wp-tests-jet-ai-search/servers` (server data and logs) |

## Layout

- `unit/`: plugin code with `Fake_Wpdb`, which scripts server answers and records every query.
- `integration/`: real TiDB through `Tidb_Test_Case`. Each test uses its own table prefix (its own "site") and drops its tables afterwards. It does not extend `WP_UnitTestCase`, because that class wraps tests in transactions and turns `CREATE TABLE` into temporary tables.
- `bin/race-worker.php`: second process for the concurrency tests.
