<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mysql_Vector;

use JET_AI_Search\Data;
use JET_AI_Search\Plugin;
use JET_AI_Search\Vector_Index\Adapter as Base_Adapter;
use JET_AI_Search\Vector_Index\Target_Lifecycle;
use JET_AI_Search\Vector_Index\Transaction;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * MySQL 9 native vector storage backend descriptor (STORE-003).
 *
 * Owns the read-only environment probe, detection of DISTANCE() (MySQL HeatWave and
 * MySQL AI only) saved per site with the server version, and the target lifecycle
 * (prepare, readiness, activation) the switching job uses. Storage lives in Index.
 */
class Adapter extends Base_Adapter implements Target_Lifecycle {

	/**
	 * Oldest MySQL version with the VECTOR type.
	 */
	const MIN_MYSQL_VERSION = '9.0.0';

	/**
	 * Option holding the saved distance capability of this site's server.
	 * Kept apart from the plugin settings so a settings save cannot reset it.
	 */
	const CAPABILITIES_OPTION = 'jet_ai_search_mysql_vector_capabilities';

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
		return __( 'MySQL native vector storage (MySQL 9+)', 'jet-ai-search' );
	}

	/**
	 * @return string Short description shown in the adapter matrix.
	 */
	public function get_description() {
		return __( "Native VECTOR storage in the site's own MySQL 9 database, ranked in the database where MySQL HeatWave or MySQL AI provides DISTANCE().", 'jet-ai-search' );
	}

	/**
	 * Ordered setup steps. The privilege step lists exactly what the probe checks.
	 *
	 * @return string[]
	 */
	public function get_setup_instructions() {
		return [
			__( 'The WordPress database must be MySQL 9.0 or later. MariaDB and MySQL 8.x are not supported.', 'jet-ai-search' ),
			__( 'On MySQL Community or Commercial, search results are ranked in PHP. On MySQL HeatWave or MySQL AI, DISTANCE() is used to rank them in the database.', 'jet-ai-search' ),
			sprintf(
				/* translators: %s: comma-separated privilege names */
				__( 'The WordPress database user needs these privileges on the WordPress database: %s.', 'jet-ai-search' ),
				implode( ', ', $this->get_required_privileges() )
			),
			__( 'Reload Settings → AI Search and select Enable. The plugin creates the index, copies the current index into it, and switches only after the new index is ready.', 'jet-ai-search' ),
		];
	}

	/**
	 * Privileges the probe checks on the WordPress database: provisioning (CREATE),
	 * transactional DML, and metadata updates.
	 *
	 * @return string[]
	 */
	public function get_required_privileges() {
		return [ 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE' ];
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
	 * Issues only SELECT and SHOW statements and writes no option.
	 *
	 * @return array { @type bool $supported, @type string $reason }
	 */
	public function probe() {

		$db      = $this->wpdb();
		$version = (string) $db->get_var( 'SELECT VERSION()' );

		// 1. MySQL (MariaDB and TiDB report MySQL-like versions with their own suffix).
		if ( ! preg_match( '/^(\d+\.\d+\.\d+)/', $version, $mysql ) || preg_match( '/mariadb|tidb/i', $version ) ) {
			return $this->unsupported( sprintf(
				/* translators: %s: detected database server, e.g. "MariaDB 10.11.18" */
				__( 'MySQL 9.0 or later is required, but the WordPress database server is %s.', 'jet-ai-search' ),
				self::describe_server( $version )
			) );
		}

		// 2. Version.
		if ( version_compare( $mysql[1], self::MIN_MYSQL_VERSION, '<' ) ) {
			return $this->unsupported( sprintf(
				/* translators: %s: detected MySQL version */
				__( 'MySQL %s is installed, but MySQL 9.0 or later is required for the VECTOR type.', 'jet-ai-search' ),
				$mysql[1]
			) );
		}

		// 3. VECTOR(D) for the setting's D (API-002).
		$required  = Data::get_embedding_dimension();
		$dimension = (int) $db->get_var( $db->prepare( 'SELECT VECTOR_DIM(STRING_TO_VECTOR(%s))', self::zero_vector( $required ) ) );

		if ( $required !== $dimension || '' !== $db->last_error ) {
			return $this->unsupported( sprintf(
				/* translators: %d: embedding dimension */
				__( 'Vector support is missing: the server cannot store %d-dimension VECTOR values.', 'jet-ai-search' ),
				$required
			) );
		}

		// 4 and 5. Effective grants.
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

		// 6. Table identifiers. Checked before any SQL that uses the prefix.
		$generations = $this->generations();

		if ( ! $generations->is_prefix_safe() ) {
			return $this->unsupported( __( 'The table prefix contains characters other than letters, digits and underscores.', 'jet-ai-search' ) );
		}

		if ( ! $generations->fits_identifier_limit() ) {
			return $this->unsupported( __( 'The table prefix is too long for the vector index table names.', 'jet-ai-search' ) );
		}

		// 7. Live generation, only while this backend is active.
		if ( $this->get_id() === Plugin::instance()->vector_index->get_active_id() ) {

			$problem = $this->live_problem( $generations->get_live() );

			if ( $problem ) {
				return $this->unsupported( __( 'The active MySQL vector index is unusable.', 'jet-ai-search' ) . ' ' . $problem );
			}

		}

		return [ 'supported' => true, 'reason' => '' ];

	}

	/**
	 * Detect whether DISTANCE() computes Euclidean distance on this server. Read-only.
	 *
	 * @return array { @type string $server_version, @type bool $distance, @type int $checked_at }
	 */
	public function detect_capabilities() {

		$db     = $this->wpdb();
		$result = $db->get_var( "SELECT DISTANCE(STRING_TO_VECTOR('[0,0]'), STRING_TO_VECTOR('[3,4]'), 'EUCLIDEAN')" );

		return [
			'server_version' => (string) $db->db_server_info(),
			'distance'       => '' === $db->last_error && null !== $result && abs( (float) $result - 5.0 ) < 1e-6,
			'checked_at'     => time(),
		];

	}

	/**
	 * Saved capability record, detected again and saved when the server version changed.
	 * With a current record this runs no query beyond the (autoloaded) option read.
	 *
	 * @return array { @type string $server_version, @type bool $distance, @type int $checked_at }
	 */
	public function get_capabilities() {

		$saved = get_option( self::CAPABILITIES_OPTION );

		if ( is_array( $saved ) && isset( $saved['server_version'] ) && (string) $this->wpdb()->db_server_info() === $saved['server_version'] ) {
			return $saved;
		}

		return $this->save_capabilities();

	}

	/**
	 * Detect and save the capability record.
	 *
	 * @return array
	 */
	public function save_capabilities() {
		$capabilities = $this->detect_capabilities();
		// Autoloaded: every request that resolves the strategy reads it.
		update_option( self::CAPABILITIES_OPTION, $capabilities, true );
		return $capabilities;
	}

	/**
	 * Record that native ranking failed on this server. The DISTANCE() probe can still pass
	 * when the ranking statement fails, so resolutions keep PHP ranking until the server
	 * version changes or prepare_target() detects the capability again.
	 *
	 * @return array The saved record.
	 */
	public function disable_native_ranking() {
		$capabilities = [
			'server_version' => (string) $this->wpdb()->db_server_info(),
			'distance'       => false,
			'ranking_failed' => true,
			'checked_at'     => time(),
		];
		update_option( self::CAPABILITIES_OPTION, $capabilities, true );
		return $capabilities;
	}

	/**
	 * Strategy for the site's live generation, with the saved distance capability (detected
	 * again when the server version changed). Never provisions anything: without a usable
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
				__( 'The active MySQL vector index is unusable.', 'jet-ai-search' ) . ' ' . $problem,
				[ 'generation' => $live ? $live['generation'] : null, 'db_error' => $db->last_error ]
			) );
		}

		return new Index( $db, $live, null, $this->get_capabilities() );

	}

	/**
	 * {@inheritdoc}
	 *
	 * Saves the distance capability, then creates a new staging generation: metadata row
	 * (state provisioning) and the table with VECTOR(D). The row becomes staging only when
	 * the table exists; otherwise it is marked failed and can never be activated.
	 *
	 * D is the job's dimension, an integer from Data::EMBEDDING_DIMENSIONS, so interpolating it
	 * into the DDL is safe. $replace_live is ignored: the live generation is never touched.
	 */
	public function prepare_target( $dimension = null, $replace_live = false ) {

		$db          = $this->wpdb();
		$generations = $this->generations();
		$dimension   = null === $dimension ? Data::get_embedding_dimension() : Data::parse_dimension( $dimension );

		if ( null === $dimension ) {
			return $this->error( 'jet_ai_search_vector_prepare', __( 'The embedding dimension is not supported.', 'jet-ai-search' ) );
		}

		if ( ! $generations->is_prefix_safe() || ! $generations->fits_identifier_limit() ) {
			return $this->error( 'jet_ai_search_vector_prepare', __( 'The table prefix cannot be used for the vector index.', 'jet-ai-search' ) );
		}

		$this->save_capabilities();

		if ( ! $generations->ensure_meta_table() ) {
			return $this->error( 'jet_ai_search_vector_prepare', __( 'Could not create the vector index metadata.', 'jet-ai-search' ), [ 'db_error' => $db->last_error ] );
		}

		$generation = $generations->latest_number() + 1;

		if ( ! $generations->insert( $generation, Data::EMBEDDING_MODEL, $dimension ) ) {
			return $this->error( 'jet_ai_search_vector_prepare', __( 'Could not record the new vector index.', 'jet-ai-search' ), [ 'db_error' => $db->last_error ] );
		}

		$table   = $generations->table( $generation );
		$collate = $db->get_charset_collate();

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
	 * MySQL builds nothing asynchronously: a generation is ready once its metadata is
	 * staging (or live) and its table exists. Given the job's D, a generation recorded with
	 * another dimension is failed, whatever the current setting is (API-002).
	 */
	public function get_target_status( $target, $dimension = null ) {

		$generations = $this->generations();

		if ( ! $generations->is_prefix_safe() ) {
			return $this->failed( __( 'The table prefix cannot be used for the vector index.', 'jet-ai-search' ), [ 'generation' => (int) $target ] );
		}

		$generation = $generations->get( $target );

		if ( ! $generation || ! in_array( $generation['state'], [ Generations::STAGING, Generations::LIVE ], true ) ) {
			return $this->failed( __( 'The new vector index has no usable metadata.', 'jet-ai-search' ), [ 'generation' => (int) $target ] );
		}

		if ( null === Data::parse_dimension( $generation['dimension'] ) || ( null !== $dimension && (int) $dimension !== $generation['dimension'] ) ) {
			return $this->failed( __( 'The new vector index was built for a different embedding dimension.', 'jet-ai-search' ), [ 'generation' => (int) $target ] );
		}

		if ( ! $generations->table_exists( $generation['table'] ) ) {
			return $this->failed( __( 'The new vector index table is missing.', 'jet-ai-search' ), [ 'generation' => (int) $target ] );
		}

		return [ 'status' => 'ready', 'progress' => '', 'reason' => '' ];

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

		// Idempotent for the job's own target: a worker may have promoted it and stopped before its
		// checkpoint. Every job prepares a newer generation, so a live latest target is this job's.
		if ( $generation && Generations::LIVE === $generation['state'] && $generations->latest_number() === $target ) {
			return true;
		}

		if ( ! $generation || Generations::STAGING !== $generation['state'] || $generations->latest_number() !== $target ) {
			return $this->error( 'jet_ai_search_vector_activate', __( 'Only the vector index prepared for the current switch can be activated.', 'jet-ai-search' ), [ 'generation' => $target ] );
		}

		$status = $this->get_target_status( $target );

		if ( 'ready' !== $status['status'] ) {
			return $this->error( 'jet_ai_search_vector_activate', __( 'The new vector index is not ready yet.', 'jet-ai-search' ), [ 'generation' => $target, 'status' => $status['status'] ] );
		}

		$promoted = $generations->promote( $target );

		if ( true !== $promoted ) {
			$message = Transaction::OPEN === $promoted
				? __( 'The new vector index cannot be activated while another database transaction is open on this connection.', 'jet-ai-search' )
				: __( 'Could not activate the new vector index.', 'jet-ai-search' );
			return $this->error( 'jet_ai_search_vector_activate', $message, [ 'generation' => $target, 'db_error' => $this->wpdb()->last_error ] );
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

		// A dimension that differs from the setting is reported through the embedding status (API-002);
		// only a dimension no setting can have makes the generation unusable.
		if ( null === Data::parse_dimension( $live['dimension'] ) ) {
			/* translators: %d: stored dimension */
			return sprintf( __( 'It was built for the unsupported embedding dimension %d.', 'jet-ai-search' ), $live['dimension'] );
		}

		if ( $check_table && ! $this->generations()->table_exists( $live['table'] ) ) {
			return __( 'Its table is missing.', 'jet-ai-search' );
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
				return [ 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'DROP' ];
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
		if ( preg_match( '/tidb-v?(\d+(?:\.\d+)*)/i', $version, $tidb ) ) {
			$number = $tidb[1];
		}
		$type   = false !== stripos( $version, 'mariadb' ) ? 'MariaDB' : ( false !== stripos( $version, 'tidb' ) ? 'TiDB' : 'MySQL' );
		return '' !== $number ? $type . ' ' . $number : __( 'an unknown server', 'jet-ai-search' );
	}

	/**
	 * @param  int $dimension
	 * @return string Zero vector text of the given dimension.
	 */
	private static function zero_vector( $dimension ) {
		return '[' . implode( ',', array_fill( 0, (int) $dimension, '0' ) ) . ']';
	}

	/**
	 * @param  string $reason
	 * @return array
	 */
	private function unsupported( $reason ) {
		return [ 'supported' => false, 'reason' => $reason ];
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
