<?php
namespace JET_AI_Search\Vector_Index\Adapters\Mariadb_Vector;

use JET_AI_Search\Data;
use JET_AI_Search\Vector_Index\Adapter as Base_Adapter;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Adapter as Mysql_Adapter;
use JET_AI_Search\Vector_Index\Registry;
use JET_AI_Search\Vector_Index\Target_Lifecycle;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Registers, probes and provisions MariaDB's native vector index on the WordPress database.
 */
class Adapter extends Base_Adapter implements Target_Lifecycle {

	private const PRIVILEGES = [ 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE' ];

	/** @var \wpdb|null Explicit connection when supplied, otherwise use the current site's wpdb. */
	private $wpdb;

	/** @param \wpdb|null $wpdb Optional WordPress connection. */
	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb = $wpdb;
	}

	/** @return string Stable ID for the registry and selection option. */
	public function get_id() {
		return 'mariadb_vector';
	}

	/** @return string Localized descriptor name. */
	public function get_name() {
		return __( 'MariaDB vector index', 'jet-ai-search' );
	}

	/** @return string Localized description of the backend. */
	public function get_description() {
		return __( 'Uses native Euclidean nearest-neighbor retrieval in the site’s MariaDB database.', 'jet-ai-search' );
	}

	/** @return string[] Ordered, localized requirements and setup steps. */
	public function get_setup_instructions() {
		return [
			__( 'The WordPress database must be MariaDB 11.8 or later with InnoDB. MySQL and earlier MariaDB releases are unsupported.', 'jet-ai-search' ),
			sprintf(
				/* translators: %s: comma-separated database privilege names */
				__( 'The WordPress database account needs these privileges: %s.', 'jet-ai-search' ),
				implode( ', ', self::PRIVILEGES )
			),
			__( 'Reload Settings → AI Search and select Enable. The plugin creates the index, copies the current index into it, and switches once the new index is ready.', 'jet-ai-search' ),
			__( 'Results from the vector index are approximate and can occasionally miss a relevant post.', 'jet-ai-search' ),
		];
	}

	/**
	 * Run capability checks in order, stopping at the first failing requirement.
	 *
	 * @return array Support flag and safe reason. Executes no DDL or DML.
	 */
	public function probe() {
		$database = $this->connection();
		return $database->quietly( function () use ( $database ) {
			$problem = $this->probe_problem( $database->wpdb );
			return [ 'supported' => '' === $problem, 'reason' => $problem ];
		} );
	}

	/**
	 * Identify the first unsupported requirement or an unusable active generation.
	 *
	 * @param \wpdb $db WordPress connection.
	 * @return string Safe diagnostic, or an empty string for support.
	 */
	private function probe_problem( \wpdb $db ) {
		$server = (string) $db->db_server_info();
		if ( ! preg_match( '/\bMariaDB\b/i', $server ) || false !== stripos( $server, 'TiDB' ) ) {
			$detected = false !== stripos( $server, 'TiDB' ) ? 'TiDB' : __( 'an unknown server', 'jet-ai-search' );
			if ( preg_match( '/\A\d+\.\d+\.\d+/', $server ) && false === stripos( $server, 'TiDB' ) ) {
				$detected = 'MySQL';
			}
			return sprintf(
				/* translators: %s: detected database server family */
				__( 'MariaDB 11.8 or later is required. Detected %s.', 'jet-ai-search' ),
				$detected
			);
		}

		$version_header = preg_replace( '/\A5\.5\.5-/', '', $server );
		if ( ! preg_match( '/\A\d+\.\d+\.\d+/', $version_header, $version ) ) {
			return __( 'The MariaDB version could not be read. MariaDB 11.8 or later is required.', 'jet-ai-search' );
		}
		if ( version_compare( $version[0], '11.8.0', '<' ) ) {
			return sprintf(
				/* translators: %s: detected MariaDB version */
				__( 'Detected MariaDB %s. MariaDB 11.8 or later is required.', 'jet-ai-search' ),
				$version[0]
			);
		}

		// Test a vector of the setting's D (API-002).
		$tail = str_repeat( ',0', Data::get_embedding_dimension() - 2 ) . ']';
		$distance = $db->get_var( $db->prepare(
			'SELECT VEC_DISTANCE_EUCLIDEAN(VEC_FromText(%s), VEC_FromText(%s))',
			'[0,0' . $tail,
			'[3,4' . $tail
		) );
		if ( '' !== $db->last_error || ! is_numeric( $distance ) || 5.0 !== (float) $distance ) {
			return __( 'Vector support is missing in this MariaDB server.', 'jet-ai-search' );
		}

		$variables = $db->get_results( $db->prepare( 'SHOW VARIABLES LIKE %s', $db->esc_like( 'mhnsw_' ) . '%' ) );
		if ( '' !== $db->last_error || ! $variables ) {
			return __( 'MariaDB vector indexes are not available.', 'jet-ai-search' );
		}

		$engines = $db->get_results( 'SHOW ENGINES', ARRAY_A );
		if ( '' !== $db->last_error ) {
			return __( 'The database storage engines could not be verified.', 'jet-ai-search' );
		}
		$support = array_column( $engines, 'Support', 'Engine' );
		if ( ! in_array( $support['InnoDB'] ?? '', [ 'DEFAULT', 'YES' ], true ) ) {
			return __( 'InnoDB is required for the MariaDB vector index.', 'jet-ai-search' );
		}

		// MariaDB's unqualified SHOW GRANTS includes the active role, inherited roles and PUBLIC.
		$grants = $db->get_col( 'SHOW GRANTS' );
		if ( '' !== $db->last_error || ! $grants ) {
			return __( 'The database privileges could not be verified.', 'jet-ai-search' );
		}

		$missing = array_diff( self::PRIVILEGES, Mysql_Adapter::granted_privileges( $grants, $db->dbname ) );
		if ( $missing ) {
			return sprintf(
				/* translators: %s: comma-separated missing database privilege names */
				__( 'The WordPress database account is missing the following privileges: %s.', 'jet-ai-search' ),
				implode( ', ', $missing )
			);
		}

		$generations = new Generations( $db );
		$problem = $generations->prefix_problem();
		if ( $problem ) {
			return $problem;
		}
		if ( $this->get_id() === get_option( Registry::ACTIVE_OPTION ) ) {
			return $generations->problem( $generations->get(), [ Generations::LIVE ] );
		}
		return '';
	}

	/**
	 * Bind the live generation without provisioning. An unavailable generation gives a failing strategy.
	 *
	 * @return Index Site strategy bound to the live generation or its resolution error.
	 */
	public function create_index() {
		$database = $this->connection();
		return $database->quietly( function () use ( $database ) {
			$generations = new Generations( $database->wpdb );
			$record = null;
			$problem = $generations->prefix_problem();
			if ( ! $problem ) {
				$record = $generations->get();
				$problem = $generations->problem( $record, [ Generations::LIVE ] );
			}
			if ( $problem ) {
				return new Index( $database, null, null, $database->failure( 'unusable', $problem, isset( $record['generation'] ) ? (int) $record['generation'] : null ) );
			}
			$number = (int) $record['generation'];
			return new Index( $database, $generations->table( $number ), $number, null, (int) $record['dimension'] );
		} );
	}

	/**
	 * Provision and verify an isolated target. A failed stage can never be activated.
	 *
	 * @param int|null $dimension    D the target is built for (API-002); null uses the setting.
	 * @param bool     $replace_live Ignored: a new generation never touches the live one.
	 * @return int|\WP_Error The reserved staging generation, or the original failure.
	 */
	public function prepare_target( $dimension = null, $replace_live = false ) {
		$database = $this->connection();
		$generations = new Generations( $database->wpdb );
		$problem = $generations->prefix_problem();
		if ( $problem ) {
			return Database::error( 'prepare', $problem );
		}
		$dimension = null === $dimension ? Data::get_embedding_dimension() : Data::parse_dimension( $dimension );
		if ( null === $dimension ) {
			return Database::error( 'prepare', __( 'The embedding dimension is not supported.', 'jet-ai-search' ) );
		}

		return $database->quietly( function () use ( $database, $generations, $dimension ) {
			return $database->locked(
				$generations->metadata_table(),
				'prepare',
				__( 'Could not lock the MariaDB vector generations for preparation.', 'jet-ai-search' ),
				null,
				function () use ( $database, $generations, $dimension ) {
					return $this->provision( $database, $generations, $dimension );
				}
			);
		} );
	}

	/**
	 * Reserve the next unused number and verify the resulting schema before staging.
	 *
	 * @param Database $database Site connection.
	 * @param Generations $generations Site metadata and table definitions.
	 * @param int $dimension D of the new generation.
	 * @return int|\WP_Error Ready target identifier, or a failure recorded where possible.
	 */
	private function provision( Database $database, Generations $generations, $dimension ) {
		if ( ! $generations->ensure_metadata() ) {
			return $database->failure( 'prepare', __( 'Could not create the MariaDB vector metadata.', 'jet-ai-search' ) );
		}

		$latest = $generations->latest( true );
		if ( null === $latest || ! Generations::valid_number( $latest + 1 ) ) {
			return $database->failure( 'prepare', __( 'Could not allocate a new MariaDB vector generation.', 'jet-ai-search' ) );
		}

		$generation = $latest + 1;
		if ( ! $generations->reserve( $generation, $dimension ) ) {
			return $database->failure( 'prepare', __( 'Could not reserve the new MariaDB vector generation.', 'jet-ai-search' ) );
		}

		if ( ! $generations->create_table( $generation, $dimension ) ) {
			$message = __( 'Could not create the MariaDB vector table.', 'jet-ai-search' );
		} elseif ( ! $generations->has_vector_index( $generation, $dimension ) ) {
			$message = __( 'Could not verify the Euclidean MariaDB vector index.', 'jet-ai-search' );
		} elseif ( ! $generations->finish_provisioning( $generation, Generations::STAGING ) ) {
			$message = __( 'Could not mark the MariaDB vector generation ready.', 'jet-ai-search' );
		} else {
			return $generation;
		}

		$error = $database->failure( 'prepare', $message, $generation );
		$generations->finish_provisioning( $generation, Generations::FAILED );
		return $error;
	}

	/**
	 * Bind an explicit target to its own usable fragment table.
	 *
	 * @param int $target Generation returned by prepare_target().
	 * @return Index|\WP_Error Target strategy or a safe readiness error.
	 */
	public function get_target_index( $target ) {
		$target = Generations::normalize( $target );
		$database = $this->connection();
		$generations = new Generations( $database->wpdb );
		return $database->quietly( function () use ( $database, $generations, $target ) {
			$problem = $this->target_problem( $generations, $target );
			if ( $problem ) {
				return $database->failure( 'target', $problem, Generations::valid_number( $target ) ? $target : null );
			}
			return new Index( $database, $generations->table( $target ), $target, null, (int) $generations->get( $target )['dimension'] );
		} );
	}

	/**
	 * Report ready or failed from current metadata and the physical index.
	 *
	 * @param int      $target    Generation returned by prepare_target().
	 * @param int|null $dimension The job's D; a generation recorded with another D is failed (API-002).
	 * @return array Readiness status and safe diagnostic.
	 */
	public function get_target_status( $target, $dimension = null ) {
		$target = Generations::normalize( $target );
		$database = $this->connection();
		return $database->quietly( function () use ( $database, $target, $dimension ) {
			$problem = $this->target_problem( new Generations( $database->wpdb ), $target, $dimension );
			return [ 'status' => $problem ? 'failed' : 'ready', 'reason' => $problem ];
		} );
	}

	/**
	 * Activate the latest ready staging target without changing WordPress's backend selection.
	 *
	 * @param int $target Generation returned by prepare_target().
	 * @return true|\WP_Error Whether the target became live.
	 */
	public function activate_target( $target ) {
		$target = Generations::normalize( $target );
		$database = $this->connection();
		$generations = new Generations( $database->wpdb );
		$problem = $generations->prefix_problem();
		if ( $problem || ! Generations::valid_number( $target ) ) {
			return Database::error( 'activate', $problem ?: __( 'The MariaDB vector generation number is invalid.', 'jet-ai-search' ) );
		}

		return $database->quietly( function () use ( $database, $generations, $target ) {
			return $database->locked(
				$generations->metadata_table(),
				'activate',
				__( 'Could not lock the MariaDB vector generations for activation.', 'jet-ai-search' ),
				$target,
				function () use ( $database, $generations, $target ) {
					$record = $generations->get( $target );
					// Idempotent for the job's own target, promoted by a worker that stopped before its checkpoint.
					if ( Generations::LIVE === ( $record['state'] ?? '' ) && $generations->latest() === $target ) {
						return true;
					}
					$problem = $generations->problem( $record, [ Generations::STAGING ] );
					if ( $problem ) {
						return $database->failure( 'activate', $problem, $target );
					}
					$latest = $generations->latest();
					if ( null === $latest ) {
						return $database->failure( 'activate', __( 'Could not read the MariaDB vector generations for activation.', 'jet-ai-search' ), $target );
					}
					if ( $target !== $latest ) {
						return $database->failure( 'activate', __( 'Only the latest staged MariaDB vector generation can be activated.', 'jet-ai-search' ), $target );
					}
					return $generations->promote( $target, $database );
				}
			);
		} );
	}

	/**
	 * Check a target without changing its stored state.
	 *
	 * @param Generations $generations Site metadata and tables.
	 * @param mixed $target Proposed target generation.
	 * @param int|null $dimension Expected D, when the job knows it.
	 * @return string Safe reason, or empty when the target is usable.
	 */
	private function target_problem( Generations $generations, $target, $dimension = null ) {
		$prefix_problem = $generations->prefix_problem();
		if ( $prefix_problem ) {
			return $prefix_problem;
		}
		if ( ! Generations::valid_number( $target ) ) {
			return __( 'The MariaDB vector generation number is invalid.', 'jet-ai-search' );
		}
		return $generations->problem( $generations->get( $target ), [ Generations::STAGING, Generations::LIVE ], $dimension );
	}

	/** @return Database Connection wrapper for the explicitly bound or current WordPress site. */
	private function connection() {
		return new Database( $this->wpdb ?? $GLOBALS['wpdb'] );
	}
}
