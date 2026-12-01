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

	/**
	 * @var Switch_Job|null
	 */
	private $switch_job = null;

	public function __construct() {
		$this->register_default_adapters();
	}

	/**
	 * Backend switching job (STORE-001, "Switching adapters").
	 *
	 * @return Switch_Job
	 */
	public function switch_job() {

		if ( null === $this->switch_job ) {
			$this->switch_job = new Switch_Job( $this );
		}

		return $this->switch_job;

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
			// Writes through the active strategy are coordinated with a pending switch.
			$this->active_indexes[ $site ] = new Coordinated_Index( $adapter->create_index(), $id, $this->switch_job() );
		}

		return $this->active_indexes[ $site ];

	}

	/**
	 * Build a backend's own strategy without caching or switch coordination.
	 * Used by the switching job for the source and the newly published index.
	 *
	 * @param  string $id
	 * @return Index_Interface|\WP_Error
	 */
	public function create_raw( $id ) {

		$adapter = $this->get( $id );

		if ( ! $adapter ) {
			return new \WP_Error(
				'jet_ai_search_index_unavailable',
				sprintf( 'Configured vector index backend "%s" is not available.', $id )
			);
		}

		return $adapter->create_index();

	}

	/**
	 * Forget strategies resolved earlier in this request, after the active ID changed.
	 */
	public function flush() {
		$this->active_indexes = [];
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


	/**
	 * Adapter matrix snapshot for the settings page (ADMIN-001, "Extensibility").
	 *
	 * Lists registered adapters in registry order, including those whose probe fails.
	 * Display data only: no factories, probe code, credentials or raw database errors.
	 *
	 * @return array {
	 *     @type array       $adapters          Ordered rows: id, name, description, setup_instructions, supported, reason.
	 *     @type string      $active_id         Effective site default.
	 *     @type array|null  $pending           Pending switch: target id, user-facing status and kind (switch or reindex).
	 *     @type array|null  $last_switch_error Failed target id and safe message.
	 * }
	 */
	public function get_vector_index_snapshot() {

		$adapters = [];

		foreach ( $this->adapters as $id => $adapter ) {

			$probe = $adapter->safe_probe();

			$adapters[] = [
				'id'                 => $id,
				'name'               => (string) $adapter->get_name(),
				'description'        => (string) $adapter->get_description(),
				'setup_instructions' => array_values( array_map( 'strval', (array) $adapter->get_setup_instructions() ) ),
				'supported'          => (bool) $probe['supported'],
				'reason'             => $probe['supported'] ? '' : (string) $probe['reason'],
			];

		}

		return [
			'adapters'          => $adapters,
			'active_id'         => $this->get_active_id(),
			'pending'           => $this->get_pending_switch(),
			'last_switch_error' => $this->get_last_switch_error(),
		];

	}

	/**
	 * Pending switch for the current site, or null.
	 *
	 * @return array|null { @type string $id, @type string $status }
	 */
	public function get_pending_switch() {
		return $this->switch_job()->get_pending();
	}

	/**
	 * Last terminal switch failure for the current site, or null.
	 *
	 * @return array|null { @type string $id, @type string $message }
	 */
	public function get_last_switch_error() {
		return $this->switch_job()->get_last_error();
	}

	/**
	 * Admin request: return the authoritative adapter matrix snapshot.
	 *
	 * @param array      $request
	 * @param Dispatcher $dispatcher
	 */
	public function dispatch_snapshot( $request, $dispatcher ) {

		$this->check_admin_request( $dispatcher );

		wp_send_json_success( [ 'vector_index' => $this->get_vector_index_snapshot() ] );

	}

	/**
	 * Admin request: advance the pending switch by one bounded step and return the snapshot.
	 * The settings page calls it repeatedly while a switch is pending, including after a reload.
	 *
	 * @param array      $request
	 * @param Dispatcher $dispatcher
	 */
	public function dispatch_switch_step( $request, $dispatcher ) {

		$this->check_admin_request( $dispatcher );

		$this->switch_job()->run();
		$this->flush();

		wp_send_json_success( $this->admin_payload() );

	}

	/**
	 * Admin request: re-index all content at the current embedding dimension (API-002, "Re-index").
	 *
	 * Starts a recovery rebuild whose target is the active backend, with `kind: reindex` and the
	 * setting as its dimension. Runs no step: the page follows with dispatch_switch_step, so the
	 * response always reports the job as pending.
	 *
	 * Request: `scope`, a non-empty list of fetchable post types. Any other value is refused, and a
	 * refused request writes no job.
	 *
	 * @param array      $request
	 * @param Dispatcher $dispatcher
	 */
	public function dispatch_reindex( $request, $dispatcher ) {

		$this->check_admin_request( $dispatcher );

		$requested = ( is_array( $request ) && isset( $request['scope'] ) ) ? $request['scope'] : null;
		$fetchable = wp_list_pluck( \JET_AI_Search\Plugin::instance()->data->get_fetchable_post_types(), 'value' );
		$valid     = is_array( $requested ) && ! empty( $requested );

		// Every entry must itself be a fetchable post type: nothing is dropped or coerced silently.
		foreach ( $valid ? $requested : [] as $post_type ) {
			if ( ! is_string( $post_type ) || ! in_array( $post_type, $fetchable, true ) ) {
				$valid = false;
				break;
			}
		}

		if ( ! $valid ) {
			$this->send_enable_error( __( 'Select at least one post type that can be indexed.', 'jet-ai-search' ) );
		}

		$scope = array_values( array_unique( $requested ) );

		$job = $this->switch_job();

		if ( null !== $job->get_pending() ) {
			$this->send_enable_error( __( 'Another switch is already in progress.', 'jet-ai-search' ) );
		}

		$id      = $this->get_active_id();
		$adapter = $this->get( $id );

		if ( ! $adapter ) {
			$this->send_enable_error( __( 'This vector index backend is not registered.', 'jet-ai-search' ) );
		}

		$probe = $adapter->safe_probe();

		if ( ! $probe['supported'] ) {
			$this->send_enable_error( $probe['reason'] ? $probe['reason'] : __( 'This vector index backend is not supported on this site.', 'jet-ai-search' ) );
		}

		if ( ! $adapter instanceof Target_Lifecycle ) {
			$this->send_enable_error( __( 'This vector index backend cannot be re-indexed.', 'jet-ai-search' ) );
		}

		// The dimension is read when the job is recorded, under the lock settings saves use.
		$started = $job->start( $id, Switch_Job::MODE_RECOVERY, $scope, Switch_Job::KIND_REINDEX );

		if ( is_wp_error( $started ) ) {
			$this->send_enable_error( $started->get_error_message() );
		}

		wp_send_json_success( $this->admin_payload() );

	}

	/**
	 * Response body for switch and re-index requests: the adapter matrix and the embedding snapshot.
	 *
	 * @return array
	 */
	private function admin_payload() {
		return [
			'vector_index' => $this->get_vector_index_snapshot(),
			'embedding'    => \JET_AI_Search\Plugin::instance()->data->get_embedding_snapshot(),
		];
	}

	/**
	 * Admin request: enable a registered adapter as the site default (ADMIN-001, STORE-001).
	 *
	 * Validates the target against the live registry and a fresh probe, so a stale
	 * supported flag or unknown ID cannot authorize activation. The active ID changes
	 * only when the switching job has built and activated the target. Ordinary settings
	 * saves never reach this handler.
	 *
	 * Request: `id` (target backend ID) and, for a confirmed recovery rebuild, `recovery`
	 * (list of fetchable post types).
	 *
	 * @param array      $request
	 * @param Dispatcher $dispatcher
	 */
	public function dispatch_enable( $request, $dispatcher ) {

		$this->check_admin_request( $dispatcher );

		$request = is_array( $request ) ? $request : [];
		$id      = ( isset( $request['id'] ) && is_string( $request['id'] ) ) ? $request['id'] : '';
		$adapter = $this->get( $id );
		$job     = $this->switch_job();

		if ( ! $adapter ) {
			$this->send_enable_error( __( 'This vector index backend is not registered.', 'jet-ai-search' ) );
		}

		$pending = $job->get_pending();

		if ( null !== $pending ) {

			if ( $pending['id'] !== $id ) {
				$this->send_enable_error( __( 'Another switch is already in progress.', 'jet-ai-search' ) );
			}

			// Repeated request for the pending target: resume it and return its status.
			$this->send_switch_progress();

		}

		if ( $id === $this->get_active_id() ) {
			// Idempotent.
			wp_send_json_success( [ 'vector_index' => $this->get_vector_index_snapshot() ] );
		}

		$probe = $adapter->safe_probe();

		if ( ! $probe['supported'] ) {
			$this->send_enable_error( $probe['reason'] ? $probe['reason'] : __( 'This vector index backend is not supported on this site.', 'jet-ai-search' ) );
		}

		if ( ! $adapter instanceof Target_Lifecycle ) {
			$this->send_enable_error( __( 'This vector index backend cannot be switched to.', 'jet-ai-search' ) );
		}

		$mode  = Switch_Job::MODE_COPY;
		$scope = [];

		// Stored vectors of another dimension cannot be copied into a target built at the setting (API-002).
		$status   = \JET_AI_Search\Plugin::instance()->data->get_embedding_status();
		$mismatch = \JET_AI_Search\Data::STATUS_REINDEX_REQUIRED === $status['status'];
		$unread   = $mismatch ? null : $job->source_read_error();

		// A stored post of the wrong length is reported like the same problem found during the copy,
		// not as unreadable storage that needs a paid rebuild.
		$copy_error = $unread ? Switch_Job::copy_failure_message( $unread ) : null;

		if ( null !== $copy_error ) {
			$this->send_enable_error( $copy_error );
		}

		if ( $mismatch || $unread ) {

			$scope = $this->validate_recovery_scope( isset( $request['recovery'] ) ? $request['recovery'] : null );

			if ( empty( $scope ) ) {
				// The administrator has to confirm a rebuild from WordPress posts first.
				wp_send_json_error( [
					'message'           => $mismatch
						? __( 'The current index uses a different embedding dimension, so the new backend must be built from WordPress posts.', 'jet-ai-search' )
						: __( 'The current index cannot be read, so it cannot be copied. Select the post types to rebuild the new index from published WordPress posts.', 'jet-ai-search' ),
					'requires_recovery' => true,
					'target'            => $id,
					'vector_index'      => $this->get_vector_index_snapshot(),
				] );
			}

			$mode = Switch_Job::MODE_RECOVERY;

		}

		$started = $job->start( $id, $mode, $scope );

		if ( is_wp_error( $started ) ) {
			$this->send_enable_error( $started->get_error_message() );
		}

		$this->send_switch_progress();

	}

	/**
	 * Keep only fetchable post types from a recovery request.
	 *
	 * @param  mixed $requested
	 * @return string[]
	 */
	private function validate_recovery_scope( $requested ) {

		if ( ! is_array( $requested ) ) {
			return [];
		}

		$fetchable = wp_list_pluck( \JET_AI_Search\Plugin::instance()->data->get_fetchable_post_types(), 'value' );
		$scope     = [];

		foreach ( $requested as $post_type ) {
			if ( is_string( $post_type ) && in_array( $post_type, $fetchable, true ) && ! in_array( $post_type, $scope, true ) ) {
				$scope[] = $post_type;
			}
		}

		return $scope;

	}

	/**
	 * Run one bounded step of the pending switch and answer with the refreshed matrix.
	 * A switch that failed during this step answers with its diagnostic.
	 */
	private function send_switch_progress() {

		$this->switch_job()->run();
		$this->flush();

		$payload  = $this->admin_payload();
		$snapshot = $payload['vector_index'];

		if ( null === $snapshot['pending'] && $snapshot['last_switch_error'] ) {
			wp_send_json_error( [ 'message' => $snapshot['last_switch_error']['message'] ] + $payload );
		}

		wp_send_json_success( $payload );

	}

	/**
	 * Stop the request unless the nonce is valid and the user can manage options.
	 *
	 * @param Dispatcher $dispatcher
	 */
	private function check_admin_request( $dispatcher ) {

		if ( ! $dispatcher->verify_nonce() ) {
			wp_send_json_error( [ 'message' => __( 'Link is expired. Reload page and try again', 'jet-ai-search' ) ] );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Access denied', 'jet-ai-search' ) ] );
		}

	}

	/**
	 * Send an Enable failure with the refreshed matrix.
	 *
	 * @param string $message Safe, user-facing message.
	 */
	private function send_enable_error( $message ) {
		wp_send_json_error( [
			'message'      => $message,
			'vector_index' => $this->get_vector_index_snapshot(),
		] );
	}

}
