# WooCommerce module acceptance record

## Environment and commands

- PHPUnit 9.6.39 and PHP 8.5.7. WordPress 7.1.5 and a separate WooCommerce 11.3.1 checkout. MySQL 9 at 127.0.0.1:13309 used isolated databases ending in _tests. Indexing requests used the loopback fake provider.
- Active PHP run. Set WP_CORE_DIR, WP_TESTS_DIR, JET_AI_SEARCH_TEST_WC_PLUGIN and the disposable database variables, then run <code>vendor/bin/phpunit --do-not-cache-result --group woocommerce</code>.
- Inactive PHP run. Unset JET_AI_SEARCH_TEST_WC_PLUGIN and select a separate disposable database, then run <code>vendor/bin/phpunit --do-not-cache-result --group woocommerce-inactive</code>.
- Browser runs. Run <code>node tests/bin/woocommerce-admin.cjs</code> against the loopback WordPress fixture with the test extension installed. For the inactive run, deactivate WooCommerce on the fixture and set JET_AI_SEARCH_TEST_BROWSER_INACTIVE=1. Chromium was driven by Playwright Core 1.65.2 on Node 22.11.0.

## Acceptance results

The active baseline ran 15 PHPUnit cases and 184 assertions, with 13 expected feature failures. The inactive PHP baseline passed 1 case and 8 assertions. The three active browser cases reached the settings page and failed on missing controls. The inactive browser case passed. The archived production baseline was repeated after correcting the WooCommerce attribute fixture and isolating the simulated shutdown from PHPUnit's output buffer. The acceptance assertions were unchanged.

| Criterion | Check and entry point | Expected baseline | Observed baseline | Final |
|---|---|---|---|---|
| UI-1 | Settings page checks WooCommerce section and choices after Fetch Content | Section missing | Only the five core headings appeared | Passed. One select with Default, Hide, and Show at end below the core sections |
| UI-2 | Save all three policies through admin AJAX and reload with the same core values | Stock control missing | Control missing on first load | Passed. Default on first load, all three choices persisted, and the submitted core values survived reload |
| ACT-1 | Inactive settings page and core settings, indexing, and WP_Query with a product-shaped post | Core works without integrations | PHP settings, indexing and search worked with WooCommerce unloaded | Passed. PHPUnit and Chromium verified core settings, ordinary indexing and search, and no WooCommerce section |
| EXT-1 | Test integration uses the public settings hook and saves through the admin page | Extension section missing | The fixture heading was missing | Passed. The independent section rendered, saved, and reopened with the chosen value |
| EXT-2 | Apply a third-party result filter on a WordPress query | Adapter ranking survives | WordPress returned all three adapter-ranked IDs | Passed. WordPress returned the restricted and reordered IDs within its inclusion list |
| MOD-1 | Check autoloaded module location and boot core without WooCommerce | Inactive core boots. Module missing | Standalone core booted. Module class was absent | Passed. The module autoloaded from the requested directory, and core booted with WooCommerce unloaded |
| SCOPE-1 | Issue mixed, unrestricted, variation and product WP_Query calls. Change parent stock post-indexing | Scope controls work. Stock ignored in product mode | Ordinary paths passed. The newly out-of-stock parent still preceded the backorder | Passed. Explicit product searches used current parent stock and kept the backorder. Other scopes kept normal rank |
| SEARCH-1 | Compare saved Default and no policy with identical vectors and query | Same results and no stock read | Both results and ordinary adapter options matched. No stock SQL | Passed. Identical rank, ordinary adapter arguments, and zero stock lookups |
| SEARCH-2 | Query Hide with mixed stock statuses | Out-of-stock IDs survive | Returned first ten ranked IDs instead of seven available IDs | Passed. Hide returned seven available matches in adapter order |
| SEARCH-3 | Query Show at end with interleaved rank and explicit catalog visibility | Stock groups remain interleaved | Visible out-of-stock ID preceded the available ID | Passed. Available matches preceded out-of-stock matches, with the catalog exclusion honored |
| SEARCH-4 | Exercise AI modes, real scan threshold, anonymous password and taxonomy constraints, limits and failures | Core restrictions and adapter error preserved. Stock failure path absent | AI-off and existing visibility cases reached ordinary behavior. Adapter failure fell back and notified. Stock error injection had no lookup to intercept | Passed. Eligibility, threshold, cap, inclusion, and password protection held. Both injected errors notified and fell back |
| LIMIT-1 | Observe scan options and stock SQL for finite policies, Default, and zero | Ordinary limits. No stock read | Default requested ten and performed no lookup. Finite policies returned the first ten, and unlimited retained adapter order | Passed. One call at limits 20, 10, or 0 as applicable, with one stock batch for each non-default fixture window |
| LIMIT-2 | Run the 7/13 fixture and a separate inclusion restriction | Core caps and intersects in rank order | Both finite policies returned the first ten. Inclusion case kept only the higher-ranked unavailable ID | Passed. Hide returned seven IDs. Show at end returned seven plus the first three out-of-stock IDs. Inclusion preceded selection |
| FALLBACK-1 | Trigger all-out-of-stock or missing-stock selection, partial selection, and empty retrieval | No stock-driven fallback | All-out-of-stock selection remained semantic and returned one ranked ID instead of both keyword matches | Passed. Empty semantic selections used native keyword order. A nonempty partial selection stayed semantic |
| IDX-1 | Capture provider inputs through dispatcher fetch and enabled product save | Details row missing | Manual fetch sent two ordinary rows. Auto-fetch sent the updated title only | Passed. Manual fetch and enabled auto-fetch sent one ordered details row per indexed parent |
| IDX-2 | Observe fragment filter arguments, preserve ordinary rows and stored metadata, and index a non-product control | Ordinary behavior works | Manual filter received all three arguments and ordinary rows matched. The active non-product control passed | Passed. Ordinary rows, filter arguments and stored metadata matched. Non-products received no catalog row |
| IDX-3 | Index sale, free, variable and variation products with taxonomy and attribute data | Catalog details missing | Free and variable fixtures embedded only titles | Passed. Sale, zero and variable prices, readable terms and attributes, empty fields and variation handling |
| IDX-4 | Update an indexed product and inspect the next auto-fetch request and stored rows | Core replaces old rows. Current details missing | Save triggered one request for the updated name. Current price and SKU were absent | Passed. The next enabled save embedded the updated name, price and SKU and replaced the stored rows |

## Summary and additional checks

All 18 acceptance criteria passed. The active PHP suite passed 15 tests and 231 assertions, the inactive PHP suite passed 1 test and 8 assertions, and Chromium passed 3 active cases and 1 inactive case.

- PHP syntax checks, the one-time production webpack build, Node syntax checks, and `git diff --check` passed.
- The full PHPUnit rerun reported 463 tests, 19,360 assertions, 77 skips, one known SQLite assertion failure, and zero errors. The corrected inactive case passed in the full run. The default run skips the opt-in WooCommerce and MariaDB profiles, which were exercised separately.
- The MariaDB vector regression group passed 79 tests and 5,705 assertions. The standalone SQLite suite reported 48 tests, 48,344 assertions, and two skips where its schema prevented fixture corruption.
- The existing SQLite `wp-transaction` assertion failed in the broad suite and reproduced on the archived baseline. It observed three WordPress option reads where the assertion expects zero. The targeted baseline command was `vendor/bin/phpunit --do-not-cache-result --filter 'SqliteBucketsTest.*wp-transaction'`.
- Installed-site and live-provider checks were unrun. The slow benchmarks, multisite profile, and native HeatWave scoring profile were unrun.
