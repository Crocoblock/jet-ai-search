<?php
namespace JET_AI_Search\Modules\WooCommerce;

use JET_AI_Search\Plugin;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/** Applies the configured WooCommerce stock policy to semantic product search candidates. */
class Stock_Search {

	/** Maximum number of product IDs in a prepared stock lookup statement. */
	const BATCH_SIZE = 500;

	/**
	 * Intersect the effective inclusion list just before WooCommerce replaces it.
	 *
	 * @param int[] $catalog WooCommerce's catalog inclusion list.
	 * @return int[] Inclusion list for the storefront query.
	 */
	public function preserve_catalog_inclusion( $catalog ) {
		global $wp_the_query;

		// WooCommerce configures the storefront main query during pre_get_posts.
		if ( ! doing_action( 'pre_get_posts' ) || ! $wp_the_query || ! $wp_the_query->is_search() || ! $this->is_product_query( $wp_the_query ) ) {
			return $catalog;
		}

		$requested = (array) $wp_the_query->get( 'post__in' );
		if ( ! $requested ) {
			return $catalog;
		}

		$included = array_map( 'absint', $requested );
		$catalog  = (array) $catalog;
		if ( $catalog ) {
			$included = array_intersect( array_map( 'absint', $catalog ), $included );
		}

		return $included ? array_values( $included ) : [ 0 ];
	}

	/**
	 * Expand the finite candidate window when stock handling can discard or move ranked IDs.
	 *
	 * @param int       $limit Candidate window before WooCommerce processing.
	 * @param \WP_Query $query Search query.
	 * @return int Candidate window for the adapter.
	 */
	public function expand_candidate_limit( $limit, $query ) {
		if ( ! $this->get_policy( $query ) || 0 === $limit ) {
			return $limit;
		}

		return $limit <= intdiv( PHP_INT_MAX, 2 ) ? 2 * $limit : PHP_INT_MAX;
	}

	/**
	 * Restrict or group eligible candidates by current parent stock in adapter order.
	 *
	 * @param int[]|\WP_Error $ids Ranked candidates after the query's ID restrictions, or an earlier filter's error.
	 * @param \WP_Query      $query Search query.
	 * @return int[]|\WP_Error Ordered candidates, or a safe lookup failure for keyword fallback.
	 */
	public function filter_results( $ids, $query ) {
		if ( ! is_array( $ids ) || ! $ids ) {
			return $ids;
		}
		$policy = $this->get_policy( $query );
		if ( ! $policy ) {
			return $ids;
		}

		$statuses = $this->get_stock_statuses( $ids );
		if ( is_wp_error( $statuses ) ) {
			return $statuses;
		}

		$available    = [];
		$out_of_stock = [];
		foreach ( $ids as $id ) {
			if ( empty( $statuses[ $id ] ) ) {
				continue;
			}
			if ( 'outofstock' === $statuses[ $id ] ) {
				$out_of_stock[] = $id;
			} else {
				$available[] = $id;
			}
		}
		return 'hide' === $policy ? $available : array_merge( $available, $out_of_stock );
	}

	/**
	 * Restore semantic rank for the selected stock policy after WooCommerce applies catalog sorting.
	 *
	 * @param \WP_Query $query Search query with its final ranked IDs.
	 */
	public function preserve_result_order( $query ) {
		if ( ! $this->get_policy( $query ) || $query->get( 'suppress_filters' ) ) {
			return;
		}

		$ids = implode( ',', array_map( 'absint', $query->get( 'post__in' ) ) );
		$restore_order = static function ( $clauses, $current_query ) use ( $query, $ids, &$restore_order ) {
			if ( $query !== $current_query ) {
				return $clauses;
			}

			remove_filter( 'posts_clauses', $restore_order, PHP_INT_MAX );
			global $wpdb;
			$clauses['orderby'] = "FIELD({$wpdb->posts}.ID,$ids)";
			return $clauses;
		};

		add_filter( 'posts_clauses', $restore_order, PHP_INT_MAX, 2 );
	}

	/**
	 * Resolve a non-default policy only for a search explicitly scoped to parent products.
	 *
	 * @param \WP_Query $query Search query.
	 * @return string|false Enabled stock policy, or false for ordinary ranking.
	 */
	private function get_policy( $query ) {
		if ( ! $this->is_product_query( $query ) ) {
			return false;
		}

		$policy = Plugin::instance()->settings->get_extension_setting( Module::SECTION, Module::STOCK_POLICY );
		return in_array( $policy, [ 'hide', 'show_at_end' ], true ) ? $policy : false;
	}

	/** Whether the query explicitly requests parent products only. */
	private function is_product_query( $query ) {
		$type = $query->get( 'post_type' );
		if ( is_array( $type ) && 1 === count( $type ) ) {
			$type = reset( $type );
		}
		return 'product' === $type;
	}

	/**
	 * Read catalog stock from WooCommerce in batches. The posts join excludes deleted products
	 * and variations even when stale index rows or lookup rows remain.
	 *
	 * @param int[] $ids Eligible candidates.
	 * @return array<int, string>|\WP_Error Status by product ID, or a safe error if a batch fails.
	 */
	private function get_stock_statuses( $ids ) {
		global $wpdb;

		$error = new \WP_Error( 'jet_ai_search_stock_lookup_failed', __( 'WooCommerce stock status could not be loaded.', 'jet-ai-search' ) );
		if ( empty( $wpdb->wc_product_meta_lookup ) ) {
			return $error;
		}

		$statuses   = [];
		$suppressed = $wpdb->suppress_errors( true );
		try {
			foreach ( array_chunk( $ids, self::BATCH_SIZE ) as $batch ) {
				$placeholders = implode( ', ', array_fill( 0, count( $batch ), '%d' ) );
				$rows = $wpdb->get_results( $wpdb->prepare(
					"SELECT stock.product_id, stock.stock_status
					FROM {$wpdb->wc_product_meta_lookup} AS stock
					INNER JOIN {$wpdb->posts} AS products ON products.ID = stock.product_id AND products.post_type = 'product'
					WHERE stock.product_id IN ($placeholders)",
					$batch
				), ARRAY_A );
				if ( $wpdb->last_error ) {
					return $error;
				}
				$statuses += array_column( $rows, 'stock_status', 'product_id' );
			}
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}

		return $statuses;
	}
}
