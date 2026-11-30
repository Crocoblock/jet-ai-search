---
id: PARSE-001
type: parser
relationships: ["INDEX-001", "STORE-001"]
implements_with: {"files": ["includes/post-parser.php", "includes/data.php"]}
acceptance_criteria: ["A plain 1000-byte line with an empty title yields two 500-byte fragments.", "A short title and body can yield one forced fallback row."]
---

# PARSE-001. Post fragment extraction

## Status

- Last updated: 2026-11-30
- Related: [INDEX-001 · Bulk indexing, statistics and post lifecycle](INDEX-001.md), [STORE-001 · Vector index contract and backend registry](STORE-001.md)

## Summary

The parser converts filtered post HTML and the raw excerpt into separately parsed fragments carrying post identity.

## Goals

Supply embedding input with title or heading context.

## Non-goals

The parser does not tokenize according to the embedding model.

## Data model

Each row contains post_id, post_title, post_url (the GUID), source (post type) and fragment. The indexing flow adds the embedding downstream. Storage identifiers are owned by the selected backend.

## Server-side contract

Each parse resets results and sets metadata defaults. H1–H4 regex matches select a heading path. Text preceding a heading uses the previous heading or post title, and the remainder uses the last heading. Preparation strips markup and trims text. Without headings, split prepared text at newlines, split lines of at least 1000 bytes into 500-byte pieces, prefix the title once and accumulate until at least 110 bytes. Normal stacking requires a nonempty valid fragment. If body and excerpt together yield none, Data force-stacks prepared title plus body when nonempty.

## Extensibility

stack_result, set_stack_defaults and get_result support the post-fragments filter. Item fields override defaults.

## Performance considerations

Parsing and accumulation run in memory per post. The heading path has no upper fragment length.

## Security considerations

Tag stripping prepares text for the external provider. It does not enforce post visibility.

## Observability / debugging

Inspect parser output and the final filtered fragment list before embedding.

## Acceptance criteria

- [ ] A plain 1000-byte line with an empty title yields two 500-byte fragments.
- [ ] A short title and body can yield one forced fallback row.

## Test plan

Exercise short plain text, multiple heading levels, body plus excerpt, and long multibyte text. Compare exact strings and metadata.

## Open questions / Known issues

An underlength tail after an accepted fragment is discarded. Byte splitting can break UTF-8 and prevent JSON encoding. The greedy heading regex can combine headings on one line. A heading at the start can survive the empty-prefix branch and be repeated in the final fragment.
