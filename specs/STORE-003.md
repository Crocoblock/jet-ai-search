---
id: STORE-003
type: storage
relationships: ["STORE-001", "ADMIN-001", "INDEX-001", "SEARCH-003"]
implements_with: {}
acceptance_criteria: ["The probe identifies a capable TiDB Self-Managed with TiFlash deployment without modifying it.", "An incapable server provides a reason and a failed provisioning attempt leaves the current selection intact.", "Replacing a post twice yields one complete replacement. An injected write failure preserves its previous fragments.", "Export across a page boundary preserves all fragment metadata and numeric vectors within float32 precision. Counts, deletion and clear respect site and generation boundaries."]
---

# STORE-003. MySQL-compatible native vector index storage

## Registry and setup

Registry ID: `mysql_vector`. The v1 reference dialect is TiDB Self-Managed 8.4+ with TiFlash. Display the name “MySQL-compatible vector index (TiDB)” and describe it as native HNSW retrieval on the site's self-hosted database. Include PingCAP’s public-preview status in the instructions. Other MySQL-protocol servers require a separately verified dialect before this descriptor can advertise support. [TiDB vector index documentation](https://docs.pingcap.com/tidb/dev/vector-search-index/)

1. Connect WordPress to a compatible self-managed TiDB deployment with TiFlash available.
2. Give the WordPress DB account access to its site tables, transactional DML, vector-index provisioning and the metadata required to verify the replica and index.
3. Reload Settings → AI Search and select Enable. The plugin prepares the target and checks readiness before activation.

The read-only probe identifies TiDB, checks its vector functions, TiFlash availability and effective grants, and inspects schema and index metadata for an existing generation. A fresh target may report supported when provisioning prerequisites are present. A scalar distance function alone is insufficient. Return the missing requirement on failure.

Use a fixed-dimensional `VECTOR(D)` and an HNSW index on `((VEC_L2_DISTANCE(embedding)))`. Create it with the table or prepare the TiFlash replica first. Check replica availability, index build errors and the indexed query plan before activation. Pending provisioning uses the shared switch state. Recheck readiness after bulk load. Treat a fresh empty generation as ready once its replica and index definition are usable.

## Writes, administration and migration

Keep each site and staging generation isolated. Persist the schema version, embedding model and dimension D with the index. Each fragment has a stable row key, post ID, ordinal within the post, post type, title, URL, text and embedding. Index post ID and ordinal for replacement and export. Bind input values and derive identifiers only from trusted site and generation metadata.

Validate the complete replacement, including dimension and finite representability, before committing. Serialize concurrent replacements for the same post. Delete its previous fragments and write the complete replacement in one transaction. Empty replacement and repeated deletion remove only that post. Count distinct posts grouped by type. Clear all fragments and derived index entries for this generation. Surface storage failures separately from zero counts and empty batches.

For migration, keyset-page distinct post IDs and export each selected post's complete ordered fragments and decoded numeric vectors from a consistent read. Corrupt data fails the batch. An empty source, partial copy, interrupted job and concurrent updates follow the [shared switching protocol](STORE-001.md#switching-adapters). Setup and provisioning errors go to the admin matrix as safe diagnostics.

Candidate retrieval is specified in [SEARCH-003](SEARCH-003.md).

## Acceptance criteria

- [ ] The probe identifies a capable TiDB Self-Managed with TiFlash deployment without modifying it.
- [ ] An incapable server provides a reason and a failed provisioning attempt leaves the current selection intact.
- [ ] Replacing a post twice yields one complete replacement. An injected write failure preserves its previous fragments.
- [ ] Export across a page boundary preserves all fragment metadata and numeric vectors within float32 precision. Counts, deletion and clear respect site and generation boundaries.
