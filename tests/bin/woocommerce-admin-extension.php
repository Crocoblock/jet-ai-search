<?php
/**
 * Plugin Name: Jet AI Search acceptance extension
 *
 * Use as a must-use plugin on the disposable WooCommerce browser fixture.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register a third-party section for the browser acceptance run.
 *
 * @param array $sections Current sections.
 * @return array Sections with a fixture field appended.
 */
function jet_ai_search_acceptance_extension( $sections ) {
	$sections['fixture_extension'] = [
		'title'  => 'Fixture integration',
		'fields' => [
			'choice' => [
				'label'   => 'Fixture choice',
				'default' => 'first',
				'choices' => [ 'first' => 'First', 'second' => 'Second' ],
			],
		],
	];
	return $sections;
}

add_filter( 'jet-ai-search/settings-sections', 'jet_ai_search_acceptance_extension' );
