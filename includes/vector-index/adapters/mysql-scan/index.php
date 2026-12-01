<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mysql_Scan;

use JET_AI_Search\Vector_Index\Index_Interface;
use JET_AI_Search\Vector_Index\Transaction;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Stock MySQL storage with exact PHP scan retrieval (STORE-002, SEARCH-002).
 *
 * This is the original plugin implementation moved behind the shared contract.
 */
class Index implements Index_Interface {

	/**
	 * @var DB
	 */
	private $db;

	public function __construct( DB $db ) {
		$this->db = $db;
	}

	/**
	 * @return \wpdb
	 */
	private function wpdb() {
		return $this->db->wpdb();
	}

	/**
	 * Build a WP_Error from the latest database error.
	 *
	 * @param  string $message
	 * @return \WP_Error
	 */
	private function db_error( $message ) {
		return new \WP_Error( 'jet_ai_search_index_db_error', $message, [
			'backend'  => 'mysql_scan',
			'db_error' => $this->wpdb()->last_error,
		] );
	}

	/**
	 * {@inheritdoc}
	 */
	public function replace_post_fragments( $post_id, array $fragments ) {

		$post_id = absint( $post_id );

		if ( ! $post_id ) {
			return new \WP_Error( 'jet_ai_search_invalid_post', 'Invalid post ID.' );
		}

		if ( empty( $fragments ) ) {
			return $this->delete_post( $post_id );
		}

		// START TRANSACTION and the table's DDL would commit a transaction the caller left open
		// (STORE-002 Caller transactions). On a refusal no transaction statement may follow.
		$refusal = Transaction::prepare( $this->wpdb(), Transaction::READ_WRITE );

		if ( Transaction::OPEN === $refusal ) {
			return $this->db_error( 'The search index cannot be changed while another database transaction is open on this connection.' );
		}

		if ( null !== $refusal ) {
			return $this->db_error( 'Could not start writing to the search index.' );
		}

		if ( ! $this->db->create_table() ) {
			return $this->db_error( 'Could not create the embeddings index table.' );
		}

		$rows = [];

		foreach ( $fragments as $fragment ) {

			if ( empty( $fragment['embedding'] ) || ! is_array( $fragment['embedding'] ) ) {
				return new \WP_Error( 'jet_ai_search_invalid_fragment', 'Fragment has no embedding.' );
			}

			$rows[] = [
				'post_id'    => $post_id,
				'post_title' => isset( $fragment['post_title'] ) ? (string) $fragment['post_title'] : '',
				'post_url'   => isset( $fragment['post_url'] ) ? (string) $fragment['post_url'] : '',
				'fragment'   => isset( $fragment['fragment'] ) ? (string) $fragment['fragment'] : '',
				'embedding'  => wp_json_encode( array_map( 'floatval', array_values( $fragment['embedding'] ) ) ),
				'source'     => isset( $fragment['source'] ) ? (string) $fragment['source'] : '',
			];

		}

		$wpdb  = $this->wpdb();
		$table = $this->db->table();

		// Delete + insert in one transaction so a failed write keeps the previous rows (InnoDB).
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return $this->db_error( 'Could not start writing to the search index.' );
		}

		if ( false === $wpdb->delete( $table, [ 'post_id' => $post_id ], [ '%d' ] ) ) {
			$error = $this->db_error( 'Could not remove previous fragments.' );
			$wpdb->query( 'ROLLBACK' );
			return $error;
		}

		foreach ( $rows as $row ) {
			if ( ! $wpdb->insert( $table, $row, [ '%d', '%s', '%s', '%s', '%s', '%s' ] ) ) {
				$error = $this->db_error( 'Could not store a fragment.' );
				$wpdb->query( 'ROLLBACK' );
				return $error;
			}
		}

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$error = $this->db_error( 'Could not commit fragments.' );
			$wpdb->query( 'ROLLBACK' );
			return $error;
		}

		return true;

	}

	/**
	 * {@inheritdoc}
	 */
	public function read_post_batch( $after_post_id, $limit ) {

		$after_post_id = absint( $after_post_id );
		$limit         = max( 1, absint( $limit ) );

		if ( ! $this->db->is_table_exists() ) {
			return [ 'posts' => [], 'next_cursor' => $after_post_id, 'done' => true ];
		}

		$wpdb  = $this->wpdb();
		$table = $this->db->table();

		// Fetch one extra ID to know whether the end of the index is reached.
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT post_id FROM `$table` WHERE post_id > %d ORDER BY post_id ASC LIMIT %d",
			$after_post_id,
			$limit + 1
		) );

		if ( $wpdb->last_error ) {
			return $this->db_error( 'Could not read indexed posts.' );
		}

		$ids  = array_map( 'absint', $ids );
		$done = count( $ids ) <= $limit;
		$ids  = array_slice( $ids, 0, $limit );

		if ( empty( $ids ) ) {
			return [ 'posts' => [], 'next_cursor' => $after_post_id, 'done' => true ];
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT ID, post_id, post_title, post_url, fragment, embedding, source FROM `$table` WHERE post_id IN ($placeholders) ORDER BY post_id ASC, ID ASC",
			$ids
		), ARRAY_A );

		if ( $wpdb->last_error ) {
			return $this->db_error( 'Could not read indexed fragments.' );
		}

		$posts = [];

		foreach ( (array) $rows as $row ) {

			$embedding = json_decode( $row['embedding'], true );

			if ( ! is_array( $embedding ) || empty( $embedding ) ) {
				return new \WP_Error( 'jet_ai_search_malformed_vector', sprintf( 'Malformed embedding in row %d.', $row['ID'] ) );
			}

			$post_id = absint( $row['post_id'] );

			$posts[ $post_id ][] = [
				'post_id'    => $post_id,
				'post_title' => $row['post_title'],
				'post_url'   => $row['post_url'],
				'fragment'   => $row['fragment'],
				'source'     => $row['source'],
				'embedding'  => array_map( 'floatval', $embedding ),
			];

		}

		return [
			'posts'       => $posts,
			'next_cursor' => end( $ids ),
			'done'        => $done,
		];

	}

	/**
	 * {@inheritdoc}
	 */
	public function delete_post( $post_id ) {

		if ( ! $this->db->is_table_exists() ) {
			return true;
		}

		if ( false === $this->wpdb()->delete( $this->db->table(), [ 'post_id' => absint( $post_id ) ], [ '%d' ] ) ) {
			return $this->db_error( 'Could not delete post fragments.' );
		}

		return true;

	}

	/**
	 * {@inheritdoc}
	 */
	public function count_indexed_posts_by_type() {

		if ( ! $this->db->is_table_exists() ) {
			return [];
		}

		$wpdb  = $this->wpdb();
		$table = $this->db->table();
		$rows  = $wpdb->get_results(
			"SELECT `source`, COUNT( DISTINCT `post_id` ) AS total FROM `$table` GROUP BY `source`",
			ARRAY_A
		);

		if ( $wpdb->last_error ) {
			return $this->db_error( 'Could not count indexed posts.' );
		}

		$result = [];

		foreach ( (array) $rows as $row ) {
			$result[ $row['source'] ] = absint( $row['total'] );
		}

		return $result;

	}

	/**
	 * {@inheritdoc}
	 */
	public function clear() {

		if ( ! $this->db->is_table_exists() ) {
			return true;
		}

		$table = $this->db->table();

		if ( false === $this->wpdb()->query( "TRUNCATE TABLE `$table`" ) ) {
			return $this->db_error( 'Could not clear the index.' );
		}

		return true;

	}

	/**
	 * Exact PHP scan over all eligible fragments (SEARCH-002).
	 *
	 * {@inheritdoc}
	 */
	public function search( array $embedding, array $options = [] ) {

		$post_types = ! empty( $options['post_types'] ) ? array_values( array_filter( (array) $options['post_types'], 'is_string' ) ) : [];
		$post_types = array_values( array_diff( $post_types, [ 'any' ] ) );
		$threshold  = isset( $options['threshold'] ) ? floatval( $options['threshold'] ) : 0.7;
		$limit      = isset( $options['limit'] ) ? absint( $options['limit'] ) : 10;

		if ( empty( $embedding ) || ! $this->db->is_table_exists() ) {
			return [];
		}

		$wpdb  = $this->wpdb();
		$table = $this->db->table();
		$sql   = "SELECT ID, post_id, embedding FROM `$table`";

		if ( ! empty( $post_types ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
			$sql          = $wpdb->prepare( $sql . " WHERE `source` IN ($placeholders)", $post_types );
		}

		$rows = $wpdb->get_results( $sql );

		if ( $wpdb->last_error ) {
			return $this->db_error( 'Could not read embeddings for search.' );
		}

		$embedding = array_map( 'floatval', array_values( $embedding ) );
		$matches   = [];

		foreach ( (array) $rows as $row ) {

			$vector = json_decode( $row->embedding, true );

			if ( ! is_array( $vector ) || empty( $vector ) ) {
				continue;
			}

			$distance = self::distance( $vector, $embedding );

			// Strictly below the threshold.
			if ( $distance < $threshold ) {
				$matches[] = [
					'post_id'  => absint( $row->post_id ),
					'distance' => $distance,
				];
			}

		}

		usort( $matches, function ( $a, $b ) {
			return $a['distance'] <=> $b['distance'];
		} );

		// Deduplicate by post keeping the closest fragment, then apply the limit.
		$hits = [];
		$seen = [];

		foreach ( $matches as $match ) {

			if ( isset( $seen[ $match['post_id'] ] ) ) {
				continue;
			}

			$seen[ $match['post_id'] ] = true;
			$hits[]                    = $match;

			if ( $limit && count( $hits ) >= $limit ) {
				break;
			}

		}

		return $hits;

	}

	/**
	 * Exact Euclidean distance.
	 *
	 * @param  float[] $u
	 * @param  float[] $v
	 * @return float
	 */
	public static function distance( array $u, array $v ) {

		$sum = 0.0;
		$len = min( count( $u ), count( $v ) );

		for ( $i = 0; $i < $len; $i++ ) {
			$diff = $u[ $i ] - $v[ $i ];
			$sum += $diff * $diff;
		}

		return sqrt( $sum );

	}

}
