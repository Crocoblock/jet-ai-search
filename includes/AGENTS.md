# PHP services

## Indexing and storage

- Manual indexing starts in `Data::dispatch_fetch()`. It fetches published, passwordless posts of one type in batches of ten. `Auto_Fetch` uses per-type save hooks and the delete hook. Both indexing paths call `Data::fetch_post()` and `Data::write_embeddings()`.
- `fetch_post()` removes the post’s existing rows before replacement embeddings are available. Account for this ordering when changing retries or API error handling.
- `Post_Parser` splits content into fragments and attaches post metadata. `Data` combines filtered post content and excerpt fragments, supplies a fallback, and calls `jet-ai-search/post-fragments` with the fragments, post, and parser. Preserve that extension point and its argument order.
- `Open_AI::request()` handles HTTP transport and response decoding. `Data::write_embeddings()` submits fragment text in a batch and pairs returned vectors with fragments by array position. Keep the indexing and query embedding models compatible with each other and with stored vectors.
- `DB::table()` resolves the site-prefixed `jet_ai_embeddings_index` table. Each row represents a fragment, with a JSON vector in `embedding` and the post type in `source`. Admin statistics count distinct posts per source. Use the table helper and prepare dynamic SQL values, including source lists.

## Search integration

- Follow `Handle_Search::handle_search()` from `pre_get_posts` for live queries. JetSearch sets the `is_ai` query flag through `jet-search/ajax-search/query-args`. Mode `none` checks that query flag, while `by_request` checks for the request parameter. Mode `all` processes search queries without either flag.
- `Handle_Search::get_results()` ranks fragments by ascending Euclidean distance. Only distances below `strictness` qualify. The result limit applies to unique post IDs, so multiple matching fragments can contribute one post.
- On a match, the handler sets `post__in` and orders by it. A self-removing `posts_search` filter clears the keyword clause. Preserve native search when there are no matching IDs.

## Admin requests and settings

- `Admin_Page` registers the settings screen. `Dispatcher::dispatch_action()` resolves the UI’s dotted action names to service methods on the singleton. The settings, fetch, and clear handlers each verify the nonce and check `manage_options`. Apply both checks and validate request values in any new handler that changes state.
- `Settings` merges defaults with the saved `jet-ai-search` option on read. On update, omitted keys take their defaults. When adding a setting, update the defaults and the settings payload in `assets/src/admin.js` together.
