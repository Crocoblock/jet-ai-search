<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter;
use JET_AI_Search\Vector_Index\Registry;

/**
 * Shared search vectors, fragments and an independent distance reference.
 */
class Search_Fixtures {

	/**
	 * Pad fixture coordinates to the storage dimension.
	 *
	 * @param float ...$coordinates Leading coordinates.
	 * @return float[]
	 */
	public static function vector( ...$coordinates ) {
		return array_pad( $coordinates, Vectors::D, 0.0 );
	}

	/**
	 * Shared ranking fixture. Each row contains a post ID, ordinal, type and leading coordinates.
	 *
	 * @return array[]
	 */
	public static function ranking() {
		return [
			[ 10, 0, 'post', [ 0, 0.125 ] ],
			[ 20, 0, 'post', [ 0.375 ] ],
			[ 20, 1, 'post', [ 0.125 ] ],
			[ 20, 2, 'post', [ 0.1875 ] ],
			[ 30, 0, 'page', [ 0.25 ] ],
			[ 40, 0, 'post', [ 0.5 ] ],
			[ 50, 0, 'post', [ 0.75 ] ],
		];
	}

	/**
	 * Distinct distances for default and unlimited result limits.
	 *
	 * @param int[] $ids IDs in ascending rank order.
	 * @return array[]
	 */
	public static function ordered( array $ids ) {
		$rows = [];
		foreach ( array_values( $ids ) as $position => $id ) {
			$rows[] = [ $id, 0, 'post', [ ( $position + 1 ) / 32 ] ];
		}
		return $rows;
	}

	/**
	 * Seed complete fragment sets through the index API.
	 *
	 * @param \JET_AI_Search\Vector_Index\Index_Interface $index Destination index.
	 * @param array[] $rows Fixture rows grouped by post and ordinal.
	 * @return true|\WP_Error First write failure or true.
	 */
	public static function seed( $index, array $rows ) {
		$posts = [];
		foreach ( $rows as [ $id, $ordinal, $type, $coordinates ] ) {
			$posts[ $id ][ $ordinal ] = [ 'source' => $type, 'embedding' => self::vector( ...$coordinates ) ];
		}
		foreach ( $posts as $id => $fragments ) {
			ksort( $fragments );
			$result = $index->replace_post_fragments( $id, $fragments );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return true;
	}

	/**
	 * Independently score fixture vectors at stored precision.
	 *
	 * @param float[] $coordinates Leading row coordinates.
	 * @param float[] $query Full query vector.
	 * @return float Binary64 Euclidean distance.
	 */
	public static function distance( array $coordinates, array $query ) {
		$squares = array_map(
			static function ( $stored, $input ) {
				return ( Vectors::f32( $stored ) - Vectors::f32( $input ) ) ** 2;
			},
			self::vector( ...$coordinates ),
			$query
		);
		return sqrt( array_sum( $squares ) );
	}

	/**
	 * Build typed hits from an ordered post-ID-to-distance map.
	 *
	 * @param array $distances Distance by post ID in rank order.
	 * @return array[]
	 */
	public static function hits( array $distances ) {
		$hits = [];
		foreach ( $distances as $id => $distance ) {
			$hits[] = [ 'post_id' => $id, 'distance' => (float) $distance ];
		}
		return $hits;
	}

	/**
	 * Resolve the real adapter for a disposable site's connection.
	 *
	 * @param \wpdb $db Test connection with a fixture prefix.
	 * @return Registry
	 */
	public static function registry( \wpdb $db ) {
		return new class( $db ) extends Registry {
			/** @var Adapter Native adapter for the fixture site. */
			private $native;

			/**
			 * Register the ordinary descriptors and bind the fixture adapter.
			 *
			 * @param \wpdb $db Fixture connection.
			 */
			public function __construct( \wpdb $db ) {
				parent::__construct();
				$this->native = new Adapter( $db );
			}

			/**
			 * Use the fixture connection for the native descriptor.
			 *
			 * @param string $id Backend ID.
			 * @return \JET_AI_Search\Vector_Index\Adapter|null
			 */
			public function get( $id ) {
				return 'mysql_vector' === $id ? $this->native : parent::get( $id );
			}
		};
	}

	/**
	 * Prepare native answers and save the routing record for a fresh fixture resolution.
	 *
	 * @param Search_Wpdb $db Fixture connection.
	 * @param bool $native Whether to select the native ranking path.
	 * @param array[] $rows Fragment fixtures.
	 * @param float[] $query Rounded at the same boundary as stored coordinates.
	 * @param bool $force_collision Whether to simulate native distances tied at 0.5.
	 * @return array Saved capability.
	 */
	public static function select_path( Search_Wpdb $db, $native, array $rows, array $query, $force_collision = false ) {
		$db->native_scores = null;
		if ( $native && ( $force_collision || '1' !== getenv( 'JET_AI_SEARCH_TEST_NATIVE_DISTANCE' ) ) ) {
			$db->native_scores = [];
			foreach ( $rows as [ $id, $ordinal, $type, $coordinates ] ) {
				$db->native_scores[ $id ][ $ordinal ] = $force_collision ? 0.5 : self::distance( $coordinates, $query );
			}
		}
		$capability = [ 'server_version' => $db->db_server_info(), 'distance' => $native, 'checked_at' => 1 ];
		update_option( Adapter::CAPABILITIES_OPTION, $capability );
		return $capability;
	}

}
