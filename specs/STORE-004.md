---
id: STORE-004
type: storage
relationships: ["STORE-001", "STORE-002", "STORE-003", "ADMIN-001", "INDEX-001", "PARSE-001", "SEARCH-001", "SEARCH-004", "API-002"]
implements_with: {}
acceptance_criteria: ["AC-01 Registered descriptor", "AC-02 Read-only probe of a capable fresh server", "AC-03 Unsupported environments give a reason", "AC-04 Server identity and version parsing", "AC-05 Unusable live generation is reported, not hidden", "AC-06 Prepare an empty target generation", "AC-07 Readiness status", "AC-08 Failed provisioning keeps the current selection", "AC-09 Activation", "AC-10 Repeated replacement", "AC-11 Concurrent replacement of one post", "AC-12 Validation before commit", "AC-13 Injected write failure", "AC-14 Empty replacement and repeated deletion", "AC-15 Distinct counts by type", "AC-16 Clear", "AC-17 Export across page boundaries", "AC-18 Corrupt rows fail the batch", "AC-19 Consistent export of one post", "AC-20 Site and generation isolation", "AC-21 Bound values and trusted identifiers", "AC-22 Safe diagnostics", "AC-23 Old generations are kept", "AC-24 Copy from the stock index", "AC-25 Search before SEARCH-004", "AC-26 Caller's open transaction is never committed"]
---

# STORE-004. MariaDB native vector index storage

## Status

- Last updated: 2026-12-01
- Related:
  - [STORE-001 · Vector index contract and backend registry](STORE-001.md): registry, shared index contract, target lifecycle and switching protocol.
  - [STORE-002 · Stock MySQL and PHP scan storage](STORE-002.md): the default `mysql_scan` backend, whose export format this backend matches.
  - [STORE-003 · MySQL native vector storage](STORE-003.md): the `mysql_vector` backend. This backend follows the same generation model and write guarantees, adapted to MariaDB.
  - [SEARCH-004 · MariaDB native vector index retrieval](SEARCH-004.md): candidate retrieval through the vector index defined here.
  - [SEARCH-001 · Shared semantic search contract](SEARCH-001.md): failure and fallback rules for search.
  - [ADMIN-001 · Settings and index administration](ADMIN-001.md): adapter matrix, Enable action and diagnostics display.
  - [INDEX-001 · Bulk indexing, statistics and post lifecycle](INDEX-001.md): callers of replace, delete, count and clear.
  - [PARSE-001 · Post fragment extraction](PARSE-001.md): fragment metadata.
  - [API-002 · Configurable embedding dimension](API-002.md): D comes from the embedding dimension setting; a dimension mismatch is reported through the embedding status, not as an unusable generation.

---

## Summary

`mariadb_vector` is a vector index backend for sites whose WordPress database is MariaDB 11.8 or later. It stores each indexed fragment's embedding in MariaDB's native `VECTOR(D)` column and maintains a native vector index on that column with the Euclidean metric. [SEARCH-004](SEARCH-004.md) uses that index for approximate nearest-neighbor retrieval. [MariaDB vector overview](https://mariadb.com/docs/server/reference/sql-structure/vectors/vector-overview) · [MariaDB vector settings](https://mariadb.com/docs/server/reference/sql-structure/vectors/vector-system-variables)

This spec covers the registry descriptor, the read-only probe, provisioning of index generations with their vector index, the shared write, statistics, clear and export operations from [STORE-001](STORE-001.md#shared-contract), and the storage guarantees retrieval relies on.

The backend uses the WordPress database connection (`$wpdb`). It has no separate host, credentials or connection settings.

---

## Goals

- Register `mariadb_vector` so the adapter matrix lists it with its name, description, setup steps and probe result.
- Report through a read-only probe whether this site's database can host the backend, with a reason naming the missing requirement when it cannot.
- Provision an empty, isolated target generation with a Euclidean vector index when the switching job asks for one, and report when it is ready.
- Implement every shared index operation with the failure semantics in STORE-001: per-post atomic replacement, idempotent deletion, distinct counts, clear, and complete export for migration.
- Keep each site's data and each generation separate.
- Report a live generation whose table, metadata or vector index is missing or incompatible as unusable, never as empty, and never report such a generation as ready for activation.

## Non-goals

- MySQL, TiDB, and MariaDB before 11.8, including the 11.7 rolling releases. MySQL 9 is [STORE-003](STORE-003.md). These servers are reported as unsupported.
- Ranking and result shaping ([SEARCH-004](SEARCH-004.md)).
- Tuning the vector index: its `M` parameter and the server's `mhnsw_*` settings stay at the server's values.
- Cosine or dot-product distance.
- A separate database connection or credentials for the vector index.
- Changing the embedding model or dimension of an existing generation, and migrating a generation between schema versions. A model mismatch is reported as unusable, and a dimension that differs from the setting through the embedding status ([API-002](API-002.md)), and a new Enable builds a fresh generation.
- The switching job itself: batching, checkpoints, worker ownership, write coordination, recovery rebuild and publishing the active ID belong to [STORE-001](STORE-001.md#switching-adapters). This spec defines only what that job asks of `mariadb_vector`. An end-to-end switch through Settings → AI Search is verified with that job.
- Dropping old generations and uninstall cleanup. Staging generations from failed or abandoned switches, and live generations left behind after switching away, stay in the database untouched.

---

## Admin UI contract

The adapter matrix ([ADMIN-001](ADMIN-001.md)) shows `mariadb_vector` from its descriptor and probe. No JavaScript change is needed.

- **Name:** “MariaDB vector index”.
- **Description:** native Euclidean nearest-neighbor retrieval in the site's own MariaDB database.
- **Setup instructions,** as ordered text steps that together state:
  1. The WordPress database must be MariaDB 11.8 or later with InnoDB. MySQL and earlier MariaDB releases are not supported.
  2. The WordPress database account needs every privilege the probe checks, named individually (see [Server-side contract](#server-side-contract)).
  3. Reload Settings → AI Search and select Enable. The plugin creates the index, copies the current index into it, and switches only after the new index is ready.
  4. Results are approximate: the vector index can occasionally miss a relevant post.
- **Is supported = No** shows the probe reason from the reason table below.

---

## Data model

### Generations

A generation is one self-contained copy of the site's `mariadb_vector` index: one fragment table with its vector index, plus a metadata record. Each site has at most one **live** generation, the one the strategy uses when `mariadb_vector` is the active backend. A **staging** generation is one a switch is building. Only the most recently prepared generation can be activated. Earlier staging generations and **retired** generations (former live ones) stay in the database and are never used again.

- The table name is derived only from the site's `$wpdb->prefix`, a fixed plugin base name distinct from those of `mysql_scan` and `mysql_vector`, and a positive integer generation number assigned by the plugin. The identifier must fit the 64-character limit. If it cannot, the probe reports unsupported.
- Each generation's metadata record is persisted in the site's database: schema version (`1` for this spec), embedding model, dimension D, and state (`provisioning`, `staging`, `live`, `retired` or `failed`). The probe and strategy read it from the database. `mariadb_vector` metadata is kept apart from `mysql_vector` metadata.
- D is the embedding dimension setting at provisioning time, one of 256, 512, 768, 1024 or 1536 ([API-002](API-002.md)); the job passes it to prepare. The model is `text-embedding-3-small` (`Data::EMBEDDING_MODEL` in `includes/data.php`). The physical index check and readiness compare the column type with the generation's own D. A live generation whose D differs from the current setting stays usable for reads and administration and is reported through the embedding status, not as unusable.

### Fragment table

The table uses InnoDB.

| Field | Type and rule |
| --- | --- |
| row key | Unsigned integer primary key assigned by the server. It is the fragment identity SEARCH-004 retrieves and merges by. It is unique within a generation. A replacement inserts new rows with new keys. |
| post ID | Unsigned integer, required. |
| ordinal | 0-based position of the fragment in the replacement array, required. (post ID, ordinal) is unique within a generation and indexed for replacement and export. |
| post type | Text up to 64 characters, required (the fragment's `source`). |
| title, URL, text | `post_title`, `post_url`, `fragment` from [PARSE-001](PARSE-001.md), stored verbatim. A value the column cannot hold fails the replacement. It is never truncated. |
| embedding | `VECTOR(D) NOT NULL`, covered by the table's single vector index, created with explicit `DISTANCE=EUCLIDEAN`. |

Fragment keys other than those above (for example custom keys added through `jet-ai-search/post-fragments`) are not persisted, as in `mysql_scan`.

### Vector encoding

- Writes bind each validated embedding as JSON array text and store it with `VEC_FromText()`. The stored value is the single-precision rounding of each written coordinate.
- Export returns the stored float32 coordinates without loss of precision. Text output that rounds coordinates to fewer significant digits than float32 needs is not used.

### Export format

`read_post_batch()` returns the same structure as `mysql_scan` (`includes/vector-index/adapters/mysql-scan/index.php`): `posts` maps post ID to its fragments in ordinal order, and each fragment has `post_id`, `post_title`, `post_url`, `fragment`, `source` and `embedding` (a list of D PHP floats). It also returns `next_cursor` (the last post ID in the batch, or the input cursor when the batch is empty) and `done`.

### Usable live generation

When `mariadb_vector` is active, its live generation is usable only when all of these hold:

- its metadata record exists with state `live`, schema version `1`, and the current embedding model and dimension;
- its fragment table exists;
- the table has a vector index on `embedding` that uses the Euclidean metric.

### Compatibility

- There is no legacy `mariadb_vector` data. Existing `mysql_scan` or `mysql_vector` rows reach this backend only through the STORE-001 copy, which reuses their embeddings.
- A stored embedding is the single-precision rounding of the written value. Every consumer must accept that precision.

---

## Server-side contract

### Probe

The probe is read-only. It issues no DDL or DML, creates, alters, truncates or drops nothing, and writes no option. It runs the checks below in order and stops at the first one that fails. It then reports `supported: false` with that check's reason and issues no query for any later check. It reports `supported: true` only when every check passes. A server that fails an early check usually fails later ones too (MariaDB 10.11, for example, has no vector functions), so the earliest failure is the one reported.

| # | Condition | Reason must state |
| --- | --- | --- |
| 1 | The server is not MariaDB (for example MySQL or TiDB). | MariaDB 11.8 or later is required, and the detected server. |
| 2 | The MariaDB version is below 11.8.0. | The detected version and the 11.8 minimum. |
| 3 | `VEC_FromText` of D-dimension literal vectors, or `VEC_DISTANCE_EUCLIDEAN` between them, fails or returns an unexpected distance. | Vector support is missing. |
| 4 | The vector index settings (`mhnsw_*` system variables) cannot be read. | Vector indexes are not available. |
| 5 | InnoDB is not available. | InnoDB is required. |
| 6 | Effective grants cannot be read. | Privileges could not be verified. |
| 7 | A privilege required for provisioning or transactional reads and writes is missing. | Each missing privilege by name. |
| 8 | The table prefix has characters outside `[A-Za-z0-9_]`, or a derived table identifier exceeds 64 characters. | The table prefix cannot be used, or is too long. |
| 9 | `mariadb_vector` is active and its live generation is unusable. | Which part is unusable: metadata, table, or vector index. |

- The server identity and version come from `$wpdb->db_server_info()`. A leading `5.5.5-` compatibility prefix is ignored, so `5.5.5-11.8.3-MariaDB` is MariaDB 11.8.3.
- The required privileges on the WordPress database are `SELECT`, `INSERT`, `UPDATE`, `DELETE` and `CREATE`. Creating the table with its indexes inline needs no separate `INDEX` privilege.
- When `mariadb_vector` is not active, a site with no generation is supported once checks 1–8 pass, whatever generations or tables already exist. Existing generations do not affect support then, because Enable always prepares a new one.

### Target lifecycle

This backend implements the [target lifecycle in STORE-001](STORE-001.md#target-lifecycle) as follows.

- **Prepare target.** Create a new staging generation for this site, with a generation number no existing generation or table of this site uses: the metadata record (first `provisioning`, then `staging`) and the InnoDB table with its `VECTOR(D) NOT NULL` column and Euclidean vector index. After creation, verify that the table's vector index is on `embedding` and uses the Euclidean metric. Prepare never touches the live generation, any other site's tables, the active backend ID, the source backend's data or any other generation. On success it returns the generation number. Failures are handled by when they happen:
  1. **Before a generation number is recorded** (for example the metadata storage cannot be created or the new `provisioning` record cannot be inserted): return a `WP_Error` whose data has the raw database error and no generation number. No metadata record and no fragment table exist for the attempt.
  2. **After the `provisioning` record exists** (table creation, index verification, or saving the `staging` state fails): return a `WP_Error` whose data has the generation number and the raw database error, then try to set the record to `failed`. If saving `failed` also fails, the error is still returned and the record stays `provisioning`. A fragment table that was already created stays in place, unused.
  3. A record in `provisioning` or `failed` is never ready and can never be activated. A later prepare always takes a number above every recorded generation and existing table of this site, so it yields a new, empty generation whatever an earlier attempt left behind.
- **Target index.** The shared index operations below, bound to the staging generation. The switching job copies and applies coordinated writes through it. SEARCH-004 retrieval on it searches the staging generation.
- **Readiness status.** MariaDB maintains the vector index during each write, so readiness needs no build step. A prepared generation is `ready` when all of these hold: its metadata state is `staging` or `live`; its schema version, model and dimension match the current schema version and embedding model; its table exists; and the table's vector index is on `embedding` and uses the Euclidean metric. Otherwise it is `failed`, with a safe reason naming the first problem in that order: missing metadata or a `provisioning` or `failed` state; a schema version, model or dimension mismatch (naming which); a missing table; a missing or non-Euclidean vector index. Readiness therefore applies the same metadata and index rules as the [usable live generation](#usable-live-generation), so a generation that would be unusable once live is never `ready`. For example, a plugin update that changes the embedding model while a switch is pending makes its target `failed`, and a new Enable prepares a fresh generation. Readiness never fails because time has passed.
- **Activate target.** Refused with a `WP_Error`, leaving all generations unchanged, unless the target is the most recently prepared generation, its state is `staging` and its readiness is `ready`. A metadata mismatch, `provisioning` or `failed` state, missing table or missing or non-Euclidean index therefore refuses activation. On success, in one transaction, the staging generation's metadata becomes `live` and the previous live generation of this site, if any, becomes `retired` and is left in place. From then on, a strategy resolved for `mariadb_vector` uses that generation. Activation does not change the active backend ID; STORE-001 publishes that.

### Caller transactions

`START TRANSACTION` implicitly commits a transaction that is already open on the connection. A plugin that saves a post inside its own transaction, which triggers auto-fetch and `replace_post_fragments()`, would otherwise have its unrelated writes committed by this backend and lose its ability to roll back.

- Before replacement and activation start their transaction, the backend reads `@@in_transaction`. The value must be `0`. If it is not, or if the statement fails or a `query` filter cancels it, the operation returns a `WP_Error` and issues no `START TRANSACTION`, `COMMIT` or `ROLLBACK`. When a transaction is open, the safe message says that another transaction is open on this connection. The caller's work stays uncommitted, and auto-fetch reports the error through `jet-ai-search/index-failed` like any other failure.
- Export and search run the same check before their snapshot, as specified with [SEARCH-004](SEARCH-004.md).
- Single-statement operations (`delete_post`, an empty replacement, `clear` and counts) start no transaction. Inside a caller's transaction they join it and are rolled back with it.

### Strategy resolution

`create_index()` binds the site's live generation. It never provisions. When `mariadb_vector` is active and its live generation is unusable, every shared operation returns a `WP_Error`. None returns an empty result in that case, and none creates a table.

### Shared index operations

All operations act on exactly one generation of the current site and bind every value as a parameter.

- **`replace_post_fragments(post_id, fragments)`.**
  1. Validate the whole set before any write. The post ID must be a positive integer. Every fragment must have an embedding of exactly D integers or floats, each finite and within single-precision range (no NaN, ±Infinity or magnitude above about 3.4028235e38), and a post type of 1 to 64 characters.
  2. A failed validation returns a `WP_Error` and writes nothing.
  3. In one transaction, delete the post's rows and insert the complete set with ordinals 0…n−1.
  4. Concurrent replacements of the same post are serialized per site, generation and post, so the result is exactly one of the submitted sets and both calls succeed. Serialization must not rely on InnoDB gap locks, which can deadlock concurrent first inserts of an absent post.
  5. Any storage failure rolls back, preserves the previous rows, and returns a `WP_Error`.
  6. An empty set behaves as `delete_post`.
- **`delete_post(post_id)`.** Removes that post's rows only. Returns `true` if the post was absent.
- **`count_indexed_posts_by_type()`.** Returns `post_type => number of distinct post IDs`. An empty generation returns `[]`. A failure returns a `WP_Error`, never `[]` or zeros.
- **`clear()`.** Removes every fragment of this generation, and so every vector index entry, in bounded batches. The table and its vector index remain, and the generation stays usable and ready without a new prepare. Clear must complete for a generation of 100,000 fragments at D = 1536. It does not use `TRUNCATE`, which needs the `DROP` privilege. A failure returns a `WP_Error`.
- **`read_post_batch(after_post_id, limit)`.**
  - Select up to `limit` distinct post IDs greater than the cursor, in ascending order.
  - Return each selected post's complete fragments in ordinal order with decoded embeddings. Read the batch from one consistent snapshot, so a replacement committed during the read is seen whole or not at all. A connection with an open transaction returns a `WP_Error` instead, because starting the snapshot would commit that transaction.
  - `done` is true when no post ID greater than the batch's last post ID exists.
  - A row whose embedding does not decode to D finite numbers, or whose required fields are NULL, makes the whole batch return a `WP_Error` that names the post ID. No partial batch is returned.
- **`search(embedding, options)`.** Retrieval on a usable live or staging generation is specified in [SEARCH-004](SEARCH-004.md). On an unusable generation, `search()` returns the unusable-generation error like every other operation.

### Errors

Failures are `WP_Error` objects whose code identifies the operation's failure class. The message is safe to display: it contains no SQL text, table name, credentials or raw server error. The raw server error, the backend ID `mariadb_vector` and the generation number, when one has been assigned, go in the error data only. Admin surfaces follow [ADMIN-001](ADMIN-001.md) and show only the message.

---

## Extensibility

- The descriptor is registered by the plugin in `Registry::register_default_adapters()` (`includes/vector-index/registry.php`) under the allowed ID `mariadb_vector`, and implements `Vector_Index\Target_Lifecycle` (`includes/vector-index/target-lifecycle.php`). Third-party code cannot replace it (STORE-001 rejects duplicates).
- Existing hooks keep their behavior: `jet-ai-search/post-fragments` supplies fragments, `jet-ai-search/index-failed` receives auto-fetch failures (`includes/auto-fetch.php`), and `jet-ai-search/search-failed` receives search failures. This backend adds no hooks.

---

## Performance considerations

- Replacement runs once per indexed post on manual fetch and auto-fetch and touches only that post's rows. Each inserted fragment also updates the vector index, so writes cost more than in `mysql_vector`.
- Export reads at most `limit` posts per call. It never loads the whole generation.
- A `VECTOR(1536)` value takes 6,144 bytes, against about 20 KB for the JSON text `mysql_scan` stores. The vector index adds storage on top.
- Resolving the strategy checks the live metadata, table and vector index with a bounded number of metadata queries and no table scan.

---

## Security considerations

- The probe and all operations run with the WordPress database account. No credentials are stored or displayed.
- Values (post IDs, text, vector text, limits, lock names) are always bound. Identifiers come only from `$wpdb->prefix`, the fixed base name and the integer generation number. A prefix containing characters outside `[A-Za-z0-9_]` is treated as unsupported and never interpolated.
- Capability and nonce checks for Enable are owned by [ADMIN-001](ADMIN-001.md) and STORE-001. This backend performs DDL only when the switching job calls prepare, and it never drops a table.
- Probe reasons and error messages never include raw server errors, SQL or connection details.

---

## Observability / debugging

- Probe reasons name the failing requirement, including which part of an unusable live generation is missing or incompatible.
- Storage errors carry the backend ID, generation number and raw server error in `WP_Error` data, for logging through the existing failure actions.

---

## Acceptance criteria

Fixture notes: “capable MariaDB” means a disposable MariaDB 11.8 or later server whose WordPress database account has the documented privileges. Vectors are D = 1536 unless stated. “Float32 equal” means equal to the value after a PHP `pack('g')`/`unpack('g')` round trip.

- [ ] **AC-01 Registered descriptor:** Given the plugin is loaded, when the registry's admin snapshot is built, then it contains one implemented `mariadb_vector` row with the name “MariaDB vector index”, a non-empty description, and setup steps that state the MariaDB 11.8 minimum, InnoDB, every privilege the probe checks, and that results are approximate.
- [ ] **AC-02 Read-only probe of a capable fresh server:** Given a capable MariaDB with no `mariadb_vector` generation and `mysql_scan` active, when the probe runs, then it returns `supported: true` with an empty reason, and the table list, every table's indexes and all plugin options are unchanged.
- [ ] **AC-03 Unsupported environments give a reason:** For each condition N from 1 to 8 in the probe reason table, given an environment where checks 1 to N−1 pass and check N fails (N = 1: MySQL 9; 2: MariaDB 10.11; 3: failing vector functions; 4: unreadable vector settings; 5: no InnoDB; 6: unreadable grants; 7: an account missing one privilege; 8: an unsafe prefix and, separately, a too long prefix), when the probe runs, then it returns `supported: false` with a reason containing row N's required content, issues no query belonging to a check after N, and changes nothing, as in AC-02. Given scripted answers where checks 2 and 5 both fail, the reason is row 2's.
- [ ] **AC-04 Server identity and version parsing:** Given server info strings `11.8.0-MariaDB`, `5.5.5-11.8.3-MariaDB-log` and `12.1.2-MariaDB`, the identity and version checks pass. Given `11.7.2-MariaDB`, `5.5.5-10.11.9-MariaDB` and `9.7.4`, the probe returns `supported: false` with the reason for row 2, row 2 and row 1 respectively.
- [ ] **AC-05 Unusable live generation is reported, not hidden:** Given `mariadb_vector` active with a populated live generation, when its table is dropped, its metadata gives schema version 2 or a different model or dimension, its vector index is dropped, or its vector index is recreated with `DISTANCE=COSINE` (one case per run), then the probe returns `supported: false` with a reason naming the metadata, table or vector index. `count_indexed_posts_by_type()`, `read_post_batch(0, 10)`, `replace_post_fragments()`, `delete_post()` and `clear()` each return a `WP_Error`, and no table is created. Search on an unusable generation is covered by SEARCH-004.
- [ ] **AC-06 Prepare an empty target generation:** Given a capable MariaDB with `mysql_scan` active and indexed, when prepare runs, then a new InnoDB table exists for this site with a `vector(1536) NOT NULL` embedding column and exactly one vector index, on `embedding`, using the Euclidean metric. Its metadata record holds schema version 1, model `text-embedding-3-small`, dimension 1536 and state `staging`. It holds no rows. The active backend ID and the `mysql_scan` rows are unchanged.
- [ ] **AC-07 Readiness status:** Given a just-prepared generation, readiness returns `ready`, also after 1,000 fragments are written to it. It returns `failed` with a safe reason naming the problem in each of these cases (one per run): the table has been dropped; the metadata record is missing; the state is `provisioning` or `failed`; the schema version is 2; the model differs from the current one; the dimension is 1024; the vector index has been dropped; the vector index has been recreated with `DISTANCE=COSINE`. Repeated checks never change `ready` or `failed` to another state by time alone.
- [ ] **AC-08 Failed provisioning keeps the current selection:** Given `mysql_scan` active with indexed posts, each of these simulated failures during prepare returns a `WP_Error`, leaves the active backend ID and every `mysql_scan` row unchanged, and is followed by a successful prepare that yields a different, empty, `ready` generation:
  - creating the metadata storage, or inserting the `provisioning` record, fails: the error data has the raw database error and no generation number, and no record or fragment table exists for the attempt;
  - the fragment table's `CREATE TABLE` fails: the error data names the generation, its record is `failed`, and activating it is refused;
  - the `CREATE TABLE` fails and saving the `failed` state also fails: the error data names the generation, its record stays `provisioning`, its readiness is `failed`, and activating it is refused;
  - the table is created but saving the `staging` state fails: the error data names the generation, the record is not `staging`, and activating it is refused.
- [ ] **AC-09 Activation:** Given a target that is not the most recently prepared generation, is in `provisioning` or `failed` state, or whose readiness is `failed` for any AC-07 reason, including a schema version, model or dimension mismatch, activate returns a `WP_Error` and every generation's state is unchanged. Given the most recent staging generation is `ready` and the site already has a live generation, activate makes the staging generation `live` and the previous one `retired`, with its table and rows unchanged. A strategy resolved for `mariadb_vector` afterwards reads and writes only the new live generation.
- [ ] **AC-10 Repeated replacement:** Given a live generation where post 10 has 3 fragments, when post 10 is replaced with set B (2 fragments) and then with set C (4 fragments), then `read_post_batch(9, 1)` returns exactly C's 4 fragments in submitted order, with metadata equal and embeddings float32 equal.
- [ ] **AC-11 Concurrent replacement of one post:** Given post 10 is absent, when two database connections replace post 10 at the same time with sets B (2 fragments) and C (4 fragments), then both calls return `true` and post 10 afterwards holds exactly B or exactly C, with no mixture or duplicate ordinals. Repeating the race 20 times never produces another outcome.
- [ ] **AC-12 Validation before commit:** Given post 10 holds set A and post 11 holds set X, when post 10 is replaced with a set in which one fragment has 1535 or 1537 numbers, NaN, INF, 1e39, a non-numeric value, no embedding, or an empty or 65-character post type (one case per run), then each call returns a `WP_Error`, and posts 10 and 11 still hold A and X.
- [ ] **AC-13 Injected write failure:** Given post 10 holds set A, when replacing it with a 3-fragment set and the database rejects the second fragment's insert, then the call returns a `WP_Error` and post 10 still holds exactly A.
- [ ] **AC-14 Empty replacement and repeated deletion:** Given posts 10 and 11 are indexed, when post 10 is replaced with an empty set, then post 10 is absent and post 11 is unchanged. Calling `delete_post(10)` twice more returns `true` both times.
- [ ] **AC-15 Distinct counts by type:** Given posts 10 (type `post`, 3 fragments), 11 (`post`, 1) and 12 (`page`, 2), `count_indexed_posts_by_type()` returns `['post' => 2, 'page' => 1]`. An empty live generation returns `[]`. A failed count query returns a `WP_Error`.
- [ ] **AC-16 Clear:** Given a live generation with fragments, when `clear()` runs, then it returns `true`, counts return `[]`, the table still has its Euclidean vector index, readiness returns `ready` without a new prepare, and a new replacement succeeds and is exported. Given a generation of 100,000 fragments, clear also succeeds. Given a failing clear query, it returns a `WP_Error`.
- [ ] **AC-17 Export across page boundaries:** Given posts 3, 5, 8, 13 and 21 with 1–3 fragments each, `read_post_batch(0, 2)` returns posts 3 and 5 with `done: false` and `next_cursor: 5`. `read_post_batch(5, 2)` returns 8 and 13 with `done: false`, and `read_post_batch(13, 2)` returns 21 with `done: true`. Every fragment's metadata matches what was written, in ordinal order, and its embedding is float32 equal to what was written, including coordinates such as `0.1`, `1/3` and `1.0000001` that need nine significant digits. An empty generation and a cursor of 21 each return no posts with `done: true`.
- [ ] **AC-18 Corrupt rows fail the batch:** Given a generation where one row of post 8 has a NULL title, text or post type (written directly in the fixture), when a batch including post 8 is read, then it returns a `WP_Error` naming post 8 and no posts. A stored embedding that decodes to fewer than D numbers or to a non-finite number has the same result; where the server refuses to store such a value, simulate the read.
- [ ] **AC-19 Consistent export of one post:** Given post 10 holds set A, when `read_post_batch(9, 1)` runs while another connection repeatedly commits replacements of post 10 with sets B and A, then every batch holds exactly A or exactly B.
- [ ] **AC-20 Site and generation isolation:** Given site A's live generation, site A's staging generation and site B's live generation each hold post 10, when site A's live strategy replaces, deletes, counts, exports and clears, then only site A's live generation changes or is reported.
- [ ] **AC-21 Bound values and trusted identifiers:** Given a fragment whose title, URL and text contain `'`, `"`, `\`, `;`, `--`, a NUL byte and non-ASCII text, when it is replaced and exported, then the values round-trip byte for byte. Given a `$wpdb->prefix` containing a character outside `[A-Za-z0-9_]`, the probe reports unsupported and no SQL uses that prefix.
- [ ] **AC-22 Safe diagnostics:** Given any failure in AC-03, AC-05, AC-07, AC-08, AC-09, AC-12, AC-13, AC-15 or AC-16, the returned reason or `WP_Error` message contains no SQL statement, table name, credential or raw server error text. For storage failures, the raw server error and the backend ID `mariadb_vector` are present in the error data, and so is the generation number whenever one was assigned (AC-08 states the one case without it).
- [ ] **AC-23 Old generations are kept:** Given site A has a staging generation left by a failed switch (with rows) and a live generation from an earlier period when `mariadb_vector` was active, while `mysql_scan` is active, when prepare runs again, then both earlier tables, their rows, indexes and metadata are unchanged, and the new staging generation is a different, empty table.
- [ ] **AC-24 Copy from the stock index:** Given a site on `mysql_scan` with indexed posts of two types, when every batch from its `read_post_batch()` is written through a prepared `mariadb_vector` target's `replace_post_fragments()` and the target is activated, then the target's counts equal the source counts and its export returns every source post with equal metadata and float32-equal embeddings.
- [ ] **AC-25 Search before SEARCH-004:** Given `mariadb_vector` active with a usable, populated live generation and SEARCH-004 not implemented, a direct `search()` with a valid embedding returns a `WP_Error`, not `[]`, and issues no database statement. Its message says semantic search is not yet available for this backend, and its data has the backend ID and generation number. An AI-eligible WordPress search with a visible keyword match returns the keyword results, fires `jet-ai-search/search-failed` once with that error and exposes it through `get_last_error()`.
- [ ] **AC-26 Caller's open transaction is never committed:** Given a live generation where post 10 holds set A and post 11 holds set X, a ready staging generation, and a fixture connection that has started a transaction and inserted a row into a scratch table, when `replace_post_fragments(10, B)` or `activate_target(staging)` runs on that connection (one case per call), then the call returns a `WP_Error` whose message contains no SQL statement, table name, credential or raw server error text, with the backend ID `mariadb_vector` in its data. After the fixture rolls back, the scratch row is absent, post 10 still holds A, and the previous live generation is still live with the staging generation still `staging`. Given the same open transaction, `replace_post_fragments(10, [])` and `delete_post(11)` return `true`, and after the rollback posts 10 and 11 are unchanged. With no transaction open, the replacement and activation succeed.

---

## Test plan

Test levels:

- **PHP unit:** plugin code with the scripted `$wpdb` test double. No real database.
- **WordPress integration:** requests through `pre_get_posts` on a WordPress test install whose database is the disposable MariaDB 11.8 server below, with a controlled embedding response.
- **MariaDB integration:** PHP calls through a WordPress database connection to a disposable MariaDB 11.8 or later server started by the test harness, with a database name ending in `_tests` and no other site data. Each test uses its own table prefix. The harness's existing MariaDB 10.11 and MySQL servers serve the unsupported-probe rows. See [tests/README.md](../tests/README.md).

| Criteria | Level | Entry point | Fixtures and notes |
| --- | --- | --- | --- |
| AC-01 | PHP unit | Registry admin snapshot | Default registry. |
| AC-02 | MariaDB integration | Probe | Capture tables, `SHOW INDEX` output and plugin options before and after. |
| AC-03 | MariaDB integration, PHP unit | Probe | Integration: MySQL 9 (row 1), MariaDB 10.11 (row 2), an account without one privilege (row 7). Unit with scripted answers for every row, including rows 3–6 and 8 and the two-failure case; record the issued queries to show that later checks were skipped. |
| AC-04 | PHP unit | Probe | Scripted server info strings. |
| AC-05 | MariaDB integration | Probe, count, read, replace, delete, clear | Active populated live generation, then drop the table or index, recreate the index with `DISTANCE=COSINE`, or edit the metadata. |
| AC-06, AC-07, AC-09, AC-23 | MariaDB integration | Prepare, readiness, activate | Real generations on one test site. Inspect `SHOW CREATE TABLE` and index metadata. For AC-07 and AC-09, edit the metadata record directly (state, schema version, model, dimension) or drop or recreate the index. |
| AC-08 | PHP unit, MariaDB integration | Prepare | `$wpdb` wrapper that fails the chosen statement once against the real server (metadata storage creation, record insert, fragment `CREATE TABLE`, the `failed` state update together with `CREATE TABLE`, the `staging` state update), then a normal prepare. Inspect the error data, metadata records, tables and the active ID. |
| AC-10, AC-12, AC-14, AC-15, AC-17, AC-18, AC-21 | MariaDB integration | Shared operations | Fixed posts and vectors as stated. AC-12 also runs as PHP unit. Direct SQL for corrupt rows; scripted reads where the server rejects the value. |
| AC-11, AC-19 | MariaDB integration | Replace and read on two connections | Two PHP processes started together, as in the existing race worker. Repeat AC-11 20 times. |
| AC-13, AC-15 failure, AC-16 failure | MariaDB integration | Shared operations | `$wpdb` wrapper that fails the chosen query once against the real server. |
| AC-16 volume | MariaDB integration (slow group) | Clear | 100,000 fragments built with server-side copies. |
| AC-20 | MariaDB integration | Shared operations | Second site with another prefix, plus a staging generation. |
| AC-22 | PHP unit, MariaDB integration | Same as each referenced criterion | Assert on message text and on error data. |
| AC-24 | MariaDB integration | `mysql_scan` export, target `replace_post_fragments()`, activate | `mysql_scan` and `mariadb_vector` on the same MariaDB test database with two post types. |
| AC-25 | PHP unit, WordPress integration | `search()` on the live strategy; `pre_get_posts` | Unit: usable live strategy with the query log, a valid embedding. WordPress: a test install on the MariaDB server with `mariadb_vector` active, a controlled embedding response and a keyword-matching visible post. |
| AC-26 | MariaDB integration | Replace, activate and delete on the fixture connection | Scratch table created before the caller's `START TRANSACTION`. Assert after the fixture's `ROLLBACK`. |

---

## Open questions / TODO

- None.
