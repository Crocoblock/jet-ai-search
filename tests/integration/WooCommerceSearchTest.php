<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Data;
use JET_AI_Search\Plugin;
use JET_AI_Search\Secret_Box;
use JET_AI_Search\Settings;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\DB;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Scan\Index;
use JET_AI_Search\Vector_Index\Registry;
use PHPUnit\Framework\TestCase;

/** Run ranked and keyword WordPress queries against the stock scan and real WooCommerce data. */
class WooCommerceSearchTest extends TestCase {

	private $services;
	private $saved;
	private $index;
	private $posts = [];
	private $stock_queries = [];
	private $break_stock = false;

	/** Prepare a disposable catalog, exact scan, and deterministic query embedding. */
	protected function setUp(): void {
		if ( ! getenv( 'JET_AI_SEARCH_TEST_WC_PLUGIN' ) ) {
			$this->markTestSkipped( 'Run with a disposable WooCommerce checkout.' );
		}
		$this->assertTrue( class_exists( '\WooCommerce', false ) );
		global $wpdb;
		$plugin = Plugin::instance();
		$this->services = [ $plugin->settings, $plugin->data, $plugin->vector_index ];
		$this->saved = get_option( Settings::OPTION );
		$this->index = new class( new DB( $wpdb ) ) extends Index {
			public $calls = [];
			public $broken = false;

			/** Record the actual retrieval options and optionally inject a safe adapter error. */
			public function search( array $embedding, array $options = [] ) {
				$this->calls[] = $options;
				return $this->broken ? new \WP_Error( 'fixture_adapter_failed', 'Fixture adapter failure' ) : parent::search( $embedding, $options );
			}
		};
		$plugin->vector_index = new class( $this->index ) extends Registry {
			private $index;

			/** Retain the fixture's traced, exact scan for this request. */
			public function __construct( Index $index ) {
				parent::__construct();
				$this->index = $index;
			}

			/** Resolve the traced adapter used by WordPress. */
			public function resolve() {
				return $this->index;
			}
		};
		$plugin->data = new class extends Data {
			/** Return the query origin for the fixture's one-coordinate distances. */
			public function get_embeddings( array $inputs, $dimension = null ) {
				return [ array_fill( 0, $dimension ?? 256, 0.0 ) ];
			}
		};
		$this->assertTrue( $this->index->clear() );
		wp_set_current_user( 0 );
		add_filter( 'query', [ $this, 'observe_stock' ] );
	}

	/** Remove test posts and rows, and restore the prior plugin state. */
	protected function tearDown(): void {
		if ( ! $this->services ) {
			return;
		}
		remove_filter( 'query', [ $this, 'observe_stock' ] );
		foreach ( array_reverse( $this->posts ) as $id ) {
			wp_delete_post( $id, true );
		}
		$this->index->clear();
		if ( false === $this->saved ) {
			delete_option( Settings::OPTION );
		} else {
			update_option( Settings::OPTION, $this->saved );
		}
		$plugin = Plugin::instance();
		[ $plugin->settings, $plugin->data, $plugin->vector_index ] = $this->services;
	}

	/** Capture stock lookup SQL and simulate a database read failure when requested. */
	public function observe_stock( $sql ) {
		global $wpdb;
		if ( preg_match( '/^\s*SELECT\b/i', $sql ) && false !== strpos( $sql, $wpdb->wc_product_meta_lookup ) ) {
			$this->stock_queries[] = $sql;
			if ( $this->break_stock ) {
				return "SELECT stock_status FROM {$wpdb->prefix}missing_stock_fixture";
			}
		}
		return $sql;
	}

	/** Seed persisted settings independently of the settings UI or extension write path. */
	private function settings( $policy = null, $limit = 10, $mode = 'all' ) {
		$options = [
			'api_key' => Secret_Box::encrypt( 'fixture-only' ), 'embedding_dimension' => 256,
			'strictness' => 0.5, 'limit' => $limit, 'mode' => $mode,
		];
		if ( null !== $policy ) {
			$options['extensions']['woocommerce']['stock_policy'] = $policy;
		}
		update_option( Settings::OPTION, $options );
		Plugin::instance()->settings = new Settings();
	}

	/** Persist a WooCommerce parent product and index its ID at the given distance, if supplied. */
	private function product( $title, $stock, $distance = null, $password = '' ) {
		$product = new \WC_Product_Simple();
		$product->set_name( $title );
		$product->set_regular_price( '12' );
		$product->set_stock_status( $stock );
		$product->set_status( 'publish' );
		$id = $product->save();
		$this->posts[] = $id;
		if ( '' !== $password ) {
			wp_update_post( [ 'ID' => $id, 'post_password' => $password ] );
		}
		if ( null !== $distance ) {
			$this->index_post( $id, 'product', $distance );
		}
		return $id;
	}

	/** Insert a WordPress post of the given type at the given semantic distance. */
	private function post( $type, $title, $distance, $parent = 0 ) {
		$id = wp_insert_post( [
			'post_type' => $type, 'post_title' => $title, 'post_status' => 'publish', 'post_parent' => $parent,
		], true );
		$this->assertIsInt( $id );
		$this->posts[] = $id;
		$this->index_post( $id, $type, $distance );
		return $id;
	}

	/** Seed one exact vector without involving the indexing acceptance path. */
	private function index_post( $id, $type, $distance ) {
		$embedding = array_fill( 0, 256, 0.0 );
		$embedding[0] = $distance;
		$this->assertTrue( $this->index->replace_post_fragments( $id, [ [
			'post_id' => $id, 'source' => $type, 'post_title' => get_the_title( $id ),
			'post_url' => get_post( $id )->guid, 'fragment' => 'Fixture', 'embedding' => $embedding,
		] ] ) );
	}

	/** Run a regular WordPress query and return its visible IDs in order. */
	private function query( array $args = [] ) {
		$this->index->calls = [];
		$this->stock_queries = [];
		$query = new \WP_Query( $args + [
			'post_type' => 'product', 's' => 'stockfixturekeyword', 'fields' => 'ids', 'posts_per_page' => 100,
		] );
		return array_map( 'intval', $query->posts );
	}

	/** Run the storefront main query with WooCommerce's catalog sorting and SQL pagination. */
	private function catalog_query( $orderby, $page, array $args = [] ) {
		global $wp_query, $wp_the_query;
		$previous_query = $wp_query;
		$previous_main = $wp_the_query;
		$previous_get = $_GET;
		$product_type = get_post_type_object( 'product' );
		$previous_archive = $product_type->has_archive;
		$product_type->has_archive = 'shop';
		$wp_query = $wp_the_query = new \WP_Query();
		$_GET['orderby'] = $orderby;

		try {
			$posts = $wp_query->query( $args + [
				'post_type' => 'product', 's' => 'stockfixturekeyword', 'posts_per_page' => 1, 'paged' => $page,
			] );
			$this->assertSame( 'product_query', $wp_query->get( 'wc_query' ) );
			return array_map( 'intval', wp_list_pluck( $posts, 'ID' ) );
		} finally {
			WC()->query->remove_ordering_args();
			$product_type->has_archive = $previous_archive;
			$wp_query = $previous_query;
			$wp_the_query = $previous_main;
			$_GET = $previous_get;
		}
	}

	/** @group woocommerce */
	public function test_default_keeps_rank_without_a_stock_read(): void {
		$this->settings();
		$out = $this->product( 'Ranked unavailable', 'outofstock', 0.125 );
		$in = $this->product( 'Ranked available', 'instock', 0.25 );
		$this->assertSame( [ $out, $in ], $this->query() );
		$this->settings( 'default' );
		$this->assertSame( [ $out, $in ], $this->query() );
		$this->assertSame( [ [ 'post_types' => [ 'product' ], 'threshold' => 0.5, 'limit' => 10 ] ], $this->index->calls );
		$this->assertSame( [], $this->stock_queries );
	}

	/**
	 * @group woocommerce
	 * @dataProvider catalog_sort_orders
	 */
	public function test_stock_policies_keep_semantic_order_across_pages_with_catalog_sorting( $orderby ): void {
		$this->settings( 'show_at_end' );
		$products = [
			'out' => [ 'Out of stockfixturekeyword', 'outofstock', 0.125 ],
			'lower_rank' => [ 'Lower rank stockfixturekeyword', 'instock', 0.375 ],
			'higher_rank' => [ 'Higher rank stockfixturekeyword', 'instock', 0.25 ],
		];
		// The catalog sorts break ties by ID. Seed IDs so each native sort puts the unavailable product first.
		if ( 'price' !== $orderby ) {
			$products = array_reverse( $products, true );
		}
		$ids = [];
		foreach ( $products as $name => $args ) {
			$ids[ $name ] = $this->product( ...$args );
		}

		$this->assertSame( [ $ids['higher_rank'] ], $this->catalog_query( $orderby, 1 ) );
		$this->assertSame( [ $ids['lower_rank'] ], $this->catalog_query( $orderby, 2 ) );
		$this->assertSame( [ $ids['out'] ], $this->catalog_query( $orderby, 3 ) );

		$this->settings( 'hide' );
		$this->assertSame( [ $ids['higher_rank'] ], $this->catalog_query( $orderby, 1 ) );
		$this->assertSame( [ $ids['lower_rank'] ], $this->catalog_query( $orderby, 2 ) );
		$this->assertSame( [], $this->catalog_query( $orderby, 3 ) );

		$this->settings( 'default' );
		$this->assertSame( [ $ids['lower_rank'] ], $this->catalog_query( $orderby, 2 ) );
		$this->assertTrue( $this->index->clear() );
		foreach ( [ 'hide', 'show_at_end' ] as $policy ) {
			$this->settings( $policy );
			$this->assertSame( [ $ids['out'] ], $this->catalog_query( $orderby, 1 ) );
		}
	}

	public static function catalog_sort_orders(): array {
		return [
			'Price ascending' => [ 'price' ],
			'Price descending' => [ 'price-desc' ],
			'Popularity' => [ 'popularity' ],
			'Rating' => [ 'rating' ],
		];
	}

	/** @group woocommerce */
	public function test_requested_product_scope_uses_current_parent_stock(): void {
		$this->settings( 'hide' );
		$out = $this->product( 'Changed since indexing', 'instock', 0.125 );
		$product = wc_get_product( $out );
		$product->set_stock_status( 'outofstock' );
		$product->save();
		$backorder = $this->product( 'Backordered product', 'onbackorder', 0.25 );
		$variation = $this->post( 'product_variation', 'Variation', 0.0625, $out );
		$post = $this->post( 'post', 'Ordinary post', 0.375 );

		$this->assertSame( [ $out, $backorder, $post ], $this->query( [ 'post_type' => [ 'product', 'post' ] ] ) );
		$this->assertSame( [ $out, $backorder, $post ], $this->query( [ 'post_type' => 'any' ] ) );
		$this->assertSame( [ $variation ], $this->query( [ 'post_type' => 'product_variation' ] ) );
		foreach ( [ 'default', 'hide', 'show_at_end' ] as $policy ) {
			$this->settings( $policy );
			$this->assertSame( [ $post ], $this->query( [ 'post_type' => 'post' ] ) );
		}

		$this->settings( 'hide' );
		$this->assertSame( [ $backorder ], $this->query() );
		$this->assertSame( [ $backorder ], $this->query( [ 'post_type' => [ 'product' ] ] ) );
	}

	/**
	 * @group woocommerce
	 * @dataProvider stock_windows
	 */
	public function test_policies_use_one_bounded_window_and_keep_relative_rank( $policy, $limit, $adapter_limit ): void {
		$this->settings();
		$available = [];
		$unavailable = [];
		$ranked = [];
		for ( $i = 1; $i <= 20; ++$i ) {
			$stock = 0 === $i % 3 || 20 === $i ? 'instock' : 'outofstock';
			$id = $this->product( 'Window product ' . $i, $stock, $i / 100 );
			$ranked[] = $id;
			if ( 'instock' === $stock ) {
				$available[] = $id;
			} else {
				$unavailable[] = $id;
			}
		}
		$outside = $this->product( 'Beyond the window', 'instock', 0.21 );

		$this->assertSame( array_slice( $ranked, 0, 10 ), $this->query() );
		$this->settings( $policy, $limit );
		$expected = $available;
		if ( 'show_at_end' === $policy ) {
			$expected = $limit ? array_merge( $available, array_slice( $unavailable, 0, 3 ) ) : array_merge( $available, [ $outside ], $unavailable );
		}
		$this->assertSame( $expected, $this->query() );
		$this->assertSame( [ [ 'post_types' => [ 'product' ], 'threshold' => 0.5, 'limit' => $adapter_limit ] ], $this->index->calls );
		$this->assertCount( 1, $this->stock_queries );
	}

	/** Provide the finite and unlimited adapter window scenarios. */
	public static function stock_windows(): array {
		return [
			'Hide' => [ 'hide', 10, 20 ],
			'Show at end' => [ 'show_at_end', 10, 20 ],
			'Unlimited' => [ 'show_at_end', 0, 0 ],
		];
	}

	/** @group woocommerce */
	public function test_inclusion_restriction_precedes_stock_selection(): void {
		$this->settings( 'show_at_end', 2 );
		$this->product( 'Higher available outside inclusion', 'instock', 0.125 );
		$second = $this->product( 'Higher out of stock', 'outofstock', 0.1875 );
		$third = $this->product( 'Third available', 'instock', 0.25 );
		$fourth = $this->product( 'Fourth available', 'instock', 0.375 );
		$this->assertSame( [ $third, $fourth ], $this->query( [ 'post__in' => [ $second, $third, $fourth ] ] ) );
		$this->settings( 'hide', 2 );
		$this->assertSame( [ $fourth ], $this->query( [ 'post__in' => [ $second, $fourth ] ] ) );
	}

	/** @group woocommerce */
	public function test_catalog_search_preserves_caller_and_shop_inclusion_restrictions(): void {
		$this->settings( 'show_at_end', 2 );
		$shop_only = $this->product( 'Shop only stockfixturekeyword', 'instock', 0.125 );
		$caller_only = $this->product( 'Caller only stockfixturekeyword', 'instock', 0.25 );
		$shared = $this->product( 'Shared semantic product', 'instock', 0.375 );

		$this->assertSame( [ $caller_only, $shared ], $this->catalog_query( 'price', 1, [
			'post__in' => [ $caller_only, $shared ],
			'posts_per_page' => 10,
		] ) );

		$shop_inclusion = static function () use ( $shop_only, $shared ) {
			return [ $shop_only, $shared ];
		};
		add_filter( 'loop_shop_post_in', $shop_inclusion );
		try {
			$this->assertSame( [ $shared ], $this->catalog_query( 'price', 1, [
				'post__in' => [ $caller_only, $shared ],
				'posts_per_page' => 10,
			] ) );
			$this->assertSame( [], $this->catalog_query( 'price', 1, [ 'post__in' => [ $caller_only ] ] ) );
		} finally {
			remove_filter( 'loop_shop_post_in', $shop_inclusion );
		}
	}

	/**
	 * @group woocommerce
	 * @dataProvider inclusion_hooks
	 */
	public function test_catalog_search_preserves_inclusion_set_by_query_hooks( $hook ): void {
		$this->settings( 'hide' );
		$shop_only = $this->product( 'Shop only stockfixturekeyword', 'instock', 0.125 );
		$caller_only = $this->product( 'Caller only stockfixturekeyword', 'instock', 0.25 );
		$shared = $this->product( 'Shared stockfixturekeyword', 'instock', 0.375 );
		$restrict = static function ( $query ) use ( $caller_only, $shared ) {
			if ( $query->is_main_query() ) {
				$query->set( 'post__in', [ $caller_only, $shared ] );
			}
		};
		$shop_inclusion = static function () use ( $shop_only, $shared ) {
			return [ $shop_only, $shared ];
		};

		add_action( $hook, $restrict, 5 );
		add_filter( 'loop_shop_post_in', $shop_inclusion );
		try {
			$args = [ 'posts_per_page' => 10 ];
			$this->assertSame( [ $shared ], $this->catalog_query( 'price', 1, $args ) );
			$this->assertTrue( $this->index->clear() );
			$this->assertSame( [ $shared ], $this->catalog_query( 'price', 1, $args ) );
		} finally {
			remove_filter( 'loop_shop_post_in', $shop_inclusion );
			remove_action( $hook, $restrict, 5 );
		}
	}

	public static function inclusion_hooks(): array {
		return [
			'parse_query' => [ 'parse_query' ],
			'early pre_get_posts' => [ 'pre_get_posts' ],
		];
	}

	/** @group woocommerce */
	public function test_zero_only_inclusion_preserves_empty_keyword_result(): void {
		$this->settings( 'hide', 1 );
		$product = $this->product( 'Available stockfixturekeyword', 'instock', 0.125 );

		$this->assertSame( [ $product ], $this->query( [ 'post__in' => [] ] ) );
		$this->assertSame( [], $this->query( [ 'post__in' => [ 0 ] ] ) );
		$this->assertSame( [], $this->stock_queries );
	}

	/** @group woocommerce */
	public function test_explicit_exclusion_applies_before_stock_selection_and_limit(): void {
		$this->settings( 'show_at_end', 1 );
		$excluded = $this->product( 'Excluded semantic product', 'instock', 0.125 );
		$eligible = $this->product( 'Unavailable semantic product', 'outofstock', 0.25 );
		$this->product( 'Available beyond the window', 'instock', 0.375 );

		$this->assertSame( [ $eligible ], $this->query( [ 'post__not_in' => [ $excluded ] ] ) );
		$this->assertSame( [ $eligible ], $this->query( [
			'post__in'     => [ $excluded, $eligible ],
			'post__not_in' => [ $excluded ],
		] ) );
	}

	/** @group woocommerce */
	public function test_modes_threshold_password_and_catalog_visibility_remain_effective(): void {
		$this->settings( 'show_at_end', 3, 'none' );
		$keyword = $this->product( 'stockfixturekeyword', 'outofstock' );
		$this->product( 'Protected product', 'instock', 0.0625, 'fixture-password' );
		$out = $this->product( 'Out of stock product', 'outofstock', 0.125 );
		$visible = $this->product( 'Available product', 'instock', 0.25 );
		$hidden = $this->product( 'Catalog excluded product', 'instock', 0.375 );
		wp_set_object_terms( $hidden, 'exclude-from-search', 'product_visibility', true );
		$this->product( 'At threshold', 'instock', 0.5 );

		$this->assertSame( [ $keyword ], $this->query() );
		$this->assertSame( [], $this->index->calls );
		$this->settings( 'show_at_end', 4, 'none' );
		$args = apply_filters( 'jet-search/ajax-search/query-args', [
			'tax_query' => [ [
				'taxonomy' => 'product_visibility', 'field' => 'slug', 'terms' => [ 'exclude-from-search' ], 'operator' => 'NOT IN',
			] ],
		] );
		$this->assertSame( [ $visible, $out ], $this->query( $args ) );

		$this->settings( 'show_at_end', 4, 'by_request' );
		$this->assertSame( [ $keyword ], $this->query() );
		$_REQUEST['is_ai'] = '1';
		try {
			$this->assertSame( [ $visible, $out ], $this->query( $args ) );
		} finally {
			unset( $_REQUEST['is_ai'] );
		}
	}

	/** @group woocommerce */
	public function test_stock_selection_can_fall_back_or_return_fewer_results(): void {
		global $wpdb;
		$this->settings( 'hide', 2 );
		$keyword = $this->product( 'A stockfixturekeyword', 'outofstock', 0.125 );
		$second = $this->product( 'B stockfixturekeyword', 'outofstock' );
		$this->product( 'Other unavailable', 'outofstock', 0.1875 );
		$native = [ 'orderby' => 'title', 'order' => 'DESC' ];
		$available = $this->product( 'Semantic available', 'instock', 0.25 );
		$this->assertSame( [ $second, $keyword ], $this->query( $native + [ 's' => 'stockfixturekeyword', 'post__in' => [ $keyword, $second ] ] ) );
		$this->assertSame( [ $available ], $this->query( $native ) );
		$wpdb->delete( $wpdb->wc_product_meta_lookup, [ 'product_id' => $available ], [ '%d' ] );
		$this->assertSame( [ $second, $keyword ], $this->query( $native ) );
		$this->settings( 'show_at_end', 2 );
		$this->assertSame( [ $keyword ], $this->query( $native + [ 'post__in' => [ $available, $keyword ] ] ) );
	}

	/** @group woocommerce */
	public function test_empty_retrieval_or_operational_failure_keeps_original_keyword_search(): void {
		$this->settings( 'show_at_end', 2 );
		$keyword = $this->product( 'stockfixturekeyword', 'outofstock' );
		$this->product( 'Ranked unavailable', 'outofstock', 0.125 );
		$failures = [];
		$record = static function ( $error ) use ( &$failures ) {
			$failures[] = $error->get_error_code();
		};
		add_action( 'jet-ai-search/search-failed', $record );
		try {
			$this->index->broken = true;
			$this->assertSame( [ $keyword ], $this->query() );
			$this->assertSame( [ 'fixture_adapter_failed' ], $failures );
			$this->index->broken = false;
			$this->break_stock = true;
			$this->assertSame( [ $keyword ], $this->query() );
			$this->assertCount( 2, $failures );
			$this->break_stock = false;
			$this->assertTrue( $this->index->clear() );
			$this->assertSame( [ $keyword ], $this->query() );
			$this->assertCount( 2, $failures );
		} finally {
			remove_action( 'jet-ai-search/search-failed', $record );
		}
	}

	/** @group woocommerce */
	public function test_integration_can_reorder_and_restrict_the_ranked_ids(): void {
		$this->settings();
		$first = $this->post( 'post', 'First semantic post', 0.125 );
		$second = $this->post( 'post', 'Second semantic post', 0.25 );
		$third = $this->post( 'post', 'Third semantic post', 0.375 );
		$unranked = $this->post( 'post', 'Outside the threshold', 0.5 );
		$transform = static function ( $ids, $query, $limit ) use ( $third, $first, $unranked ) {
			return 'post' === $query->get( 'post_type' ) && 10 === $limit ? [ $third, $first, $unranked, $third ] : $ids;
		};
		add_filter( 'jet-ai-search/search-result-ids', $transform, 10, 3 );
		try {
			$this->assertSame( [ $third, $first ], $this->query( [ 'post_type' => 'post' ] ) );
			$this->assertSame( [ $first ], $this->query( [ 'post_type' => 'post', 'post__in' => [ $first, $second ] ] ) );
		} finally {
			remove_filter( 'jet-ai-search/search-result-ids', $transform, 10 );
		}
	}

	/** @group woocommerce */
	public function test_module_owns_its_woocommerce_registration(): void {
		$module = 'JET_AI_Search\Modules\WooCommerce\Module';
		$this->assertTrue( class_exists( $module ), 'WooCommerce module should be autoloadable.' );
		$this->assertStringEndsWith( '/includes/modules/woocommerce/module.php', ( new \ReflectionClass( $module ) )->getFileName() );
	}
}
