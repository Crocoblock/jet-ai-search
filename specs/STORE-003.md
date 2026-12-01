---
id: STORE-003
type: storage
relationships: ["STORE-001", "STORE-002", "ADMIN-001", "INDEX-001", "PARSE-001", "SEARCH-001", "SEARCH-003", "API-002"]
implements_with: {"files": ["includes/vector-index/adapters/mysql-vector/adapter.php", "includes/vector-index/adapters/mysql-vector/generations.php", "includes/vector-index/adapters/mysql-vector/index.php", "includes/vector-index/target-lifecycle.php", "includes/vector-index/registry.php"]}
acceptance_criteria: ["AC-01 Registered descriptor", "AC-02 Read-only probe of a capable fresh server", "AC-03 Unsupported environments give a reason", "AC-04 Unusable live generation is reported, not hidden", "AC-05 Prepare an empty target generation", "AC-06 Readiness status", "AC-07 Failed provisioning keeps the current selection", "AC-08 Activation", "AC-09 Repeated replacement", "AC-10 Concurrent replacement of one post", "AC-11 Validation before commit", "AC-12 Injected write failure", "AC-13 Empty replacement and repeated deletion", "AC-14 Distinct counts by type", "AC-15 Clear", "AC-16 Export across page boundaries", "AC-17 Corrupt rows fail the batch", "AC-18 Consistent export of one post", "AC-19 Site and generation isolation", "AC-20 Bound values and trusted identifiers", "AC-21 Safe diagnostics", "AC-22 Old generations are kept", "AC-23 Saved distance capability", "AC-24 End-to-end switch", "AC-25 Caller's open transaction is never committed"]
---

# STORE-003. MySQL native vector storage

## Status

- Last updated: 2026-12-01
- Related:
  - [STORE-001 · Vector index contract and backend registry](STORE-001.md): registry, shared index contract, switching protocol.
  - [STORE-002 · Stock MySQL and PHP scan storage](STORE-002.md): the default `mysql_scan` backend and its export format, which this backend must match.
  - [SEARCH-003 · MySQL native vector retrieval](SEARCH-003.md): ranking on the storage defined here.
  - [SEARCH-001 · Shared semantic search contract](SEARCH-001.md): failure and fallback rules for search.
  - [ADMIN-001 · Settings and index administration](ADMIN-001.md): adapter matrix, Enable action and diagnostics display.
  - [INDEX-001 · Bulk indexing, statistics and post lifecycle](INDEX-001.md): callers of replace, delete, count and clear.
  - [PARSE-001 · Post fragment extraction](PARSE-001.md): fragment metadata.
  - [API-002 · Configurable embedding dimension](API-002.md): D comes from the embedding dimension setting; a dimension mismatch is reported through the embedding status, not as an unusable generation.

---

## Summary

`mysql_vector` is a vector index backend for sites whose WordPress database is MySQL 9.0 or later. It stores each indexed fragment's embedding in MySQL's native `VECTOR(D)` column type (single-precision floats) instead of JSON text.

MySQL Community and Commercial servers have the `VECTOR` type but no distance function and no vector index. `DISTANCE()` exists only on MySQL HeatWave on OCI and MySQL AI ([MySQL vector functions](https://dev.mysql.com/doc/refman/9.5/en/vector-functions.html)). This backend therefore detects whether `DISTANCE()` works, saves the result with the server version, and lets [SEARCH-003](SEARCH-003.md) rank in SQL when it does and in PHP otherwise. Storage is the same in both cases.

This spec covers the registry descriptor, the read-only probe, capability detection, provisioning of index generations, the shared write, statistics, clear and export operations from [STORE-001](STORE-001.md#shared-contract), and the storage guarantees retrieval relies on.

The backend uses the WordPress database connection (`$wpdb`). It has no separate host, credentials or connection settings.

---

## Goals

- Register `mysql_vector` so the adapter matrix lists it with its own name, description, setup steps and probe result.
- Report through a read-only probe whether this site's database can host the backend, with a reason naming the missing requirement when it cannot.
- Detect whether `DISTANCE()` is available, save that with the server version, and detect again when the version changes or the backend is enabled.
- Provision an empty, isolated target generation when the switching job asks for one, and report when it is ready.
- Implement every shared index operation with the failure semantics in STORE-001: per-post atomic replacement, idempotent deletion, distinct counts, clear, and complete export for migration.
- Keep each site's data and each generation separate.

## Non-goals

- TiDB, MariaDB and MySQL 8.x. MariaDB is [STORE-004](STORE-004.md). MySQL before 9.0 has no `VECTOR` type and is reported as unsupported.
- Requiring MySQL AI or HeatWave. They are used when present, never required.
- Offloading tables to the MySQL AI engine (`SECONDARY_LOAD`) or any vector index. Community MySQL has none.
- A separate database connection or credentials for the vector index.
- Cosine or dot-product distance.
- Changing the embedding model or dimension of an existing generation, and migrating a generation between schema versions. A model mismatch is reported as unusable (see AC-04); a dimension that differs from the setting is reported through the embedding status ([API-002](API-002.md)), and a new Enable builds a fresh generation.
- Ranking and result shaping ([SEARCH-003](SEARCH-003.md)).
- The switching job itself: batching, checkpoints, worker ownership, write coordination and recovery rebuild belong to [STORE-001](STORE-001.md#switching-adapters). This spec defines only what that job asks of `mysql_vector`.
- Dropping old generations. A staging generation from a failed or abandoned switch, and a live generation left behind after switching away from `mysql_vector`, stay in the database untouched. Prepare always creates a new generation and never drops one. Uninstall cleanup is also out of scope.

---

## Admin UI contract

The adapter matrix ([ADMIN-001](ADMIN-001.md)) shows `mysql_vector` from its descriptor and probe. No JavaScript change is needed.

- **Name:** “MySQL native vector storage (MySQL 9+)”.
- **Description:** native `VECTOR` storage in the site's own MySQL 9 database, with SQL ranking where MySQL AI or HeatWave provides `DISTANCE()`.
- **Setup instructions,** as ordered text steps that together state:
  1. The WordPress database must be MySQL 9.0 or later. MariaDB and MySQL 8.x are not supported.
  2. On MySQL Community or Commercial, results are ranked in PHP. On MySQL HeatWave or MySQL AI, `DISTANCE()` is used to rank in the database.
  3. The WordPress database account needs every privilege the probe checks (see [Server-side contract](#server-side-contract)), named individually.
  4. Reload Settings → AI Search and select Enable. The plugin creates the index, copies the current index into it, and switches only after the new index is ready.
- **Is supported = No** shows the probe reason from the reason table below.

---

## Data model

### Generations

A generation is one self-contained copy of the site's `mysql_vector` index: one fragment table plus a metadata record. Each site has at most one **live** generation, the one the strategy uses when `mysql_vector` is the active backend. A **staging** generation is one a switch is building. Only the generation prepared for the current switch (the most recent one) can be activated. Staging generations from earlier attempts and **retired** generations (former live ones) stay in the database and are never used again.

- The table name is derived only from the site's `$wpdb->prefix`, a fixed plugin base name, and a positive integer generation number assigned by the plugin. The resulting identifier must fit MySQL's 64-character limit. If it cannot, the probe reports unsupported (see the reason table).
- Each generation's metadata record is persisted in the site's database: schema version (`1` for this spec), embedding model, dimension D, and state (`provisioning`, `staging`, `live`, `retired` or `failed`). The probe and strategy read it from the database.
- D is the embedding dimension setting at provisioning time, one of 256, 512, 768, 1024 or 1536 ([API-002](API-002.md)); the job passes it to prepare. The model is `text-embedding-3-small` (`Data::EMBEDDING_MODEL` in `includes/data.php`). A live generation whose D differs from the current setting stays usable for reads and administration and is reported through the embedding status, not as unusable.

### Fragment rows

| Field | Type and rule |
| --- | --- |
| post ID | Unsigned integer, required. (post ID, ordinal) is the primary key. |
| ordinal | 0-based position of the fragment in the replacement array, required. (post ID, ordinal) is unique within a generation and is the fragment's stable identity. |
| post type | Text up to 64 characters, required (the fragment's `source`). |
| title, URL, text | `post_title`, `post_url`, `fragment` from [PARSE-001](PARSE-001.md), stored verbatim. A value the column cannot hold fails the replacement. It is never truncated. |
| embedding | `VECTOR(D) NOT NULL`. MySQL accepts shorter vectors in a `VECTOR(D)` column, so the plugin validates the length on write and on read. |

Vector columns cannot be part of any key. Fragment keys other than those above (for example custom keys added through `jet-ai-search/post-fragments`) are not persisted, as in `mysql_scan`.

### Vector encoding

- Writes bind each embedding as the hexadecimal form of its little-endian float32 bytes and store it with `UNHEX()`. This is exact and keeps the SQL text ASCII.
- Reads select `HEX(embedding)` and decode the bytes as little-endian float32. `VECTOR_TO_STRING()` is not used, because it prints only six significant digits.

### Export format

`read_post_batch()` returns the same structure as `mysql_scan` (`includes/vector-index/adapters/mysql-scan/index.php`): `posts` maps post ID to its fragments in ordinal order, and each fragment has `post_id`, `post_title`, `post_url`, `fragment`, `source` and `embedding` (a list of D PHP floats). It also returns `next_cursor` (the last post ID in the batch, or the input cursor when the batch is empty) and `done`.

### Saved distance capability

- The capability record holds the server version string (`$wpdb->db_server_info()`), whether `DISTANCE(…, 'EUCLIDEAN')` works, and when it was checked. It is stored per site in the `jet_ai_search_mysql_vector_capabilities` option, apart from the plugin settings so a settings save cannot reset it.
- Detection is read-only: one `SELECT DISTANCE(STRING_TO_VECTOR(…), STRING_TO_VECTOR(…), 'EUCLIDEAN')` on literal vectors. It counts as available only when the query succeeds and returns the expected distance.
- The record is written when a target is prepared (Enable), and when the strategy is resolved and the saved server version differs from the connection's current one. The probe reads and detects but never writes it.
- SEARCH-003 reads the capability through the strategy. A missing record counts as unavailable until it is detected.

### Compatibility

- There is no legacy `mysql_vector` data. Existing `mysql_scan` rows reach this backend only through the STORE-001 copy, which reuses their embeddings.
- A stored embedding is the single-precision rounding of the written value. Every consumer must accept that precision.

---

## Server-side contract

### Probe

The probe is read-only. It issues no DDL or DML, creates, alters, truncates or drops nothing, and writes no option. It reports `supported: true` when every check passes. Otherwise it reports `supported: false` with the reason for the first failing check, in this order:

| # | Condition | Reason must state |
| --- | --- | --- |
| 1 | The server is not MySQL (for example MariaDB or TiDB). | MySQL 9.0 or later is required, and the detected server. |
| 2 | The MySQL version is below 9.0.0. | The detected version and the 9.0 minimum. |
| 3 | `STRING_TO_VECTOR` into a D-dimension vector fails. | Vector support is missing. |
| 4 | Effective grants cannot be read. | Privileges could not be verified. |
| 5 | A privilege required for provisioning, transactional DML or metadata updates is missing. | Each missing privilege by name. |
| 6 | The table prefix has characters outside `[A-Za-z0-9_]`, or the derived table identifier exceeds 64 characters. | The table prefix cannot be used, or is too long. |
| 7 | `mysql_vector` is active and its live generation is unusable (see below). | Which part is unusable. |

The required privileges on the WordPress database are `SELECT`, `INSERT`, `UPDATE`, `DELETE` and `CREATE`.

When `mysql_vector` is not active, a fresh site with no generation is supported once checks 1–6 pass. When `mysql_vector` is active, the probe also checks the live generation. It is unusable if its table or metadata is missing, its schema version is not `1`, or its model or dimension differs from the current embedding model. `DISTANCE()` availability never affects support.

### Target lifecycle

This backend implements the [target lifecycle in STORE-001](STORE-001.md#target-lifecycle) as follows.

- **Prepare target.** Detect and save the distance capability. Create a new staging generation for this site, with a generation number no existing generation or table of this site uses: the metadata record (first `provisioning`, then `staging`) and the table with `VECTOR(D)`. Prepare never touches the live generation, any other site's tables, the active backend ID, the source backend's data, or any other generation. If any step fails, prepare returns a `WP_Error` whose data names the generation, the record becomes `failed`, and that generation can never be activated.
- **Target index.** The shared index operations below, bound to the staging generation. The switching job copies and applies coordinated writes through it.
- **Readiness status.** MySQL has no asynchronous index build, so a prepared generation is `ready` as soon as its metadata is `staging` (or `live`) and its table exists. It is `failed` with a safe reason when the metadata or table is missing or the record is `failed`. It never fails because time has passed.
- **Activate target.** Refused unless readiness is `ready` and the target is the most recently prepared generation. On success, the staging generation's metadata becomes `live`, and the previous live generation of this site, if any, becomes `retired` and is left in place, in one transaction. From then on, a strategy resolved for `mysql_vector` uses that generation. Activation does not change the active backend ID; STORE-001 publishes that.

### Shared index operations (live strategy)

All operations act on exactly one generation of the current site and bind every value as a parameter.

- **`replace_post_fragments(post_id, fragments)`.**
  1. Validate the whole set before any write. The post ID must be a positive integer. Every fragment must have an embedding of exactly D numbers, each finite and within single-precision range (no NaN, ±Infinity or magnitude above about 3.4028235e38), and a post type of 1 to 64 characters.
  2. A failed validation returns a `WP_Error` and writes nothing.
  3. In one transaction, delete the post's rows and insert the complete set with ordinals 0…n−1.
  4. Concurrent replacements of the same post are serialized, so the result is exactly one of the submitted sets and both calls succeed. Serialization uses a named lock (`GET_LOCK`) scoped to the site, generation and post, held until the transaction ends. It must not rely on InnoDB gap locks, which deadlock concurrent inserts of an absent post.
  5. Any storage failure rolls back, preserves the previous rows, and returns a `WP_Error`.
  6. An empty set behaves as `delete_post`.
- **`delete_post(post_id)`.** Removes that post's rows only. Returns `true` if the post was absent.
- **`count_indexed_posts_by_type()`.** Returns `post_type => number of distinct post IDs`. An empty generation returns `[]`. A failure returns a `WP_Error`, never `[]` or zeros.
- **`clear()`.** Removes every fragment of this generation in bounded batches. The generation stays usable and ready without a new prepare. A failure returns a `WP_Error`. Clear must complete for a generation of 100,000 fragments at D = 1536. It does not use `TRUNCATE`, which needs the `DROP` privilege.
- **`read_post_batch(after_post_id, limit)`.**
  - Select up to `limit` distinct post IDs greater than the cursor, in ascending order.
  - Return each selected post's complete fragments in ordinal order with decoded embeddings. Read the batch from one consistent snapshot (`START TRANSACTION WITH CONSISTENT SNAPSHOT`), so a replacement committed during the read is seen whole or not at all.
  - `done` is true when no post ID greater than the batch's last post ID exists.
  - A row whose embedding does not decode to D finite numbers, or whose required fields are NULL, makes the whole batch return a `WP_Error` that names the post ID. No partial batch is returned.
- **`search(embedding, options)`.** As specified in [SEARCH-003](SEARCH-003.md).

When `mysql_vector` is active and its live generation is unusable, every operation returns a `WP_Error`. It never returns an empty result, and it never provisions a generation outside the switching job.

### Caller transactions

`START TRANSACTION` implicitly commits a transaction that is already open on the connection. A plugin that saves a post inside its own transaction, which triggers auto-fetch and `replace_post_fragments()`, would otherwise have its unrelated writes committed by this backend and lose its ability to roll back.

- Before starting a transaction (replacement, export, activation and search), the backend issues a one-shot `SET TRANSACTION` statement. MySQL refuses it while a transaction is open, without committing anything, and it needs no privilege. Replacement and activation use `SET TRANSACTION READ WRITE`, which leaves the isolation level unchanged. Export and search use `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ`, so their snapshot is consistent on a site that defaults to READ COMMITTED.
- If the statement is refused, the operation returns a `WP_Error` with a safe message saying that another transaction is open on this connection, and it issues no `START TRANSACTION`, `COMMIT` or `ROLLBACK`. The caller's work stays uncommitted. Auto-fetch reports the error through `jet-ai-search/index-failed` like any other failure.
- Single-statement operations (`delete_post`, an empty replacement, `clear` and counts) start no transaction. Inside a caller's transaction they join it and are rolled back with it.

### Errors

Failures are `WP_Error` objects whose code identifies the operation's failure class. The message is safe to display: it contains no SQL text, table name, credentials or raw server error. The raw server error, the backend ID and the generation number go in the error data only. Admin surfaces follow [ADMIN-001](ADMIN-001.md) and show only the message.

---

## Extensibility

- The descriptor is registered by the plugin in `Registry::register_default_adapters()` (`includes/vector-index/registry.php`) under the allowed ID `mysql_vector`. Third-party code cannot replace it (STORE-001 rejects duplicates).
- Existing hooks keep their behaviour: `jet-ai-search/post-fragments` supplies fragments, `jet-ai-search/index-failed` receives auto-fetch failures (`includes/auto-fetch.php`), and `jet-ai-search/search-failed` receives search failures. This backend adds no hooks.

---

## Performance considerations

- Replacement runs once per indexed post on manual fetch and auto-fetch and touches only that post's rows through the primary key.
- Export reads at most `limit` posts per call. It never loads the whole generation.
- A `VECTOR(1536)` value takes 6,144 bytes, against about 20 KB for the JSON text `mysql_scan` stores.
- Resolving the strategy reads the live metadata in one query and compares the saved server version with the connection's, without a query. Detection runs again only when they differ.

---

## Security considerations

- The probe and all operations run with the WordPress database account. No credentials are stored or displayed.
- Values (post IDs, text, vector bytes, limits, lock names) are always bound. Identifiers come only from `$wpdb->prefix`, the fixed base name, and the integer generation number. A prefix containing characters outside `[A-Za-z0-9_]` is treated as unsupported and never interpolated.
- Capability and nonce checks for Enable are owned by [ADMIN-001](ADMIN-001.md) and STORE-001. This backend performs DDL only when the switching job calls prepare, and it never drops a table.
- Probe reasons and error messages never include raw server errors, SQL or connection details.

---

## Observability / debugging

- Probe reasons name the failing requirement (see the reason table).
- Storage errors carry the backend ID, generation number and raw server error in `WP_Error` data, for logging through the existing failure actions.
- The saved capability option shows which ranking path SEARCH-003 uses on this site.

---

## Acceptance criteria

Fixture notes: "capable MySQL" means a disposable MySQL Community 9.x server and a WordPress test site whose account has the documented privileges. Vectors are D = 1536 unless stated. "Float32 equal" means equal to the value after a PHP `pack('g')`/`unpack('g')` round trip.

- [ ] **AC-01 Registered descriptor:** Given the plugin is loaded, when the registry's admin snapshot is built, then it contains one `mysql_vector` row with the name “MySQL native vector storage (MySQL 9+)”, a non-empty description, and setup steps that state the MySQL 9.0 minimum, the `DISTANCE()` behaviour on Community versus HeatWave or MySQL AI, and every privilege the probe checks.
- [ ] **AC-02 Read-only probe of a capable fresh server:** Given a capable MySQL with no `mysql_vector` generation and `mysql_scan` active, when the probe runs, then it returns `supported: true` with an empty reason, and the table list and the saved capability option are unchanged.
- [ ] **AC-03 Unsupported environments give a reason:** For each condition 1–6 in the probe reason table, given an environment with only that condition failing (MariaDB, MySQL 8.0, no vector support, unreadable grants, a missing privilege, an unsafe or too long prefix), when the probe runs, then it returns `supported: false` with a reason containing that row's required content and changes nothing, as in AC-02.
- [ ] **AC-04 Unusable live generation is reported, not hidden:** Given `mysql_vector` is active with a live generation, when the generation's table is dropped (or its metadata gives schema version 2, or a different model or dimension), then the probe returns `supported: false` with a reason naming the problem. `count_indexed_posts_by_type()`, `read_post_batch(0, 10)` and `replace_post_fragments()` each return a `WP_Error`, and no table is created.
- [ ] **AC-05 Prepare an empty target generation:** Given a capable MySQL with `mysql_scan` active and indexed, when prepare runs, then a new table exists for this site with a `vector(1536)` embedding column and a metadata record (schema version 1, model `text-embedding-3-small`, dimension 1536, state `staging`). It holds no rows. The active backend ID and the `mysql_scan` rows are unchanged.
- [ ] **AC-06 Readiness status:** Given a just-prepared generation, readiness returns `ready`, also after 1,000 fragments are written to it. It returns `failed` with a safe reason when the generation's table has been dropped or its metadata is missing. Repeated checks never turn `ready` or `failed` into another state by time alone.
- [ ] **AC-07 Failed provisioning keeps the current selection:** Given `mysql_scan` active with indexed posts and an account allowed to create the metadata table but not the generation table (simulated by a failing `CREATE TABLE`), when prepare runs, then it returns a `WP_Error` naming the generation in its data, the active backend ID and every `mysql_scan` row are unchanged, activation of that generation is refused, and a later successful prepare yields a different, empty generation.
- [ ] **AC-08 Activation:** Given a staging generation that is not the most recent one, or whose readiness is not `ready`, activate is refused and the live generation is unchanged. Given the most recent staging generation is `ready` and the site already has a live generation, activate makes the staging generation `live` and the previous one `retired` (its table and rows unchanged). A strategy resolved for `mysql_vector` afterwards reads and writes only the new live generation.
- [ ] **AC-09 Repeated replacement:** Given a live generation where post 10 has 3 fragments, when post 10 is replaced with set B (2 fragments) and then with set C (4 fragments), then `read_post_batch(9, 1)` returns exactly C's 4 fragments in submitted order, with metadata equal and embeddings float32 equal.
- [ ] **AC-10 Concurrent replacement of one post:** Given post 10 is absent, when two database connections replace post 10 at the same time with sets B (2 fragments) and C (4 fragments), then both calls return `true` and post 10 afterwards holds exactly B or exactly C, with no mixture or duplicate ordinals. Repeating the race 20 times never produces another outcome.
- [ ] **AC-11 Validation before commit:** Given post 10 holds set A and post 11 holds set X, when post 10 is replaced with a set in which one fragment has 1535 numbers, NaN, INF, 1e39, a non-numeric value, or no embedding (one case per run), then each call returns a `WP_Error`, and posts 10 and 11 still hold A and X.
- [ ] **AC-12 Injected write failure:** Given post 10 holds set A, when replacing it with a 3-fragment set and the database rejects the second fragment's insert, then the call returns a `WP_Error` and post 10 still holds exactly A.
- [ ] **AC-13 Empty replacement and repeated deletion:** Given posts 10 and 11 are indexed, when post 10 is replaced with an empty set, then post 10 is absent and post 11 is unchanged. Calling `delete_post(10)` twice more returns `true` both times.
- [ ] **AC-14 Distinct counts by type:** Given posts 10 (type `post`, 3 fragments), 11 (`post`, 1) and 12 (`page`, 2), `count_indexed_posts_by_type()` returns `['post' => 2, 'page' => 1]`. An empty live generation returns `[]`. A failed count query returns a `WP_Error`.
- [ ] **AC-15 Clear:** Given a live generation with fragments, when `clear()` runs, then it returns `true`, counts return `[]`, readiness returns `ready` without a new prepare, and new writes succeed. Given a generation of 100,000 fragments, clear also succeeds. Given a failing clear query, it returns a `WP_Error`.
- [ ] **AC-16 Export across page boundaries:** Given posts 3, 5, 8, 13 and 21 with 1–3 fragments each, `read_post_batch(0, 2)` returns posts 3 and 5 with `done: false` and `next_cursor: 5`. `read_post_batch(5, 2)` returns 8 and 13 (`done: false`), and `read_post_batch(13, 2)` returns 21 (`done: true`). Every fragment's metadata matches what was written, in ordinal order, and its embedding is float32 equal to what was written. An empty generation and a cursor of 21 each return no posts with `done: true`.
- [ ] **AC-17 Corrupt rows fail the batch:** Given a generation where one row of post 8 has a NULL title, text or post type, or an embedding shorter than D (written directly in the fixture), when a batch including post 8 is read, then it returns a `WP_Error` naming post 8 and no posts.
- [ ] **AC-18 Consistent export of one post:** Given post 10 holds set A, when `read_post_batch(9, 1)` runs while another connection repeatedly commits replacements of post 10 with sets B and A, then every batch holds exactly A or exactly B.
- [ ] **AC-19 Site and generation isolation:** Given site A's live generation, site A's staging generation and site B's live generation each hold post 10, when site A's live strategy replaces, deletes, counts, exports and clears, then only site A's live generation changes or is reported.
- [ ] **AC-20 Bound values and trusted identifiers:** Given a fragment whose title, URL and text contain `'`, `"`, `\`, `;`, `--`, a NUL byte and non-ASCII text, when it is replaced and exported, then the values round-trip byte for byte. Given a `$wpdb->prefix` containing a character outside `[A-Za-z0-9_]`, the probe reports unsupported and no SQL uses that prefix.
- [ ] **AC-21 Safe diagnostics:** Given any failure in AC-03, AC-04, AC-07, AC-11, AC-12, AC-14, AC-15 or AC-25, the returned reason or `WP_Error` message contains no SQL statement, table name, credential or raw server error text. For storage failures, the raw server error is present in the error data.
- [ ] **AC-22 Old generations are kept:** Given site A has a staging generation left by a failed switch (with rows) and a live generation from an earlier period when `mysql_vector` was active, while `mysql_scan` is active, when prepare runs again, then both earlier tables and their rows and metadata are unchanged, and the new staging generation is a different, empty table.
- [ ] **AC-23 Saved distance capability:** Given MySQL Community 9.x, when prepare runs, then the capability option holds the connection's server version and `distance: false`. Given a server whose `DISTANCE(…, 'EUCLIDEAN')` returns the expected value, detection reports `distance: true`. Given a saved record whose server version differs from the connection's, resolving the strategy detects again and saves the new version. Given a saved record with the current version, resolving the strategy runs no detection query.
- [ ] **AC-24 End-to-end switch:** Given a site on `mysql_scan` with indexed posts of two types, including a manually indexed post whose type has auto-fetch disabled, when an administrator enables `mysql_vector` and the switch completes, then the active backend ID is `mysql_vector`, its counts equal the source counts, and export returns every source post with float32-equal embeddings. This criterion requires the STORE-001 switching job.
- [ ] **AC-25 Caller's open transaction is never committed:** Given a live generation where post 10 holds set A and post 11 holds set X, a ready staging generation, and a fixture connection that has started a transaction and inserted a row into a scratch table, when `replace_post_fragments(10, B)`, `read_post_batch(0, 10)` or `activate_target(staging)` runs on that connection (one case per call), then the call returns a `WP_Error` whose message passes the AC-21 check. After the fixture rolls back, the scratch row is absent, post 10 still holds A, and the previous live generation is still live with the staging generation still `staging`. Given the same open transaction, `replace_post_fragments(10, [])` and `delete_post(11)` return `true`, and after the rollback posts 10 and 11 are unchanged. With no transaction open, the replacement, export and activation succeed.

---

## Test plan

Test levels:

- **PHP unit:** plugin code with a test double for `$wpdb` that scripts server answers. No real database.
- **MySQL integration:** PHP calls against a disposable WordPress test install on a disposable MySQL Community 9.x server, with a dedicated database and no other site data. Probe rows 1 and 2 use disposable MariaDB and MySQL 8.0 servers.
- **Manual QA:** Settings → AI Search on a disposable site backed by such a server.

| Criteria | Level | Entry point | Fixtures and notes |
| --- | --- | --- | --- |
| AC-01 | PHP unit | Registry admin snapshot | Default registry. |
| AC-02 | MySQL integration | Probe | Capture tables and the capability option before and after. |
| AC-03 | MySQL integration, PHP unit | Probe | Integration: MariaDB, MySQL 8.0, an account without one privilege. Unit: no vector support, unreadable grants, unsafe and long prefixes. |
| AC-04 | MySQL integration | Probe, count, read, replace | Active live generation, then drop the table or edit the metadata. |
| AC-05, AC-06, AC-08, AC-22 | MySQL integration | Prepare, readiness, activate | Real generations on one test site. |
| AC-07 | MySQL integration | Prepare | `$wpdb` wrapper that fails the generation's `CREATE TABLE` once, then a normal prepare. |
| AC-09, AC-11, AC-13, AC-14, AC-16, AC-17, AC-20 | MySQL integration | Shared operations | Fixed posts and vectors as stated. AC-11 validation cases also run as PHP unit. Direct SQL for corrupt rows. |
| AC-10, AC-18 | MySQL integration | Replace and read on two connections | Two PHP processes started together. Repeat AC-10 20 times. |
| AC-12, AC-14 failure, AC-15 failure | MySQL integration | Shared operations | `$wpdb` wrapper that fails the chosen query once against the real server. |
| AC-15 volume | MySQL integration | Clear | 100,000 fragments built with server-side copies. |
| AC-19 | MySQL integration | Shared operations | Second site with another prefix, plus a staging generation. |
| AC-21 | PHP unit, MySQL integration | Same as each referenced criterion | Assert on message text and on error data. |
| AC-23 | PHP unit, MySQL integration | Prepare, detection, `create_index()` | Integration on Community for `distance: false` and version refresh. Unit with a scripted `DISTANCE()` answer for `distance: true` and to count detection queries. |
| AC-24 | Manual QA or MySQL integration | Settings → AI Search, Enable | Requires the STORE-001 switching job. |
| AC-25 | MySQL integration | Replace, export, activate and delete on the fixture connection | Scratch table created before the caller's `START TRANSACTION`. Assert after the fixture's `ROLLBACK`. |

---

## Open questions / TODO

- The SQL ranking path in SEARCH-003 is unverified until it runs on MySQL HeatWave or MySQL AI.
