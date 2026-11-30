<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mysql_Vector;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Builds the native ranking statement and its binary64 ranking checks.
 *
 * The native score alone cannot establish cutoff, ordering or limit membership
 * at rounding boundaries. The statement returns either certified hits or one
 * status row asking the caller to verify in PHP or report corrupt storage.
 */
class Sql_Search {

	/**
	 * Prepare the native ranking query for a validated generation and rounded query.
	 *
	 * @param \wpdb $wpdb Site database connection.
	 * @param string $table Validated generation table identifier.
	 * @param string $filter SQL source predicate containing placeholders.
	 * @param string[] $types Prepared source values.
	 * @param float[] $query Rounded query coordinates.
	 * @param string $query_bytes Original little-endian float32 representation.
	 * @param float $threshold Exclusive cutoff.
	 * @param int $limit Maximum hits, or zero for unlimited.
	 * @return string Prepared ranking SQL. A failure is reported when the caller executes it.
	 */
	public static function prepare( \wpdb $wpdb, $table, $filter, array $types, array $query, $query_bytes, $threshold, $limit ) {
		$decimal_point = localeconv()['decimal_point'];
		$numbers = [];
		$native_safe = true;
		foreach ( $query as $coordinate ) {
			$numbers[] = str_replace( $decimal_point, '.', sprintf( '%.17e', $coordinate ) );
			if ( 0.0 !== $coordinate && abs( $coordinate ) < 2 ** -126 ) {
				$native_safe = false;
			}
		}
		$vector_json = '[' . implode( ',', $numbers ) . ']';
		$cutoff = str_replace( $decimal_point, '.', sprintf( '%.17e', $threshold ) );

		// Take the bits from the stored bytes rather than the lossy VECTOR_TO_STRING().
		// A nonzero significand is at most 24 bits, and scaling it by a power of two is exact.
		// The nonnegative terms have no cancellation. For 1536 terms 1e-12 covers rounding
		// in both binary64 sums, regardless of SQL aggregation order, and in their square roots.
		// Sums with at most one nonzero term already match the ordered reference.
		// Keep extreme magnitudes out of native arithmetic. The PHP scan can score them in binary64.
		// Materialize the query coordinates once, then aggregate each fragment before ranking posts.
		$sql = "WITH params AS (
			SELECT %s AS vector_json, UNHEX(%s) AS query_bytes, CAST(%s AS DOUBLE) AS cutoff,
				%d AS byte_count, %d AS query_safe, %d AS hit_limit
		),
		query_coordinates AS (
			SELECT DISTINCT coordinate_no, input_coordinate
			FROM params AS p
			JOIN JSON_TABLE(p.vector_json, '$[*]' COLUMNS (
				coordinate_no FOR ORDINALITY,
				input_coordinate DOUBLE PATH '$'
			)) AS coordinates ON TRUE
		),
		fragment_scores AS (
			SELECT f.post_id,
				LENGTH(f.embedding) <> p.byte_count OR metrics.invalid_words > 0 AS corrupt,
				SQRT(metrics.squares) AS reference_score,
				metrics.nonzero,
				CASE WHEN LENGTH(f.embedding) = p.byte_count AND metrics.invalid_words = 0
					AND p.query_safe AND metrics.magnitude <= 1.4411518807585587e17
					AND (metrics.squares = 0e0 OR metrics.squares BETWEEN 1.1754943508222875e-38 AND 1e37)
				THEN CASE WHEN CAST(STRING_TO_VECTOR(p.vector_json) AS BINARY) = p.query_bytes
					THEN DISTANCE(f.embedding, STRING_TO_VECTOR(p.vector_json), 'EUCLIDEAN') END
				END AS native_score
			FROM `$table` AS f
			CROSS JOIN params AS p
			JOIN LATERAL (
				SELECT SUM(delta * delta) AS squares, SUM(delta <> 0e0) AS nonzero,
					SUM(exponent_bits = 255) AS invalid_words,
					MAX(GREATEST(ABS(stored_coordinate), ABS(input_coordinate))) AS magnitude
				FROM (
					SELECT exponent_bits, input_coordinate, stored_coordinate,
						stored_coordinate - input_coordinate AS delta
					FROM (
						SELECT exponent_bits, input_coordinate,
							IF(exponent_bits = 255, 0e0,
								IF(bits >> 31, -1e0, 1e0) *
								((bits & 8388607) + IF(exponent_bits = 0, 0, 8388608)) *
								POW(2e0, CAST(GREATEST(exponent_bits, 1) AS SIGNED) - 150)
							) AS stored_coordinate
						FROM (
							SELECT (bits >> 23) & 255 AS exponent_bits, bits, input_coordinate
							FROM (
								SELECT CAST(CONV(HEX(REVERSE(SUBSTRING(CAST(f.embedding AS BINARY),
									4 * coordinates.coordinate_no - 3, 4))), 16, 10) AS UNSIGNED) AS bits,
									coordinates.input_coordinate
								FROM query_coordinates AS coordinates
							) AS words
						) AS bit_fields
					) AS decoded
				) AS differences
			) AS metrics ON TRUE
			WHERE 1 = 1$filter
		),
		post_scores AS (
			SELECT post_id, MAX(corrupt) AS corrupt, MAX(native_score IS NULL) AS missing_score,
				MIN(native_score) AS distance,
				MIN(IF(nonzero <= 1, reference_score, reference_score * (1e0 - 1e-12))) AS low,
				MIN(IF(nonzero <= 1, reference_score, reference_score * (1e0 + 1e-12))) AS high
			FROM fragment_scores
			GROUP BY post_id
		),
		ranked AS (
			SELECT s.*,
				ROW_NUMBER() OVER ranking AS rank_no,
				LAG(low) OVER ranking AS previous_low,
				LAG(high) OVER ranking AS previous_high,
				LAG(post_id) OVER ranking AS previous_id
			FROM post_scores AS s
			CROSS JOIN params AS p
			WHERE s.distance < p.cutoff
			WINDOW ranking AS (ORDER BY distance, post_id)
		),
		verdict AS (
			SELECT CASE
				WHEN EXISTS (SELECT 1 FROM post_scores WHERE corrupt) THEN 'corrupt'
				WHEN EXISTS (
					SELECT 1 FROM post_scores AS s
					WHERE s.missing_score OR NOT (
						(s.distance < p.cutoff AND s.high < p.cutoff)
						OR (s.distance >= p.cutoff AND s.low >= p.cutoff)
					)
				) OR EXISTS (
					SELECT 1 FROM ranked AS r
					WHERE (p.hit_limit = 0 OR r.rank_no <= p.hit_limit)
						AND (
							(r.low <> r.high AND GREATEST(ABS(r.distance - r.low), ABS(r.distance - r.high))
								> GREATEST(1.401298464324817e-45, r.low * 1.1920928955078125e-7))
							OR (r.previous_id IS NOT NULL AND NOT (
								r.previous_high < r.low OR
								(r.previous_low = r.previous_high AND r.previous_high = r.low
									AND r.low = r.high AND r.previous_id < r.post_id)
							))
						)
				) OR EXISTS (
					SELECT 1 FROM ranked AS boundary
					JOIN ranked AS omitted ON omitted.rank_no > boundary.rank_no
					WHERE boundary.rank_no = p.hit_limit AND NOT (
						boundary.high < omitted.low OR
						(boundary.low = boundary.high AND boundary.high = omitted.low
							AND omitted.low = omitted.high AND boundary.post_id < omitted.post_id)
					)
				) THEN 'verify'
				ELSE 'ok'
			END AS status
			FROM params AS p
		)
		SELECT post_id, distance, status
		FROM (
			SELECT r.post_id, IF(r.low = r.high, r.low, r.distance) AS distance, NULL AS status, r.rank_no
			FROM ranked AS r
			CROSS JOIN params AS p
			CROSS JOIN verdict AS v
			WHERE v.status = 'ok' AND (p.hit_limit = 0 OR r.rank_no <= p.hit_limit)
			UNION ALL
			SELECT NULL, NULL, status, 0 FROM verdict WHERE status <> 'ok'
		) AS results
		ORDER BY rank_no";

		return $wpdb->prepare( $sql, array_merge( [
			$vector_json, bin2hex( $query_bytes ), $cutoff, strlen( $query_bytes ), (int) $native_safe, $limit,
		], $types ) );
	}

}
