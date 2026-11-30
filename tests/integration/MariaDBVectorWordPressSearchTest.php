<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Data;
use JET_AI_Search\Plugin;
use JET_AI_Search\Settings;
use JET_AI_Search\Tests\MariaDB_Vector_Test_Case;
use JET_AI_Search\Tests\Search_Wpdb;
use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Registry;

/**
 * STORE-004 AC-25 through both resolved strategies and a real WordPress query.
 *
 * @group mariadb-vector
 */
class MariaDBVectorWordPressSearchTest extends MariaDB_Vector_Test_Case {

	/** Confirm search reports unavailability without SQL and WordPress keeps keyword results. */
	public function test_ac25_wordpress_keeps_keyword_search() {
		$db = Test_DB::connect( $this->prefix, null, Search_Wpdb::class );
		$adapter = $this->adapter( $db );
		$live = $this->make_live( $adapter );
		$this->assertTrue( $live->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 10 ) ) );
		$target = $this->prepare( $adapter );
		$staging = $adapter->get_target_index( $target );
		$vector = Vectors::make( 10 );
		$db->statements = [];
		foreach ( [ 1 => $live, $target => $staging ] as $generation => $strategy ) {
			$error = $strategy->search( $vector );
			$this->assertWPError( $error );
			$this->assertStringContainsStringIgnoringCase( 'semantic search is not yet available', $error->get_error_message() );
			$this->assertSame( 'mariadb_vector', $error->get_error_data()['backend'] );
			$this->assertSame( $generation, $error->get_error_data()['generation'] );
			self::assertSafeMessage( $error->get_error_message(), [ 'jet_ai_mdb_vec_' ] );
		}
		$this->assertSame( [], $db->statements );

		$plugin = Plugin::instance();
		$services = [ $plugin->settings, $plugin->data, $plugin->vector_index ];
		$saved = get_option( $plugin->slug() );
		$failures = [];
		$record = static function ( $error ) use ( &$failures ) {
			$failures[] = $error;
		};
		$post = 0;
		add_action( 'jet-ai-search/search-failed', $record );
		try {
			$plugin->settings = new Settings();
			$plugin->settings->update_settings( [ 'api_key' => 'fixture-key', 'mode' => 'all' ] );
			$plugin->data = new class extends Data {
				/**
				 * Provide a deterministic embedding with no outbound API request.
				 *
				 * @param string[] $inputs Text supplied by search.
				 * @return float[][] Single fixture embedding.
				 */
				public function get_embeddings( array $inputs ) {
					return [ Vectors::make( 10 ) ];
				}
			};
			$plugin->vector_index = new class( $adapter ) extends Registry {
				/** @var \JET_AI_Search\Vector_Index\Adapter Fixture adapter bound to its own prefix. */
				private $fixture;

				/** @param \JET_AI_Search\Vector_Index\Adapter $adapter Fixture service. */
				public function __construct( $adapter ) {
					$this->fixture = $adapter;
					parent::__construct();
				}

				/**
				 * Use the fixture connection for MariaDB while keeping default resolution.
				 *
				 * @param string $id Registered ID.
				 * @return \JET_AI_Search\Vector_Index\Adapter|null Resolved descriptor.
				 */
				public function get( $id ) {
					return 'mariadb_vector' === $id ? $this->fixture : parent::get( $id );
				}
			};
			update_option( Registry::ACTIVE_OPTION, 'mariadb_vector' );
			$post = wp_insert_post( [
				'post_title'  => 'jasfallbackkeyword',
				'post_status' => 'publish',
				'post_type'   => 'post',
			], true );
			$this->assertNotWPError( $post );
			$query = new \WP_Query( [ 's' => 'jasfallbackkeyword', 'post_type' => 'post', 'fields' => 'ids' ] );
			$this->assertSame( [ $post ], array_map( 'intval', $query->posts ) );
			$this->assertCount( 1, $failures );
			$this->assertSame( $live->search( $vector )->get_error_code(), $failures[0]->get_error_code() );
			$this->assertSame( $failures[0], $plugin->search_handler->get_last_error() );
		} finally {
			remove_action( 'jet-ai-search/search-failed', $record );
			if ( is_int( $post ) && $post > 0 ) {
				wp_delete_post( $post, true );
			}
			if ( false === $saved ) {
				delete_option( $plugin->slug() );
			} else {
				update_option( $plugin->slug(), $saved );
			}
			[ $plugin->settings, $plugin->data, $plugin->vector_index ] = $services;
		}
	}
}
