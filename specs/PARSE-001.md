---
id: PARSE-001
type: parser
relationships: ["INDEX-001", "STORE-001", "API-002"]
implements_with: {"files": ["includes/post-parser.php", "includes/data.php"]}
acceptance_criteria: ["A 1,860-character section yields two balanced fragments, not 1,800 + 60.", "No fragment exceeds 2,400 characters and no post yields more than 12 content fragments plus one summary.", "Scripts, styles, navigation, share blocks, shortcodes, URLs and boilerplate lines never reach a fragment.", "Every content fragment starts with its title and heading path.", "Multibyte text is split on character boundaries and every fragment is valid UTF-8."]
---

# PARSE-001. Post fragment extraction

## Status

- Last updated: 2026-12-02
- Related: [INDEX-001 · Bulk indexing, statistics and post lifecycle](INDEX-001.md), [STORE-001 · Vector index contract and backend registry](STORE-001.md), [API-002 · Configurable embedding dimension](API-002.md)

## Summary

The parser turns one post (title, rendered content, raw excerpt) into a small list of plain-text fragments that are embedded and stored one row per fragment. Search ranks a post by its closest fragment, so every fragment should describe one topic of the post, carry enough context to be understood alone, and contain no text that is not about the post.

The parser runs in three stages: **clean** the HTML into a list of headings and paragraphs, **section** the list by heading path, and **size** each section into balanced fragments within a per-post cap. A summary fragment built from the title and excerpt is added first.

The plugin is unreleased. The new output replaces the old one on the next fetch; there is no migration. After re-indexing, the strictness threshold should be re-checked because fragment lengths change the distance distribution.

## Goals

- Keep each fragment on one topic: target 1,800 characters, never above 2,400.
- Bound storage and scan time: at most 12 content fragments per post, plus one summary.
- Remove markup, scripts, layout and navigation blocks, shortcodes, URLs and boilerplate before embedding.
- Give every fragment its context: the post title and heading path as a prefix.
- Split on paragraph, then sentence, then word boundaries; count and cut characters, never bytes.

## Non-goals

- Tokenizing with the embedding model's tokenizer. Lengths are Unicode characters (`mb_strlen`); 1,800 characters is roughly 450 tokens of English.
- Rewriting language: no lowercasing, stemming, stop-word removal or translation. Embedding models work best on natural text.
- Overlap between fragments. The shared prefix already links a post's fragments.
- Enforcing post visibility (INDEX-001 selects the posts).

## Data model

Each row is an array with `post_id`, `post_title`, `post_url` (the GUID), `source` (post type) and `fragment` (plain text). Rows are ordered: the summary fragment first (when present), then content fragments in document order. The indexing flow adds `embedding` downstream (INDEX-001); storage identifiers are owned by the backend (STORE-001).

### Configuration

Defaults, all overridable through the `jet-ai-search/parser-config` filter (see Extensibility). Values are characters unless noted.

| Key | Default | Meaning |
| --- | ---: | --- |
| `target_length` | 1800 | Preferred fragment length, prefix included. |
| `max_length` | 2400 | Hard upper bound for any fragment, prefix included. |
| `min_length` | 400 | Fragments shorter than this are merged into a neighbour when the result fits. |
| `max_fragments` | 12 | Maximum content fragments per post. The summary fragment is not counted. |
| `summary_length` | 600 | Maximum length of the opening text used for a summary when the post has no excerpt. |
| `max_prefix_length` | 300 | Maximum length of the title and heading path prefix. |
| `remove_tags` | see Clean | Elements removed with all their content. |
| `noise_pattern` | see Clean | Regex matched against `class` and `id` values; matching elements are removed. |
| `boilerplate` | see Clean | Lines removed when they equal one of these phrases. |

Invalid numbers fall back to defaults; `min_length` < `target_length` ≤ `max_length` is enforced by clamping `target_length` into `[min_length + 1, max_length]`.

## Server-side contract

### Entry point

`Post_Parser::get_post_fragments( $ID, $title, $link, $content, $type, $excerpt = '' )` resets the result stack, sets the metadata defaults, runs the pipeline and returns the rows. `$content` is the post content after `the_content`; `$excerpt` is the raw excerpt. `Data::fetch_post()` calls it once per post with both values, then applies the `jet-ai-search/post-fragments` filter unchanged.

Indexing requires PHP's mbstring and DOM extensions. If either is unavailable, manual fetch reports an indexing error and save-time indexing fires `jet-ai-search/index-failed` while WordPress continues saving the post.

### Stage 1. Clean

1. Load the HTML into `DOMDocument` as UTF-8 (wrapped in a document with a UTF-8 charset declaration; libxml errors suppressed). Shortcode-like text and entities are handled as text, not markup.
2. Remove these elements with their content (`remove_tags` default): `script`, `style`, `noscript`, `template`, `iframe`, `object`, `embed`, `video`, `audio`, `canvas`, `svg`, `math`, `img`, `picture`, `form`, `input`, `select`, `textarea`, `button`, `nav`, `aside`, `header`, `footer`, `pre`. Inline `code` keeps its text.
3. Remove any element whose `class` or `id` matches `noise_pattern`, case-insensitive, on word-like boundaries (`-`, `_`, space or string edge). An element holding more than half of the remaining text is kept, so a content wrapper such as `entry-content share-enabled` is not removed. Default words: `share`, `sharing`, `social`, `related`, `ad`, `ads`, `advert`, `advertisement`, `sponsor`, `sponsored`, `breadcrumb`, `breadcrumbs`, `toc`, `ez-toc`, `table-of-contents`, `newsletter`, `subscribe`, `cookie`, `comments`, `comment-respond`, `author-box`, `screen-reader-text`, `sr-only`.
4. Walk the remaining tree in document order and emit blocks:
   - `h1`–`h6` emit a heading block with its level and text.
   - Block-level elements (`p`, `div`, `section`, `article`, `main`, `blockquote`, `li`, `dt`, `dd`, `figcaption`, `caption`, `tr`, `address`, `details`, `summary`, and `br`) end the current paragraph block. Each list item is its own paragraph block. Table cells in one row are joined with `; `.
   - Links keep their visible text; `href` and all attributes are dropped.
   - Inline elements contribute text with a space between adjacent elements, so words from neighbouring tags never join.
5. Normalize each block's text:
   - Decode HTML entities; convert no-break and other Unicode spaces to a space; remove zero-width characters, soft hyphens and control characters.
   - Remove shortcode tags that remain unexpanded (`[name …]`, `[/name]`, `[name/]`, where name starts with a letter and contains letters, digits, `_` or `-`), keeping text between an opening and closing tag.
   - Remove URLs (`scheme://…`, `www.…`) and email addresses.
   - Remove runs of three or more decorative characters (`-`, `_`, `=`, `*`, `~`, `#`, `•`, `·`, `|`, `>`), collapse whitespace and trim. Remove leading list bullets.
6. Drop paragraph blocks that are:
   - empty after normalization;
   - a boilerplate line: the text, lowercased with surrounding punctuation trimmed, equals a `boilerplate` phrase. Defaults: `read more`, `continue reading`, `click here`, `learn more`, `share`, `share this`, `share this post`, `tweet`, `pin it`, `print`, `table of contents`, `contents`, `advertisement`, `related posts`, `related articles`, `you may also like`, `leave a comment`, `leave a reply`, `subscribe`, `back to top`, `skip to content`;
   - a label: no letters or digits, or at most 24 characters with fewer than two words containing letters or digits. Prose in scripts commonly written without spaces, including Chinese and Japanese, is exempt from the two-word check;
   - a repeat: the same lowercased text as an earlier paragraph block of the same post.
   Heading blocks are kept even when short; a heading that becomes empty is dropped.

`prepare_fragment( $html )` runs stages 1.1–1.6 and returns the remaining blocks' text joined with newlines, headings included as their own lines. `prepare_heading( $text )` normalizes text as in 1.5, trims trailing `.`, `:` and spaces, and appends `. ` when nonempty.

### Stage 2. Section

1. Keep a heading path. A heading of level L removes path entries of level ≥ L and appends itself. An `h1` or first heading equal to the post title (case-insensitive, after normalization) is not added, but still ends the section and removes path entries of level ≥ L.
2. A section is the run of paragraph blocks between two headings; its path is the path at that point. A heading without paragraphs before the next heading only changes the path. Paragraphs before the first heading form a section with an empty path.
3. The prefix of a section is `Title › H2 › H3. ` — the title and path entries joined with ` › `, then `. `. With an empty title the path alone is used; with neither, no prefix. When the prefix exceeds `max_prefix_length`, middle path entries are dropped (title, `…`, last heading) and, if still too long, the prefix is cut at a word boundary.

### Stage 3. Size

For each section, with prefix length P and body (paragraphs joined with `\n`) length B:

1. Budgets: `max_body = max_length − P`, `target_body = target_length − P`.
2. Piece count: `n = max( 1, ceil( B / max_body ), round( B / target_body ) )`. A section whose whole fragment fits in `max_length` and rounds to one piece stays whole.
3. Units: paragraphs. A paragraph longer than `max_body` is split into sentences (end at `.`, `!`, `?` or `…` followed by whitespace, or at CJK sentence punctuation). A sentence longer than `max_body` is cut at a word boundary near the piece goal, or at the character boundary at the goal when there is no whitespace before it.
4. Packing: with goal `g = B / n`, add units in order to the current piece; close the piece before a unit when adding it would exceed `max_body`, or when the piece's length is closer to `g` without the unit than with it. The last piece takes the remaining units. Pieces may be slightly more or fewer than `n`; every piece is ≤ `max_body`.
5. Each piece becomes `prefix + piece` (trimmed).

Examples (prefix included): a 1,860-character section gives `n = max(1, 1, 1) = 1` and stays one fragment. A 3,000-character section gives `n = max(1, 2, 2) = 2`, two pieces of about 1,500. A 4,000-character section gives `n = max(1, 2, 2) = 2`, two of about 2,000. A 5,000-character section gives `n = max(1, 3, 3) = 3`.

### Merge

A fragment is rendered from one or more parts, each a body with its heading path. Its prefix uses the title and the heading path all parts share; a part whose path goes deeper starts with the remaining headings as an inline lead (`H3. text`, or `H2 › H3. text`). A heading ending in `.`, `!`, `?`, `…` or `:` gets no extra period.

After sizing all sections, in document order, any content fragment shorter than `min_length` is merged with its shorter adjacent neighbour when the rendered result is ≤ `max_length` (the other neighbour is tried if the shorter one does not fit). Parts keep document order. If neither neighbour fits, the fragment stays as it is. A fragment is never dropped for being short. Merging repeats until no mergeable fragment remains.

Example: intro text, then `<h2>Why</h2>` with a short paragraph, then `<h3>Distance</h3>` with one sentence, all short, become one fragment `T. intro\nWhy body\nWhy › Distance. sentence`.

### Cap

If more than `max_fragments` content fragments remain, the first `max_fragments` in document order are kept and the rest are discarded.

### Summary fragment

- With a nonempty excerpt after cleaning: `prepare_heading( title ) + excerpt`, cut at a sentence (then word) boundary to `max_length`.
- Without one: when the post has at least two content fragments, `prepare_heading( title ) + opening text`, where opening text is the first paragraph blocks of the content up to `summary_length`, cut at a sentence (then word) boundary. The combined summary is bounded by `max_length`. With fewer than two content fragments no summary is added (it would repeat the only fragment).
- A summary identical to a content fragment is not added.

### Fallback

When the post yields no content fragment and no summary, but the title or cleaned content is nonempty, one fragment `prepare_heading( title ) + content` is produced, cut to `max_length`. The fallback retains short labels and still excludes boilerplate and repeats. A title alone is a valid fragment. A post with neither yields no rows and is removed from the index (INDEX-001).

### Results stack

`stack_result( $item, $force = false )` appends `$item` merged over the defaults when `fragment` is nonempty after trimming (`is_valid_fragment()`; `$force` is kept for compatibility and has the same effect). `reset_results()`, `set_stack_defaults()` and `get_result()` behave as before.

## Extensibility

- `jet-ai-search/post-fragments` (`$fragments, $post, $parser`) is unchanged and runs after the parser. Fragments added there are not counted against `max_fragments` and are not resized.
- `jet-ai-search/parser-config` (`$config, $post_id, $type`) returns the configuration array above. It is read once per `get_post_fragments()` call.
- `prepare_fragment()` and `prepare_heading()` stay public so filter callbacks clean their own text the same way (README example). `prepare_fragment()` uses the resolved configuration for the post when called through its fragment filter.

### WooCommerce product details

When WooCommerce is active, its fragment filter appends one plain-text row for an indexed parent product. In order, the fields are product name, current selling price with store currency, readable stock status, SKU, short description, categories, tags, brand, and attributes. Variable prices show the minimum and maximum when they differ. Category, tag, brand, and global attribute terms use display names. Each attribute is written with its label followed by a colon and its values. Empty fields are omitted and zero prices are retained.

The details row uses the existing post metadata. Its 8,000-byte UTF-8 budget reserves room for labels and trims oversized values so later fields can fit. Ordinary parser fragments, filter arguments, and fragment helpers follow the same contract. Variations and other post types gain no details row. Existing indexed products gain the row on their next normal indexing pass. [WooCommerce indexing contract](WC-001.md#product-indexing)

## Performance considerations

- Parsing is in memory and linear in the content size. The body and any excerpt each get one DOM, and the fallback reuses the cleaned body blocks.
- Expected index size: a typical 4,000–8,000-character post produces 2–5 content fragments plus at most one summary. The cap bounds a post at 13 rows; at D = 512 that is about 26 KB of float32 vectors per post.
- Brute-force backends (`mysql_scan`, PHP ranking paths) scale with row count, so the cap is the main lever on worst-case search time. Text beyond roughly 12 × 2,400 characters is not indexed.

## Security considerations

Cleaning prepares text for the external embeddings provider. It removes scripts, forms and hidden screen-reader text but does not enforce post visibility or redact personal data.

## Observability / debugging

Inspect `get_post_fragments()` output and the filtered list from `Data::fetch_post()` before embedding. The fragment text stored by the backend is the exact embedding input.

## Acceptance criteria

- [ ] **AC-01 Balanced split:** A section with title prefix `T. ` and 3,000 characters of paragraphs of about 300 characters yields two fragments, each between 1,200 and 1,800 characters, both starting with `T. `.
- [ ] **AC-02 Whole section:** A section whose prefixed text is 1,860 characters yields exactly one fragment.
- [ ] **AC-03 Hard maximum:** For any input (long paragraphs, one 10,000-character sentence, 10,000 characters without spaces), no content fragment exceeds `max_length` characters.
- [ ] **AC-04 Cap:** A post with 30 sections of 1,500 characters yields 12 content fragments, the first 12 in document order, plus one summary.
- [ ] **AC-05 Merge:** A 150-character section between two 1,500-character sections is merged into one neighbour with its heading as an inline lead; a 150-character section between two 2,350-character sections stays its own fragment with prefix `T › Small. `. No text is lost.
- [ ] **AC-06 Heading path:** Content under `<h2>A</h2><h3>B</h3>` in post `T` starts with `T › A › B. `; content after a following `<h2>C</h2>` starts with `T › C. `.
- [ ] **AC-07 Noise removal:** `script`, `style`, `nav`, `iframe`, `form`, `figure img`, an element with class `sharedaddy share-buttons`, unexpanded `[gallery ids="1,2"]`, `https://example.com/x`, `mail@example.com` and a `Read more` paragraph do not appear in any fragment; link text and the text inside `[note]text[/note]` do.
- [ ] **AC-08 Word boundaries:** `<p>one</p><p>two</p>` and `<td>a</td><td>b</td>` never produce `onetwo` or `ab`.
- [ ] **AC-09 Multibyte:** A 6,000-character Ukrainian text without headings yields fragments that are valid UTF-8 (`json_encode` succeeds) and within the limits.
- [ ] **AC-10 Summary:** A post with an excerpt yields a first fragment `T. <excerpt>`; a post without an excerpt and with one content fragment yields no summary.
- [ ] **AC-11 Fallback:** A post with title `T` and empty content and excerpt yields one fragment `T`.
- [ ] **AC-12 Duplicates:** A paragraph repeated three times in a post appears once.
- [ ] **AC-13 Config filter:** Setting `max_fragments` to 3 through `jet-ai-search/parser-config` caps content fragments at 3.

## Test plan

PHPUnit unit tests (`tests/unit/PostParserTest.php`) call `Post_Parser` directly with literal HTML and assert exact fragments, lengths and order for AC-01–AC-13. Manual: fetch a post type on the local site, compare fragment counts before and after, and run a few searches to re-check the strictness threshold.

## Open questions / Known issues

- Content past the cap is not indexed. Very long posts may need a larger cap through the filter.
- Page builders that output layout as nested `div`s are handled as paragraphs; builder-specific noise classes may need additions to `noise_pattern`.
- Character counts approximate tokens differently per language (Cyrillic uses more tokens per character than English), so the same limits give longer token counts for non-English text.
