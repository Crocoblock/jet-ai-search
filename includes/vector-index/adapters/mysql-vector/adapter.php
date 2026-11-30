<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mysql_Vector;

use JET_AI_Search\Data;
use JET_AI_Search\Plugin;
use JET_AI_Search\Vector_Index\Adapter as Base_Adapter;
use JET_AI_Search\Vector_Index\Target_Lifecycle;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * MySQL-compatible native vector index backend descriptor for TiDB with TiFlash (STORE-003).
 *
 * Owns the read-only environment probe and the target lifecycle (prepare, readiness,
 * activation) the switching job uses. Storage operations live in Index.
 */
class Adapter extends Base_Adapter implements Target_Lifecycle {

	/**
	 * Oldest supported TiDB version.
	 */
	const MIN_TIDB_VERSION = '8.4.0';

	/**
	 * Candidate count used for the readiness EXPLAIN (SEARCH-003 starting K).
	 */
	const PLAN_CHECK_LIMIT = 32;

	/**
	 * @var \wpdb|null Connection override (tests, another site). Defaults to the global $wpdb.
	 */
	private $wpdb;

	/**
	 * @param \wpdb|null $wpdb Connection to use instead of the global $wpdb.
	 */
	public function __construct( $wpdb = null ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * @return string Registry ID.
	 */
	public function get_id() {
		return 'mysql_vector';
	}

	/**
	 * @return string Name shown in the adapter matrix.
	 */
	public function get_name() {
		return __( 'MySQL-compatible vector index (TiDB)', 'jet-ai-search' );
	}

	/**
	 * @return string Short description shown in the adapter matrix.
	 */
	public function get_description() {
		return __( "Native HNSW vector retrieval in the site's own self-hosted TiDB database.", 'jet-ai-search' );
	}

	/**
	 * Ordered setup steps. The privilege step lists exactly what the probe checks.
	 *
	 * @return string[]
	 */
	public function get_setup_instructions() {
		return [
			__( 'The WordPress database must be TiDB Self-Managed v8.4.0 or later (v8.5.0 or later recommended) with at least one TiFlash node deployed. TiFlash encryption at rest is not supported for vector indexes.', 'jet-ai-search' ),
			__( 'PingCAP labels TiDB vector search as beta. It may change without notice.', 'jet-ai-search' ),
			sprintf(
				/* translators: %s: comma-separated privilege names */
				__( 'The WordPress database user needs these privileges on the WordPress database: %s.', 'jet-ai-search' ),
				implode( ', ', $this->get_required_privileges() )
			),
			__( 'Reload Settings → AI Search and select Enable. The plugin creates the index, copies the current index into it, and switches only after the new index is ready.', 'jet-ai-search' ),
		];
	}

	/**
	 * Privileges the probe checks on the WordPress database: provisioning (CREATE, ALTER for the
	 * TiFlash replica, INDEX for the vector index), transactional DML, and metadata updates.
	 *
	 * @return string[]
	 */
	public function get_required_privileges() {
		return [ 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX' ];
	}

	/**
	 * @return \wpdb
	 */
	public function wpdb() {
		global $wpdb;
		return $this->wpdb ? $this->wpdb : $wpdb;
	}

	/**
	 * @return Generations
	 */
	private function generations() {
		return new Generations( $this->wpdb() );
	}

	/**
	 * Read-only capability check (STORE-003 probe reason table, checked in order).
	 * Issues only SELECT, SHOW and EXPLAIN statements.
	 *
	 * @return array { @type bool $supported, @type string $reason }
	 */
	public function probe() {

		$db      = $this->wpdb();
		$version = (string) $db->get_var( 'SELECT VERSION()' );

		// 1. TiDB.
		if ( ! preg_match( '/TiDB-v?(\d+\.\d+\.\d+)/i', $version, $tidb ) ) {
			return $this->unsupported( sprintf(
				/* translators: %s: detected database server, e.g. "MySQL 8.0.35" */
				__( 'TiDB is required, but the WordPress database server is %s.', 'jet-ai-search' ),
				self::describe_server( $version )
			) );
		}

		// 2. Version.
		if ( version_compare( $tidb[1], self::MIN_TIDB_VERSION, '<' ) ) {
			return $this->unsupported( sprintf(
				/* translators: 1: detected TiDB version, 2: minimum version */
				__( 'TiDB %1$s is installed, but TiDB %2$s or later is required.', 'jet-ai-search' ),
				$tidb[1],
				self::MIN_TIDB_VERSION
			) );
		}

		// 3. VECTOR(D) and VEC_L2_DISTANCE.
		$dimension = Data::EMBEDDING_DIMENSION;
		$zero      = self::zero_vector();
		$distance  = $db->get_var( $db->prepare(
			"SELECT VEC_L2_DISTANCE(CAST(%s AS VECTOR($dimension)), CAST(%s AS VECTOR($dimension)))",
			$zero,
			$zero
		) );

		if ( null === $distance || '' !== $db->last_error ) {
			return $this->unsupported( sprintf(
				/* translators: %d: embedding dimension */
				__( 'Vector support is missing: the server cannot store VECTOR(%d) values or compute VEC_L2_DISTANCE.', 'jet-ai-search' ),
				$dimension
			) );
		}

		// 4. TiFlash. Store status is readable without the PROCESS privilege.
		$tiflash = (int) $db->get_var( $db->prepare(
			"SELECT COUNT(*) FROM INFORMATION_SCHEMA.TIKV_STORE_STATUS WHERE LABEL LIKE %s AND STORE_STATE_NAME = 'Up'",
			'%' . $db->esc_like( '"tiflash"' ) . '%'
		) );

		if ( $tiflash < 1 ) {
			return $this->unsupported( __( 'TiFlash is required, but no available TiFlash node was found.', 'jet-ai-search' ) );
		}

		// 5 and 6. Effective grants.
		$grants = $db->get_col( 'SHOW GRANTS FOR CURRENT_USER()' );

		if ( empty( $grants ) || '' !== $db->last_error ) {
			return $this->unsupported( __( 'The database privileges could not be verified.', 'jet-ai-search' ) );
		}

		$missing = array_diff( $this->get_required_privileges(), self::granted_privileges( $grants, $db->dbname ) );

		if ( ! empty( $missing ) ) {
			return $this->unsupported( sprintf(
				/* translators: %s: comma-separated privilege names */
				__( 'The database user is missing these privileges on the WordPress database: %s.', 'jet-ai-search' ),
				implode( ', ', $missing )
			) );
		}

		// 7. Table identifiers. Checked before any SQL that uses the prefix.
		$generations = $this->generations();

		if ( ! $generations->is_prefix_safe() ) {
			return $this->unsupported( __( 'The table prefix contains characters other than letters, digits and underscores.', 'jet-ai-search' ) );
		}

		if ( ! $generations->fits_identifier_limit() ) {
			return $this->unsupported( __( 'The table prefix is too long for the vector index table names.', 'jet-ai-search' ) );
		}

		// 8. Live generation, only while this backend is active.
		if ( $this->get_id() === Plugin::instance()->vector_index->get_active_id() ) {

			$live    = $generations->get_live();
			$problem = $this->live_problem( $live );

			if ( ! $problem ) {
				$problem = $this->replica_problem( $live['table'] );
			}

			if ( $problem ) {
				return $this->unsupported( __( 'The active MySQL-compatible vector index is unusable.', 'jet-ai-search' ) . ' ' . $problem );
			}

		}

		return [ 'supported' => true, 'reason' => '' ];

	}

	/**
	 * Strategy for the site's live generation. Never provisions anything: without a usable
	 * live generation every operation of the returned strategy fails.
	 *
	 * @return Index
	 */
	public function create_index() {

		$db          = $this->wpdb();
		$generations = $this->generations();

		if ( ! $generations->is_prefix_safe() ) {
			return new Index( $db, null, $this->error( 'jet_ai_search_vector_unavailable', __( 'The vector index is not available for this table prefix.', 'jet-ai-search' ) ) );
		}

		$live    = $generations->get_live();
		$problem = $this->live_problem( $live, false );

		if ( $problem ) {
			return new Index( $db, null, $this->error(
				'jet_ai_search_vector_unavailable',
				__( 'The active MySQL-compatible vector index is unusable.', 'jet-ai-search' ) . ' ' . $problem,
				[ 'generation' => $live ? $live['generation'] : null, 'db_error' => $db->last_error ]
			) );
		}

		return new Index( $db, $live );

	}

	/**
	 * {@inheritdoc}
	 *
	 * Creates a new staging generation: metadata row (state provisioning), table with
	 * VECTOR(D), one TiFlash replica, then the HNSW L2 index. The row becomes staging only
	 * when every step succeeded; otherwise it is marked failed and can never be activated.
	 */
	public function prepare_target() {

		$db          = $this->wpdb();
		$generations = $this->generations();

		if ( ! $generations->is_prefix_safe() || ! $generations->fits_identifier_limit() ) {
			return $this->error( 'jet_ai_search_vector_prepare', __( 'The table prefix cannot be used for the vector index.', 'jet-ai-search' ) );
		}

		if ( ! $generations->ensure_meta_table() ) {
			return $this->error( 'jet_ai_search_vector_prepare', __( 'Could not create the vector index metadata.', 'jet-ai-search' ), [ 'db_error' => $db->last_error ] );
		}

		$generation = $generations->latest_number() + 1;

		if ( ! $generations->insert( $generation, Data::EMBEDDING_MODEL, Data::EMBEDDING_DIMENSION ) ) {
			return $this->error( 'jet_ai_search_vector_prepare', __( 'Could not record the new vector index.', 'jet-ai-search' ), [ 'db_error' => $db->last_error ] );
		}

		$table     = $generations->table( $generation );
		$dimension = Data::EMBEDDING_DIMENSION;
		$collate   = $db->get_charset_collate();

		$steps = [
			__( 'Could not create the vector index table.', 'jet-ai-search' ) => "CREATE TABLE `$table` (
				post_id BIGINT UNSIGNED NOT NULL,
				ordinal INT UNSIGNED NOT NULL,
				source VARCHAR(64) NULL,
				post_title LONGTEXT NULL,
				post_url LONGTEXT NULL,
				fragment LONGTEXT NULL,
				embedding VECTOR($dimension) NOT NULL,
				PRIMARY KEY (post_id, ordinal)
			) $collate",
			__( 'Could not create the TiFlash replica for the vector index.', 'jet-ai-search' ) => "ALTER TABLE `$table` SET TIFLASH REPLICA 1",
			__( 'Could not create the vector index. Check that the database user has the INDEX privilege.', 'jet-ai-search' ) => "CREATE VECTOR INDEX idx_embedding ON `$table` ((VEC_L2_DISTANCE(embedding))) USING HNSW",
		];

		foreach ( $steps as $message => $sql ) {
			if ( false === $db->query( $sql ) ) {
				$error = $this->error( 'jet_ai_search_vector_prepare', $message, [ 'generation' => $generation, 'db_error' => $db->last_error ] );
				$generations->set_state( $generation, Generations::FAILED );
				return $error;
			}
		}

		if ( ! $generations->set_state( $generation, Generations::STAGING ) ) {
			return $this->error( 'jet_ai_search_vector_prepare', __( 'Could not record the new vector index.', 'jet-ai-search' ), [ 'generation' => $generation, 'db_error' => $db->last_error ] );
		}

		return $generation;

	}

	/**
	 * {@inheritdoc}
	 */
	public function get_target_index( $target ) {

		if ( ! $this->generations()->is_prefix_safe() ) {
			return $this->error( 'jet_ai_search_vector_target', __( 'The table prefix cannot be used for the vector index.', 'jet-ai-search' ) );
		}

		$generation = $this->generations()->get( $target );

		if ( ! $generation || Generations::STAGING !== $generation['state'] ) {
			return $this->error( 'jet_ai_search_vector_target', __( 'The new vector index is not available.', 'jet-ai-search' ), [ 'generation' => (int) $target ] );
		}

		return new Index( $this->wpdb(), $generation );

	}

	/**
	 * {@inheritdoc}
	 *
	 * Ready needs an available TiFlash replica, no index build error and an EXPLAIN of the
	 * SEARCH-003 query that uses the ANN index. The index build itself may still be running.
	 */
	public function get_target_status( $target ) {

		$db = $this->wpdb();

		if ( ! $this->generations()->is_prefix_safe() ) {
			return $this->failed( __( 'The table prefix cannot be used for the vector index.', 'jet-ai-search' ), [ 'generation' => (int) $target ] );
		}

		$generation = $this->generations()->get( $target );

		if ( ! $generation || ! in_array( $generation['state'], [ Generations::STAGING, Generations::LIVE ], true ) ) {
			return $this->failed( __( 'The new vector index has no usable metadata.', 'jet-ai-search' ), [ 'generation' => (int) $target ] );
		}

		$table = $generation['table'];

		if ( ! $this->generations()->table_exists( $table ) ) {
			return $this->failed( __( 'The new vector index table is missing.', 'jet-ai-search' ), [ 'generation' => (int) $target ] );
		}

		$build_error = $this->index_build_error( $table );

		if ( $build_error ) {
			return $this->failed( __( 'TiDB reported an error while building the vector index.', 'jet-ai-search' ), [ 'generation' => (int) $target, 'db_error' => $build_error ] );
		}

		$replica = $this->replica( $table );

		if ( ! $replica || 1 !== (int) $replica['AVAILABLE'] ) {
			return $this->pending( $replica
				/* translators: %d: percentage */
				? sprintf( __( 'TiFlash replica %d%% synchronized.', 'jet-ai-search' ), (int) round( 100 * (float) $replica['PROGRESS'] ) )
				: __( 'Waiting for the TiFlash replica.', 'jet-ai-search' )
			);
		}

		$plan = $db->get_results( 'EXPLAIN ' . Index::search_sql( $db, $table, self::zero_vector(), self::PLAN_CHECK_LIMIT ), ARRAY_A );

		foreach ( (array) $plan as $step ) {
			if ( isset( $step['operator info'] ) && false !== strpos( $step['operator info'], 'annIndex:' ) ) {
				return [ 'status' => 'ready', 'progress' => '', 'reason' => '' ];
			}
		}

		return $this->pending( __( 'Waiting for TiDB to use the vector index.', 'jet-ai-search' ) );

	}

	/**
	 * {@inheritdoc}
	 *
	 * Only the generation prepared last (the current switch's target) can be activated.
	 */
	public function activate_target( $target ) {

		$target      = (int) $target;
		$generations = $this->generations();
		$generation  = $generations->is_prefix_safe() ? $generations->get( $target ) : null;

		if ( ! $generation || Generations::STAGING !== $generation['state'] || $generations->latest_number() !== $target ) {
			return $this->error( 'jet_ai_search_vector_activate', __( 'Only the vector index prepared for the current switch can be activated.', 'jet-ai-search' ), [ 'generation' => $target ] );
		}

		$status = $this->get_target_status( $target );

		if ( 'ready' !== $status['status'] ) {
			return $this->error( 'jet_ai_search_vector_activate', __( 'The new vector index is not ready yet.', 'jet-ai-search' ), [ 'generation' => $target, 'status' => $status['status'] ] );
		}

		if ( ! $generations->promote( $target ) ) {
			return $this->error( 'jet_ai_search_vector_activate', __( 'Could not activate the new vector index.', 'jet-ai-search' ), [ 'generation' => $target, 'db_error' => $this->wpdb()->last_error ] );
		}

		return true;

	}

	/**
	 * Problems with the live generation found from its metadata (and, optionally, its table).
	 *
	 * @param  array|null $live
	 * @param  bool       $check_table Also check that the table exists (one more query).
	 * @return string Safe description, or '' when usable.
	 */
	private function live_problem( $live, $check_table = true ) {

		if ( ! $live ) {
			return __( 'Its metadata is missing.', 'jet-ai-search' );
		}

		if ( Generations::SCHEMA_VERSION !== $live['schema_version'] ) {
			/* translators: %d: schema version */
			return sprintf( __( 'Its schema version %d is not supported.', 'jet-ai-search' ), $live['schema_version'] );
		}

		if ( Data::EMBEDDING_MODEL !== $live['model'] ) {
			return __( 'It was built for a different embedding model.', 'jet-ai-search' );
		}

		if ( Data::EMBEDDING_DIMENSION !== $live['dimension'] ) {
			/* translators: 1: stored dimension, 2: current dimension */
			return sprintf( __( 'It was built for embedding dimension %1$d, but the current model uses %2$d.', 'jet-ai-search' ), $live['dimension'], Data::EMBEDDING_DIMENSION );
		}

		if ( $check_table && ! $this->generations()->table_exists( $live['table'] ) ) {
			return __( 'Its table is missing.', 'jet-ai-search' );
		}

		return '';

	}

	/**
	 * Replica or index build problems of an existing table.
	 *
	 * @param  string $table
	 * @return string Safe description, or ''.
	 */
	private function replica_problem( $table ) {

		if ( $this->index_build_error( $table ) ) {
			return __( 'TiDB reports a vector index build error.', 'jet-ai-search' );
		}

		$replica = $this->replica( $table );

		if ( ! $replica || 1 !== (int) $replica['AVAILABLE'] ) {
			return __( 'Its TiFlash replica is not available.', 'jet-ai-search' );
		}

		return '';

	}

	/**
	 * @param  string $table
	 * @return array|null TIFLASH_REPLICA row.
	 */
	private function replica( $table ) {
		$db = $this->wpdb();
		return $db->get_row( $db->prepare(
			'SELECT AVAILABLE, PROGRESS FROM INFORMATION_SCHEMA.TIFLASH_REPLICA WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
			$table
		), ARRAY_A );
	}

	/**
	 * First index build error TiDB reports for a table.
	 *
	 * @param  string $table
	 * @return string Raw error text, or ''. A failed metadata query is not a build error.
	 */
	private function index_build_error( $table ) {

		$db   = $this->wpdb();
		$rows = $db->get_results( $db->prepare(
			'SELECT ERROR_MESSAGE, ROWS_STABLE_NOT_INDEXED FROM INFORMATION_SCHEMA.TIFLASH_INDEXES WHERE TIDB_DATABASE = DATABASE() AND TIDB_TABLE = %s',
			$table
		), ARRAY_A );

		foreach ( (array) $rows as $row ) {
			if ( ! empty( $row['ERROR_MESSAGE'] ) ) {
				return (string) $row['ERROR_MESSAGE'];
			}
		}

		return '';

	}

	/**
	 * Union of privileges granted on the given database (or globally).
	 *
	 * @param  string[] $grants SHOW GRANTS lines.
	 * @param  string   $database
	 * @return string[]
	 */
	public static function granted_privileges( array $grants, $database ) {

		$granted = [];

		foreach ( $grants as $grant ) {

			if ( ! preg_match( '/^GRANT\s+(.+?)\s+ON\s+(\S+)\s+TO\s/i', (string) $grant, $matches ) ) {
				continue;
			}

			if ( ! preg_match( '/^`?(.+?)`?\.(\*|`?[^`]+`?)$/', $matches[2], $scope ) || '*' !== $scope[2] ) {
				continue; // Table- and column-level grants do not cover new tables.
			}

			if ( '*' !== $scope[1] && ! self::database_matches( str_replace( '``', '`', $scope[1] ), $database ) ) {
				continue;
			}

			$privileges = array_map( 'trim', explode( ',', strtoupper( $matches[1] ) ) );

			if ( in_array( 'ALL', $privileges, true ) || in_array( 'ALL PRIVILEGES', $privileges, true ) ) {
				return [ 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'DROP', 'PROCESS' ];
			}

			$granted = array_merge( $granted, $privileges );

		}

		return array_values( array_unique( $granted ) );

	}

	/**
	 * Whether a grant's database pattern (with % and _ wildcards, \ escapes) covers the database.
	 *
	 * @param  string $pattern
	 * @param  string $database
	 * @return bool
	 */
	private static function database_matches( $pattern, $database ) {

		$regex = '';
		$len   = strlen( $pattern );

		for ( $i = 0; $i < $len; $i++ ) {
			$char = $pattern[ $i ];
			if ( '\\' === $char && $i + 1 < $len ) {
				$regex .= preg_quote( $pattern[ ++$i ], '/' );
			} elseif ( '%' === $char ) {
				$regex .= '.*';
			} elseif ( '_' === $char ) {
				$regex .= '.';
			} else {
				$regex .= preg_quote( $char, '/' );
			}
		}

		return 1 === preg_match( '/^' . $regex . '$/i', (string) $database );

	}

	/**
	 * Server name and version for a reason text, built only from digits and dots.
	 *
	 * @param  string $version VERSION() output.
	 * @return string
	 */
	private static function describe_server( $version ) {
		$number = preg_match( '/^(\d+(?:\.\d+)*)/', $version, $matches ) ? $matches[1] : '';
		$type   = false !== stripos( $version, 'mariadb' ) ? 'MariaDB' : 'MySQL';
		return '' !== $number ? $type . ' ' . $number : __( 'an unknown server', 'jet-ai-search' );
	}

	/**
	 * @return string Zero vector text of the current dimension.
	 */
	private static function zero_vector() {
		return '[' . implode( ',', array_fill( 0, Data::EMBEDDING_DIMENSION, '0' ) ) . ']';
	}

	/**
	 * @param  string $reason
	 * @return array
	 */
	private function unsupported( $reason ) {
		return [ 'supported' => false, 'reason' => $reason ];
	}

	/**
	 * @param  string $progress
	 * @return array
	 */
	private function pending( $progress ) {
		return [ 'status' => 'pending', 'progress' => $progress, 'reason' => '' ];
	}

	/**
	 * @param  string $reason Safe reason.
	 * @param  array  $data   Diagnostic data for the attached error.
	 * @return array
	 */
	private function failed( $reason, array $data ) {
		return [
			'status'   => 'failed',
			'progress' => '',
			'reason'   => $reason,
			'error'    => $this->error( 'jet_ai_search_vector_not_ready', $reason, $data ),
		];
	}

	/**
	 * @param  string $code
	 * @param  string $message Safe message.
	 * @param  array  $data
	 * @return \WP_Error
	 */
	private function error( $code, $message, array $data = [] ) {
		return new \WP_Error( $code, $message, array_merge( [ 'backend' => $this->get_id() ], $data ) );
	}

}
