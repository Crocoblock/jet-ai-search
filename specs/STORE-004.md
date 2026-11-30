---
id: STORE-004
type: storage
relationships: ["STORE-001", "ADMIN-001", "INDEX-001", "SEARCH-004"]
implements_with: {}
acceptance_criteria: ["The probe identifies a capable MariaDB Vector deployment without modifying it.", "An incapable server provides a reason and a failed provisioning attempt leaves the current selection intact.", "Replacing a post twice yields one complete replacement. An injected write failure preserves its previous fragments.", "Export across a page boundary preserves all fragment metadata and numeric vectors within float32 precision. Counts, deletion and clear respect site and generation boundaries."]
---

# STORE-004. MariaDB native vector index storage

## Registry and setup

Registry ID: `mariadb_vector`. Display the name “MariaDB vector index” and describe it as native Euclidean nearest-neighbor retrieval in the WordPress database. MariaDB introduced vector support in the 11.7 series. Select a host-supported release with the actual vector features enabled. [MariaDB vector settings](https://mariadb.com/docs/server/reference/sql-structure/vectors/vector-system-variables)

1. Use a local MariaDB server offering InnoDB, fixed-dimensional vectors and native vector indexes.
2. Allow the WordPress database account to inspect and provision adapter tables and indexes and perform transactional reads and writes.
3. Reload Settings → AI Search and select Enable to provision and populate the site index.

Probe MariaDB identity, the read-only vector conversion and Euclidean distance functions, vector-specific server settings, InnoDB and effective grants. Inspect existing schema and index metadata. On a fresh site report provisionability independently of table existence. A missing capability or incompatible existing schema returns an actionable reason.

Use InnoDB with `embedding VECTOR(D) NOT NULL` and a single vector index on that column with explicit `DISTANCE=EUCLIDEAN`. Insert validated arrays via bound text and `VEC_FromText`; export stored coordinates via `VEC_ToText` or their lossless float32 representation. Verify the resulting metric and indexed query shape at provisioning. [MariaDB index syntax](https://mariadb.com/docs/server/reference/sql-statements/data-definition/create/create-index)

## Writes, administration and migration

Keep each site and staging generation isolated. Persist the schema version, embedding model and dimension D with the index. Each fragment has a stable row key, post ID, ordinal within the post, post type, title, URL, text and embedding. Index post ID and ordinal for replacement and export. Bind input values and derive identifiers only from trusted site and generation metadata.

Validate the complete replacement, including dimension and finite representability, before committing. Serialize concurrent replacements for the same post. Delete its previous fragments and write the complete replacement in one transaction. Empty replacement and repeated deletion remove only that post. Count distinct posts grouped by type. Clear all fragments and derived index entries for this generation. Surface storage failures separately from zero counts and empty batches.

For migration, keyset-page distinct post IDs and export each selected post's complete ordered fragments and decoded numeric vectors from a consistent read. Corrupt data fails the batch. An empty source, partial copy, interrupted job and concurrent updates follow the [shared switching protocol](STORE-001.md#switching-adapters). Setup and provisioning errors go to the admin matrix as safe diagnostics.

Candidate retrieval is specified in [SEARCH-004](SEARCH-004.md).

## Acceptance criteria

- [ ] The probe identifies a capable MariaDB Vector deployment without modifying it.
- [ ] An incapable server provides a reason and a failed provisioning attempt leaves the current selection intact.
- [ ] Replacing a post twice yields one complete replacement. An injected write failure preserves its previous fragments.
- [ ] Export across a page boundary preserves all fragment metadata and numeric vectors within float32 precision. Counts, deletion and clear respect site and generation boundaries.
