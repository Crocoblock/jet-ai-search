<?php
namespace JET_AI_Search\Vector_Index\Adapters\Sqlite_Buckets;

use JET_AI_Search\Settings;
use JET_AI_Search\Vector_Index\Distance;
use PDO;
use PDOException;
use PDOStatement;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Selects candidates from persisted SQLite buckets and ranks them by exact distance in PHP.
 */
class Search {

	private const MAX_RADIUS = 2;
	private const CANDIDATE_BUDGET = 4096;
	private const FRAGMENT_BATCH = 500;

	/**
	 * Validate the embedding and search one read snapshot of the bound generation.
	 *
	 * @param PDO    $db Strategy's SQLite connection.
	 * @param string $token Expected site identifier.
	 * @param int    $number Expected generation number.
	 * @param array  $embedding Query embedding in coordinate order.
	 * @param array  $options Shared search options.
	 * @param int    $dimension The bound generation's D.
	 * @return array|\WP_Error Ranked hits or a diagnostic without partial results.
	 */
	public static function run( PDO $db, string $token, int $number, array $embedding, array $options, int $dimension ) {
		$bytes = Planes::encode( $embedding, $dimension );
		if ( null === $bytes ) {
			return Database::error(
				'invalid_embedding',
				__( 'The search embedding must have the expected number of finite single-precision coordinates.', 'jet-ai-search' ),
				'invalid query embedding dimension, coordinate type or float32 range',
				$number
			);
		}
		$query = Planes::decode( $bytes, $dimension );
		foreach ( $query as $index => $coordinate ) {
			if ( 0.0 === $coordinate ) {
				$query[ $index ] = 0.0;
			}
		}
		$types = array_values( array_unique( array_diff( array_filter( (array) ( $options['post_types'] ?? [] ), 'is_string' ), [ 'any' ] ) ) );
		$threshold = $options['threshold'] ?? Settings::DEFAULT_STRICTNESS;
		if ( ! is_numeric( $threshold ) || ! is_finite( (float) $threshold ) ) {
			return Database::error(
				'invalid_threshold',
				__( 'The search threshold must be a finite number.', 'jet-ai-search' ),
				'invalid or non-finite search threshold',
				$number
			);
		}
		$threshold = (float) $threshold;
		$limit = max( 0, (int) ( $options['limit'] ?? Settings::DEFAULT_LIMIT ) );

		try {
			return Database::transaction( $db, false, static function () use ( $db, $token, $number, $query, $types, $threshold, $limit ) {
				$planes = Database::read_projection( $db, $token, $number );
				if ( is_wp_error( $planes ) ) {
					return $planes;
				}

				// Check both tables even when the search would find no candidates.
				$tables = $db->query( "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('memberships', 'fragments')" )->fetchColumn();
				if ( 2 !== (int) $tables ) {
					return Database::unusable( 'database', 'the SQLite retrieval tables are missing', $number );
				}

				$codes = Planes::buckets( $planes, $query );
				unset( $planes );
				return self::retrieve( $db, $number, $codes, $query, $types, $threshold, $limit );
			} );
		} catch ( PDOException $failure ) {
			return Database::error( 'search', '', 'SQLite bucket retrieval failed', $number, $failure );
		}
	}

	/**
	 * Probe successive radii and score their newly discovered fragments in bounded batches.
	 *
	 * @param PDO      $db Generation connection in the search snapshot.
	 * @param int      $number Generation number for diagnostics.
	 * @param int[]    $codes Query bucket code per plane set.
	 * @param float[]  $query Rounded query vector.
	 * @param string[] $types Eligible types, or an empty array for all types.
	 * @param float    $threshold Exclusive distance cutoff.
	 * @param int      $limit Distinct post limit, or zero for unlimited hits.
	 * @return array|\WP_Error Ranked hits or a diagnostic for corrupt candidate rows.
	 * @throws PDOException If SQLite cannot read the generation.
	 */
	private static function retrieve( PDO $db, int $number, array $codes, array $query, array $types, float $threshold, int $limit ) {
		$lookup = self::prepare_lookup( $db, $types );
		$limit_parameter = 4 + count( $types );
		$seen = [];
		$hits = [];
		// Candidates decode 1-based (Planes::decode_unchecked()); key the query the same way once.
		$query = array_combine( range( 1, count( $query ) ), $query );
		$cutoff = Distance::cutoff( $threshold );

		for ( $radius = 0; $radius <= self::MAX_RADIUS; ++$radius ) {
			$candidates = [];
			foreach ( $codes as $set => $code ) {
				foreach ( self::neighbor_codes( $code, $radius ) as $bucket ) {
					self::collect_bucket( $lookup, $set, $bucket, $limit_parameter, $seen, $candidates );
					if ( self::CANDIDATE_BUDGET === count( $seen ) ) {
						break 2;
					}
				}
			}

			foreach ( array_chunk( $candidates, self::FRAGMENT_BATCH ) as $keys ) {
				$valid = self::score_batch( $db, $keys, $query, $types, $threshold, $cutoff, $hits );
				if ( ! $valid ) {
					return Database::error(
						'search',
						__( 'The SQLite index contains an invalid search candidate.', 'jet-ai-search' ),
						'a candidate fragment is missing or has an invalid post ID, type or embedding',
						$number
					);
				}
			}

			if ( self::CANDIDATE_BUDGET === count( $seen ) || ( $limit > 0 && count( $hits ) >= $limit ) ) {
				break;
			}
		}

		usort( $hits, static function ( $a, $b ) {
			return $a['distance'] <=> $b['distance'] ?: $a['post_id'] <=> $b['post_id'];
		} );
		return $limit > 0 ? array_slice( $hits, 0, $limit ) : $hits;
	}

	/**
	 * Prepare a keyset-paged lookup and bind the type filter for all buckets.
	 *
	 * @param PDO $db Generation connection.
	 * @param string[] $types Named types, or an empty array for all.
	 * @return PDOStatement Lookup with the applicable covering index.
	 * @throws PDOException If SQLite cannot prepare the statement.
	 */
	private static function prepare_lookup( PDO $db, array $types ): PDOStatement {
		$index = $types ? 'memberships_bucket_type_fragment' : 'memberships_bucket_fragment';
		$filter = $types ? ' AND post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '?' ) ) . ')' : '';
		$lookup = $db->prepare( "SELECT fragment_row_key FROM memberships INDEXED BY $index
			WHERE plane_set = ? AND bucket_code = ? AND fragment_row_key > ?$filter
			ORDER BY fragment_row_key LIMIT ?" );
		foreach ( $types as $offset => $type ) {
			$lookup->bindValue( 4 + $offset, $type, PDO::PARAM_STR );
		}
		return $lookup;
	}

	/**
	 * Enumerate numeric bucket codes at the given Hamming distance.
	 *
	 * @param int $code Query bucket code for one plane set.
	 * @param int $radius Hamming distance between zero and two.
	 * @return int[] Neighbor codes in ascending numeric order.
	 */
	private static function neighbor_codes( int $code, int $radius ): array {
		if ( 0 === $radius ) {
			return [ $code ];
		}
		$codes = [];
		for ( $first = 0; $first < Planes::PER_SET; ++$first ) {
			$neighbor = $code ^ ( 1 << $first );
			if ( 1 === $radius ) {
				$codes[] = $neighbor;
				continue;
			}
			for ( $second = $first + 1; $second < Planes::PER_SET; ++$second ) {
				$codes[] = $neighbor ^ ( 1 << $second );
			}
		}
		sort( $codes, SORT_NUMERIC );
		return $codes;
	}

	/**
	 * Collect unique fragment keys until this bucket is exhausted or the budget is full.
	 *
	 * @param PDOStatement $lookup Prepared membership statement.
	 * @param int          $set Plane set number.
	 * @param int          $bucket Bucket code.
	 * @param int          $limit_parameter Position of the remaining-budget parameter.
	 * @param array        $seen Set of keys collected by this search, updated in place.
	 * @param int[]        $candidates New keys for this radius, updated in place.
	 * @throws PDOException If SQLite cannot read the bucket.
	 */
	private static function collect_bucket( PDOStatement $lookup, int $set, int $bucket, int $limit_parameter, array &$seen, array &$candidates ): void {
		$lookup->bindValue( 1, $set, PDO::PARAM_INT );
		$lookup->bindValue( 2, $bucket, PDO::PARAM_INT );
		$cursor = 0;
		do {
			$remaining = self::CANDIDATE_BUDGET - count( $seen );
			$lookup->bindValue( 3, $cursor, PDO::PARAM_INT );
			$lookup->bindValue( $limit_parameter, $remaining, PDO::PARAM_INT );
			$lookup->execute();
			$keys = $lookup->fetchAll( PDO::FETCH_COLUMN );
			foreach ( $keys as $key ) {
				$cursor = (int) $key;
				if ( ! isset( $seen[ $cursor ] ) ) {
					$seen[ $cursor ] = true;
					$candidates[] = $cursor;
				}
			}
			// A full page can consist of rows collected from earlier buckets.
		} while ( count( $keys ) === $remaining && count( $seen ) < self::CANDIDATE_BUDGET );
	}

	/**
	 * Read and score every key in a batch, retaining each eligible post's best hit.
	 *
	 * @param PDO      $db Generation connection.
	 * @param int[]    $keys Distinct primary keys for this batch.
	 * @param float[]  $query Rounded query vector keyed 1 … D.
	 * @param string[] $types Eligible types, or an empty array for all.
	 * @param float    $threshold Exclusive distance cutoff.
	 * @param float    $cutoff Distance::cutoff( $threshold ).
	 * @param array    $hits Best qualifying hits keyed by post ID, updated in place.
	 * @return bool Whether all requested candidates are valid and present.
	 * @throws PDOException If SQLite cannot read the fragment batch.
	 */
	private static function score_batch( PDO $db, array $keys, array $query, array $types, float $threshold, float $cutoff, array &$hits ): bool {
		$dimension = count( $query );
		$placeholders = implode( ', ', array_fill( 0, count( $keys ), '?' ) );
		// PDO can expose SQLite TEXT and BLOB values as the same PHP string.
		$statement = $db->prepare( "SELECT CASE WHEN typeof(post_id) = 'integer' THEN post_id END,
			CASE WHEN typeof(post_type) = 'text' THEN post_type END,
			CASE WHEN typeof(embedding) = 'blob' THEN embedding END
			FROM fragments WHERE row_key IN ($placeholders)" );
		foreach ( $keys as $offset => $key ) {
			$statement->bindValue( $offset + 1, $key, PDO::PARAM_INT );
		}
		$statement->execute();
		$read = 0;
		while ( $row = $statement->fetch( PDO::FETCH_NUM ) ) {
			[ $post_id, $post_type, $blob ] = $row;
			// PDO SQLite before PHP 8.1 can return integer columns as strings.
			$id = (int) $post_id;
			if ( $id < 1 || ( $post_id !== $id && $post_id !== (string) $id ) || ( $types && ! in_array( $post_type, $types, true ) ) ) {
				return false;
			}
			// Rejects a wrong length and any non-finite coordinate before scoring.
			$vector = Planes::decode_unchecked( $blob, $dimension );
			if ( null === $vector ) {
				return false;
			}
			// Exact distance for qualifying fragments; others stop summing at the cutoff.
			$distance = Distance::within( $vector, $query, $dimension, $threshold, $cutoff, 1 );
			if ( null !== $distance && ( ! isset( $hits[ $id ] ) || $distance < $hits[ $id ]['distance'] ) ) {
				$hits[ $id ] = [ 'post_id' => $id, 'distance' => $distance ];
			}
			++$read;
		}
		// The primary-key predicate returns at most one row per requested key.
		return count( $keys ) === $read;
	}
}
