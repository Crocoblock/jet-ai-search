<?php
namespace JET_AI_Search\Vector_Index\Adapters\Sqlite_Buckets;

use JET_AI_Search\Data;
use JET_AI_Search\Vector_Index\Adapter as Base_Adapter;
use JET_AI_Search\Vector_Index\Registry;
use JET_AI_Search\Vector_Index\Target_Lifecycle;
use PDO;
use PDOException;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Describes and provisions isolated SQLite generations for the current WordPress site.
 */
class Adapter extends Base_Adapter implements Target_Lifecycle {

	private const STATES = [ 'provisioning', 'staging', 'live', 'retired', 'failed' ];

	/** @return string Stable backend identifier. */
	public function get_id() {
		return 'sqlite_buckets';
	}

	/** @return string Localized adapter name for the registry. */
	public function get_name() {
		return __( 'SQLite with PHP vector buckets', 'jet-ai-search' );
	}

	/** @return string Localized storage and scoring description. */
	public function get_description() {
		return __( 'Uses a local SQLite file with indexed bucket lookups and PHP scoring.', 'jet-ai-search' );
	}

	/** @return string[] Ordered, localized setup instructions, including the site's uploads URL path. */
	public function get_setup_instructions() {
		$uploads = wp_upload_dir( null, false );
		$path = rtrim( (string) wp_parse_url( $uploads['baseurl'] ?? '', PHP_URL_PATH ), '/' );
		$rule = 'location ^~ ' . $path . '/jet-ai-search- { deny all; }';

		return [
			__( 'Enable PDO SQLite in the PHP runtime serving WordPress.', 'jet-ai-search' ),
			__( 'Define JET_AI_SEARCH_SQLITE_DIR in wp-config.php. For the recommended private mode, use an absolute path to an existing directory outside every web-served location, including the document root, WordPress directory, wp-content, and uploads. PHP needs write and traverse (execute) permission. When open_basedir is set, the directory must be inside one of its entries. Keep the directory and all files private, including journals and backups.', 'jet-ai-search' ),
			sprintf(
				/* translators: %s: Nginx server-block rule for the site's uploads URL path. */
				__( 'Alternatively, set the value to public. The plugin creates a protected folder with a random name under uploads. Protection relies on .htaccess on Apache and LiteSpeed. On Nginx, add %s to the site’s server block or use a private directory. On Caddy, IIS, and other servers that ignore .htaccess, add an equivalent deny rule for the same URL prefix.', 'jet-ai-search' ),
				$rule
			),
			__( 'Use a local disk. A network filesystem such as NFS or SMB may have unreliable SQLite locking. Preparation refuses a directory that fails the locking check, which cannot detect every unreliable filesystem.', 'jet-ai-search' ),
			__( 'A copy of this site must use a separate private directory because it reuses the original file names.', 'jet-ai-search' ),
			__( 'To move the index, stop writes to the site, copy every jet-ai-search-* file including the -wal files, and update JET_AI_SEARCH_SQLITE_DIR. In public mode, moving uploads moves the index with it.', 'jet-ai-search' ),
			__( 'Reload Settings → AI Search and select Enable. The plugin creates the index file, copies the current index, and switches once the new index is ready.', 'jet-ai-search' ),
			__( 'Results are approximate. Bucket lookups can occasionally miss a relevant post.', 'jet-ai-search' ),
		];
	}

	/**
	 * Check the environment and, when active, the usability of the site's live generation.
	 *
	 * @return array Support flag and safe reason. Creates no options or generation files. Opening the live
	 *               generation read-only can leave SQLite's own -wal and -shm files beside it.
	 */
	public function probe() {
		$problem = $this->driver_error();
		if ( ! $problem ) {
			$record = Storage::record();
			$location = Storage::location( $record );
			$problem = is_wp_error( $location ) ? $location : null;
			if ( ! $problem && $this->get_id() === get_option( Registry::ACTIVE_OPTION ) ) {
				$number = $this->live_number( $record );
				$live = $this->inspect( $record, $number, [ 'live' ], true, false, $location );
				$problem = is_wp_error( $live ) ? $live : null;
			}
		}
		return [ 'supported' => null === $problem, 'reason' => $problem ? $problem->get_error_message() : '' ];
	}

	/**
	 * Bind a present, usable live generation, restoring missing public protection if allowed.
	 *
	 * @return Index Live strategy or a strategy returning the resolution error from every operation.
	 */
	public function create_index() {
		$record = Storage::record();
		$number = $this->live_number( $record );
		$bound = $this->inspect( $record, $number, [ 'live' ], false, true );
		return is_wp_error( $bound ) ? new Index( null, [], $number, null, $bound ) : new Index( $bound[0], $bound[1], $number, $record['token'] );
	}

	/**
	 * Create an empty, isolated generation and reserve it for the switching job.
	 *
	 * @return int|\WP_Error Staging generation or the provisioning failure.
	 */
	public function prepare_target( $dimension = null, $replace_live = false ) {
		// $replace_live is ignored: a new generation file never touches the live one.
		$dimension = null === $dimension ? Data::get_embedding_dimension() : Data::parse_dimension( $dimension );
		if ( null === $dimension ) {
			return $this->provision_error( 'unsupported embedding dimension' );
		}
		return $this->with_record_lock( 'prepare', function () use ( $dimension ) {
			return $this->prepare_locked( $dimension );
		} );
	}

	/**
	 * Provision a generation while holding the site record lock.
	 *
	 * @param int $dimension D of the new generation (API-002).
	 * @return int|\WP_Error Staging generation or the provisioning failure.
	 */
	private function prepare_locked( $dimension ) {
		$error = $this->driver_error();
		if ( $error ) {
			return $error;
		}
		$record = Storage::record();
		$location = Storage::location( $record );
		if ( is_wp_error( $location ) ) {
			return $location;
		}
		if ( null === $record ) {
			try {
				$record = [ 'token' => bin2hex( random_bytes( 16 ) ), 'generations' => [] ];
			} catch ( \Exception $failure ) {
				return $this->provision_error( 'site token generation failed' );
			}
		}

		$generations = $this->generations( $record );
		if ( null === $generations ) {
			return Database::unusable( 'record', 'invalid site generation states' );
		}
		$token = $record['token'];
		$directory = $location['directory'];
		if ( $location['public'] ) {
			$directory = Storage::folder( $location['base'], $token );
			$protection = Storage::protect( $directory, true );
			if ( is_wp_error( $protection ) ) {
				return $protection;
			}
		}

		$number = $generations ? max( array_keys( $generations ) ) : 0;
		do {
			if ( PHP_INT_MAX === $number ) {
				return $this->provision_error( 'generation number range is exhausted' );
			}
			$file = Storage::file( $directory, $token, ++$number );
		} while ( Storage::exists( $file ) );

		$record['generations'][ $number ] = 'provisioning';
		if ( ! Storage::save( $record ) ) {
			return $this->provision_error( 'saving the provisioning state failed' );
		}

		try {
			if ( ! Storage::create_file( $file ) ) {
				throw new \RuntimeException( 'exclusive generation file creation failed' );
			}
			$db = $this->connect( $file, false );
			Database::provision( $db, $token, $number, $dimension );
			$this->verify_locking( $db, $file );

			$record['generations'][ $number ] = 'staging';
			if ( ! Storage::save( $record ) ) {
				throw new \RuntimeException( 'saving the staging state failed' );
			}
			return $number;
		} catch ( PDOException $failure ) {
			$error = $this->provision_error( 'SQLite generation provisioning failed', $number, $failure );
		} catch ( \Exception $failure ) {
			$error = $this->provision_error( $failure->getMessage(), $number );
		}

		$record['generations'][ $number ] = 'failed';
		Storage::save( $record );
		return $error;
	}

	/**
	 * Open the latest staging generation for copying and coordinated writes.
	 *
	 * @param int $target Prepared generation number.
	 * @return Index|\WP_Error Target strategy or the reason it cannot be bound.
	 */
	public function get_target_index( $target ) {
		$record = Storage::record();
		$generations = $this->generations( $record );
		$known = $this->known_number( $generations, $target );
		if ( null === $known || max( array_keys( $generations ) ) !== $known ) {
			return Database::unusable( 'record', 'target is not the latest recorded generation', $known );
		}
		$bound = $this->inspect( $record, $target, [ 'staging' ], false );
		return is_wp_error( $bound ) ? $bound : new Index( $bound[0], $bound[1], $target, $record['token'] );
	}

	/**
	 * Check target readiness without writing options or protection files.
	 * The read-only open can leave SQLite's own -wal and -shm files beside the generation.
	 *
	 * @param int      $target Prepared generation number.
	 * @param int|null $dimension The job's D; a generation built for another D is failed (API-002).
	 * @return array Ready, or failed with its safe reason and diagnostic.
	 */
	public function get_target_status( $target, $dimension = null ) {
		$bound = $this->inspect( Storage::record(), $target, [ 'staging', 'live' ], true );
		if ( ! is_wp_error( $bound ) && null !== $dimension && count( $bound[1][0][0] ) !== (int) $dimension ) {
			$bound = Database::unusable( 'metadata', 'generation was built for a different embedding dimension', $target );
		}
		return is_wp_error( $bound )
			? [ 'status' => 'failed', 'reason' => $bound->get_error_message(), 'error' => $bound ]
			: [ 'status' => 'ready' ];
	}

	/**
	 * Publish the latest ready staging generation as live in one site-record save.
	 *
	 * @param int $target Prepared generation number.
	 * @return true|\WP_Error Success or refusal, with the previous selection and files intact.
	 */
	public function activate_target( $target ) {
		return $this->with_record_lock( 'activate', function () use ( $target ) {
			return $this->activate_locked( $target );
		} );
	}

	/**
	 * Publish a target while holding the site record lock.
	 *
	 * @param int $target Prepared generation number.
	 * @return true|\WP_Error Success or refusal.
	 */
	private function activate_locked( $target ) {
		$record = Storage::record();
		$generations = $this->generations( $record );
		$known = $this->known_number( $generations, $target );
		// Idempotent for the job's own target, published by a worker that stopped before its checkpoint.
		if ( null !== $known && max( array_keys( $generations ) ) === $known && 'live' === $generations[ $known ] ) {
			return true;
		}
		if ( null === $known || max( array_keys( $generations ) ) !== $known || 'staging' !== $generations[ $known ] ) {
			return Database::unusable( 'record', 'activation requires the latest generation to be staging', $known );
		}
		$bound = $this->inspect( $record, $target, [ 'staging' ], true );
		if ( is_wp_error( $bound ) ) {
			return $bound;
		}

		foreach ( $generations as $number => $state ) {
			if ( 'live' === $state ) {
				$record['generations'][ $number ] = 'retired';
			}
		}
		$record['generations'][ $target ] = 'live';
		return Storage::save( $record )
			? true
			: Database::error( 'activate', __( 'The SQLite target could not be activated.', 'jet-ai-search' ), 'saving the activated site record failed', $target );
	}

	/**
	 * Serialize read-modify-save of the site record between requests.
	 *
	 * The lock name is derived from the site's options table, so each site has its own lock.
	 * MySQL releases it if the request ends without RELEASE_LOCK.
	 *
	 * @param string   $operation Failure code suffix.
	 * @param callable $work Reads the record after the lock is held and saves it.
	 * @return mixed The work's result, or a lock timeout error.
	 */
	private function with_record_lock( $operation, callable $work ) {
		global $wpdb;
		$lock = 'jet_ai_search_sqlite_' . md5( $wpdb->options );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 15 ) ) ) {
			return Database::error( 'lock_timeout', __( 'Another SQLite index change is in progress. Try again shortly.', 'jet-ai-search' ), 'site record lock was not obtained during ' . $operation );
		}
		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Validate record, directory and file before opening and inspecting the SQLite generation.
	 *
	 * @param mixed      $record Site record.
	 * @param int|null   $number Requested generation.
	 * @param string[]   $states Allowed states for this entry point.
	 * @param bool       $readonly Open the file in read-only mode.
	 * @param bool       $repair Whether live resolution can restore missing protection.
	 * @param array|null $location Previously validated probe location, if already known.
	 * @return array|\WP_Error Connected database and its planes, or the first failure.
	 */
	private function inspect( $record, $number, array $states, $readonly, $repair = false, $location = null ) {
		$generations = $this->generations( $record );
		$number = $this->known_number( $generations, $number );
		if ( null === $number || ! in_array( $generations[ $number ], $states, true ) ) {
			return Database::unusable( 'record', 'site has no matching generation in an allowed state', $number );
		}

		$location = $location ?? Storage::location( $record );
		if ( is_wp_error( $location ) ) {
			return Database::unusable( 'directory', $location->get_error_data()['detail'], $number );
		}
		$directory = $location['directory'];
		if ( $location['public'] ) {
			$error = $this->check_protection( $directory, $location['missing_protection'], $repair, $number );
			if ( $error ) {
				return $error;
			}
		}

		$token = $record['token'];
		$file = Storage::file( $directory, $token, $number );
		clearstatcache( true, $file );
		if ( @is_link( $file ) || ! @is_file( $file ) || ! @is_readable( $file ) || ! @is_writable( $file ) ) {
			return Database::unusable( 'file', 'generation is not a readable, writable regular file', $number );
		}
		if ( $this->driver_error() ) {
			return Database::unusable( 'database', 'PDO SQLite is not enabled', $number );
		}
		try {
			$db = $this->connect( $file, $readonly );
		} catch ( PDOException $failure ) {
			return Database::unusable( 'database', 'opening the generation failed', $number, $failure );
		}
		$planes = Database::inspect( $db, $token, $number );
		return is_wp_error( $planes ) ? $planes : [ $db, $planes ];
	}

	/**
	 * Require a protected existing directory or restore missing protection for live resolution.
	 *
	 * @param string        $directory Expected public folder.
	 * @param string[]|null $missing Missing protection files, or null for an absent directory.
	 * @param bool          $repair Whether repair is allowed.
	 * @param int           $number Recorded generation.
	 * @return \WP_Error|null A safe directory failure or null.
	 */
	private function check_protection( $directory, $missing, $repair, $number ) {
		if ( null === $missing ) {
			return Database::unusable( 'directory', 'the public storage folder is missing or incompatible', $number );
		}
		if ( [] === $missing ) {
			return null;
		}
		if ( ! $repair ) {
			return Database::unusable( 'directory', 'missing protection: ' . implode( ', ', $missing ), $number );
		}
		$result = Storage::protect( $directory, false, $missing );
		return is_wp_error( $result ) ? Database::unusable( 'directory', $result->get_error_data()['detail'], $number ) : null;
	}

	/**
	 * Extract the positive integer generation keys and recognized states from a valid record.
	 *
	 * @param mixed $record Saved site option.
	 * @return array|null Generation states, or null for a malformed record.
	 */
	private function generations( $record ) {
		if ( null === Storage::token( $record ) || ! is_array( $record['generations'] ?? null ) ) {
			return null;
		}
		foreach ( $record['generations'] as $number => $state ) {
			if ( ! is_int( $number ) || $number < 1 || ! in_array( $state, self::STATES, true ) ) {
				return null;
			}
		}
		return $record['generations'];
	}

	/**
	 * Identify a number only when it is present in the site's validated generation map.
	 *
	 * @param array|null $generations Validated map or null.
	 * @param mixed      $number Requested generation.
	 * @return int|null Recorded generation or null.
	 */
	private function known_number( $generations, $number ) {
		return is_int( $number ) && isset( $generations[ $number ] ) ? $number : null;
	}

	/**
	 * Identify the site's single live generation.
	 *
	 * @param mixed $record Saved site option.
	 * @return int|null Live number, or null if no unique live generation is recorded.
	 */
	private function live_number( $record ) {
		$live = array_keys( $this->generations( $record ) ?? [], 'live', true );
		return 1 === count( $live ) ? $live[0] : null;
	}

	/**
	 * Confirm another SQLite connection cannot obtain the held write lock.
	 *
	 * @param PDO    $db Newly provisioned generation connection.
	 * @param string $file Its validated path.
	 * @throws \Exception If locking cannot be confirmed.
	 */
	private function verify_locking( PDO $db, $file ) {
		Database::transaction( $db, true, function () use ( $file ) {
			$second = $this->connect( $file, false );
			// Without this, the refusal arrives only after the full busy timeout.
			$second->exec( 'PRAGMA busy_timeout = 0' );
			try {
				$second->exec( 'BEGIN IMMEDIATE' );
			} catch ( PDOException $failure ) {
				if ( Database::is_lock_error( $failure ) ) {
					return;
				}
				throw $failure;
			}
			$second->exec( 'ROLLBACK' );
			throw new \RuntimeException( 'the second connection acquired a write lock' );
		} );
	}

	/**
	 * Open a generation with SQLite creation disabled.
	 *
	 * @param string $path Existing generation file.
	 * @param bool   $readonly Whether to open read-only.
	 * @return PDO Connected generation.
	 * @throws PDOException If the database cannot be opened.
	 */
	protected function connect( string $path, bool $readonly ): PDO {
		return Database::connect( $path, $readonly );
	}

	/** @return string[] PDO drivers available in this PHP runtime. */
	protected function available_drivers(): array {
		return class_exists( PDO::class ) ? PDO::getAvailableDrivers() : [];
	}

	/** @return \WP_Error|null Safe missing-driver diagnostic or null. */
	private function driver_error() {
		return in_array( 'sqlite', $this->available_drivers(), true )
			? null
			: Database::error( 'environment', __( 'PDO SQLite must be enabled in PHP.', 'jet-ai-search' ), 'PDO SQLite driver is unavailable' );
	}

	/**
	 * Build a safe error for the failed provisioning attempt.
	 *
	 * @param string            $detail Underlying failure description.
	 * @param int|null          $number Reserved number, if one was saved.
	 * @param PDOException|null $exception Optional SQLite failure.
	 * @return \WP_Error Provisioning diagnostic.
	 */
	private function provision_error( $detail, $number = null, ?PDOException $exception = null ) {
		return Database::error( 'prepare', __( 'The SQLite generation could not be prepared.', 'jet-ai-search' ), $detail, $number, $exception );
	}
}
