<?php
namespace JET_AI_Search\Vector_Index;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Vector index backend registry and resolver (STORE-001).
 *
 * The registry is owned by the plugin. Only the v1 backend IDs can be registered.
 * Indexing, search, statistics and clear all resolve the active strategy through it.
 */
class Registry {

	/**
	 * Allowed v1 backend IDs.
	 */
	const ALLOWED_IDS = [
		'mysql_scan',
		'mysql_vector',
		'mariadb_vector',
		'sqlite_buckets',
	];

	/**
	 * Backend used by sites without a saved selection.
	 */
	const DEFAULT_ID = 'mysql_scan';

	/**
	 * Option storing the authoritative active backend ID.
	 * Kept apart from the general settings so the settings form can't switch backends.
	 */
	const ACTIVE_OPTION = 'jet_ai_search_vector_index';

	/**
	 * @var Adapter[]
	 */
	private $adapters = [];

	/**
	 * Strategies constructed for each site visited during the current request.
	 *
	 * @var array<int, Index_Interface|\WP_Error>
	 */
	private $active_indexes = [];

	public function __construct() {
		$this->register_default_adapters();
	}

	/**
	 * Register the built-in vector index adapters without probing or opening storage.
	 */
	private function register_default_adapters() {
		$this->register( new Adapters\Mysql_Scan\Adapter() );
		$this->register( new Adapters\Mysql_Vector\Adapter() );
		$this->register( new Adapters\Mariadb_Vector\Adapter() );
		$this->register( new Adapters\Sqlite_Buckets\Adapter() );
	}

	/**
	 * Register a backend descriptor.
	 *
	 * @param  Adapter $adapter
	 * @return true|\WP_Error
	 */
	public function register( Adapter $adapter ) {

		$id = $adapter->get_id();

		if ( ! in_array( $id, self::ALLOWED_IDS, true ) ) {
			return new \WP_Error(
				'jet_ai_search_unknown_adapter',
				sprintf( 'Vector index backend "%s" is not an allowed v1 backend.', $id )
			);
		}

		if ( isset( $this->adapters[ $id ] ) ) {
			return new \WP_Error(
				'jet_ai_search_duplicate_adapter',
				sprintf( 'Vector index backend "%s" is already registered.', $id )
			);
		}

		$this->adapters[ $id ] = $adapter;

		return true;

	}

	/**
	 * @param  string $id
	 * @return Adapter|null
	 */
	public function get( $id ) {
		return isset( $this->adapters[ $id ] ) ? $this->adapters[ $id ] : null;
	}

	/**
	 * @return Adapter[]
	 */
	public function get_all() {
		return $this->adapters;
	}

	/**
	 * Whether the ID belongs to an implemented (registered) backend.
	 *
	 * @param  string $id
	 * @return bool
	 */
	public function is_registered( $id ) {
		return isset( $this->adapters[ $id ] );
	}

	/**
	 * Site's active backend ID. Sites without a saved backend use mysql_scan.
	 *
	 * @return string
	 */
	public function get_active_id() {
		$id = get_option( self::ACTIVE_OPTION, '' );
		return ( is_string( $id ) && '' !== $id ) ? $id : self::DEFAULT_ID;
	}

	/**
	 * Resolve the active strategy once per site in the current request.
	 * A switched WordPress blog gets its own strategy and selection.
	 *
	 * @return Index_Interface|\WP_Error Identifiable error when the configured backend is unavailable.
	 */
	public function resolve() {

		$site = get_current_blog_id();
		if ( isset( $this->active_indexes[ $site ] ) ) {
			return $this->active_indexes[ $site ];
		}

		$id      = $this->get_active_id();
		$adapter = $this->get( $id );

		if ( ! $adapter ) {
			$this->active_indexes[ $site ] = new \WP_Error(
				'jet_ai_search_index_unavailable',
				sprintf( 'Configured vector index backend "%s" is not available.', $id )
			);
		} else {
			$this->active_indexes[ $site ] = $adapter->create_index();
		}

		return $this->active_indexes[ $site ];

	}

	/**
	 * Admin snapshot built from descriptor metadata, probe results and the site selection.
	 * Allowed IDs without an implementation are listed as not selectable.
	 *
	 * @return array
	 */
	public function get_admin_snapshot() {

		$active_id = $this->get_active_id();
		$adapters  = [];

		foreach ( self::ALLOWED_IDS as $id ) {

			$adapter = $this->get( $id );

			if ( ! $adapter ) {
				$adapters[] = [
					'id'          => $id,
					'implemented' => false,
					'supported'   => false,
					'reason'      => __( 'This backend is not implemented yet.', 'jet-ai-search' ),
					'selectable'  => false,
					'active'      => false,
				];
				continue;
			}

			$probe = $adapter->safe_probe();

			$adapters[] = [
				'id'          => $id,
				'name'        => $adapter->get_name(),
				'description' => $adapter->get_description(),
				'setup'       => $adapter->get_setup_instructions(),
				'implemented' => true,
				'supported'   => $probe['supported'],
				'reason'      => $probe['reason'],
				'selectable'  => $probe['supported'],
				'active'      => ( $id === $active_id ),
			];

		}

		return [
			'active'   => $active_id,
			'adapters' => $adapters,
		];

	}

}
