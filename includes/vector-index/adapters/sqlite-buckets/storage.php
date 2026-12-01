<?php
namespace JET_AI_Search\Vector_Index\Adapters\Sqlite_Buckets;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Resolves the site's storage directory and owns the files created by the backend.
 */
class Storage {

	const OPTION = 'jet_ai_search_sqlite_buckets';

	private const PREFIX = 'jet-ai-search-';
	private const PROTECTION = [
		'.htaccess' => "# Jet AI Search: deny all web access to this folder.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
		'index.php' => "<?php\n// Silence is golden.\n",
	];

	/** @return mixed The site's saved record, or null when absent. */
	public static function record() {
		return get_option( self::OPTION, null );
	}

	/**
	 * Save a complete site record without autoloading it.
	 *
	 * @param array $record Site token and generation states.
	 * @return bool Whether WordPress saved the record.
	 */
	public static function save( array $record ) {
		return null === self::record()
			? add_option( self::OPTION, $record, '', false )
			: update_option( self::OPTION, $record, false );
	}

	/**
	 * Extract a safe site identifier before constructing any relative path.
	 *
	 * @param mixed $record Saved site option.
	 * @return string|null A valid token, or null.
	 */
	public static function token( $record ) {
		$token = is_array( $record ) ? ( $record['token'] ?? null ) : null;
		return is_string( $token ) && preg_match( '/\A[0-9a-f]{32}\z/', $token ) ? $token : null;
	}

	/**
	 * Validate the configured location in probe order, without filesystem writes.
	 *
	 * @param mixed $record Saved site option, or null when absent.
	 * @return array|\WP_Error Public-mode flag, base, and generation directory, or a safe diagnostic.
	 */
	public static function location( $record ) {
		clearstatcache( true );
		if ( ! defined( 'JET_AI_SEARCH_SQLITE_DIR' ) ) {
			return Database::error( 'location', __( 'Define JET_AI_SEARCH_SQLITE_DIR in wp-config.php as an absolute private directory path or public.', 'jet-ai-search' ), 'configuration constant is undefined' );
		}

		$configured = JET_AI_SEARCH_SQLITE_DIR;
		$public = 'public' === $configured;
		if ( ! $public && ( ! is_string( $configured ) || '' === $configured || false !== strpos( $configured, "\0" ) || ! @path_is_absolute( $configured ) ) ) {
			return Database::error( 'location', __( 'JET_AI_SEARCH_SQLITE_DIR must be an absolute directory path or public.', 'jet-ai-search' ), 'configuration value is invalid' );
		}

		$token = self::token( $record );
		$location = $public ? self::public_location( $token ) : self::private_location( $configured );
		if ( is_wp_error( $location ) ) {
			return $location;
		}
		if ( null !== $record && null === $token ) {
			return Database::error( 'record', __( 'The stored index identifier is invalid.', 'jet-ai-search' ), 'site token is missing or invalid' );
		}
		return $location;
	}

	/**
	 * Resolve a private directory and reject web-served roots and insufficient permissions.
	 *
	 * @param string $configured Absolute directory as written in the configuration.
	 * @return array|\WP_Error Validated private location or the first failure.
	 */
	private static function private_location( $configured ) {
		$directory = self::canonical_directory( $configured );
		if ( null === $directory ) {
			if ( self::excluded_by_open_basedir( $configured ) ) {
				return Database::error( 'location', __( 'PHP’s open_basedir restriction excludes the directory. Add the directory to open_basedir or use public.', 'jet-ai-search' ), 'realpath denied by open_basedir' );
			}
			return Database::error( 'location', __( 'The configured directory does not exist or cannot be resolved.', 'jet-ai-search' ), 'realpath did not return a directory' );
		}

		$uploads = wp_upload_dir( null, false );
		$roots = [
			[ $uploads['basedir'] ?? '', __( 'uploads directory', 'jet-ai-search' ) ],
			[ WP_CONTENT_DIR, __( 'content directory', 'jet-ai-search' ) ],
			[ ABSPATH, __( 'WordPress directory', 'jet-ai-search' ) ],
			[ $_SERVER['DOCUMENT_ROOT'] ?? '', __( 'document root', 'jet-ai-search' ) ],
		];
		$match = null;
		$depth = -1;
		foreach ( $roots as [ $path, $label ] ) {
			$root = self::canonical_directory( $path );
			if ( null !== $root && strlen( $root ) > $depth && self::is_within( $directory, $root ) ) {
				$match = $label;
				$depth = strlen( $root );
			}
		}
		if ( null !== $match ) {
			return Database::error( 'location', sprintf(
				/* translators: %s: kind of web-served directory. */
				__( 'The configured directory is web-served because it is in the %s. Choose a directory outside web-served locations or use public.', 'jet-ai-search' ),
				$match
			), 'private directory is under a web-served root' );
		}
		if ( ! self::can_write( $directory ) ) {
			return self::permission_error();
		}
		return [ 'public' => false, 'base' => $directory, 'directory' => $directory ];
	}

	/**
	 * Resolve the uploads base and check any existing site folder and protection.
	 *
	 * @param string|null $token Valid site token, if recorded.
	 * @return array|\WP_Error Validated public location or the first failure.
	 */
	private static function public_location( $token ) {
		$uploads = wp_upload_dir( null, false );
		$base = self::canonical_directory( $uploads['basedir'] ?? '' );
		if ( ! empty( $uploads['error'] ) || null === $base ) {
			return Database::error( 'location', __( 'The uploads directory is unavailable.', 'jet-ai-search' ), 'wp_upload_dir did not return a usable base directory' );
		}

		$directory = null === $token ? null : self::folder( $base, $token );
		$existing = null !== $directory && self::exists( $directory );
		$missing = null;
		if ( $existing ) {
			if ( is_link( $directory ) || ! is_dir( $directory ) ) {
				return self::folder_error();
			}
			$missing = self::protection( $directory );
			if ( is_wp_error( $missing ) ) {
				return $missing;
			}
		}
		if ( ! self::can_write( $existing ? $directory : $base ) ) {
			return self::permission_error();
		}
		return [ 'public' => true, 'base' => $base, 'directory' => $directory, 'missing_protection' => $missing ];
	}

	/**
	 * Check for missing protection files without following links or opening non-regular files.
	 *
	 * @param string $directory Existing public folder.
	 * @return string[]|\WP_Error Missing fixed filenames, or an incompatible-file error.
	 */
	public static function protection( $directory ) {
		$missing = [];
		foreach ( self::PROTECTION as $name => $bytes ) {
			$path = $directory . '/' . $name;
			if ( ! self::exists( $path ) ) {
				$missing[] = $name;
				continue;
			}
			if ( is_link( $path ) || ! is_file( $path ) || $bytes !== @file_get_contents( $path, false, null, 0, strlen( $bytes ) + 1 ) ) {
				return Database::error( 'location', sprintf(
					/* translators: %s: .htaccess or index.php. */
					__( 'The directory protection file %s is incompatible. Delete it so the plugin can recreate it.', 'jet-ai-search' ),
					$name
				), 'protection path is not a regular file with the expected bytes: ' . $name );
			}
		}
		return $missing;
	}

	/**
	 * Create a protected public folder if allowed, or repair missing files in an existing folder.
	 *
	 * @param string        $directory Expected public folder.
	 * @param bool          $create_folder Whether provisioning can create the folder.
	 * @param string[]|null $missing Protection paths already checked by location validation.
	 * @return true|\WP_Error Success or a safe filesystem failure.
	 */
	public static function protect( $directory, $create_folder, $missing = null ) {
		if ( $create_folder && ! self::exists( $directory ) ) {
			$umask = umask( 0077 );
			try {
				@mkdir( $directory, 0700 );
			} finally {
				umask( $umask );
			}
			clearstatcache( true, $directory );
		}
		if ( is_link( $directory ) || ! is_dir( $directory ) ) {
			return self::folder_error();
		}
		if ( ! self::can_write( $directory ) ) {
			return self::permission_error();
		}

		$missing = $missing ?? self::protection( $directory );
		if ( is_wp_error( $missing ) ) {
			return $missing;
		}
		foreach ( $missing as $name ) {
			if ( ! self::create_file( $directory . '/' . $name, self::PROTECTION[ $name ] ) ) {
				// A simultaneous resolution may have restored the same file first.
				$check = self::protection( $directory );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				if ( in_array( $name, $check, true ) ) {
					return Database::error( 'location', sprintf(
						/* translators: %s: .htaccess or index.php. */
						__( 'The directory protection file %s could not be created.', 'jet-ai-search' ),
						$name
					), 'exclusive protection file write failed: ' . $name );
				}
			}
		}
		return true;
	}

	/**
	 * Create a new owner-only file without opening an existing path, including a symlink.
	 *
	 * @param string $path Trusted storage path.
	 * @param string $bytes Optional content, empty for a new database.
	 * @return bool Whether the file was created and its content fully written.
	 */
	public static function create_file( $path, $bytes = '' ) {
		// fopen creates with mode 0666 before applying the umask. Limit access from the first open.
		$umask = umask( 0077 );
		try {
			$file = @fopen( $path, 'xb' );
		} finally {
			umask( $umask );
		}
		if ( false === $file ) {
			return false;
		}
		try {
			return '' === $bytes || strlen( $bytes ) === @fwrite( $file, $bytes );
		} finally {
			fclose( $file );
			clearstatcache( true, $path );
		}
	}

	/**
	 * Build the site's public folder from a canonical uploads base and validated token.
	 *
	 * @param string $base Canonical uploads base.
	 * @param string $token Validated site token.
	 * @return string Site folder.
	 */
	public static function folder( $base, $token ) {
		return rtrim( $base, '/' ) . '/' . self::PREFIX . $token;
	}

	/**
	 * Build a generation filename from previously validated components.
	 *
	 * @param string $directory Validated storage directory.
	 * @param string $token Validated site token.
	 * @param int    $number Positive generation number.
	 * @return string Expected generation filename.
	 */
	public static function file( $directory, $token, $number ) {
		return rtrim( $directory, '/' ) . '/' . self::PREFIX . $token . '-g' . $number . '.sqlite';
	}

	/**
	 * Test whether a path is occupied, including a dangling symbolic link.
	 *
	 * @param string $path Storage entry to check.
	 * @return bool Whether anything exists at the path.
	 */
	public static function exists( $path ) {
		return @is_link( $path ) || @file_exists( $path );
	}

	/**
	 * Resolve a local directory or return null for an unavailable location.
	 *
	 * @param mixed $path Configured or WordPress-supplied path.
	 * @return string|null Normalized canonical path.
	 */
	private static function canonical_directory( $path ) {
		if ( ! is_string( $path ) || '' === $path || false !== strpos( $path, "\0" ) ) {
			return null;
		}
		$resolved = @realpath( $path );
		return false !== $resolved && @is_dir( $resolved ) ? wp_normalize_path( $resolved ) : null;
	}

	/**
	 * Compare equal or descendant paths on a directory boundary.
	 *
	 * @param string $path Candidate directory.
	 * @param string $root Directory to compare.
	 * @return bool Whether the candidate is inside or equal to the root.
	 */
	private static function is_within( $path, $root ) {
		$path = rtrim( wp_normalize_path( $path ), '/' );
		$root = rtrim( wp_normalize_path( $root ), '/' );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$path = strtolower( $path );
			$root = strtolower( $root );
		}
		return $path === $root || 0 === strpos( $path, $root . '/' );
	}

	/**
	 * Diagnose open_basedir when PHP cannot canonicalize the configured directory.
	 *
	 * @param string $configured Directory as written, before symlink resolution.
	 * @return bool Whether all nonempty open_basedir entries exclude the path.
	 */
	private static function excluded_by_open_basedir( $configured ) {
		$entries = array_filter( explode( PATH_SEPARATOR, (string) ini_get( 'open_basedir' ) ), 'strlen' );
		foreach ( $entries as $entry ) {
			if ( self::is_within( $configured, $entry ) ) {
				return false;
			}
		}
		return ! empty( $entries );
	}

	/**
	 * Check actual PHP permissions on an existing directory.
	 *
	 * @param string $directory Directory the runtime needs to write and traverse.
	 * @return bool Whether the required permissions are present.
	 */
	private static function can_write( $directory ) {
		return @is_writable( $directory ) && @is_executable( $directory );
	}

	/** @return \WP_Error Safe diagnostic for a missing or invalid public storage folder. */
	private static function folder_error() {
		return Database::error( 'location', __( 'The storage folder is not a regular directory.', 'jet-ai-search' ), 'public storage folder is absent, a symlink, or not a directory' );
	}

	/** @return \WP_Error Safe diagnostic for an unwritable or untraversable directory. */
	private static function permission_error() {
		return Database::error( 'location', __( 'PHP needs write and execute (traverse) permission on the storage directory.', 'jet-ai-search' ), 'PHP cannot write to or traverse the storage location' );
	}
}
