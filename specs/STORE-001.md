---
id: STORE-001
type: storage
relationships: ["CORE-001", "ADMIN-001", "INDEX-001", "PARSE-001", "SEARCH-001", "STORE-002", "STORE-003", "STORE-004", "STORE-005", "SEARCH-002", "API-002"]
implements_with: {}
acceptance_criteria: ["Only the four v1 backend IDs can be registered.", "Indexing and search resolve the same active backend.", "A failed rebuild leaves the previous backend active."]
---

# STORE-001. Vector index contract and backend registry

## Status

- Last updated: 2026-12-01
- Related [ADMIN-001 · Settings and index administration](ADMIN-001.md), [INDEX-001 · Bulk indexing, statistics and post lifecycle](INDEX-001.md), [SEARCH-001 · WordPress and JetSearch semantic search](SEARCH-001.md), [STORE-002 · Stock MySQL storage](STORE-002.md), [STORE-003 · MySQL native vector storage](STORE-003.md), [API-002 · Configurable embedding dimension](API-002.md)

## Summary

Jet AI Search uses the Strategy pattern for the vector index. One site-wide backend handles both writes and retrieval. Each implementation may adapt its database or library to the shared contract. Parsing, embedding generation, and WordPress result rendering stay in their respective flows.

## Allowed v1 backends

| Stable ID | Backend | Implementation specifications |
| --- | --- | --- |
| `mysql_scan` | Stock MySQL with PHP scanning | [Storage](STORE-002.md), [Search](SEARCH-002.md) |
| `mysql_vector` | MySQL 9 with native `VECTOR` storage | [Storage](STORE-003.md), [Search](SEARCH-003.md) |
| `mariadb_vector` | MariaDB with a native vector index | [Storage](STORE-004.md), [Search](SEARCH-004.md) |
| `sqlite_buckets` | SQLite with PHP vector buckets | [Storage](STORE-005.md), [Search](SEARCH-005.md) |

## Registry and selection

- The registry is owned by the plugin. Each implemented backend registers one descriptor with a stable ID, localized name, short description, setup instructions, a server-side environment probe, and a factory that produces a vector index strategy. The registry rejects duplicate IDs and IDs outside the v1 list.
- Each adapter supplies its own setup steps and implements a read-only probe returning a boolean `supported` and a human-readable `reason` when unsupported. Support describes this site’s current environment and permissions. It is independent of which adapter is enabled. A failed probe marks only its own adapter unsupported and provides a safe diagnostic.
- The registry builds the admin snapshot from descriptor metadata, probe results, and the authoritative site selection, as specified in [ADMIN-001](ADMIN-001.md). The settings page reads the same registry as the server. It offers implemented, available options for selection and explains why a registered option is unavailable. An allowed ID without an implementation cannot be selected. An implementation checks for the capabilities its own spec requires.
- A site without a saved backend uses `mysql_scan`. The resolver reads the site's active ID and constructs one strategy per request for indexing, search, and index administration. An explicitly configured backend that is unavailable produces an identifiable failure. Search follows [SEARCH-001](SEARCH-001.md) and admin operations report the failure.
- The Enable action accepts a target ID. The server resolves it through the registry and probes it again before accepting a switch. Enabling the active adapter is idempotent. While a switch is pending, repeated requests for its target return its status and competing targets are rejected.
- A backend change prepares and rebuilds the target index before putting it into use. The active ID changes only after the target is ready for the current embedding model and the job's embedding dimension ([API-002](API-002.md)). Failure or interruption preserves the previous selection and source index. If the source is already unavailable, search follows the keyword fallback in [SEARCH-001](SEARCH-001.md).

## Switching adapters

- For a normal switch, copy the active site's indexed posts and their complete fragment sets into an empty target, including manually indexed posts whose type has auto-fetch disabled. Reuse compatible embeddings. A successfully enumerated empty source activates an empty target. An unreadable source is a distinct outcome.
- If the source cannot be enumerated, offer an explicit recovery rebuild. The administrator selects one or more fetchable post types and confirms rebuilding from current published, passwordless WordPress posts of those types. Show the scope and explain that this generates fresh embeddings and can change index membership. A statistics error alone does not establish that enumeration failed.
- The switch runs in bounded batches. Persist the site, source, target, scope, cursor and phase between requests. Advance the checkpoint only after the target batch succeeds. Replaying a batch must be safe. Reopening the settings page resumes the pending job from its checkpoint. Use expiring worker ownership so a crashed request cannot permanently lock a switch, and prevent stale workers from writing or activating after ownership changes.
- Coordinate the copy and final activation with indexing operations. Include successful replacements, deletions and clears committed during the copy, in order, including writes from requests started before the switch. For a recovery rebuild, also reconcile posts entering, changing within or leaving the confirmed scope during the rebuild. Clear must invalidate older copy work. Before publishing the new active ID, verify all batches and intervening changes have been applied and prevent a write from landing solely in the old index across activation.
- On a terminal error, release the pending switch, retain a safe diagnostic across page reloads and allow another Enable attempt. A fresh attempt builds into a clean target. Only a verified target can serve searches.

## Shared contract

| Operation | Required behavior |
| --- | --- |
| `replace_post_fragments(post_id, fragments)` | Replace one post's complete set of embedded fragments. An empty set removes that post's entries. Report failures and preserve the previous usable entries if replacement fails. |
| `read_post_batch(after_post_id, limit)` | Enumerate complete indexed fragment sets, including metadata and embeddings, in ascending post ID order for migration. Return a continuation cursor and an explicit end-of-index indication. Report read failure separately. |
| `delete_post(post_id)` | Remove the given post's fragments. Repeating the operation succeeds if the post is already absent. |
| `count_indexed_posts_by_type()` | Return counts of distinct indexed posts by post type. |
| `clear()` | Clear the active site's index and report failure if the operation fails. |
| `search(embedding, options)` | Return ranked hits according to [SEARCH-001](SEARCH-001.md). |

A fragment passed from indexing carries its post ID, post type, and numeric embedding. The parsed fragment metadata is described in [PARSE-001](PARSE-001.md). Each backend spec defines its representation, provisioning, and lookup algorithm. The same embedding model and dimensions apply to indexed and query vectors.

## Target lifecycle

The switching job builds the target only through these per-backend operations. Each backend spec defines how its storage meets them.

| Operation | Required behavior |
| --- | --- |
| Prepare target | Create an empty target index for the current site, isolated from the backend's active index and from other sites. Never change the active backend ID or the source index. Report failure. A failed target can never be activated, and the next prepare yields an empty target. |
| Target index | Provide the shared contract operations above, bound to the prepared target, so that the copy and coordinated writes land in the target only. |
| Readiness status | Report `pending` (with a user-facing progress text), `ready`, or `failed` (with a safe reason). |
| Activate target | Refuse unless readiness is `ready`. On success, the target becomes the index the backend's strategy uses. The active backend ID is published separately by the switching job. |

The switching job checks readiness after the last batch and before activation. While readiness is `pending`, the switch stays pending and rechecks on each resumed request, with no time limit. `failed` is a terminal error.

## Acceptance criteria

- [ ] The registry rejects unknown and duplicate IDs. The admin selector and server validation use the same registered options.
- [ ] An existing site without a backend setting resolves to the existing MySQL scan index.
- [ ] Indexing, search, statistics, and clear resolve the same active backend.
- [ ] A failed switch preserves the previous selection and restores Enable. A readable source continues serving searches.
- [ ] The switching job activates a target only after its readiness is `ready`. A `pending` target keeps the switch pending across resumed requests without a time limit, and a `failed` target ends the switch as a terminal error.

## Test plan

Use a registry fixture with an available backend, an unavailable backend, a duplicate ID, and an unknown ID. Verify default resolution and exercise each shared index operation with a fake strategy. Copy a manually indexed post with auto-fetch disabled. Interrupt a batch, reopen the page and replay it. Interleave replacements, deletion and clear with the copy and verify the target matches the committed index at activation. Test an empty source, an unreadable source requiring confirmed recovery, and a terminal failure followed by a successful retry. Use a fake target whose readiness stays `pending` across several resumed requests, then turns `ready`, and another that turns `failed`. Check that activation happens only after `ready` and that `failed` ends the switch.
