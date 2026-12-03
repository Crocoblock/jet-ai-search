<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Data;
use JET_AI_Search\Plugin;
use JET_AI_Search\Secret_Box;
use JET_AI_Search\Settings;
use JET_AI_Search\Tests\Test_DB;
use PHPUnit\Framework\TestCase;

/** Check that a product-shaped post follows ordinary core flows with no WooCommerce dependency. */
class WooCommerceInactiveTest extends TestCase {

	/** @group woocommerce-inactive */
	public function test_settings_indexing_and_search_work_without_woocommerce(): void {
		global $wpdb;
		if ( getenv( 'JET_AI_SEARCH_TEST_WC_PLUGIN' ) ) {
			$this->markTestSkipped( 'Run without WooCommerce loaded.' );
		}
		$this->assertFalse( class_exists( '\WooCommerce', false ) );
		$plugin = Plugin::instance();
		$saved_settings = $plugin->settings;
		$saved_data = $plugin->data;
		$saved_option = get_option( Settings::OPTION );
		// Exercise a fresh WordPress connection, independent of earlier transaction tests.
		$previous_db = $wpdb;
		$wpdb = Test_DB::connect( $previous_db->prefix );
		$index = $plugin->vector_index->resolve();
		$id = null;
		register_post_type( 'product', [ 'public' => true ] );
		try {
			update_option( Settings::OPTION, [
				'api_key' => Secret_Box::encrypt( 'fixture-only' ),
				'embedding_dimension' => 256,
				'extensions' => [ 'woocommerce' => [ 'stock_policy' => 'hide' ] ],
			] );
			$plugin->settings = new Settings();
			$plugin->data = new class extends Data {
				public $requests = [];

				/** Record input and provide deterministic vectors without an external service. */
				public function get_embeddings( array $inputs, $dimension = null ) {
					$this->requests[] = $inputs;
					return array_fill( 0, count( $inputs ), array_fill( 0, $dimension ?? 256, 0.0 ) );
				}
			};
			$this->assertTrue( $plugin->settings->update_settings( [
				'api_key' => 'fixture-only', 'mode' => 'all', 'limit' => 4,
			] ) );
			$this->assertSame( 4, ( new Settings() )->get( 'limit' ) );
			$this->assertSame( [], apply_filters( 'jet-ai-search/settings-sections', [] ) );
			$this->assertTrue( $index->clear() );
			$id = wp_insert_post( [
				'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Plain item',
			], true );
			$this->assertIsInt( $id );
			$plugin->data->index_posts( [ get_post( $id ) ] );
			$this->assertSame( [ [ 'Plain item' ] ], $plugin->data->requests );
			$query = new \WP_Query( [ 'post_type' => 'product', 's' => 'semanticfixture', 'fields' => 'ids' ] );
			$this->assertSame( [ $id ], array_map( 'intval', $query->posts ) );
		} finally {
			if ( is_int( $id ) ) {
				wp_delete_post( $id, true );
			}
			$index->clear();
			unregister_post_type( 'product' );
			$plugin->settings = $saved_settings;
			$plugin->data = $saved_data;
			if ( false === $saved_option ) {
				delete_option( Settings::OPTION );
			} else {
				update_option( Settings::OPTION, $saved_option );
			}
			$wpdb->close();
			$wpdb = $previous_db;
		}
	}
}
