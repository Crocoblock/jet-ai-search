---
id: STORE-005
type: storage
relationships: ["STORE-001", "SEARCH-005", "ADMIN-001", "INDEX-001"]
implements_with: {}
acceptance_criteria: ["A fresh private directory passes a read-only probe without creating a file. Missing PDO SQLite, unsafe paths and insufficient permissions give actionable reasons.", "After a failed replacement, old vectors and bucket memberships remain searchable together.", "Replacing a post twice yields one complete replacement. An injected write failure preserves its previous fragments.", "Export across a page boundary preserves all fragment metadata and numeric vectors within float32 precision. Counts, deletion and clear respect site and generation boundaries."]
---

# STORE-005. SQLite storage for PHP vector buckets

## Registry and setup

Register `sqlite_buckets` as “SQLite with PHP vector buckets”. Describe it as a local SQLite file with indexed bucket lookups and PHP scoring. Setup instructions for the administrator:

1. Enable PDO SQLite in the PHP runtime serving WordPress.
2. Configure a private absolute local directory using `JET_AI_SEARCH_SQLITE_DIR` in wp-config.php. Create it outside all web-served directories. Give the WordPress PHP user write and traversal permission. Keep database, journal and backup files private.
3. Reload Settings → AI Search and select Enable. The plugin provisions a separate file per installation, site and index generation. Sites sharing a host must use separate private directories or distinct installation namespaces.

The probe checks driver availability, the canonical path and directory access, and inspects an existing file read-only for readability, write permissions and compatible metadata. Reject a path under the document root or a symlink resolving there. A missing file with a usable configured parent is provisionable. Provisioning verifies actual transaction and locking support. Use a local filesystem with SQLite locking, a bounded busy timeout, foreign keys enabled per connection and short write transactions. Lock timeouts and disk-full errors follow the shared failure contract. [PDO SQLite](https://www.php.net/manual/en/ref.pdo-sqlite.php), [SQLite journal files](https://www.sqlite.org/tempfiles.html)

## File format

Store coordinates as little-endian IEEE 754 float32 BLOBs of exactly 4 × D bytes, preserving the original vector magnitude. Use a fragments table and a bucket-membership table with a unique key on (projection table, bucket code, fragment ID), an index for filtered lookup on (projection table, bucket code, source, fragment ID), and a foreign key to fragments with cascading deletion. Keep membership and fragment changes in the same transaction. Version the projection parameters and store the actual planes with the file as specified in [SEARCH-005](SEARCH-005.md). A schema, model or projection mismatch requires a verified rebuild.

## Writes, administration and migration

Keep each site and staging generation isolated. Persist the schema version, embedding model and dimension D with the index. Each fragment has a stable row key, post ID, ordinal within the post, post type, title, URL, text and embedding. Index post ID and ordinal for replacement and export. Bind input values and derive identifiers only from trusted site and generation metadata.

Validate the complete replacement, including dimension and finite representability, before committing. Serialize concurrent replacements for the same post. Delete its previous fragments and write the complete replacement in one transaction. Empty replacement and repeated deletion remove only that post. Count distinct posts grouped by type. Clear all fragments and derived index entries for this generation. Surface storage failures separately from zero counts and empty batches.

For migration, keyset-page distinct post IDs and export each selected post's complete ordered fragments and decoded numeric vectors from a consistent read. Corrupt data fails the batch. An empty source, partial copy, interrupted job and concurrent updates follow the [shared switching protocol](STORE-001.md#switching-adapters). Setup and provisioning errors go to the admin matrix as safe diagnostics.

## Acceptance criteria

- [ ] A fresh private directory passes a read-only probe without creating a file. Missing PDO SQLite, unsafe paths and insufficient permissions give actionable reasons.
- [ ] After a failed replacement, old vectors and bucket memberships remain searchable together.
- [ ] Replacing a post twice yields one complete replacement. An injected write failure preserves its previous fragments.
- [ ] Export across a page boundary preserves all fragment metadata and numeric vectors within float32 precision. Counts, deletion and clear respect site and generation boundaries.
