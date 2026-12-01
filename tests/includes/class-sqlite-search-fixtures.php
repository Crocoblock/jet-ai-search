<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Vector_Index\Adapters\Sqlite_Buckets\Adapter;
use PDO;
use PHPUnit\Framework\Assert as A;

/** Real SQLite generations, vectors and statement tracing shared by retrieval tests. */
class Sqlite_Search_Fixtures {

	/** @return Adapter Adapter that exposes its resolved fixture connection. */
	public static function adapter() {
		return new class extends Adapter {
			/** @var Tracing_Sqlite_Pdo Latest generation connection. */
			public $last;

			/**
			 * Open a traceable connection through the adapter's existing test seam.
			 *
			 * @param string $path Existing generation path.
			 * @param bool $readonly Whether resolution is read-only.
			 * @return PDO Fixture connection.
			 */
			protected function connect( string $path, bool $readonly ): PDO {
				return $this->last = new Tracing_Sqlite_Pdo( $path, $readonly );
			}
		};
	}

	/**
	 * Prepare a generation and optionally install known planes before resolving a writer.
	 *
	 * @param Adapter $adapter Lifecycle owner.
	 * @param string $directory Private storage directory.
	 * @param bool $axis Use axis planes instead of the persisted random planes.
	 * @param bool $live Activate and select this generation.
	 * @return array Generation number and file.
	 */
	public static function generation( $adapter, $directory, $axis = true, $live = true ): array {
		$generation = Sqlite_Fixture::prepare( $adapter, $live );
		$file = Sqlite_Fixture::path( $directory, $generation );
		if ( $axis ) {
			$db = Sqlite_Fixture::db( $file );
			$statement = $db->prepare( 'UPDATE planes SET coordinates = ? WHERE plane_set = ? AND plane_index = ?' );
			for ( $set = 0; $set < 4; ++$set ) {
				for ( $index = 0; $index < 12; ++$index ) {
					$axis_vector = self::vector();
					$axis_vector[ $set * 12 + $index ] = 1;
					$statement->bindValue( 1, pack( 'g*', ...$axis_vector ), PDO::PARAM_LOB );
					$statement->bindValue( 2, $set, PDO::PARAM_INT );
					$statement->bindValue( 3, $index, PDO::PARAM_INT );
					$statement->execute();
				}
			}
		}
		return [ $generation, $file ];
	}

	/**
	 * Pad leading coordinates to the fixture dimension.
	 *
	 * @param float ...$coordinates Leading coordinates in order.
	 * @return array Complete embedding.
	 */
	public static function vector( ...$coordinates ): array {
		return array_pad( $coordinates, Vectors::D, 0.0 );
	}

	/**
	 * Build the specification's R vector under the fixture axis planes.
	 *
	 * @param int $radius Number of negative coordinates per set.
	 * @param float $height Magnitude of the negative coordinates.
	 * @param float $distance Coordinate 100.
	 * @return array Complete embedding.
	 */
	public static function radius( $radius, $height, $distance ): array {
		$vector = self::vector();
		for ( $set = 0; $set < 4; ++$set ) {
			for ( $bit = 0; $bit < $radius; ++$bit ) {
				$vector[ $set * 12 + $bit ] = -$height;
			}
		}
		$vector[100] = $distance;
		return $vector;
	}

	/**
	 * Build one fixture fragment without generating an unused random vector.
	 *
	 * @param int $id Post ID.
	 * @param string $type Stored post type.
	 * @param array $embedding Fixture vector.
	 * @return array Fragment accepted by the index.
	 */
	public static function fragment( $id, $type, array $embedding ): array {
		return [
			'post_id' => $id, 'source' => $type, 'embedding' => $embedding,
			'post_title' => "Post $id", 'post_url' => "https://example.test/?p=$id", 'fragment' => 'Fixture text',
		];
	}

	/**
	 * Seed the shared ranking fixture.
	 *
	 * @param object $index Generation strategy.
	 * @param array|null $ids Restrict to selected fixture posts, if provided.
	 */
	public static function shared( $index, ?array $ids = null ): void {
		foreach ( [ 20 => [ 0.375, 0.125, 0.1875 ], 10 => [ 0.125 ], 30 => [ 0.25 ], 40 => [ 0.5 ], 50 => [ 0.75 ] ] as $id => $values ) {
			if ( null !== $ids && ! in_array( $id, $ids, true ) ) {
				continue;
			}
			$fragments = [];
			foreach ( $values as $value ) {
				$fragments[] = self::fragment( $id, 30 === $id ? 'page' : 'post', 10 === $id ? self::vector( 0.0, $value ) : self::vector( $value ) );
			}
			A::assertTrue( $index->replace_post_fragments( $id, $fragments ) );
		}
	}

	/**
	 * Seed the probe order fixture.
	 *
	 * @param object $index Generation strategy.
	 * @param array|null $ids Restrict to selected fixture posts, if provided.
	 */
	public static function probe( $index, ?array $ids = null ): void {
		foreach ( [ 10 => [ 3, 0.125 ], 20 => [ 2, 0.0625 ], 30 => [ 1, 0.0 ], 40 => [ 0, 0.375 ], 50 => [ 0, 0.75 ] ] as $id => [ $radius, $distance ] ) {
			if ( null === $ids || in_array( $id, $ids, true ) ) {
				self::write( $index, $id, 30 === $id ? 'page' : 'post', self::radius( $radius, 0.0625, $distance ) );
			}
		}
	}

	/**
	 * Write one complete post through the strategy.
	 *
	 * @param object $index Generation strategy.
	 * @param int $id Post ID.
	 * @param string $type Stored post type.
	 * @param array $embedding Fixture vector.
	 */
	public static function write( $index, $id, $type, array $embedding ): void {
		A::assertTrue( $index->replace_post_fragments( $id, [ self::fragment( $id, $type, $embedding ) ] ) );
	}

	/**
	 * Convert ordered fixture pairs into the exact hit shape.
	 *
	 * @param array $pairs Ordered post IDs and distances.
	 * @return array Expected search hits.
	 */
	public static function hits( array $pairs ): array {
		return array_map( static function ( $pair ) {
			return [ 'post_id' => $pair[0], 'distance' => (float) $pair[1] ];
		}, $pairs );
	}

	/**
	 * Get the reproducible variable-norm embedding queried by the reopen worker.
	 *
	 * @param int $id Fixture post ID.
	 * @return array Deterministic embedding.
	 */
	public static function self_query( $id ): array {
		return array_map( static function ( $coordinate ) use ( $id ) {
			return $coordinate * ( 0.5 + $id / 16 );
		}, Vectors::make( $id ) );
	}

	/**
	 * Get statements against one retrieval table.
	 *
	 * @param array $events Executed SQL with bindings.
	 * @param string $table Fixture table name.
	 * @return array Matching statements in execution order.
	 */
	public static function statements( array $events, $table ): array {
		return array_values( array_filter( $events, static function ( $event ) use ( $table ) {
			return preg_match( '/\bFROM\s+' . $table . '\b/i', $event[0] );
		} ) );
	}

	/**
	 * Extract the bucket identity from a logged lookup.
	 *
	 * @param array $event SQL and typed bindings.
	 * @return array Plane set and bucket code.
	 */
	public static function bucket( array $event ): array {
		return array_slice( array_column( $event[1], 0 ), 0, 2 );
	}
}
