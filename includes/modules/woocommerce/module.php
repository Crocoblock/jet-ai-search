<?php
namespace JET_AI_Search\Modules\WooCommerce;

use JET_AI_Search\Auto_Fetch;
use JET_AI_Search\Plugin;
use JET_AI_Search\Settings;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/** Registers the settings, search, and indexing integrations for an active WooCommerce installation. */
class Module {

	const SECTION = 'woocommerce';
	const STOCK_POLICY = 'stock_policy';

	/** @var array<int, array<int, bool>> Product IDs awaiting auto-fetch, grouped by site. */
	private $pending = [];

	/** @var callable Core product auto-fetch callback. */
	private $auto_fetch;

	/** Register WooCommerce integrations after WooCommerce has loaded its WordPress hooks. */
	public function __construct() {
		if ( ! did_action( 'woocommerce_loaded' ) ) {
			return;
		}

		$stock_search = new Stock_Search();
		$details      = new Product_Fragment();
		$this->auto_fetch = [ new Auto_Fetch(), 'fetch_post' ];

		add_filter( 'jet-ai-search/settings-sections', [ $this, 'register_settings' ] );
		add_filter( 'loop_shop_post_in', [ $stock_search, 'preserve_catalog_inclusion' ], PHP_INT_MAX );
		add_filter( 'jet-ai-search/search-candidate-limit', [ $stock_search, 'expand_candidate_limit' ], 10, 2 );
		add_filter( 'jet-ai-search/search-result-ids', [ $stock_search, 'filter_results' ], 10, 2 );
		add_action( 'jet-ai-search/ranked-query', [ $stock_search, 'preserve_result_order' ] );
		add_filter( 'jet-ai-search/post-fragments', [ $details, 'append' ], 10, 3 );
		add_filter( 'jet-ai-search/auto-fetch-save-callback', [ $this, 'defer_product_auto_fetch' ], 10, 2 );
		add_action( 'woocommerce_new_product', [ $this, 'product_saved' ] );
		add_action( 'woocommerce_update_product', [ $this, 'product_saved' ] );
	}

	/**
	 * Add the WooCommerce stock policy to the shared settings form.
	 *
	 * @param array $sections Settings sections registered so far.
	 * @return array Sections including the WooCommerce select field.
	 */
	public function register_settings( $sections ) {
		$sections[ self::SECTION ] = [
			'title'  => __( 'WooCommerce', 'jet-ai-search' ),
			'fields' => [
				self::STOCK_POLICY => [
					'label'   => __( 'Out-of-stock handling', 'jet-ai-search' ),
					'default' => 'default',
					'choices' => [
						'default'     => __( 'Default', 'jet-ai-search' ),
						'hide'        => __( 'Hide', 'jet-ai-search' ),
						'show_at_end' => __( 'Show at end', 'jet-ai-search' ),
					],
				],
			],
		];
		return $sections;
	}

	/**
	 * Wrap the enabled product save handler so it reads the catalog after WooCommerce finishes saving.
	 *
	 * @param callable $callback Core indexing callback for this post type.
	 * @param string   $post_type Enabled post type.
	 * @return callable Callback to register on the post type's WordPress save hook.
	 */
	public function defer_product_auto_fetch( $callback, $post_type ) {
		if ( 'product' !== $post_type ) {
			return $callback;
		}

		$this->auto_fetch = $callback;
		return [ $this, 'queue_product' ];
	}

	/**
	 * Report persisted catalog changes to recovery jobs and the site's auto-fetch queue.
	 *
	 * @param int $post_id Saved product ID.
	 */
	public function product_saved( $post_id ) {
		// CRUD can save catalog fields without save_post, even with auto-fetch disabled.
		Plugin::instance()->vector_index->switch_job()->on_post_changed( $post_id );
		$this->queue_product( $post_id );
	}

	/**
	 * Queue the product once for this site and request.
	 *
	 * WooCommerce's CRUD save can update catalog metadata after save_post_product.
	 *
	 * @param int $post_id Saved product ID.
	 */
	public function queue_product( $post_id ) {
		$settings = get_option( Settings::OPTION, [] );
		if ( ! in_array( 'product', (array) ( $settings['auto_fetch'] ?? [] ), true ) ) {
			return;
		}

		if ( ! $this->pending ) {
			// WooCommerce syncs deferred parent product data at shutdown priority 10.
			add_action( 'shutdown', [ $this, 'flush_product_auto_fetch' ], 20 );
		}
		$this->pending[ get_current_blog_id() ][ $post_id ] = true;
	}

	/** Index queued products through core auto-fetch, after their catalog metadata is persisted. */
	public function flush_product_auto_fetch() {
		$pending       = $this->pending;
		$this->pending = [];
		$plugin        = Plugin::instance();
		$settings      = $plugin->settings;

		foreach ( $pending as $site_id => $product_ids ) {
			$switched = (int) $site_id !== get_current_blog_id();
			if ( $switched ) {
				switch_to_blog( $site_id );
			}
			// Shutdown can already be in a switched blog while the singleton holds the origin settings.
			$plugin->settings = new Settings();

			try {
				foreach ( array_keys( $product_ids ) as $product_id ) {
					$post = get_post( $product_id );
					if ( $post && 'product' === $post->post_type ) {
						call_user_func( $this->auto_fetch, $post->ID, $post );
					}
				}
			} finally {
				$plugin->settings = $settings;
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}
}
