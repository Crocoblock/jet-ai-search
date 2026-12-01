<?php
namespace JET_AI_Search\Vector_Index;

use JET_AI_Search\Data;
use JET_AI_Search\Plugin;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Safe, user-facing terminal error raised inside a switch step.
 */
class Switch_Failure extends \Exception {}

/**
 * Raised when another worker took over the switch. The stale worker stops without writing.
 */
class Switch_Lost_Ownership extends \Exception {}

/**
 * Backend switching job (STORE-001, "Switching adapters").
 *
 * Builds the target backend's index through its Target_Lifecycle and publishes the active ID only
 * after the target is complete and ready:
 *
 * 1. prepare   – prepare an empty target.
 * 2. copy      – normal switch: copy the source index in post ID order, reusing embeddings.
 *    rebuild   – recovery switch: index current published, passwordless posts of the confirmed types.
 * 3. replay    – apply changes recorded in the Switch_Log while the job ran, in order.
 * 4. readiness – wait (without a time limit) until the target reports ready.
 * 5. activate  – drain the log, activate the target, publish the active ID, drain once more.
 *
 * A re-index (API-002, `kind: reindex`) is a recovery rebuild whose target is the active backend itself,
 * at the dimension the job was started with. Every job records `kind` and `dimension`; a state written
 * before they existed reads as a switch at 1536.
 *
 * The job state is one non-autoloaded, site-scoped option. Each request holds an expiring lease and
 * advances the job in bounded batches. Every checkpoint is a compare-and-swap on the stored value, so
 * a worker whose lease was taken over can neither advance the checkpoint nor activate the target.
 */
class Switch_Job {

	const STATE_OPTION = 'jet_ai_search_vector_switch';
	const ERROR_OPTION = 'jet_ai_search_vector_switch_error';
	const LOST_OPTION  = 'jet_ai_search_vector_switch_lost';

	const MODE_COPY     = 'copy';
	const MODE_RECOVERY = 'recovery';

	const KIND_SWITCH  = 'switch';
	const KIND_REINDEX = 'reindex';

	const PHASE_PREPARE   = 'prepare';
	const PHASE_COPY      = 'copy';
	const PHASE_REBUILD   = 'rebuild';
	const PHASE_REPLAY    = 'replay';
	const PHASE_READINESS = 'readiness';
	const PHASE_ACTIVATE  = 'activate';

	/**
	 * Seconds a worker owns the switch without checkpointing.
	 */
	const LEASE = 60;

	/**
	 * Seconds of work one request does before yielding back to the browser.
	 */
	const BUDGET = 8;

	const COPY_BATCH    = 20;
	const REBUILD_BATCH = 10;
	const REPLAY_BATCH  = 25;

	/**
	 * @var Registry
	 */
	private $registry;

	/**
	 * @var Switch_Log
	 */
	private $log;

	/**
	 * @var \JET_AI_Search\Data|null Indexing service, injectable for tests.
	 */
	private $data = null;

	/**
	 * Serialized state as this worker last wrote it. Null when the worker owns nothing.
	 *
	 * @var string|null
	 */
	private $owned_raw = null;

	public function __construct( Registry $registry, $log = null ) {
		$this->registry = $registry;
		$this->log      = $log ? $log : new Switch_Log();
	}

	/**
	 * Track post changes that a recovery rebuild must reconcile.
	 */
	public function register_hooks() {
		add_action( 'save_post', [ $this, 'on_post_changed' ], 99, 1 );
		add_action( 'deleted_post', [ $this, 'on_post_changed' ], 10, 1 );
	}

	/**
	 * @param \JET_AI_Search\Data $data
	 */
	public function set_data( $data ) {
		$this->data = $data;
	}

	/**
	 * @return \JET_AI_Search\Data
	 */
	private function data() {
		return $this->data ? $this->data : Plugin::instance()->data;
	}

	/**
	 * @return Switch_Log
	 */
	public function log() {
		return $this->log;
	}

	/* ---------------------------------------------------------------------
	 * Site-scoped state
	 * ------------------------------------------------------------------- */

	/**
	 * @return \wpdb
	 */
	private function wpdb() {
		global $wpdb;
		return $wpdb;
	}

	/**
	 * Read options straight from the database, bypassing the object cache,
	 * so concurrent requests see each other's changes.
	 *
	 * @param  string[] $names
	 * @return array name => raw stored value
	 */
	private function read_raw_options( array $names ) {

		$wpdb         = $this->wpdb();
		$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
		$rows         = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ($placeholders)",
			$names
		), ARRAY_A );

		$result = [];

		foreach ( (array) $rows as $row ) {
			$result[ $row['option_name'] ] = $row['option_value'];
		}

		return $result;

	}

	/**
	 * @return array [ raw|null, state|null ]
	 */
	private function read_state() {

		$raw   = $this->read_raw_options( [ self::STATE_OPTION ] );
		$raw   = isset( $raw[ self::STATE_OPTION ] ) ? $raw[ self::STATE_OPTION ] : null;
		$state = null === $raw ? null : maybe_unserialize( $raw );

		if ( ! is_array( $state ) || empty( $state['token'] ) || empty( $state['target_id'] ) ) {
			return [ $raw, null ];
		}

		return [ $raw, $state ];

	}

	/**
	 * Current pending switch state, read fresh.
	 *
	 * @return array|null
	 */
	public function get_state() {
		list( , $state ) = $this->read_state();
		return $state;
	}

	/**
	 * Insert the state only if no switch exists. The unique option name makes this atomic.
	 *
	 * @param  array $state
	 * @return bool
	 */
	private function insert_state( array $state ) {

		$wpdb = $this->wpdb();
		$raw  = maybe_serialize( $state );

		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			self::STATE_OPTION,
			$raw
		) );

		$this->forget_cached_state();

		return 1 === (int) $inserted;

	}

	/**
	 * Compare-and-swap the stored state. A null $new deletes it.
	 *
	 * Every write stores a new revision. MySQL reports an UPDATE that leaves the row unchanged as
	 * zero affected rows, so without it a checkpoint repeating the previous value within the same
	 * second (same lease expiry) would look like a lost compare-and-swap.
	 *
	 * @param  string     $expected_raw
	 * @param  array|null $new Updated with the stored revision.
	 * @return bool Whether this call replaced exactly the expected value.
	 */
	private function swap_state( $expected_raw, &$new ) {

		$wpdb = $this->wpdb();

		if ( null === $new ) {
			$changed = $wpdb->query( $wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				self::STATE_OPTION,
				$expected_raw
			) );
			$new_raw = null;
		} else {
			$new['rev'] = wp_generate_password( 12, false );
			$new_raw    = maybe_serialize( $new );
			$changed = $wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$new_raw,
				self::STATE_OPTION,
				$expected_raw
			) );
		}

		$this->forget_cached_state();

		if ( 1 !== (int) $changed ) {
			return false;
		}

		$this->owned_raw = $new_raw;

		return true;

	}

	private function forget_cached_state() {
		wp_cache_delete( self::STATE_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Renew the lease and persist the checkpoint. Stops a worker that lost ownership.
	 *
	 * @param  array $state
	 * @throws Switch_Lost_Ownership
	 */
	private function checkpoint( array &$state ) {

		$state['owner_expires'] = time() + self::LEASE;

		if ( null === $this->owned_raw || ! $this->swap_state( $this->owned_raw, $state ) ) {
			$this->owned_raw = null;
			throw new Switch_Lost_Ownership();
		}

	}

	/**
	 * Verify, before writing to the target, that this worker still owns the switch.
	 *
	 * @throws Switch_Lost_Ownership
	 */
	private function assert_owner() {

		list( $raw ) = $this->read_state();

		if ( null === $this->owned_raw || $raw !== $this->owned_raw ) {
			$this->owned_raw = null;
			throw new Switch_Lost_Ownership();
		}

	}

	/* ---------------------------------------------------------------------
	 * Admin snapshot data
	 * ------------------------------------------------------------------- */

	/**
	 * @return array|null { @type string $id, @type string $status, @type string $kind switch or reindex }
	 */
	public function get_pending() {

		$state = $this->get_state();

		if ( ! $state ) {
			return null;
		}

		return [
			'id'     => (string) $state['target_id'],
			'status' => $this->status_text( $state ),
			'kind'   => self::kind_of( $state ),
		];

	}

	/**
	 * Kind of a job state; states written before API-002 are switches.
	 *
	 * @param  array $state
	 * @return string self::KIND_SWITCH or self::KIND_REINDEX.
	 */
	public static function kind_of( array $state ) {
		return ( isset( $state['kind'] ) && self::KIND_REINDEX === $state['kind'] ) ? self::KIND_REINDEX : self::KIND_SWITCH;
	}

	/**
	 * Dimension the job builds its target for; states written before API-002 used 1536.
	 *
	 * @param  array $state
	 * @return int
	 */
	public static function dimension_of( array $state ) {
		$dimension = isset( $state['dimension'] ) ? Data::parse_dimension( $state['dimension'] ) : null;
		return null === $dimension ? Data::LEGACY_EMBEDDING_DIMENSION : $dimension;
	}

	/**
	 * @return array|null { @type string $id, @type string $message }
	 */
	public function get_last_error() {

		$error = get_option( self::ERROR_OPTION, null );

		if ( ! is_array( $error ) || empty( $error['id'] ) ) {
			return null;
		}

		return [
			'id'      => (string) $error['id'],
			'message' => isset( $error['message'] ) ? (string) $error['message'] : '',
		];

	}

	/**
	 * User-facing rebuild status.
	 *
	 * @param  array $state
	 * @return string
	 */
	public function status_text( array $state ) {

		$copied = isset( $state['copied'] ) ? absint( $state['copied'] ) : 0;

		switch ( isset( $state['phase'] ) ? $state['phase'] : '' ) {

			case self::PHASE_COPY:
				/* translators: %d: number of posts */
				return sprintf( _n( 'Copying the current index: %d post copied.', 'Copying the current index: %d posts copied.', $copied, 'jet-ai-search' ), $copied );

			case self::PHASE_REBUILD:
				if ( self::KIND_REINDEX === self::kind_of( $state ) ) {
					return sprintf(
						/* translators: 1: embedding dimension, 2: posts done, 3: posts in scope */
						__( 'Re-indexing at %1$d dimensions: %2$d of %3$d posts', 'jet-ai-search' ),
						self::dimension_of( $state ),
						$copied,
						isset( $state['total'] ) ? absint( $state['total'] ) : 0
					);
				}
				return sprintf(
					/* translators: 1: posts done, 2: posts in scope */
					__( 'Rebuilding from WordPress posts: %1$d of %2$d posts.', 'jet-ai-search' ),
					$copied,
					isset( $state['total'] ) ? absint( $state['total'] ) : 0
				);

			case self::PHASE_REPLAY:
				return __( 'Applying index changes made during the switch.', 'jet-ai-search' );

			case self::PHASE_READINESS:
				$progress = ! empty( $state['progress'] ) ? ' ' . $state['progress'] : '';
				return __( 'Waiting for the new index to be ready.', 'jet-ai-search' ) . $progress;

			case self::PHASE_ACTIVATE:
				return __( 'Activating the new index.', 'jet-ai-search' );

			default:
				return __( 'Preparing the new index.', 'jet-ai-search' );

		}

	}

	/* ---------------------------------------------------------------------
	 * Starting a switch
	 * ------------------------------------------------------------------- */

	/**
	 * Whether the active index can be enumerated for a normal copy.
	 * A statistics error alone does not count: only an actual read is checked.
	 *
	 * @return bool
	 */
	public function can_enumerate_source() {
		return null === $this->source_read_error();
	}

	/**
	 * Error from reading the first post of the active index, or null when it can be enumerated.
	 *
	 * @return \WP_Error|null
	 */
	public function source_read_error() {

		$source = $this->registry->create_raw( $this->registry->get_active_id() );

		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$batch = $source->read_post_batch( 0, 1 );

		return is_wp_error( $batch ) ? $batch : null;

	}

	/**
	 * Copy error for a post whose stored fragments cannot be copied (STORE-001, API-002).
	 *
	 * @param  \WP_Error $error Read error naming the post in its `post_id` data, or null.
	 * @return string|null Safe message, or null when the error names no post.
	 */
	public static function copy_failure_message( \WP_Error $error ) {

		$data = $error->get_error_data();

		if ( ! is_array( $data ) || empty( $data['post_id'] ) ) {
			return null;
		}

		return sprintf(
			/* translators: 1: post ID, 2: reason */
			__( 'Post #%1$d could not be copied: %2$s', 'jet-ai-search' ),
			absint( $data['post_id'] ),
			$error->get_error_message()
		);

	}

	/**
	 * Create the pending switch. The caller has validated the target and the request.
	 *
	 * @param  string   $target_id
	 * @param  string   $mode      self::MODE_COPY or self::MODE_RECOVERY.
	 * @param  string[] $scope     Post types for a recovery rebuild.
	 * @param  string   $kind      self::KIND_SWITCH, or self::KIND_REINDEX to rebuild the active backend.
	 * @param  int|null $dimension D the target is built for; null uses the current setting.
	 * @return true|\WP_Error
	 */
	public function start( $target_id, $mode, array $scope = [], $kind = self::KIND_SWITCH, $dimension = null ) {

		if ( ! $this->log->install() ) {
			return new \WP_Error( 'jet_ai_search_switch_start', __( 'Could not create the table that records index changes during the switch.', 'jet-ai-search' ) );
		}

		$state = [
			'token'         => wp_generate_password( 32, false ),
			'site'          => get_current_blog_id(),
			'source'        => $this->registry->get_active_id(),
			'target_id'     => (string) $target_id,
			'target'        => null,
			'mode'          => self::MODE_RECOVERY === $mode ? self::MODE_RECOVERY : self::MODE_COPY,
			'scope'         => array_values( $scope ),
			'phase'         => self::PHASE_PREPARE,
			'cursor'        => 0,
			'log_cursor'    => 0,
			'copied'        => 0,
			'total'         => 0,
			'progress'      => '',
			'owner'         => '',
			'owner_expires' => 0,
			'started'       => time(),
			'kind'          => self::KIND_REINDEX === $kind ? self::KIND_REINDEX : self::KIND_SWITCH,
			'dimension'     => null === $dimension ? null : (int) $dimension,
		];

		// A settings save may not change the dimension between reading it here and recording the job.
		$inserted = self::with_dimension_lock( function () use ( &$state ) {
			if ( null === $state['dimension'] ) {
				$state['dimension'] = Data::get_embedding_dimension( true );
			}
			return $this->insert_state( $state );
		} );

		if ( is_wp_error( $inserted ) ) {
			return $inserted;
		}

		if ( ! $inserted ) {
			return new \WP_Error( 'jet_ai_search_switch_pending', __( 'Another switch is already in progress.', 'jet-ai-search' ) );
		}

		// A new switch clears the previous diagnostic (ADMIN-001).
		delete_option( self::ERROR_OPTION );
		delete_option( self::LOST_OPTION );

		return true;

	}

	/**
	 * Run $work while holding the site's embedding-dimension lock (API-002).
	 *
	 * Settings::update_settings() checks for a pending job and saves the dimension under it, and
	 * start() reads the dimension and records the job under it, so neither can interleave with the
	 * other. It is a MySQL named lock per options table: not transactional, released by MySQL if the
	 * request ends.
	 *
	 * @param  callable $work
	 * @return mixed The work's result, or a WP_Error when the lock is not obtained in time.
	 */
	public static function with_dimension_lock( callable $work ) {

		global $wpdb;

		$lock = 'jet_ai_search_dimension_' . md5( $wpdb->options );

		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 10 ) ) ) {
			return new \WP_Error( 'jet_ai_search_dimension_busy', __( 'Another change to the embedding dimension is in progress. Try again shortly.', 'jet-ai-search' ) );
		}

		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $lock ) );
		}

	}

	/* ---------------------------------------------------------------------
	 * Write coordination
	 * ------------------------------------------------------------------- */

	/**
	 * Called by Coordinated_Index after every write attempt on an active strategy.
	 *
	 * Runs after the backend committed (or refused) the write, so a request that started before the
	 * switch still records its change once the switch exists. The job re-reads the post when replaying,
	 * so recording a failed write is harmless.
	 *
	 * @param string         $adapter_id Backend the write went to.
	 * @param string         $op         Switch_Log operation.
	 * @param int            $post_id
	 * @param array          $fragments  Replacement fragments (replace only).
	 * @param true|\WP_Error $result     Outcome on that backend.
	 */
	public function after_write( $adapter_id, $op, $post_id, array $fragments, $result ) {

		$raw    = $this->read_raw_options( [ self::STATE_OPTION, Registry::ACTIVE_OPTION ] );
		$state  = isset( $raw[ self::STATE_OPTION ] ) ? maybe_unserialize( $raw[ self::STATE_OPTION ] ) : null;
		$active = isset( $raw[ Registry::ACTIVE_OPTION ] ) ? maybe_unserialize( $raw[ Registry::ACTIVE_OPTION ] ) : '';
		$active = ( is_string( $active ) && '' !== $active ) ? $active : Registry::DEFAULT_ID;

		if ( is_array( $state ) && ! empty( $state['token'] ) ) {
			if ( ! $this->log->append( $state['token'], $op, $post_id ) ) {
				// The job refuses to activate a target that may be missing this change.
				update_option( self::LOST_OPTION, $state['token'], false );
			}
		}

		// Another backend was published while this request was writing: repeat the write there.
		if ( $active !== $adapter_id && $this->registry->is_registered( $active ) ) {

			$index = $this->registry->create_raw( $active );

			if ( is_wp_error( $index ) ) {
				return;
			}

			switch ( $op ) {
				case Switch_Log::OP_REPLACE:
					$index->replace_post_fragments( $post_id, $fragments );
					break;
				case Switch_Log::OP_DELETE:
					$index->delete_post( $post_id );
					break;
				case Switch_Log::OP_CLEAR:
					$index->clear();
					break;
			}

		}

	}

	/**
	 * Record post changes during a recovery rebuild, including types without auto-fetch.
	 *
	 * @param int $post_id
	 */
	public function on_post_changed( $post_id ) {

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$state = $this->get_state();

		if ( $state && self::MODE_RECOVERY === $state['mode'] ) {
			if ( ! $this->log->append( $state['token'], Switch_Log::OP_POST, $post_id ) ) {
				update_option( self::LOST_OPTION, $state['token'], false );
			}
		}

	}

	/* ---------------------------------------------------------------------
	 * Running the job
	 * ------------------------------------------------------------------- */

	/**
	 * Advance the pending switch for at most self::BUDGET seconds.
	 * Does nothing when no switch is pending or another live worker owns it.
	 */
	public function run() {

		list( $raw, $state ) = $this->read_state();

		if ( ! $state ) {
			return;
		}

		if ( ! empty( $state['owner'] ) && (int) $state['owner_expires'] > time() ) {
			return;
		}

		$state['owner']         = wp_generate_password( 20, false );
		$state['owner_expires'] = time() + self::LEASE;

		if ( ! $this->swap_state( $raw, $state ) ) {
			return;
		}

		$deadline = microtime( true ) + self::BUDGET;

		try {

			do {
				$continue = $this->advance( $state );
			} while ( $continue && microtime( true ) < $deadline );

			if ( null !== $this->owned_raw ) {
				// Release the lease so the next request continues at once.
				$state['owner']         = '';
				$state['owner_expires'] = 0;
				$this->swap_state( $this->owned_raw, $state );
			}

		} catch ( Switch_Lost_Ownership $e ) {
			// Another worker owns the switch now.
		} catch ( Switch_Failure $e ) {
			$this->fail( $state, $e->getMessage() );
		} catch ( \Throwable $e ) {
			$this->fail( $state, __( 'The switch stopped because of an unexpected error.', 'jet-ai-search' ) );
		}

		$this->owned_raw = null;

	}

	/**
	 * Run one bounded unit of work.
	 *
	 * @param  array $state
	 * @return bool Whether the job may continue in this request.
	 */
	private function advance( array &$state ) {

		switch ( $state['phase'] ) {
			case self::PHASE_PREPARE:
				return $this->step_prepare( $state );
			case self::PHASE_COPY:
				return $this->step_copy( $state );
			case self::PHASE_REBUILD:
				return $this->step_rebuild( $state );
			case self::PHASE_REPLAY:
				return $this->step_replay( $state );
			case self::PHASE_READINESS:
				return $this->step_readiness( $state );
			case self::PHASE_ACTIVATE:
				return $this->step_activate( $state );
		}

		throw new Switch_Failure( __( 'The switch is in an unknown state.', 'jet-ai-search' ) );

	}

	/**
	 * @param  array $state
	 * @return Adapter|Target_Lifecycle
	 * @throws Switch_Failure
	 */
	private function target_adapter( array $state ) {

		$adapter = $this->registry->get( $state['target_id'] );

		if ( ! $adapter || ! $adapter instanceof Target_Lifecycle ) {
			throw new Switch_Failure( __( 'This vector index backend cannot be switched to.', 'jet-ai-search' ) );
		}

		return $adapter;

	}

	/**
	 * @param  array $state
	 * @return Index_Interface
	 * @throws Switch_Failure
	 */
	private function target_index( array $state ) {

		$index = $this->target_adapter( $state )->get_target_index( $state['target'] );

		if ( is_wp_error( $index ) ) {
			throw new Switch_Failure( $index->get_error_message() );
		}

		return $index;

	}

	/**
	 * Source strategy without coordination (the job's reads must not be journaled).
	 *
	 * @param  array $state
	 * @return Index_Interface
	 * @throws Switch_Failure
	 */
	private function source_index( array $state ) {

		$index = $this->registry->create_raw( $state['source'] );

		if ( is_wp_error( $index ) ) {
			throw new Switch_Failure( __( 'The current index is not available. Enable again to rebuild from WordPress posts.', 'jet-ai-search' ) );
		}

		return $index;

	}

	private function step_prepare( array &$state ) {

		// A re-index rebuilds the active backend: a single-table backend may then empty its live index.
		$target = $this->target_adapter( $state )->prepare_target( self::dimension_of( $state ), self::KIND_REINDEX === self::kind_of( $state ) );

		if ( is_wp_error( $target ) ) {
			throw new Switch_Failure( $target->get_error_message() );
		}

		$state['target'] = $target;

		if ( self::MODE_RECOVERY === $state['mode'] ) {
			$state['phase'] = self::PHASE_REBUILD;
			$state['total'] = $this->count_scope_posts( $state['scope'] );
		} else {
			$state['phase'] = self::PHASE_COPY;
		}

		$this->checkpoint( $state );

		return true;

	}

	private function step_copy( array &$state ) {

		$source = $this->source_index( $state );
		$target = $this->target_index( $state );
		$batch  = $source->read_post_batch( (int) $state['cursor'], self::COPY_BATCH );

		if ( is_wp_error( $batch ) ) {
			$this->throw_read_failure( $batch );
		}

		$posts = isset( $batch['posts'] ) ? (array) $batch['posts'] : [];

		$this->assert_owner();

		foreach ( $posts as $post_id => $fragments ) {
			$this->write_to_target( $target, $post_id, (array) $fragments );
		}

		$state['copied'] += count( $posts );

		if ( ! empty( $batch['done'] ) || empty( $posts ) ) {
			$state['phase'] = self::PHASE_REPLAY;
		} else {
			$state['cursor'] = (int) $batch['next_cursor'];
		}

		$this->checkpoint( $state );

		return true;

	}

	private function step_rebuild( array &$state ) {

		$ids = $this->scope_post_ids( $state['scope'], (int) $state['cursor'], self::REBUILD_BATCH );

		if ( empty( $ids ) ) {
			$state['phase'] = self::PHASE_REPLAY;
			$this->checkpoint( $state );
			return true;
		}

		$target = $this->target_index( $state );
		$posts  = array_values( array_filter( array_map( 'get_post', $ids ) ) );

		$this->assert_owner();

		try {
			$this->data()->index_posts( $posts, $target, self::dimension_of( $state ) );
		} catch ( \Exception $e ) {
			throw new Switch_Failure( $e->getMessage() );
		}

		$state['cursor']  = max( $ids );
		$state['copied'] += count( $ids );

		$this->checkpoint( $state );

		return true;

	}

	private function step_replay( array &$state ) {

		$entries = $this->log->read( $state['token'], (int) $state['log_cursor'], self::REPLAY_BATCH );

		if ( is_wp_error( $entries ) ) {
			throw new Switch_Failure( $entries->get_error_message() );
		}

		if ( empty( $entries ) ) {
			$state['phase'] = self::PHASE_READINESS;
			$this->checkpoint( $state );
			return true;
		}

		$target = $this->target_index( $state );

		$this->assert_owner();

		foreach ( $entries as $entry ) {

			$restart = $this->apply_entry( $state, $target, $entry );

			$state['log_cursor'] = $entry['id'];

			if ( $restart ) {
				// Clear invalidates the copy made so far: copy the source again from the start.
				$state['phase']  = self::PHASE_COPY;
				$state['cursor'] = 0;
				$state['copied'] = 0;
				break;
			}

		}

		$this->checkpoint( $state );

		return true;

	}

	private function step_readiness( array &$state ) {

		// Readiness is judged against the job's dimension, not a setting saved later (API-002).
		$status = $this->target_adapter( $state )->get_target_status( $state['target'], self::dimension_of( $state ) );
		$code   = is_array( $status ) && isset( $status['status'] ) ? $status['status'] : 'failed';

		if ( 'ready' === $code ) {
			$state['phase']    = self::PHASE_ACTIVATE;
			$state['progress'] = '';
			$this->checkpoint( $state );
			return true;
		}

		if ( 'pending' === $code ) {
			// No time limit: stay pending and recheck on the next resumed request.
			$state['progress'] = isset( $status['progress'] ) ? (string) $status['progress'] : '';
			$this->checkpoint( $state );
			return false;
		}

		throw new Switch_Failure( ! empty( $status['reason'] ) ? (string) $status['reason'] : __( 'The new index is not usable.', 'jet-ai-search' ) );

	}

	private function step_activate( array &$state ) {

		if ( get_option( self::LOST_OPTION ) === $state['token'] ) {
			throw new Switch_Failure( __( 'An index change made during the switch could not be recorded. Enable again to retry.', 'jet-ai-search' ) );
		}

		$adapter = $this->target_adapter( $state );

		// A re-index targets the active ID, so "already published" is tracked in the state instead.
		$published = ! empty( $state['activated'] )
			|| ( self::KIND_SWITCH === self::kind_of( $state ) && $this->registry->get_active_id() === $state['target_id'] );

		if ( ! $published ) {

			$pending = $this->log->read( $state['token'], (int) $state['log_cursor'], 1 );

			if ( is_wp_error( $pending ) ) {
				throw new Switch_Failure( $pending->get_error_message() );
			}

			if ( ! empty( $pending ) ) {
				// Changes arrived after the last replay: apply them before activating.
				$state['phase'] = self::PHASE_REPLAY;
				$this->checkpoint( $state );
				return true;
			}

			// Fresh lease for the short activation section.
			$this->checkpoint( $state );

			$activated = $adapter->activate_target( $state['target'] );

			if ( is_wp_error( $activated ) ) {
				throw new Switch_Failure( $activated->get_error_message() );
			}

			$this->assert_owner();

			update_option( Registry::ACTIVE_OPTION, $state['target_id'] );
			$this->registry->flush();

			$state['activated'] = true;
			$this->checkpoint( $state );

		}

		// Writes that resolved the old backend before publication were journaled: apply them to the new active index.
		$this->drain_after_activation( $state, $adapter );

		$token = $state['token'];

		if ( null !== $this->owned_raw ) {
			$none = null;
			$this->swap_state( $this->owned_raw, $none );
		}

		$this->owned_raw = null;
		$this->log->purge( $token );
		delete_option( self::LOST_OPTION );
		delete_option( self::ERROR_OPTION );

		do_action( 'jet-ai-search/vector-index-switched', $state['target_id'], $state['source'] );

		return false;

	}

	/**
	 * Apply journal entries that arrived between the last replay and publication.
	 * The target is already active, so a failure here is reported but does not undo the switch.
	 *
	 * @param array $state
	 * @param Adapter|Target_Lifecycle $adapter
	 */
	private function drain_after_activation( array $state, $adapter ) {

		$index = $this->registry->create_raw( $state['target_id'] );

		if ( is_wp_error( $index ) ) {
			do_action( 'jet-ai-search/switch-warning', $state['target_id'], $index->get_error_message() );
			return;
		}

		do {

			$entries = $this->log->read( $state['token'], (int) $state['log_cursor'], self::REPLAY_BATCH );

			if ( is_wp_error( $entries ) ) {
				do_action( 'jet-ai-search/switch-warning', $state['target_id'], $entries->get_error_message() );
				return;
			}

			foreach ( $entries as $entry ) {
				try {
					if ( Switch_Log::OP_CLEAR === $entry['op'] ) {
						$index->clear();
					} else {
						$this->apply_entry( $state, $index, $entry );
					}
				} catch ( Switch_Failure $e ) {
					do_action( 'jet-ai-search/switch-warning', $state['target_id'], $e->getMessage() );
				}
				$state['log_cursor'] = $entry['id'];
			}

		} while ( ! empty( $entries ) );

	}

	/**
	 * Apply one journal entry to the target.
	 *
	 * @param  array           $state
	 * @param  Index_Interface $target
	 * @param  array           $entry
	 * @return bool Whether the copy must restart from the beginning.
	 * @throws Switch_Failure
	 */
	private function apply_entry( array $state, Index_Interface $target, array $entry ) {

		if ( Switch_Log::OP_CLEAR === $entry['op'] ) {

			$cleared = $target->clear();

			if ( is_wp_error( $cleared ) ) {
				throw new Switch_Failure( $cleared->get_error_message() );
			}

			// A recovery rebuild is already complete when replay runs: the clear simply empties it.
			return self::MODE_COPY === $state['mode'];

		}

		$post_id = absint( $entry['post_id'] );

		if ( ! $post_id ) {
			return false;
		}

		if ( self::MODE_RECOVERY === $state['mode'] ) {
			$this->sync_post_from_wordpress( $state, $target, $post_id );
		} else {
			$this->sync_post_from_source( $state, $target, $post_id );
		}

		return false;

	}

	/**
	 * Make the target hold exactly the source's current fragments of one post.
	 */
	private function sync_post_from_source( array $state, Index_Interface $target, $post_id ) {

		$batch = $this->source_index( $state )->read_post_batch( $post_id - 1, 1 );

		if ( is_wp_error( $batch ) ) {
			$this->throw_read_failure( $batch );
		}

		if ( ! empty( $batch['posts'][ $post_id ] ) ) {
			$this->write_to_target( $target, $post_id, (array) $batch['posts'][ $post_id ] );
			return;
		}

		$deleted = $target->delete_post( $post_id );

		if ( is_wp_error( $deleted ) ) {
			throw new Switch_Failure( $deleted->get_error_message() );
		}

	}

	/**
	 * Reconcile one post with the confirmed recovery scope: index it if eligible, otherwise remove it.
	 */
	private function sync_post_from_wordpress( array $state, Index_Interface $target, $post_id ) {

		$post = get_post( $post_id );

		if ( $this->is_in_scope( $post, $state['scope'] ) ) {
			try {
				$this->data()->index_posts( [ $post ], $target, self::dimension_of( $state ) );
			} catch ( \Exception $e ) {
				throw new Switch_Failure( $e->getMessage() );
			}
			return;
		}

		$deleted = $target->delete_post( $post_id );

		if ( is_wp_error( $deleted ) ) {
			throw new Switch_Failure( $deleted->get_error_message() );
		}

	}

	/**
	 * Stop the job because the source could not be read. A read error that names a post (for example
	 * a stored vector of the wrong length, API-002) is reported as the copy error for that post.
	 *
	 * @param  \WP_Error $error
	 * @throws Switch_Failure Always.
	 */
	private function throw_read_failure( \WP_Error $error ) {

		$message = self::copy_failure_message( $error );

		if ( null !== $message ) {
			throw new Switch_Failure( $message );
		}

		throw new Switch_Failure( __( 'The current index could not be read. Enable again to rebuild from WordPress posts.', 'jet-ai-search' ) );

	}

	private function write_to_target( Index_Interface $target, $post_id, array $fragments ) {

		$result = $target->replace_post_fragments( $post_id, $fragments );

		if ( is_wp_error( $result ) ) {
			throw new Switch_Failure( sprintf(
				/* translators: 1: post ID, 2: reason */
				__( 'Post #%1$d could not be copied: %2$s', 'jet-ai-search' ),
				$post_id,
				$result->get_error_message()
			) );
		}

	}

	/**
	 * End the switch with a terminal error: release it, keep a safe diagnostic and allow another Enable.
	 *
	 * @param array  $state
	 * @param string $message Safe, user-facing message.
	 */
	private function fail( array $state, $message ) {

		$none = null;

		if ( null === $this->owned_raw || ! $this->swap_state( $this->owned_raw, $none ) ) {
			// Another worker owns the switch now and decides its outcome.
			$this->owned_raw = null;
			return;
		}

		$this->owned_raw = null;
		$this->log->purge( $state['token'] );
		delete_option( self::LOST_OPTION );

		update_option( self::ERROR_OPTION, [
			'id'      => (string) $state['target_id'],
			'message' => (string) $message,
		], false );

		do_action( 'jet-ai-search/switch-failed', $state['target_id'], $message );

	}

	/* ---------------------------------------------------------------------
	 * Recovery scope
	 * ------------------------------------------------------------------- */

	/**
	 * @param  \WP_Post|null $post
	 * @param  string[]      $scope
	 * @return bool
	 */
	private function is_in_scope( $post, array $scope ) {
		return $post instanceof \WP_Post
			&& 'publish' === $post->post_status
			&& '' === $post->post_password
			&& in_array( $post->post_type, $scope, true );
	}

	/**
	 * Eligible post IDs of the scope after a stable ID cursor.
	 *
	 * @param  string[] $scope
	 * @param  int      $after_id
	 * @param  int      $limit
	 * @return int[]
	 */
	private function scope_post_ids( array $scope, $after_id, $limit ) {

		if ( empty( $scope ) ) {
			return [];
		}

		$wpdb         = $this->wpdb();
		$placeholders = implode( ', ', array_fill( 0, count( $scope ), '%s' ) );
		$args         = array_merge( $scope, [ absint( $after_id ), absint( $limit ) ] );

		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($placeholders) AND post_status = 'publish' AND post_password = '' AND ID > %d ORDER BY ID ASC LIMIT %d",
			$args
		) );

		if ( $wpdb->last_error ) {
			throw new Switch_Failure( __( 'Could not read WordPress posts for the rebuild.', 'jet-ai-search' ) );
		}

		return array_map( 'absint', (array) $ids );

	}

	/**
	 * @param  string[] $scope
	 * @return int
	 */
	private function count_scope_posts( array $scope ) {

		if ( empty( $scope ) ) {
			return 0;
		}

		$wpdb         = $this->wpdb();
		$placeholders = implode( ', ', array_fill( 0, count( $scope ), '%s' ) );

		return absint( $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ($placeholders) AND post_status = 'publish' AND post_password = ''",
			$scope
		) ) );

	}

}
