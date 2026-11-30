<?php
namespace JET_AI_Search\Vector_Index;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Backend descriptor registered in the registry (STORE-001).
 *
 * Holds the stable ID, localized metadata, a read-only environment probe
 * and a factory producing the vector index strategy.
 */
abstract class Adapter {

	/**
	 * Stable backend ID. Must be one of Registry::ALLOWED_IDS.
	 *
	 * @return string
	 */
	abstract public function get_id();

	/**
	 * Localized backend name.
	 *
	 * @return string
	 */
	abstract public function get_name();

	/**
	 * Localized short description.
	 *
	 * @return string
	 */
	abstract public function get_description();

	/**
	 * Localized setup steps.
	 *
	 * @return string[]
	 */
	abstract public function get_setup_instructions();

	/**
	 * Read-only check of this site's environment and permissions.
	 * Must never create, alter or truncate anything.
	 *
	 * @return array { @type bool $supported, @type string $reason }
	 */
	abstract public function probe();

	/**
	 * Build the vector index strategy.
	 *
	 * @return Index_Interface
	 */
	abstract public function create_index();

	/**
	 * Run the probe and turn any thrown error into a safe unsupported result,
	 * so a failing probe marks only its own adapter unsupported.
	 *
	 * @return array { @type bool $supported, @type string $reason }
	 */
	public function safe_probe() {

		try {
			$result = $this->probe();
		} catch ( \Throwable $e ) {
			return [
				'supported' => false,
				'reason'    => __( 'The environment check failed for this backend.', 'jet-ai-search' ),
			];
		}

		return [
			'supported' => ! empty( $result['supported'] ),
			'reason'    => ( empty( $result['supported'] ) && ! empty( $result['reason'] ) ) ? (string) $result['reason'] : '',
		];

	}

}
