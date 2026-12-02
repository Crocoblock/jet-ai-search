<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Data;

/**
 * Provider stub that counts embedding requests and answers D-length vectors.
 */
class Counting_Embeddings_Data extends Data {

	/** @var array[] Requests as [ inputs, dimension ]. */
	public $requests = [];

	/** @var \WP_Error|null Error to answer instead of vectors. */
	public $error = null;

	/**
	 * @param  array    $inputs
	 * @param  int|null $dimension
	 * @return array|\WP_Error
	 */
	public function get_embeddings( array $inputs, $dimension = null ) {
		$this->requests[] = [ $inputs, $dimension ];
		if ( $this->error ) {
			return $this->error;
		}
		return array_map( function ( $input ) use ( $dimension ) {
			$vector = array_fill( 0, $dimension, 0.0 );
			$vector[0] = 0.25;
			$vector[ $dimension - 1 ] = strlen( $input ) / 1000;
			return $vector;
		}, $inputs );
	}

}

/**
 * SEARCH-001 query embedding cache: per-request memo, transient keyed by model, dimension and the
 * normalized query, validation on read, and no caching of errors.
 */
class QueryEmbeddingCacheTest extends \WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// tests/bootstrap.php turns the persistent layer off for every other suite.
		add_filter( 'jet-ai-search/query-embedding-cache-ttl', function () {
			return Data::QUERY_EMBEDDING_CACHE_TTL;
		}, 20 );
	}

	public function test_memo_and_transient_avoid_repeated_requests() {
		$data  = new Counting_Embeddings_Data();
		$first = $data->get_query_embedding( 'Banana  Smoothie ', 256 );

		$this->assertIsArray( $first );
		$this->assertCount( 256, $first );
		$this->assertCount( 1, $data->requests );
		$this->assertSame( [ [ 'Banana  Smoothie ' ], 256 ], $data->requests[0], 'The provider receives the query as typed.' );

		// Memo within the request.
		$this->assertSame( $first, $data->get_query_embedding( 'Banana  Smoothie ', 256 ) );
		$this->assertCount( 1, $data->requests );

		// A new request (new service) reads the transient; normalization maps the variant to the same key.
		$next = new Counting_Embeddings_Data();
		$this->assertSame( $first, $next->get_query_embedding( "\u{00A0}banana\u{2003}smoothie\u{00A0}", 256 ) );
		$this->assertSame( $first, $next->get_query_embedding( "  banana\tsmoothie", 256 ) );
		$this->assertSame( [], $next->requests );
		$this->assertSame( $first, get_transient( Data::query_embedding_cache_key( 'banana smoothie', 256 ) ) );
	}

	/** A repeated query in a new request costs at most one database query and no embeddings request. */
	public function test_repeated_query_costs_at_most_one_query() {
		global $wpdb;
		$first = ( new Counting_Embeddings_Data() )->get_query_embedding( 'fig jam', 256 );

		// A later request without a persistent object cache starts with empty option caches, except
		// the autoloaded options WordPress loads during bootstrap.
		wp_cache_flush();
		wp_load_alloptions();
		$data   = new Counting_Embeddings_Data();
		$before = $wpdb->num_queries;
		$again  = $data->get_query_embedding( 'fig jam', 256 );

		$this->assertSame( $first, $again );
		$this->assertSame( [], $data->requests );
		$this->assertLessThanOrEqual( 1, $wpdb->num_queries - $before );
	}

	public function test_key_covers_model_dimension_and_normalized_text() {
		$key = Data::query_embedding_cache_key( "  Ünïcode   QUERY\n", 512 );

		$this->assertSame( Data::QUERY_EMBEDDING_CACHE_PREFIX . md5( Data::EMBEDDING_MODEL . '|512|ünïcode query' ), $key );
		$this->assertNotSame( $key, Data::query_embedding_cache_key( 'ünïcode query', 256 ) );
		$this->assertNotSame( $key, Data::query_embedding_cache_key( 'ünïcode queries', 512 ) );
		$this->assertLessThanOrEqual( 172, strlen( $key ), 'Transient names are limited to 172 characters.' );

		// A model change changes the key: the same text and dimension under another model.
		$this->assertNotSame( $key, Data::QUERY_EMBEDDING_CACHE_PREFIX . md5( 'text-embedding-3-large|512|ünïcode query' ) );
	}

	public function test_dimension_change_requests_again() {
		$data = new Counting_Embeddings_Data();
		$a    = $data->get_query_embedding( 'apple pie', 256 );
		$b    = ( new Counting_Embeddings_Data() )->get_query_embedding( 'apple pie', 512 );

		$this->assertCount( 256, $a );
		$this->assertCount( 512, $b );
		$this->assertCount( 1, $data->requests );
		$this->assertNotFalse( get_transient( Data::query_embedding_cache_key( 'apple pie', 256 ) ) );
		$this->assertNotFalse( get_transient( Data::query_embedding_cache_key( 'apple pie', 512 ) ) );
	}

	/** @return array<string, array{0: mixed}> */
	public function invalid_cached_values() {
		$valid = array_fill( 0, 256, 0.5 );
		$short = $valid;
		array_pop( $short );
		$text = $valid;
		$text[5] = 'x';
		$nan = $valid;
		$nan[7] = NAN;
		$keyed = array_combine( range( 1, 256 ), $valid );
		return [
			'string'     => [ 'not a vector' ],
			'short'      => [ $short ],
			'non-number' => [ $text ],
			'NaN'        => [ $nan ],
			'not a list' => [ $keyed ],
		];
	}

	/**
	 * @dataProvider invalid_cached_values
	 * @param mixed $cached
	 */
	public function test_invalid_cached_value_is_ignored_and_replaced( $cached ) {
		$key = Data::query_embedding_cache_key( 'cherry', 256 );
		set_transient( $key, $cached, 60 );

		$data      = new Counting_Embeddings_Data();
		$embedding = $data->get_query_embedding( 'cherry', 256 );

		$this->assertCount( 1, $data->requests );
		$this->assertCount( 256, $embedding );
		$this->assertSame( 0.25, $embedding[0] );
		$this->assertSame( $embedding, get_transient( $key ) );
	}

	public function test_errors_are_never_cached() {
		$data        = new Counting_Embeddings_Data();
		$data->error = new \WP_Error( 'jet_ai_search_embedding_error', 'down' );

		$this->assertWPError( $data->get_query_embedding( 'durian', 256 ) );
		$this->assertFalse( get_transient( Data::query_embedding_cache_key( 'durian', 256 ) ) );

		$data->error = null;
		$this->assertCount( 256, $data->get_query_embedding( 'durian', 256 ) );
		$this->assertCount( 2, $data->requests, 'The error was memoized.' );
	}

	public function test_zero_ttl_keeps_only_the_memo() {
		add_filter( 'jet-ai-search/query-embedding-cache-ttl', '__return_zero', 30 );
		$data = new Counting_Embeddings_Data();
		$data->get_query_embedding( 'elderberry', 256 );
		$data->get_query_embedding( 'elderberry', 256 );

		$this->assertCount( 1, $data->requests );
		$this->assertFalse( get_transient( Data::query_embedding_cache_key( 'elderberry', 256 ) ) );
	}

}
