<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Auto_Fetch;
use JET_AI_Search\Plugin;
use JET_AI_Search\Post_Parser;
use JET_AI_Search\Settings;
use JET_AI_Search\Tests\Fake_Provider;
use JET_AI_Search\Vector_Index\Switch_Job;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/class-fake-provider.php';

/** Exercise real admin fetch and product save requests against a loopback embedding provider. */
class WooCommerceIndexingTest extends TestCase {

	private $settings;
	private $saved;
	private $provider;
	private $provider_dir;
	private $posts = [];
	private $terms = [];
	private $attribute_id;
	private $currency;

	/** Prepare a disposable index and a provider which captures every embedding input. */
	protected function setUp(): void {
		if ( ! getenv( 'JET_AI_SEARCH_TEST_WC_PLUGIN' ) ) {
			$this->markTestSkipped( 'Run with a disposable WooCommerce checkout.' );
		}
		$plugin = Plugin::instance();
		$this->settings = $plugin->settings;
		$this->saved = get_option( Settings::OPTION );
		$this->currency = get_option( 'woocommerce_currency' );
		update_option( 'woocommerce_currency', 'USD' );
		$plugin->settings = new Settings();
		$this->assertTrue( $plugin->settings->update_settings( [ 'api_key' => 'fixture-only', 'embedding_dimension' => 256 ] ) );
		$this->assertTrue( $plugin->vector_index->resolve()->clear() );
		wp_set_current_user( 1 );
		$this->assertTrue( current_user_can( 'manage_options' ) );
		$this->provider_dir = sys_get_temp_dir() . '/jet-ai-wc-provider-' . bin2hex( random_bytes( 8 ) );
		$this->provider = new Fake_Provider( $this->provider_dir );
	}

	/** Restore WordPress options and remove provider files, fixture posts, terms, and rows. */
	protected function tearDown(): void {
		if ( ! $this->settings ) {
			return;
		}
		if ( $this->provider ) {
			$this->provider->stop();
			foreach ( glob( $this->provider_dir . '/*' ) as $file ) {
				unlink( $file );
			}
			rmdir( $this->provider_dir );
		}
		foreach ( array_reverse( $this->posts ) as $id ) {
			wp_delete_post( $id, true );
		}
		foreach ( $this->terms as [ $id, $taxonomy ] ) {
			wp_delete_term( $id, $taxonomy );
		}
		if ( $this->attribute_id ) {
			wc_delete_attribute( $this->attribute_id );
		}
		Plugin::instance()->vector_index->resolve()->clear();
		Plugin::instance()->settings = $this->settings;
		if ( false === $this->saved ) {
			delete_option( Settings::OPTION );
		} else {
			update_option( Settings::OPTION, $this->saved );
		}
		if ( false === $this->currency ) {
			delete_option( 'woocommerce_currency' );
		} else {
			update_option( 'woocommerce_currency', $this->currency );
		}
		wp_set_current_user( 0 );
	}

	/** Dispatch a fetch with the real nonce and admin user, capturing its JSON response. */
	private function fetch( $type ) {
		$request = $_REQUEST;
		$get = $_GET;
		$_GET['nonce'] = wp_create_nonce( 'jet-ai-search' );
		$_REQUEST = [ 'dispatch' => 'data.dispatch_fetch', 'post_type' => $type, 'chunk' => 1 ];
		$stop = new \Error( 'Fixture AJAX complete' );
		$handler = static function () use ( $stop ) {
			return static function () use ( $stop ) {
				throw $stop;
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $handler );
		ob_start();
		try {
			do_action( 'wp_ajax_jet_ai_search_dispatch' );
		} catch ( \Error $error ) {
			if ( $stop !== $error ) {
				throw $error;
			}
		} finally {
			$result = json_decode( ob_get_clean(), true );
			remove_filter( 'wp_die_ajax_handler', $handler );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$_REQUEST = $request;
			$_GET = $get;
		}
		$this->assertTrue( $result['success'] ?? false, json_encode( $result ) );
	}

	/** Persist a WooCommerce object and remember the fixture ID for cleanup. */
	private function save( \WC_Product $product, $name ) {
		$product->set_name( $name );
		$product->set_status( 'publish' );
		$product->save();
		$this->posts[] = $product->get_id();
		return $product->get_id();
	}

	/** Create one product taxonomy term. */
	private function term( $name, $taxonomy ) {
		$term = wp_insert_term( $name, $taxonomy );
		$this->assertFalse( is_wp_error( $term ) );
		$this->terms[] = [ $term['term_id'], $taxonomy ];
		return $term['term_id'];
	}

	/** Return the recorded texts from the latest embedding request. */
	private function texts() {
		$request = $this->provider->last();
		$this->assertSame( 256, $request['dimensions'] ?? null );
		return (array) $request['input'];
	}

	/** Return the persisted rows for one post. */
	private function rows( $id ) {
		$batch = Plugin::instance()->vector_index->resolve()->read_post_batch( $id - 1, 1 );
		$this->assertFalse( is_wp_error( $batch ) );
		$this->assertArrayHasKey( $id, $batch['posts'] );
		return $batch['posts'][ $id ];
	}

	/** Find the expected product details row among ordinary post fragments. */
	private function details( array $texts, $name ) {
		$rows = array_values( array_filter( $texts, static function ( $text ) use ( $name ) {
			return str_starts_with( $text, 'Product name: ' . $name . "\n" );
		} ) );
		$this->assertCount( 1, $rows, implode( "\n--\n", $texts ) );
		return $rows[0];
	}

	/** @group woocommerce */
	public function test_manual_fetch_embeds_ordered_catalog_details_and_preserves_row_metadata(): void {
		global $wc_product_attributes;
		$category = $this->term( 'Trail Clothing', 'product_cat' );
		$tag = $this->term( 'Rain Ready', 'product_tag' );
		$brand = $this->term( 'North & Ridge', 'product_brand' );
		$attribute_id = wc_create_attribute( [ 'name' => 'Surface Finish', 'slug' => 'wcfixturefinish' ] );
		$this->assertIsInt( $attribute_id );
		$this->attribute_id = $attribute_id;
		register_taxonomy( 'pa_wcfixturefinish', 'product', [ 'label' => 'Surface Finish' ] );
		$wc_product_attributes['pa_wcfixturefinish'] = wc_get_attribute_taxonomies()[ 'id:' . $attribute_id ];
		$finish = $this->term( 'Brushed Silver', 'pa_wcfixturefinish' );
		$global = new \WC_Product_Attribute();
		$global->set_id( $attribute_id );
		$global->set_name( 'pa_wcfixturefinish' );
		$global->set_options( [ $finish ] );
		$local = new \WC_Product_Attribute();
		$local->set_name( 'Shell material' );
		$local->set_options( [ 'Cotton', 'Silk' ] );
		$local->set_position( 1 );

		$product = new \WC_Product_Simple();
		$product->set_regular_price( '29' );
		$product->set_sale_price( '19' );
		$product->set_short_description( '<p>A &amp; B catalog description.</p>' );
		$product->set_description( '<p>Ordinary indexed product content.</p>' );
		$product->set_sku( 'TRAIL-19' );
		$product->set_stock_status( 'onbackorder' );
		$product->set_category_ids( [ $category ] );
		$product->set_tag_ids( [ $tag ] );
		$product->set_brand_ids( [ $brand ] );
		$product->set_attributes( [ $global, $local ] );
		$id = $this->save( $product, 'Trail Jacket' );
		$seen = null;
		$inspect = static function ( $fragments, $post, $parser ) use ( $id, &$seen ) {
			if ( $id === $post->ID ) {
				$seen = [ $fragments, $post, $parser ];
			}
			return $fragments;
		};
		add_filter( 'jet-ai-search/post-fragments', $inspect, 5, 3 );
		try {
			$this->fetch( 'product' );
		} finally {
			remove_filter( 'jet-ai-search/post-fragments', $inspect, 5 );
		}
		$this->assertInstanceOf( \WP_Post::class, $seen[1] );
		$this->assertInstanceOf( Post_Parser::class, $seen[2] );
		$ordinary = array_column( $seen[0], 'fragment' );
		$this->assertNotEmpty( $ordinary );
		$texts = $this->texts();
		$this->assertSame( $ordinary, array_slice( $texts, 0, count( $ordinary ) ) );
		$this->assertCount( count( $ordinary ) + 1, $texts );

		$detail = $this->details( $texts, 'Trail Jacket' );
		$this->assertSame( implode( "\n", [
			'Product name: Trail Jacket', 'Price: 19.00 USD', 'Stock status: On backorder',
			'SKU: TRAIL-19', 'Short description: A & B catalog description.', 'Categories: Trail Clothing',
			'Tags: Rain Ready', 'Brand: North & Ridge', 'Attributes: Surface Finish: Brushed Silver',
			'Shell material: Cotton, Silk',
		] ), $detail );
		$rows = $this->rows( $id );
		$this->assertSame( $texts, array_column( $rows, 'fragment' ) );
		foreach ( $rows as $row ) {
			$this->assertSame( 'product', $row['source'] );
			$this->assertSame( 'Trail Jacket', $row['post_title'] );
			$this->assertSame( get_post( $id )->guid, $row['post_url'] );
		}
	}

	/** @group woocommerce */
	public function test_non_product_uses_only_the_ordinary_fragments_with_woocommerce_active(): void {
		$id = wp_insert_post( [
			'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'An ordinary post',
		], true );
		$this->assertIsInt( $id );
		$this->posts[] = $id;
		$this->fetch( 'post' );
		$this->assertContains( 'An ordinary post', $this->texts() );
		foreach ( $this->texts() as $text ) {
			$this->assertStringNotContainsString( 'Product name:', $text );
		}
	}

	/** @group woocommerce */
	public function test_zero_and_variable_prices_omit_empty_fields_and_variations_have_no_details(): void {
		$free = new \WC_Product_Simple();
		$free->set_regular_price( '0' );
		$this->save( $free, 'Zero price' );

		$variable = new \WC_Product_Variable();
		$id = $this->save( $variable, 'Variable product' );
		foreach ( [ '10', '30' ] as $price ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $id );
			$variation->set_regular_price( $price );
			$this->save( $variation, 'Variation ' . $price );
		}
		\WC_Product_Variable::sync( $id );
		$this->fetch( 'product' );
		$texts = $this->texts();
		$free_text = $this->details( $texts, 'Zero price' );
		$this->assertStringContainsString( 'Price: 0.00 USD', $free_text );
		$this->assertStringNotContainsString( 'SKU:', $free_text );
		$this->assertStringNotContainsString( 'Attributes:', $free_text );
		$this->assertStringContainsString( 'Price: 10.00 – 30.00 USD', $this->details( $texts, 'Variable product' ) );

		$this->fetch( 'product_variation' );
		foreach ( $this->texts() as $text ) {
			$this->assertStringNotContainsString( 'Product name:', $text );
		}
	}

	/** @group woocommerce */
	public function test_manual_fetch_bounds_large_catalog_details_with_other_products_in_the_batch(): void {
		$description = new \WC_Product_Simple();
		$description->set_short_description( '<p>' . str_repeat( '編', 4000 ) . '</p>' );
		$description->set_category_ids( [ $this->term( 'Trail Clothing', 'product_cat' ) ] );
		$description->set_tag_ids( [ $this->term( 'Rain Ready', 'product_tag' ) ] );
		$description->set_brand_ids( [ $this->term( 'North Ridge', 'product_brand' ) ] );
		$description_id = $this->save( $description, 'Long description product' );

		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Material' );
		$attribute->set_options( [ str_repeat( 'catalog attribute ', 1000 ) ] );
		$finish = new \WC_Product_Attribute();
		$finish->set_name( 'Finish' );
		$finish->set_options( [ 'Matte' ] );
		$finish->set_position( 1 );
		$attributes = new \WC_Product_Simple();
		$attributes->set_attributes( [ $attribute, $finish ] );
		$attributes_id = $this->save( $attributes, 'Long attribute product' );

		$other_id = $this->save( new \WC_Product_Simple(), 'Other product in batch' );

		$this->fetch( 'product' );

		$this->assertSame( 1, $this->provider->count() );
		$texts = $this->texts();
		foreach ( [ $description_id => 'Long description product', $attributes_id => 'Long attribute product', $other_id => 'Other product in batch' ] as $id => $name ) {
			$detail = $this->details( $texts, $name );
			$this->assertLessThanOrEqual( 8000, strlen( $detail ) );
			$this->assertTrue( mb_check_encoding( $detail, 'UTF-8' ) );
			$this->assertContains( $detail, array_column( $this->rows( $id ), 'fragment' ) );
		}
		$description_details = $this->details( $texts, 'Long description product' );
		$this->assertStringContainsString( 'Short description: 編', $description_details );
		$this->assertStringContainsString( "\nCategories: Trail Clothing\nTags: Rain Ready\nBrand: North Ridge", $description_details );
		$attribute_details = $this->details( $texts, 'Long attribute product' );
		$this->assertStringContainsString( 'Attributes: Material: catalog attribute', $attribute_details );
		$this->assertStringContainsString( "\nFinish: Matte", $attribute_details );
	}

	/**
	 * @group woocommerce
	 * @dataProvider product_updates
	 */
	public function test_enabled_auto_fetch_replaces_old_rows_with_fresh_catalog_values( $change_name ): void {
		$product = new \WC_Product_Simple();
		$product->set_regular_price( '5' );
		$id = $this->save( $product, 'Original catalog name' );
		Plugin::instance()->data->index_posts( [ get_post( $id ) ] );
		$this->assertSame( 'Original catalog name', $this->rows( $id )[0]['post_title'] );
		$before = $this->provider->count();

		$this->assertTrue( Plugin::instance()->settings->update_settings( [
			'api_key' => 'fixture-only', 'auto_fetch' => [ 'product' ],
		] ) );
		$this->with_save_hooks( function () use ( $change_name, $product, $id, $before ) {
			new Auto_Fetch( [ 'product' ] );
			if ( $change_name ) {
				$product->set_name( 'Updated catalog name' );
			}
			$product->set_regular_price( '8' );
			$product->set_sku( 'FRESH-SKU' );
			$product->set_stock_status( 'outofstock' );
			$product->save();
			do_action( 'shutdown' );

			$this->assertSame( $before + 1, $this->provider->count() );
			$texts = $this->texts();
			$detail = $this->details( $texts, $product->get_name() );
			$this->assertStringContainsString( 'Price: 8.00 USD', $detail );
			$this->assertStringContainsString( 'SKU: FRESH-SKU', $detail );
			$this->assertStringContainsString( 'Stock status: Out of stock', $detail );
			$this->assertSame( $texts, array_column( $this->rows( $id ), 'fragment' ) );

			$index = Plugin::instance()->vector_index->resolve();
			$this->assertSame( [ 'product' => 1 ], $index->count_indexed_posts_by_type() );
			$this->assertInstanceOf( \WP_Post::class, wp_delete_post( $id, true ) );
			$this->assertSame( [], $index->count_indexed_posts_by_type() );
		} );
	}

	/** @group woocommerce */
	public function test_reindex_replays_catalog_only_updates_with_auto_fetch_disabled(): void {
		$product = new \WC_Product_Simple();
		$product->set_regular_price( '5' );
		$id = $this->save( $product, 'Rebuilding catalog product' );
		$updated = false;
		$update_after_parsing = static function ( $fragments, $post ) use ( $id, $product, &$updated ) {
			if ( $post->ID === $id && ! $updated ) {
				$updated = true;
				$product->set_regular_price( '8' );
				$product->set_sku( 'REPLAYED-SKU' );
				$product->save();
			}
			return $fragments;
		};

		$registry = Plugin::instance()->vector_index;
		$job = $registry->switch_job();
		$this->assertTrue( $job->start( $registry->get_active_id(), Switch_Job::MODE_RECOVERY, [ 'product' ], Switch_Job::KIND_REINDEX ) );
		add_filter( 'jet-ai-search/post-fragments', $update_after_parsing, 20, 2 );
		try {
			$job->run();
			$this->assertTrue( $updated );
			$this->assertNull( $job->get_state() );
			$this->assertFalse( get_option( Switch_Job::ERROR_OPTION ) );

			$requests = $this->provider->requests();
			$this->assertCount( 2, $requests, 'The recovery journal should replay the product.' );
			$name = $product->get_name();
			$this->assertStringContainsString( 'Price: 5.00 USD', $this->details( $requests[0]['input'], $name ) );
			$detail = $this->details( array_column( $this->rows( $id ), 'fragment' ), $name );
			$this->assertStringContainsString( 'Price: 8.00 USD', $detail );
			$this->assertStringContainsString( 'SKU: REPLAYED-SKU', $detail );
		} finally {
			remove_filter( 'jet-ai-search/post-fragments', $update_after_parsing, 20 );
			$state = $job->get_state();
			if ( $state ) {
				$job->log()->purge( $state['token'] );
				delete_option( Switch_Job::STATE_OPTION );
			}
			delete_option( Switch_Job::ERROR_OPTION );
		}
	}

	/**
	 * @group woocommerce
	 * @dataProvider multisite_auto_fetch_settings
	 */
	public function test_catalog_only_updates_use_the_destination_sites_auto_fetch_setting( $origin_enabled ): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Run with WP_MULTISITE=1.' );
		}

		$plugin = Plugin::instance();
		$origin = get_current_blog_id();
		$adapter = $plugin->vector_index->get( $plugin->vector_index->get_active_id() );
		$this->assertTrue( $adapter->db()->create_table() );
		$site = wp_insert_site( [
			'domain' => WP_TESTS_DOMAIN,
			'path' => '/wc-auto-fetch-' . bin2hex( random_bytes( 4 ) ) . '/',
			'network_id' => get_current_network_id(),
		] );
		$this->assertIsInt( $site );
		try {
			switch_to_blog( $site );
			try {
				\WC_Install::create_tables();
				( new \ActionScheduler_StoreSchema() )->register_tables();
				( new \ActionScheduler_LoggerSchema() )->register_tables();
				update_option( 'woocommerce_currency', 'USD' );
				$product = new \WC_Product_Simple();
				$product->set_name( 'Destination catalog product' );
				$product->set_status( 'publish' );
				$product->set_regular_price( '5' );
				$id = $product->save();
				$this->assertIsInt( $id );
				$this->assertTrue( ( new Settings() )->update_settings( [
					'api_key' => 'fixture-only', 'embedding_dimension' => 256,
					'auto_fetch' => $origin_enabled ? [] : [ 'product' ],
				] ) );
			} finally {
				restore_current_blog();
			}

			$this->assertTrue( $plugin->settings->update_settings( [
				'auto_fetch' => $origin_enabled ? [ 'product' ] : [],
			] ) );
			$this->with_save_hooks( function () use ( $plugin, $origin_enabled, $site, $id ) {
				new Auto_Fetch( $plugin->settings->get( 'auto_fetch' ) );
				switch_to_blog( $site );
				try {
					$product = wc_get_product( $id );
					$product->set_sku( 'DESTINATION-SKU' );
					$product->save();
					do_action( 'shutdown' );
					$this->assertSame( $site, get_current_blog_id() );
					$this->assertSame( $origin_enabled ? 0 : 1, $this->provider->count() );
					if ( ! $origin_enabled ) {
						$detail = $this->details( array_column( $this->rows( $id ), 'fragment' ), $product->get_name() );
						$this->assertStringContainsString( 'SKU: DESTINATION-SKU', $detail );
					}
				} finally {
					restore_current_blog();
				}
			} );
			$this->assertSame( $origin, get_current_blog_id() );
			$this->assertSame( [], $plugin->vector_index->resolve()->count_indexed_posts_by_type() );
		} finally {
			$include_index_table = static function ( $tables ) use ( $adapter ) {
				$tables[] = $adapter->db()->table();
				return $tables;
			};
			add_filter( 'wpmu_drop_tables', $include_index_table );
			try {
				wp_delete_site( $site );
			} finally {
				remove_filter( 'wpmu_drop_tables', $include_index_table );
			}
		}
	}

	public static function multisite_auto_fetch_settings(): array {
		return [
			'Enabled origin, disabled destination' => [ true ],
			'Disabled origin, enabled destination' => [ false ],
		];
	}

	/** Simulate auto-fetch registration and shutdown without flushing PHPUnit's output buffer. */
	private function with_save_hooks( callable $run ): void {
		global $wp_filter;
		$hook_names = [ 'save_post_product', 'woocommerce_update_product', 'delete_post', 'shutdown' ];
		$hooks = array_intersect_key( $wp_filter, array_flip( $hook_names ) );
		$hooks = array_map( static function ( $hook ) {
			return clone $hook;
		}, $hooks );
		try {
			remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
			$run();
		} finally {
			foreach ( $hook_names as $hook ) {
				if ( isset( $hooks[ $hook ] ) ) {
					$wp_filter[ $hook ] = $hooks[ $hook ];
				} else {
					unset( $wp_filter[ $hook ] );
				}
			}
		}
	}

	/** Cover updates that trigger both save hooks and updates that only trigger WooCommerce CRUD. */
	public static function product_updates(): array {
		return [
			'Post and catalog fields' => [ true ],
			'Catalog fields only' => [ false ],
		];
	}
}
