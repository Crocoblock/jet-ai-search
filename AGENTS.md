# Jet AI Search

This WordPress plugin indexes post fragments with OpenAI embeddings. At search time it embeds the query, ranks indexed fragments, and hands matching post IDs back to WordPress.

## Where to start

- **Bootstrap and services.** `jet-ai-search.php` runs on `plugins_loaded`, defines the path, URL, and version constants, and loads `includes/plugin.php`. The `JET_AI_Search\Plugin` singleton wires the services and creates `Auto_Fetch` on `init` using the saved post types.
- **PHP changes.** Start with [the backend guide](includes/AGENTS.md) for indexing, storage, query ranking, or admin requests. The autoloader maps classes under `JET_AI_Search` to lowercase paths under `includes/`, replacing underscores with hyphens. For example, `Post_Parser` lives in `post-parser.php`.
- **Settings screen.** Start with [the assets guide](assets/AGENTS.md) for UI changes and build commands. PHP supplies the initial state and enqueues the compiled script on **Settings → AI Search**.
- **Custom searchable content.** [README.md](README.md) shows how third-party code adds post metadata through the fragment filter. Changes to fragment generation take effect when content is fetched again.

## Checking changes

- From the plugin root, run `php -l` on each changed PHP file.
- The PHPUnit suite (`composer install`, then `vendor/bin/phpunit`) runs against disposable MySQL 9, MySQL 8.0 and MariaDB servers started as local processes, never a real site. [tests/README.md](tests/README.md) explains setup. It covers the vector index backends; other areas still rely on the manual checks below.
- For indexing or search changes, use a local WordPress site with a configured API key. Fetch a test post type, search for an indexed post, and check that ordinary WordPress search still works when AI returns no IDs. For auto-fetch changes, also edit and delete a post of an enabled type and check the indexed-post count.
