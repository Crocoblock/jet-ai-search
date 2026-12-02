<?php
namespace JET_AI_Search;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Data manager
 */
class Data {

	/**
	 * Embedding model used for indexed fragments and search queries.
	 * Stored vectors are only comparable with query vectors from the same model.
	 */
	const EMBEDDING_MODEL = 'text-embedding-3-small';

	/**
	 * Embedding dimensions an administrator can choose (API-002). EMBEDDING_MODEL returns
	 * shorter, normalized vectors when the request names one of them in `dimensions`.
	 */
	const EMBEDDING_DIMENSIONS = [ 256, 512, 768, 1024, 1536 ];

	/**
	 * Dimension of a site that has never saved settings.
	 */
	const DEFAULT_EMBEDDING_DIMENSION = 512;

	/**
	 * Dimension of every site indexed before the setting existed, and the fallback for a corrupted value.
	 */
	const LEGACY_EMBEDDING_DIMENSION = 1536;

	/**
	 * Embedding statuses (API-002, "Embedding status").
	 */
	const STATUS_READY            = 'ready';
	const STATUS_REINDEX_REQUIRED = 'reindex_required';
	const STATUS_REINDEXING       = 'reindexing';
	const STATUS_UNAVAILABLE      = 'unavailable';

	/**
	 * Transient name prefix of cached query embeddings (SEARCH-001, "Query embedding cache").
	 */
	const QUERY_EMBEDDING_CACHE_PREFIX = 'jet_ai_search_qe_';

	/**
	 * Default lifetime of a cached query embedding, in seconds. Filtered by
	 * `jet-ai-search/query-embedding-cache-ttl`; zero or less turns the persistent cache off.
	 */
	const QUERY_EMBEDDING_CACHE_TTL = 86400;

	private $totals = [];
	private $stats_error = null;

	/**
	 * Query embeddings already resolved in this request, keyed by cache key.
	 *
	 * @var array<string, float[]>
	 */
	private $query_embeddings = [];
	
	public function get_stats() {

		$result = [];

		foreach ( $this->get_fetchable_post_types() as $post_type ) {

			$counts = $this->count_posts( $post_type['value'] );

			$result[] = [
				'slug'    => $post_type['value'],
				'label'   => $post_type['label'],
				'total'   => $counts->publish,
				'fetched' => $this->count_fetched_posts( $post_type['value'] ),
			];
		}

		if ( $this->stats_error ) {
			// Unavailable counts are null; zero means a successful count (ADMIN-001).
			foreach ( $result as $i => $row ) {
				$result[ $i ]['fetched'] = null;
			}
		}

		return $result;

	}

	public function count_fetched_posts( $post_type ) {

		if ( empty( $this->totals ) ) {

			$index  = Plugin::instance()->vector_index->resolve();
			$totals = is_wp_error( $index ) ? $index : $index->count_indexed_posts_by_type();

			if ( is_wp_error( $totals ) ) {
				// Keep the stats page usable; the error is kept for diagnostics.
				$this->stats_error = $totals;
				$totals = [];
			}

			$this->totals = $totals;
		}

		return isset( $this->totals[ $post_type ] ) ? $this->totals[ $post_type ] : 0;

	}

	/**
	 * Error raised while counting indexed posts, if any.
	 *
	 * @return \WP_Error|null
	 */
	public function get_stats_error() {
		return $this->stats_error;
	}

	/**
	 * Safe, user-facing reason for unavailable fetched counts, or an empty string.
	 * Raw database errors stay out of the admin payload.
	 *
	 * @return string
	 */
	public function get_stats_error_message() {
		return $this->stats_error
			? __( 'The active vector index could not report fetched counts.', 'jet-ai-search' )
			: '';
	}

	/**
	 * Saved embedding dimension, resolved for every reader (API-002).
	 *
	 * Reads the raw settings option and never writes it:
	 * - no saved option: DEFAULT_EMBEDDING_DIMENSION (a fresh site);
	 * - a saved option without the key: LEGACY_EMBEDDING_DIMENSION (indexed before the setting existed);
	 * - an allowed value (integer or digit string): that value;
	 * - anything else (corrupted option): LEGACY_EMBEDDING_DIMENSION.
	 *
	 * @param  bool $fresh Read the stored option past the option cache, for decisions taken under the
	 *                     dimension lock (Switch_Job::with_dimension_lock()).
	 * @return int
	 */
	public static function get_embedding_dimension( $fresh = false ) {

		if ( $fresh ) {
			wp_cache_delete( Settings::OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}

		$settings = get_option( Settings::OPTION, null );

		if ( ! is_array( $settings ) ) {
			return self::DEFAULT_EMBEDDING_DIMENSION;
		}

		if ( ! array_key_exists( 'embedding_dimension', $settings ) ) {
			return self::LEGACY_EMBEDDING_DIMENSION;
		}

		$dimension = self::parse_dimension( $settings['embedding_dimension'] );

		return null === $dimension ? self::LEGACY_EMBEDDING_DIMENSION : $dimension;

	}

	/**
	 * Strict parse of a submitted or stored dimension.
	 *
	 * @param  mixed $value An integer or a string of digits.
	 * @return int|null The allowed dimension, or null for anything else (floats, empty strings, null, other numbers).
	 */
	public static function parse_dimension( $value ) {

		if ( is_string( $value ) && preg_match( '/\A[0-9]+\z/', $value ) ) {
			$value = (int) $value;
		}

		return ( is_int( $value ) && in_array( $value, self::EMBEDDING_DIMENSIONS, true ) ) ? $value : null;

	}

	/**
	 * Site-wide embedding status derived from the setting, the active index and the switching job (API-002).
	 * Persists nothing.
	 *
	 * @return array {
	 *     @type string   $status          One of the STATUS_* constants.
	 *     @type int      $dimension       Resolved setting.
	 *     @type int|null $index_dimension Active index D, null when unbound or unreadable.
	 *     @type string   $reason          Safe text, empty for ready and for a plain dimension mismatch.
	 * }
	 */
	public function get_embedding_status() {

		$registry  = Plugin::instance()->vector_index;
		$dimension = self::get_embedding_dimension();
		$job       = $registry->switch_job()->get_state();
		$result    = [
			'status'          => self::STATUS_READY,
			'dimension'       => $dimension,
			'index_dimension' => null,
			'reason'          => '',
		];

		$index = $registry->resolve();
		$bound = is_wp_error( $index ) ? $index : $index->get_dimension();

		if ( ! is_wp_error( $bound ) ) {
			$result['index_dimension'] = $bound;
		}

		if ( $job && Vector_Index\Switch_Job::KIND_REINDEX === Vector_Index\Switch_Job::kind_of( $job ) ) {
			$result['status'] = self::STATUS_REINDEXING;
			$result['reason'] = $registry->switch_job()->status_text( $job );
			return $result;
		}

		$complete = is_wp_error( $bound ) ? $bound : $index->is_complete();

		if ( is_wp_error( $bound ) || is_wp_error( $complete ) ) {
			$error = is_wp_error( $bound ) ? $bound : $complete;
			$result['index_dimension'] = null;
			$result['status']          = self::STATUS_UNAVAILABLE;
			$result['reason']          = self::safe_status_message( $error );
			return $result;
		}

		if ( false === $complete ) {
			$result['status'] = self::STATUS_REINDEX_REQUIRED;
			$result['reason'] = __( 'The last re-index did not finish. Re-index all content to turn AI search back on.', 'jet-ai-search' );
		} elseif ( null !== $bound && (int) $bound !== $dimension ) {
			$result['status'] = self::STATUS_REINDEX_REQUIRED;
		}

		return $result;

	}

	/**
	 * Safe text for an unavailable status. Backend errors carry safe messages and keep raw database
	 * errors in their data; a message that still looks like a raw error is replaced.
	 *
	 * @param  \WP_Error $error
	 * @return string
	 */
	private static function safe_status_message( $error ) {

		$message = (string) $error->get_error_message();

		if ( '' === $message || preg_match( '/SQLSTATE|\b(SELECT|INSERT|UPDATE|DELETE|CREATE|ALTER|DROP|SHOW)\s+[A-Z`(*]|Error \d{4}/i', $message ) ) {
			return __( 'The active vector index could not report its embedding dimension.', 'jet-ai-search' );
		}

		return $message;

	}

	/**
	 * Display-only snapshot for the settings page and admin responses (API-002, "Extensibility").
	 * Contains no vectors and no raw database errors.
	 *
	 * @return array { options, default, dimension, index_dimension, status, reason }
	 */
	public function get_embedding_snapshot() {

		$status = $this->get_embedding_status();

		return [
			'options'         => self::EMBEDDING_DIMENSIONS,
			'default'         => self::DEFAULT_EMBEDDING_DIMENSION,
			'dimension'       => $status['dimension'],
			'index_dimension' => null === $status['index_dimension'] ? null : (int) $status['index_dimension'],
			'status'          => $status['status'],
			'reason'          => (string) $status['reason'],
		];

	}

	/**
	 * Admin request: current fetched-content statistics and the embedding snapshot (API-002).
	 *
	 * The settings page refreshes them after a fetch and before preselecting a re-index scope, so
	 * neither relies on the values the page was loaded with.
	 *
	 * @param array      $request
	 * @param Dispatcher $dispatcher
	 */
	public function dispatch_stats( $request, $dispatcher ) {

		if ( ! $dispatcher->verify_nonce( $request ) ) {
			wp_send_json_error( 'Link is expired. Reload page and try again' );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Access denied' );
		}

		wp_send_json_success( [
			'stats'       => $this->get_stats(),
			'stats_error' => $this->get_stats_error_message(),
			'embedding'   => $this->get_embedding_snapshot(),
		] );

	}

	public function dispatch_clear( $request, $dispatcher ) {

		if ( ! $dispatcher->verify_nonce( $request ) ) {
			wp_send_json_error( 'Link is expired. Reload page and try again' );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Access denied' );
		}

		$index  = Plugin::instance()->vector_index->resolve();
		$result = is_wp_error( $index ) ? $index : $index->clear();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success();

	}

	public function fetch_post( $post ) {

		$post_parser = new Post_Parser();

		$GLOBALS['post'] = $post;
		setup_postdata( $post );
		$post_content = apply_filters( 'the_content', $post->post_content );

		$all_fragmets = array_merge( $post_parser->get_post_fragments( 
			$post->ID, 
			$post->post_title, 
			$post->guid,
			$post_content,
			$post->post_type,
		), $post_parser->get_post_fragments( 
			$post->ID, 
			$post->post_title, 
			$post->guid,
			$post->post_excerpt,
			$post->post_type,
		) );

		// Last attempt to get something
		if ( empty( $all_fragmets ) ) {
			
			$post_parser->set_stack_defaults( [
				'post_id'    => $post->ID,
				'post_url'   => $post->guid,
				'post_title' => $post->post_title,
				'source'     => $post->post_type,
			] );
			
			$title    = $post_parser->prepare_heading( $post->post_title );
			$fragment = $post_parser->prepare_fragment( $post_content );

			$post_parser->stack_result( [
				'fragment' => $title . $fragment
			], true );

			$all_fragmets = $post_parser->get_result();
		}

		/**
		 * Filter 'jet-ai-search/post-fragments' allows to add custom fragments related to the given post.
		 */
		$all_fragmets = apply_filters( 'jet-ai-search/post-fragments', $all_fragmets, $post, $post_parser );

		wp_reset_postdata();

		return $all_fragmets;

	}

	/**
	 * Get embeddings for the given texts from the embedding provider.
	 *
	 * The only caller of the embeddings endpoint, for indexing and queries. Always sends `dimensions`
	 * (API-002), and accepts the answer only when every vector has exactly that many finite numbers.
	 *
	 * @param  string[] $inputs
	 * @param  int|null $dimension D to request; null uses the saved setting.
	 * @return array|\WP_Error List of numeric embeddings in input order. `jet_ai_search_embedding_dimension`
	 *                         when the provider returned vectors of another length.
	 */
	public function get_embeddings( array $inputs, $dimension = null ) {

		$inputs    = array_values( $inputs );
		$dimension = null === $dimension ? self::get_embedding_dimension() : (int) $dimension;

		if ( empty( $inputs ) ) {
			return [];
		}

		$open_ai = new Open_AI( Plugin::instance()->settings->get( 'api_key' ) );

		$result = $open_ai->request( 'embeddings', json_encode( [
			'model'      => self::EMBEDDING_MODEL,
			'input'      => 1 === count( $inputs ) ? $inputs[0] : $inputs,
			'dimensions' => $dimension,
		] ) );

		$error = $open_ai->get_error();

		if ( $error ) {
			return new \WP_Error( 'jet_ai_search_embedding_error', 'Open AI API Error: ' . $error );
		}

		if ( empty( $result['data'] ) || count( $result['data'] ) !== count( $inputs ) ) {
			return new \WP_Error( 'jet_ai_search_embedding_error', 'Open AI API Error: unexpected embeddings response.' );
		}

		$embeddings = [];

		foreach ( $result['data'] as $position => $item ) {

			$index     = isset( $item['index'] ) ? absint( $item['index'] ) : $position;
			$embedding = isset( $item['embedding'] ) && is_array( $item['embedding'] ) ? array_values( $item['embedding'] ) : [];

			if ( count( $embedding ) !== $dimension || count( array_filter( $embedding, [ __CLASS__, 'is_finite_number' ] ) ) !== $dimension ) {
				return new \WP_Error( 'jet_ai_search_embedding_dimension', sprintf(
					/* translators: 1: numbers returned, 2: numbers requested */
					__( 'The embedding service returned %1$d numbers instead of %2$d.', 'jet-ai-search' ),
					count( $embedding ),
					$dimension
				) );
			}

			$embeddings[ $index ] = $embedding;

		}

		ksort( $embeddings );

		return array_values( $embeddings );

	}

	/**
	 * Embedding of one search query, cached (SEARCH-001, "Query embedding cache").
	 *
	 * Looks in a per-request memo, then in a transient, and only then calls get_embeddings(). The key
	 * covers the model, the requested D and the normalized query text, so a change of either never
	 * reuses a vector. Only valid vectors are stored; a cached value that is not exactly D finite
	 * numbers is ignored and the provider is asked again. Indexing never goes through this cache.
	 *
	 * @param  string   $query
	 * @param  int|null $dimension D to request; null uses the saved setting.
	 * @return float[]|\WP_Error The embedding, or the get_embeddings() error.
	 */
	public function get_query_embedding( $query, $dimension = null ) {

		$dimension = null === $dimension ? self::get_embedding_dimension() : (int) $dimension;
		$key       = self::query_embedding_cache_key( $query, $dimension );

		if ( isset( $this->query_embeddings[ $key ] ) ) {
			return $this->query_embeddings[ $key ];
		}

		/**
		 * Lifetime of cached query embeddings in seconds; zero or less disables the persistent cache.
		 *
		 * @param int $ttl
		 * @param int $dimension
		 */
		$ttl = (int) apply_filters( 'jet-ai-search/query-embedding-cache-ttl', self::QUERY_EMBEDDING_CACHE_TTL, $dimension );

		if ( 0 < $ttl ) {
			$cached = get_transient( $key );

			if ( self::is_valid_embedding( $cached, $dimension ) ) {
				return $this->query_embeddings[ $key ] = $cached;
			}
		}

		$embeddings = $this->get_embeddings( [ $query ], $dimension );

		if ( is_wp_error( $embeddings ) ) {
			return $embeddings;
		}

		$embedding = isset( $embeddings[0] ) ? $embeddings[0] : [];

		// get_embeddings() already rejects provider vectors of another length; check again before
		// keeping anything, so only exactly D finite numbers are ever reused.
		if ( ! self::is_valid_embedding( $embedding, $dimension ) ) {
			return $embedding;
		}

		if ( 0 < $ttl ) {
			set_transient( $key, $embedding, $ttl );
		}

		return $this->query_embeddings[ $key ] = $embedding;

	}

	/**
	 * Transient name of a query embedding: plugin prefix and a hash of the model, the dimension and
	 * the normalized query (trimmed, whitespace runs collapsed to one space, lowercased).
	 *
	 * @param  string $query
	 * @param  int    $dimension
	 * @return string
	 */
	public static function query_embedding_cache_key( $query, $dimension ) {

		$text       = trim( (string) $query );
		$collapsed  = preg_replace( '/\s+/u', ' ', $text );
		$text       = trim( null === $collapsed ? preg_replace( '/\s+/', ' ', $text ) : $collapsed );
		$text       = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );

		return self::QUERY_EMBEDDING_CACHE_PREFIX . md5( self::EMBEDDING_MODEL . '|' . (int) $dimension . '|' . $text );

	}

	/**
	 * Whether a value is a list of exactly D finite numbers.
	 *
	 * @param  mixed $embedding
	 * @param  int   $dimension
	 * @return bool
	 */
	private static function is_valid_embedding( $embedding, $dimension ) {

		if ( ! is_array( $embedding ) || count( $embedding ) !== (int) $dimension || array_keys( $embedding ) !== range( 0, $dimension - 1 ) ) {
			return false;
		}

		foreach ( $embedding as $value ) {
			if ( ! self::is_finite_number( $value ) ) {
				return false;
			}
		}

		return true;

	}

	/**
	 * Whether a value is a finite int or float.
	 *
	 * @param  mixed $value
	 * @return bool
	 */
	private static function is_finite_number( $value ) {
		return ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value );
	}

	/**
	 * Embed fragments and replace the stored fragments of every post they belong to.
	 *
	 * @param  array    $fragments Parsed fragments (see Post_Parser).
	 * @param  int[]    $post_ids  Posts whose index entries must be replaced, even with an empty set.
	 * @param  Vector_Index\Index_Interface|null $index Index to write to. Defaults to the active index;
	 *                                                  the switching job passes a target index.
	 * @param  int|null $dimension D of the index written to: the setting for the active index (default),
	 *                             the job's dimension for a switch or re-index target (API-002).
	 * @throws \Exception On embedding or index failure.
	 */
	public function write_embeddings( $fragments = [], $post_ids = [], $index = null, $dimension = null ) {

		$fragments = array_values( $fragments );
		$index     = $index ? $index : Plugin::instance()->vector_index->resolve();

		if ( is_wp_error( $index ) ) {
			throw new \Exception( $index->get_error_message() );
		}

		$embeddings = $this->get_embeddings( array_map( function( $item ) {
			return $item['fragment'];
		}, $fragments ), $dimension );

		if ( is_wp_error( $embeddings ) ) {
			throw new \Exception( $embeddings->get_error_message() );
		}

		$by_post = array_fill_keys( array_map( 'absint', $post_ids ), [] );

		foreach ( $fragments as $position => $fragment ) {
			$fragment['embedding'] = $embeddings[ $position ];
			$by_post[ absint( $fragment['post_id'] ) ][] = $fragment;
		}

		$errors = [];

		foreach ( $by_post as $post_id => $post_fragments ) {

			$result = $index->replace_post_fragments( $post_id, $post_fragments );

			if ( is_wp_error( $result ) ) {
				$errors[] = sprintf( 'Post #%d: %s', $post_id, $result->get_error_message() );
			}

		}

		if ( ! empty( $errors ) ) {
			throw new \Exception( implode( '; ', $errors ) );
		}

	}

	/**
	 * Parse, embed and store the given posts.
	 *
	 * @param  \WP_Post[] $posts
	 * @param  Vector_Index\Index_Interface|null $index Index to write to. Defaults to the active index.
	 * @param  int|null  $dimension D of that index; null uses the setting (see write_embeddings()).
	 * @throws \Exception On embedding or index failure.
	 */
	public function index_posts( $posts = [], $index = null, $dimension = null ) {

		$fragments = [];
		$post_ids  = [];

		foreach ( $posts as $post ) {
			$post_ids[] = $post->ID;
			$fragments  = array_merge( $fragments, $this->fetch_post( $post ) );
		}

		$this->write_embeddings( $fragments, $post_ids, $index, $dimension );

	}

	public function dispatch_fetch( $request, $dispatcher ) {

		if ( ! $dispatcher->verify_nonce( $request ) ) {
			wp_send_json_error( 'Link is expired. Reload page and try again' );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Access denied' );
		}

		// API-002: stored vectors that do not match the setting are never mixed with new ones, and an
		// index that cannot report its dimension is not sent paid embedding requests.
		$status = $this->get_embedding_status();

		if ( in_array( $status['status'], [ self::STATUS_REINDEX_REQUIRED, self::STATUS_REINDEXING ], true ) ) {
			wp_send_json_error( __( 'Re-index all content before fetching: the index uses a different embedding dimension.', 'jet-ai-search' ) );
		}

		if ( self::STATUS_READY !== $status['status'] ) {
			wp_send_json_error( $status['reason'] ? $status['reason'] : __( 'The active vector index is not available.', 'jet-ai-search' ) );
		}

		try {
			$chunk = $request['chunk'];
			$per_chunk = 10;
			$counts = $this->count_posts( $request['post_type'] );

			if ( ! $counts->publish ) {
				wp_send_json_success( [
					'done' => 0,
					'total' => 0,
					'has_next' => false,
				] );
			}

			$chunks = ceil( $counts->publish / $per_chunk );
			$posts  = get_posts( [
				'post_type'      => $request['post_type'],
				'post_status'    => 'publish',
				'has_password'   => false,
				'offset'         => $per_chunk * ( $chunk - 1 ),
				'posts_per_page' => $per_chunk,
			] );

			$done = $per_chunk * ( $chunk - 1 ) + count( $posts );

			$this->index_posts( $posts );

			wp_send_json_success( [
				'done'     => $done,
				'total'    => $counts->publish,
				'has_next' => ( $chunk < $chunks ? true : false ),
			] );
		} catch ( \Exception $e ) {
			wp_send_json_error( $e->getMessage() );
		}

	}

	/**
	 * Get post type count
	 * 
	 * @param  string $type [description]
	 * @return [type]       [description]
	 */
	public function count_posts( $type = 'post' ) {
		
		global $wpdb;

		if ( ! post_type_exists( $type ) ) {
			return new \stdClass();
		}

		$cache_key = 'jet_ai_search_posts_count_' . $type;

		$counts = wp_cache_get( $cache_key, 'counts' );

		if ( false !== $counts ) {
			return $counts;
		}

		$query = "SELECT post_status, COUNT( * ) AS num_posts FROM {$wpdb->posts} WHERE post_type = %s AND post_password = '' GROUP BY post_status";

		$results = (array) $wpdb->get_results( $wpdb->prepare( $query, $type ), ARRAY_A );
		$counts  = array_fill_keys( get_post_stati(), 0 );

		foreach ( $results as $row ) {
			$counts[ $row['post_status'] ] = $row['num_posts'];
		}

		$counts = (object) $counts;
		wp_cache_set( $cache_key, $counts, 'counts' );

		return $counts;

	}

	public function get_fetchable_post_types() {
		
		$post_types = get_post_types( [ 'publicly_queryable' => true ], 'objects' );
		$result = [];

		$exclude = [
			'attachment',
			'revision',
			'nav_menu_item',
			'elementor_library',
			'jet-engine',
			'jet-theme-core',
		];

		foreach ( $post_types as $slug => $cpt ) {
			if ( ! in_array( $slug, $exclude ) ) {
				$result[] = [
					'value' => $slug,
					'label' => $cpt->label
				];
			}
		}

		return $result;

	}

}
