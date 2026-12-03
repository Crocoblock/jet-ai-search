<?php
namespace JET_AI_Search;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Registers and renders the AI Search settings page and its localized form data.
 */
class Admin_Page {
	
	/**
	 * Register admin page
	 * 
	 * @return [type] [description]
	 */
	public function register() {
		add_action( 'admin_menu', [ $this, 'add_menu_page' ] );
	}

	/**
	 * Page & menu title
	 * 
	 * @return [type] [description]
	 */
	public function page_title() {
		return __( 'AI Search', 'jet-ai-search' );
	}

	/**
	 * Returns plugin slug
	 * 
	 * @return [type] [description]
	 */
	public function slug() {
		return Plugin::instance()->slug();
	}

	/**
	 * Menu page
	 */
	public function add_menu_page() {

		add_options_page( 
			$this->page_title(),
			$this->page_title(),
			'manage_options',
			$this->slug(),
			[ $this, 'render_page' ]
		);

	}

	/**
	 * Enqueue the settings screen assets and provide their core and extension form data.
	 */
	public function assets() {

		wp_enqueue_style( 'wp-components' );
		
		wp_enqueue_script(
			'jet-ai-search',
			JET_AI_SEARCH_URL . 'assets/js/admin.js',
			[ 'wp-api-fetch', 'wp-components', 'wp-element', 'lodash' ],
			JET_AI_SEARCH_VERSION . time(),
			true
		);

		$settings      = Plugin::instance()->settings;
		$core_settings = $settings->get();
		unset( $core_settings['extensions'] );

		wp_localize_script( 'jet-ai-search', 'JetAISearchData', [
			'settings'          => $core_settings,
			'settings_sections' => $settings->get_extension_sections(),
			'nonce'             => Plugin::instance()->dispatcher->create_nonce(),
			'stats'             => Plugin::instance()->data->get_stats(),
			'stats_error'       => Plugin::instance()->data->get_stats_error_message(),
			'post_types'        => Plugin::instance()->data->get_fetchable_post_types(),
			'vector_index'      => Plugin::instance()->vector_index->get_vector_index_snapshot(),
			'embedding'         => Plugin::instance()->data->get_embedding_snapshot(),
		] );

	}

	/**
	 * Render page
	 * 
	 * @return [type] [description]
	 */
	public function render_page() {
		$this->assets();
		echo '<div id="jet_ai_search_app"></div>';
	}

}
