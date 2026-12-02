---
id: STORE-002
type: storage
relationships: ["STORE-001", "INDEX-001", "SEARCH-002", "API-002"]
implements_with: {"files": ["includes/vector-index/adapters/mysql-scan/db.php", "includes/vector-index/adapters/mysql-scan/index.php", "includes/vector-index/vector-codec.php", "includes/vector-index/transaction.php"]}
acceptance_criteria: ["Embeddings round-trip as float32 BLOBs.", "Two fragments for one post may coexist.", "An unsuccessful replacement preserves the previous rows.", "A caller's open transaction is never committed."]
---

# STORE-002. Stock MySQL and PHP scan storage

## Status

- Last updated: 2026-12-02
- Related [STORE-001 · Vector index contract and backend registry](STORE-001.md), [SEARCH-002 · Stock MySQL search](SEARCH-002.md), [API-002 · Configurable embedding dimension](API-002.md)

## Data model

The `mysql_scan` backend uses `{wpdb prefix}jet_ai_embeddings_index` with the current site's charset and collation. The schema has an auto-increment `BIGINT(20)` primary key `ID`, a `BIGINT(20)` `post_id`, text columns `post_title`, `post_url`, and `source` (post type), a `LONGTEXT` column `fragment`, and a `MEDIUMBLOB NOT NULL` column `embedding`. Multiple rows may share a post ID.

Each embedding is stored as D little-endian float32 values, `pack('g*', ...)`, exactly 4 × D bytes: the encoding `sqlite_buckets` uses ([STORE-005](STORE-005.md)), through the shared `Vector_Index\Vector_Codec`. A row's D is its byte length divided by 4. Writes accept only D integers or floats that are finite and within the finite float32 range; a vector is stored rounded to float32, so reads return float32-rounded values. The BLOB is bound as a `%s` value in prepared SQL, which escapes every byte, including NUL, quote and backslash.

The plugin has not been released, so JSON embeddings are not supported and there is no migration. A development table created by an earlier build (`embedding LONGTEXT`) is reported as incompatible by the probe; drop the table and delete the `jet_ai_search_mysql_scan_dimension` option, then fetch content again. The table is provisioned again on the first write.

## Server-side contract

The strategy uses WordPress's database connection. The existing database helper creates a missing table with `dbDelta`. Replacing a post's rows must fulfill the shared failure semantics in [STORE-001](STORE-001.md). Statistics count distinct post IDs by source, and clear removes all rows in the site-prefixed table. A missing index on a fresh site behaves as an empty index for reads.

### Caller transactions

`START TRANSACTION` implicitly commits a transaction already open on the connection. A plugin that saves a post inside its own transaction, which triggers auto-fetch, would otherwise have its unrelated writes committed and lose its ability to roll back.

- Before provisioning the table and starting the replacement transaction, `replace_post_fragments()` issues a one-shot `SET TRANSACTION READ WRITE`. MySQL and MariaDB refuse it (error 1568) while a transaction is open, it commits nothing, needs no privilege and leaves the isolation level unchanged.
- If it is refused, the replacement returns a `WP_Error` with a safe message saying that another transaction is open on this connection, and it issues no DDL, `START TRANSACTION`, `COMMIT` or `ROLLBACK`. The caller's work stays uncommitted.
- Search uses a one-shot `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ` before starting a snapshot for a multi-page scan. If the caller has a transaction open, search reads all candidates in one statement in that transaction, without committing or rolling it back. See [SEARCH-002](SEARCH-002.md).
- Deletes, empty replacements, counts and export start no transaction.

## Availability and migration

Use read-only connection, schema and privilege checks for the site-prefixed table. On a fresh site, a missing table is supported when the connection can provision it and perform the required index operations. Provision on the first write. An unusable connection, incompatible schema or insufficient privileges returns unsupported with an actionable reason. A failed read or count returns an error. Probe execution never creates or truncates a table.

For a switch, page through distinct post IDs in ascending order and read all rows for each selected post. Decode each BLOB to D finite floats and preserve the fragment metadata. The exported vectors are the stored float32-rounded values, which every target accepts unchanged (the native backends store float32 as well). A BLOB that is not 4 × D bytes, holds a non-finite value, or a failed query fails the batch so that a partial export cannot activate.

The probe also reads the `embedding` column's type: a table whose `embedding` column is not a BLOB type is unsupported, with a reason telling the administrator to drop the table and fetch content again.

## Current implementation and known gaps

The writer currently deletes existing rows before parsing and embedding, then inserts vectors individually. The helper fills schema defaults and serializes array values. Only the primary key is indexed in the current schema, so filtering and per-post deletion can scan rows. Statistics currently collect distinct source/post pairs in PHP.

The legacy `ai_embeddings_install_table` GET trigger registers an `init` callback guarded by `manage_options` and lacks a nonce. Generic SQL helpers interpolate identifiers and some values and require trusted inputs. The cached table-existence flag can cause `create_table(true)` to return after dropping the table. Clear currently reports success without checking the database result. There is no registered versioned migration or uninstall cleanup.

## Acceptance criteria

- [ ] A replacement stores each vector as exactly 4 × D bytes of little-endian float32; `read_post_batch()` returns the float32-rounded values, and search ranks them. Vectors whose bytes include 0x00, 0x27 (quote) and 0x5C (backslash) round-trip unchanged.
- [ ] A vector with a non-finite or out-of-float32-range number, or of another length than the recorded D, is rejected before any SQL write. A stored BLOB of the wrong length or with a NaN or infinity makes `read_post_batch()` and `search()` return `WP_Error` naming the post, with no partial result.
- [ ] A table whose `embedding` column is text is reported unsupported by the probe, with the reason to drop and rebuild it.
- [ ] Probing a fresh site with adequate privileges leaves the table absent and reports support. Missing privileges give a reason. A failed count is distinguishable from zero.
- [ ] Two fragments for one post can coexist, and deleting that post preserves other posts' rows.
- [ ] A replacement write failure preserves the previous rows for that post.
- [ ] Clearing the index is scoped to the current site and reports actual database failures.
- [ ] **Caller's open transaction is never committed:** Given post 10 holds set A and post 11 holds set X, and the connection has started a transaction and inserted a row into a scratch table, when `replace_post_fragments(10, B)` runs on that connection, then it returns a `WP_Error` whose message contains no SQL, table name or raw server error and whose data names backend `mysql_scan`. After the caller rolls back, the scratch row is absent and post 10 still holds A. In the same open transaction, `replace_post_fragments(10, [])` and `delete_post(11)` return `true`, and after the rollback posts 10 and 11 are unchanged. With no transaction open, `replace_post_fragments(10, B)` succeeds.

## Test plan

Test an empty site and an existing table. Round-trip vectors containing NUL, quote and backslash bytes, and corrupt stored BLOBs directly in SQL. Insert two posts with multiple fragments, simulate a replacement failure, check distinct counts, delete one post, and clear the index.

The caller-transaction criterion is covered by `tests/integration/ScanCallerTransactionTest.php` on the disposable MySQL 9 server (13309). The scratch table is created before the caller's `START TRANSACTION`, and assertions run after the caller's `ROLLBACK`.
