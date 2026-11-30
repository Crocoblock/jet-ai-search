---
id: STORE-002
type: storage
relationships: ["STORE-001", "INDEX-001", "SEARCH-002"]
implements_with: {"files": ["includes/db.php", "includes/data.php"]}
acceptance_criteria: ["Existing stock MySQL rows remain usable.", "Two fragments for one post may coexist.", "An unsuccessful replacement preserves the previous rows."]
---

# STORE-002. Stock MySQL and PHP scan storage

## Status

- Last updated: 2026-11-30
- Related [STORE-001 · Vector index contract and backend registry](STORE-001.md), [SEARCH-002 · Stock MySQL search](SEARCH-002.md)

## Data model

The `mysql_scan` backend uses `{wpdb prefix}jet_ai_embeddings_index` with the current site's charset and collation. The existing schema has an auto-increment `BIGINT(20)` primary key `ID`, a `BIGINT(20)` `post_id`, text columns `post_title`, `post_url`, and `source` (post type), and `LONGTEXT` columns `fragment` and `embedding`. Embeddings are JSON numeric arrays. Multiple rows may share a post ID. Existing rows remain readable through this backend.

## Server-side contract

The strategy uses WordPress's database connection. The existing database helper creates a missing table with `dbDelta`. Replacing a post's rows must fulfill the shared failure semantics in [STORE-001](STORE-001.md). Statistics count distinct post IDs by source, and clear removes all rows in the site-prefixed table. A missing index on a fresh site behaves as an empty index for reads.

## Availability and migration

Use read-only connection, schema and privilege checks for the site-prefixed table. On a fresh site, a missing table is supported when the connection can provision it and perform the required index operations. Provision on the first write. An unusable connection, incompatible schema or insufficient privileges returns unsupported with an actionable reason. A failed read or count returns an error. Probe execution never creates or truncates a table.

For a switch, page through distinct post IDs in ascending order and read all rows for each selected post. Decode existing JSON vectors and preserve the fragment metadata. A malformed vector or failed query fails the batch so that a partial export cannot activate.

## Current implementation and known gaps

The writer currently deletes existing rows before parsing and embedding, then inserts vectors individually. The helper fills schema defaults and serializes array values. Only the primary key is indexed in the current schema, so filtering and per-post deletion can scan rows. Statistics currently collect distinct source/post pairs in PHP.

The legacy `ai_embeddings_install_table` GET trigger registers an `init` callback guarded by `manage_options` and lacks a nonce. Generic SQL helpers interpolate identifiers and some values and require trusted inputs. The cached table-existence flag can cause `create_table(true)` to return after dropping the table. Clear currently reports success without checking the database result. There is no registered versioned migration or uninstall cleanup.

## Acceptance criteria

- [ ] Existing JSON embeddings can be read without re-embedding.
- [ ] Probing a fresh site with adequate privileges leaves the table absent and reports support. Missing privileges give a reason. A failed count is distinguishable from zero.
- [ ] Two fragments for one post can coexist, and deleting that post preserves other posts' rows.
- [ ] A replacement write failure preserves the previous rows for that post.
- [ ] Clearing the index is scoped to the current site and reports actual database failures.

## Test plan

Test an empty site and an existing table. Insert two posts with multiple fragments, simulate a replacement failure, check distinct counts, delete one post, and clear the index.
