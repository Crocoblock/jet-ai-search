---
id: INDEX-001
type: index
relationships: ["ADMIN-001", "PARSE-001", "STORE-001", "API-001", "API-002"]
implements_with: {"files": ["includes/data.php", "includes/auto-fetch.php"]}
acceptance_criteria: ["Eleven eligible posts produce two chunks with done values 10 and 11.", "Disabling all auto-fetch types registers neither save nor deletion callbacks."]
---

# INDEX-001. Bulk indexing, statistics and post lifecycle

## Status

- Last updated: 2026-12-01
- Related: [ADMIN-001 · Settings and index administration](ADMIN-001.md), [PARSE-001 · Post fragment extraction](PARSE-001.md), [STORE-001 · Vector index contract and backend registry](STORE-001.md), [API-001 · Embedding provider transport](API-001.md), [API-002 · Configurable embedding dimension](API-002.md)

## Summary

Manual indexing rebuilds fragments for a selected post type. Auto-fetch runs the same replacement pipeline when a configured post type is saved.

## Goals

Keep searchable fragments and per-type counts available.

## Non-goals

No background queue, snapshot isolation or scheduled reconciliation is implemented.

## Server-side contract

data.dispatch_fetch counts passwordless published posts, takes ten at offset 10 × (chunk − 1), and returns done, total and has_next. Zero published posts return 0/0/false immediately. Each post becomes the global post for the_content filters. Parse the body and excerpt, apply the fragment filter, and call wp_reset_postdata. The writer sends the chunk’s fragments in one embedding request and pairs response rows by array position. After successful embedding, group the fragments by post and pass each complete set to the active backend’s replace operation. Provider and backend failures become JSON errors in manual fetch.

Nonempty auto_fetch registers save_post_{type} and delete_post. The default save callback indexes one post synchronously. When WooCommerce is active, the module coalesces enabled product saves per site and post ID at request shutdown so the normal indexing callback sees persisted catalog details. Permanent deletion calls the active backend to remove the post when its type is enabled. data.dispatch_clear calls the active backend to clear the site index.

While the embedding status is not `ready` ([API-002](API-002.md)), data.dispatch_fetch is refused with a JSON error and auto-fetch saves are skipped without parsing or embedding; permanent deletion still removes the post.

Manual fetch, auto-fetch, deletion and clear participate in the switch coordination defined in [STORE-001](STORE-001.md#switching-adapters). A recovery rebuild enumerates eligible posts in the confirmed types using a stable post-ID cursor. Resume and retry must tolerate edits and deletions between batches.

## Extensibility

jet-ai-search/post-fragments receives the combined fragments, WP_Post and parser. The post-type selector includes publicly_queryable types except attachment, revision, nav_menu_item, elementor_library, jet-engine and jet-theme-core.

The `jet-ai-search/auto-fetch-save-callback` filter receives the indexing callback and the enabled post type. A replacement callback receives the saved post ID and `WP_Post`. A deferred callback must index in the original site context and account for a post being deleted before it runs.

## Performance considerations

Published counts use the counts object-cache group with a per-type key. Fetched counts come from the active backend and count distinct indexed posts by post type.

## Security considerations

Manual clear and fetch require manage_options and a valid nonce. Auto-fetch sends content through the save hook without status or password checks.

## Observability / debugging

Stats report slug, label, fetched and total. done counts posts visited, independently of successful row insertion.

## Acceptance criteria

- [ ] Eleven eligible posts produce two chunks with done values 10 and 11.
- [ ] Disabling all auto-fetch types registers neither save nor deletion callbacks.

## Test plan

Index eleven published posts plus one password-protected post. Check chunk boundaries and distinct counts. Save and permanently delete a post of an enabled type.

## Open questions / Known issues

The existing stock MySQL replacement gap is documented in [STORE-002](STORE-002.md). Save-hook API exceptions propagate into the save request. Draft and protected content may be sent to the provider. Cached post totals have no explicit invalidation. An unknown type reaches unqualified new stdClass() in the plugin namespace.
