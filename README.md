# AI Search experiment

Experimental plugin for AI-driven search by Crocoblock. This plugin is literally AI search for your website. Allows parse you website content by Open AI and than search over parsed content also using Open AI possibilities. Returns a lot more better results than default WordPress search. One more advantage over deafult search - spelling insensetivity.

## Quick Start

__Step 1__

Install and activate plugin (as usual WP plugin)

__Step 2__

Go to *Settings/AI Search*

<img width="1291" alt="image" src="https://github.com/Crocoblock/jet-ai-search/assets/4987981/e2d7fd28-9d2c-45f7-9cf9-c6b8d320e78d">

Set up your Open AI API key and adjust other settings like you need (but better t test other settings later, when you set up all data)

__Step 3__

Fetch some starting content, because plugin will work only with own fetched fragments, not content directly.

__Step 4__

Enable required post types for auto-fetch. Auto fetch is required to plugin automatically update fragmnets when you create/update/delete posts of selected post type.

## Advanced Usage

### WooCommerce product search

With WooCommerce active, go to **Settings → AI Search → WooCommerce** to set **Out-of-stock handling** for AI searches that explicitly request products.

- **Default** keeps the usual AI ranking.
- **Hide** returns only available semantic matches. Products on backorder count as available.
- **Show at end** ranks available matches first, then fills the remaining result slots with out-of-stock matches. Each group keeps its semantic order.

For a positive results limit, Hide and Show at end look at up to twice that many ranked candidates. WordPress still applies the query’s visibility rules. If no semantic matches remain, the original keyword search runs with its normal visibility settings. A shorter semantic result list is returned as-is.

Fetching a product adds a plain-text fragment with its current catalog details. Fetch products again to add these details to an existing index or refresh the stored catalog text. Enabled product auto-fetch reads the product after WordPress and WooCommerce finish saving it. Search stock handling uses current WooCommerce stock independently of the embedded text. [Search contract](specs/SEARCH-001.md#woocommerce-stock-policy) · [Fragment contract](specs/PARSE-001.md#woocommerce-product-details)

### MySQL native vector search

When the MySQL native vector backend is active, AI Search ranks posts by the closest indexed fragment in the live generation. Servers with `DISTANCE()` can rank in SQL, with exact verification when scores are close. MySQL Community ranks in PHP. WordPress keeps its keyword results when semantic retrieval fails or produces no usable post IDs. [Native retrieval contract](specs/SEARCH-003.md)

### MariaDB native vector index

The MariaDB vector backend uses the site's WordPress database. It requires MariaDB 11.8 or later with InnoDB and the `SELECT`, `INSERT`, `UPDATE`, `DELETE`, and `CREATE` privileges on that database. Each prepared generation has a Euclidean vector index and can receive a copy of the current index. Earlier generations remain in the database. [MariaDB storage contract](specs/STORE-004.md)

With this backend selected, AI Search asks the vector index for the nearest fragments of the live generation and returns each matching post once, ranked by its closest fragment. Results are approximate, so a relevant post can occasionally be missing. Every returned post matches the requested post types and is strictly within the strictness threshold. WordPress keeps its keyword results when retrieval fails or returns no posts. [MariaDB retrieval contract](specs/SEARCH-004.md)

### SQLite with PHP vector buckets

Enable PDO SQLite in the PHP runtime serving WordPress. Set `JET_AI_SEARCH_SQLITE_DIR` in `wp-config.php` to an absolute path to an existing private directory on a local disk. Choose a location outside the document root, WordPress, wp-content, and uploads. PHP needs write and traverse permission, and the directory must be allowed by `open_basedir` when it is configured. Give staging copies their own directory.

The value `public` creates a directory under the site's uploads base. Apache and LiteSpeed must honor its `.htaccess`. For Nginx, add the rule below to the server block and replace `/wp-content/uploads` with the URL path of the site's uploads base. Configure equivalent access denial on Caddy, IIS, and other servers that ignore `.htaccess`. These files can contain private post content.

```nginx
location ^~ /wp-content/uploads/jet-ai-search- { deny all; }
```

The backend stages an empty generation and preserves earlier files. An adapter switch can copy compatible embeddings into the new generation before activating it. The operation is exposed through the adapter lifecycle. The Settings → AI Search matrix and Enable workflow depend on the admin and switching implementations. [SQLite storage contract](specs/STORE-005.md) · [Switching contract](specs/STORE-001.md#switching-adapters)

When SQLite is active, AI Search looks in nearby buckets in the live generation and scores the selected fragments by Euclidean distance. Each matching post appears once, ranked by its closest scored fragment. Results are approximate, so a relevant post can be missing. Every semantic hit matches the requested post types and is strictly within the strictness threshold. A results limit of zero returns all qualifying posts among the selected candidates. WordPress keeps its keyword results when retrieval fails or returns no usable post IDs. [SQLite retrieval contract](specs/SEARCH-005.md)

To relocate private storage, stop site writes, copy every `jet-ai-search-*` file including any `-wal` files, then update `JET_AI_SEARCH_SQLITE_DIR`. In public mode, move the protected directory along with uploads. Keep the files and any backups private.

### Fragment size and cleanup

Post indexing requires PHP's mbstring and DOM extensions.

Each post is cleaned (scripts, navigation, share and related-posts blocks, shortcodes, URLs and boilerplate lines are removed) and split into fragments of about 1,800 characters, never more than 2,400, each starting with the post title and heading path. A post produces at most 12 content fragments plus one summary built from the title and excerpt. Adjust the limits and noise lists with the `jet-ai-search/parser-config` filter, then fetch the content again. [Parser contract](specs/PARSE-001.md)

```php
add_filter( 'jet-ai-search/parser-config', function( $config, $post_id, $post_type ) {
	if ( 'product' === $post_type ) {
		$config['max_fragments'] = 4;
	}
	$config['boilerplate'][] = 'add to wishlist';
	return $config;
}, 10, 3 );
```

### Allow to search by custom field values

Next code snippet allow you to add value from meta field to parsed content fragments. Using this you can run AI search by selected custom field values, not only posts content/excerpt.

```php
add_filter( 'jet-ai-search/post-fragments', function( $fragments, $post, $parser ) {

	// Optional part - making sure we work with posts of need type
	if ( 'product' !== $post->post_type ) {
		return $fragments;
	}

	// Getting field value
	$field_name = 'description-for-the-search';
	$custom_description = get_post_meta( $post->ID, $field_name, true );

	// If value is empty - nothing to do here
	if ( ! $custom_description ) {
		return $fragments;
	}

	// Reset previously parsed stack and store new fragment
	$parser->reset_results();

	$parser->set_stack_defaults( [
		'post_id'    => $post->ID,
		'post_url'   => $post->guid,
		'post_title' => $post->post_title,
		'source'     => $post->post_type,
	] );

	// Optional - store post title with field value for better context
	$title = $parser->prepare_heading( $post->post_title );

	$fragment = $parser->prepare_fragment( $custom_description );

	$parser->stack_result( [
		'fragment' => $title . $fragment
	], true );

	// Merge stored fragment with all previous fragmnets
	$fragments = array_merge( $fragments, $parser->get_result() );

	return $fragments;
	
}, 10, 3 );
```
After adding this code, you need to re-fetch content of required post type to make sure new fragments stored in DB. 
