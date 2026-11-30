# PHP services

## Indexing and storage

- Manual indexing starts in `Data::dispatch_fetch()`. It fetches published, passwordless posts of one type in batches of ten. `Auto_Fetch` uses per-type save hooks and the delete hook. Both indexing paths call `Data::index_posts()`, which runs `Data::fetch_post()` per post and then `Data::write_embeddings()`.
- `write_embeddings()` embeds all fragments first, then calls the active index's `replace_post_fragments()` once per post. A post's previous rows are only replaced after its new embeddings are available, and a post with no fragments is removed from the index.
- `Post_Parser` splits content into fragments and attaches post metadata. `Data` combines filtered post content and excerpt fragments, supplies a fallback, and calls `jet-ai-search/post-fragments` with the fragments, post, and parser. Preserve that extension point and its argument order.
- `Open_AI::request()` handles HTTP transport and response decoding. `Data::get_embeddings()` is the single place that calls the embeddings endpoint, for both indexing and queries, and pairs returned vectors with inputs by position. Keep the indexing and query embedding models compatible with each other and with stored vectors.

## Vector index backends

- Storage and retrieval go through the vector index strategy (specs `STORE-001`, `SEARCH-001`). `Vector_Index\Index_Interface` is the shared contract: `replace_post_fragments`, `read_post_batch`, `delete_post`, `count_indexed_posts_by_type`, `clear`, `search`. Operational failures are returned as `WP_Error`; an empty result is normal.
- `Vector_Index\Registry` (available as `Plugin::instance()->vector_index`) owns backend registration. It accepts only the v1 IDs `mysql_scan`, `mysql_vector`, `mariadb_vector`, `sqlite_buckets` and rejects duplicates. `resolve()` returns the active strategy, built once per request. The active ID is stored in the `jet_ai_search_vector_index` option, separate from settings, and defaults to `mysql_scan`.
- Each backend is a `Vector_Index\Adapter` descriptor (ID, name, description, setup steps, read-only `probe()`, `create_index()` factory) under `includes/vector-index/adapters/<id>/`. Register new built-in adapters in `Registry::register_default_adapters()`.
- `mysql_scan` (`adapters/mysql-scan/`) is the original implementation: the site-prefixed `jet_ai_embeddings_index` table, one row per fragment, JSON vector in `embedding`, post type in `source`, exact Euclidean scan in PHP. `Mysql_Scan\DB` holds the schema and creates the table on the first write. Probes must never create or truncate tables. Prepare all dynamic SQL values, including source lists.
- `mysql_vector` (`adapters/mysql-vector/`) stores fragments in TiDB as `VECTOR(1536)` with an HNSW L2 index served by TiFlash. Each site has numbered generations: tables `{prefix}jet_ai_vec_g{N}` and one row per generation in `{prefix}jet_ai_vec_meta` (schema version, model, dimension, state `provisioning`, `staging`, `live`, `retired` or `failed`). `create_index()` binds the `live` generation and never provisions; without a usable one, every operation returns `WP_Error`. Only `prepare_target()` runs DDL, and nothing drops or truncates a generation.
- Backends that can be switched to implement `Vector_Index\Target_Lifecycle` (prepare, target index, readiness, activate) from STORE-001. Activation changes the backend's own live index only; the switching job publishes the active ID.
- In `mysql_vector`, validate a replacement completely before any SQL. Writes use `BEGIN PESSIMISTIC` with a `FOR UPDATE` point lock on `(post_id, 0)` to serialize writers of one post, because TiDB has no gap locks. Exports run in `START TRANSACTION WITH CONSISTENT SNAPSHOT`. Vectors are written as JSON of float32-rounded values and read back with `VEC_AS_TEXT()`. Build table names only through `Generations`, after checking that the prefix is safe.
- Shared embedding settings live in `Data::EMBEDDING_MODEL` and `Data::EMBEDDING_DIMENSION`. A generation built for another model or dimension is reported as unusable, not migrated.

## Search integration

- Follow `Handle_Search::handle_search()` from `pre_get_posts` for live queries. JetSearch sets the `is_ai` query flag through `jet-search/ajax-search/query-args`. Mode `none` checks that query flag, while `by_request` checks for the request parameter. Mode `all` processes search queries without either flag.
- `Handle_Search::get_results()` embeds the query, resolves the active index and calls `search()` with the post-type filter, `strictness` as the distance threshold and `limit`. Only distances strictly below the threshold qualify; the limit applies to unique post IDs. Any failure fires `jet-ai-search/search-failed` and keeps the keyword search.
- On a match, the handler sets `post__in` (intersected with any existing `post__in`) and orders by it. A self-removing `posts_search` filter, scoped to that query only, clears the keyword clause and keeps the anonymous password restriction. Preserve native search when there are no matching IDs.

## Admin requests and settings

- `Admin_Page` registers the settings screen. It passes the registry's admin snapshot to the UI as `JetAISearchData.backends`. `Dispatcher::dispatch_action()` resolves the UI's dotted action names to service methods on the singleton. The settings, fetch, and clear handlers each verify the nonce and check `manage_options`. Apply both checks and validate request values in any new handler that changes state.
- `Settings` merges defaults with the saved `jet-ai-search` option on read. On update, omitted keys take their defaults. When adding a setting, update the defaults and the settings payload in `assets/src/admin.js` together.
