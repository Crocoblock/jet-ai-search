<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Vector_Index\Registry;
use JET_AI_Search\Vector_Index\Target_Lifecycle;
use PHPUnit\Framework\Assert;

/** Temporary directories, SQLite inspection, and assertions shared by STORE-005 tests. */
class Sqlite_Fixture {

	const OPTION = 'jet_ai_search_sqlite_buckets';
	const ID = 'sqlite_buckets';
	const HTACCESS = "# Jet AI Search: deny all web access to this folder.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n";
	const INDEX = "<?php\n// Silence is golden.\n";

	/** @return string Create an isolated fixture directory. */
	public static function root() {
		$root = realpath( sys_get_temp_dir() ) . '/jet-sqlite-' . bin2hex( random_bytes( 8 ) );
		mkdir( $root, 0700 );
		return $root;
	}

	/** Remove only the supplied temporary tree, without following symlinks. */
	public static function remove( $path ) {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
		} elseif ( is_dir( $path ) ) {
			chmod( $path, 0700 );
			foreach ( new \FilesystemIterator( $path ) as $entry ) {
				self::remove( $entry->getPathname() );
			}
			rmdir( $path );
		}
	}

	/** @return array Hashes, modes and symlink targets for the given fixture tree. */
	public static function snapshot( $root ) {
		clearstatcache();
		$result = [];
		foreach ( new \FilesystemIterator( $root ) as $entry ) {
			$name = $entry->getFilename();
			$file = $entry->getPathname();
			$result[ $name ] = [ $entry->getPerms() & 0777 ];
			if ( $entry->isLink() ) {
				$result[ $name ][] = readlink( $file );
			} elseif ( $entry->isDir() ) {
				$result[ $name ][] = is_readable( $file ) && is_executable( $file ) ? self::snapshot( $file ) : [];
			} else {
				$result[ $name ][] = is_readable( $file ) ? hash_file( 'sha256', $file ) : null;
			}
		}
		ksort( $result );
		return $result;
	}

	/** @return Target_Lifecycle The registered SQLite adapter, or an explicit baseline failure. */
	public static function adapter() {
		$adapter = ( new Registry() )->get( self::ID );
		Assert::assertInstanceOf( Target_Lifecycle::class, $adapter, 'SQLite backend must register its target lifecycle' );
		return $adapter;
	}

	/** @return int Prepared identifier, optionally made live before returning. */
	public static function prepare( $adapter, $live = false ) {
		$target = $adapter->prepare_target();
		Assert::assertIsInt( $target, is_wp_error( $target ) ? $target->get_error_message() . ' ' . json_encode( $target->get_error_data() ) : '' );
		if ( $live ) {
			Assert::assertTrue( $adapter->activate_target( $target ) );
			update_option( Registry::ACTIVE_OPTION, self::ID );
		}
		return $target;
	}

	/** @return string File path for a recorded generation in the specified storage folder. */
	public static function path( $directory, $generation ) {
		return $directory . '/jet-ai-search-' . get_option( self::OPTION )['token'] . '-g' . $generation . '.sqlite';
	}

	/** @return \PDO Independent fixture connection to an existing generation. */
	public static function db( $file ) {
		Assert::assertFileExists( $file );
		$db = new \PDO( 'sqlite:' . $file, null, null, [ \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION ] );
		$db->exec( 'PRAGMA busy_timeout = 5000' );
		return $db;
	}

	/** @return array Exact fragment and membership rows, suitable for rollback comparisons. */
	public static function rows( \PDO $pdo ) {
		return [
			$pdo->query( 'SELECT * FROM fragments ORDER BY row_key' )->fetchAll( \PDO::FETCH_ASSOC ),
			$pdo->query( 'SELECT * FROM memberships ORDER BY fragment_row_key, plane_set' )->fetchAll( \PDO::FETCH_ASSOC ),
		];
	}

	/** @return array The stock contract representation after float32 rounding. */
	public static function exported( $id, array $set ) {
		return array_map( static function ( $fragment ) use ( $id ) {
			return [
				'post_id'    => $id,
				'post_title' => $fragment['post_title'],
				'post_url'   => $fragment['post_url'],
				'fragment'   => $fragment['fragment'],
				'source'     => $fragment['source'],
				'embedding'  => Vectors::f32_all( $fragment['embedding'] ),
			];
		}, $set );
	}

	/** Verify a complete post and exactly four memberships per fragment. */
	public static function holds( $index, \PDO $db, $id, array $set ) {
		$batch = $index->read_post_batch( $id - 1, 1 );
		Assert::assertIsArray( $batch );
		Assert::assertSame( self::exported( $id, $set ), $batch['posts'][ $id ] ?? null );
		$statement = $db->prepare( 'SELECT f.ordinal, m.plane_set FROM fragments f JOIN memberships m ON m.fragment_row_key = f.row_key WHERE f.post_id = ? ORDER BY f.ordinal, m.plane_set' );
		$statement->execute( [ $id ] );
		$expected = [];
		foreach ( array_keys( $set ) as $ordinal ) {
			foreach ( range( 0, 3 ) as $plane ) {
				$expected[] = [ $ordinal, $plane ];
			}
		}
		Assert::assertSame( $expected, $statement->fetchAll( \PDO::FETCH_NUM ) );
	}

	/** Assert safe text and the presence or absence of recorded and SQLite error details. */
	public static function error( $error, $generation, $sqlite = false, array $secrets = [] ) {
		Assert::assertInstanceOf( \WP_Error::class, $error );
		self::safe( $error->get_error_message(), $secrets );
		$data = $error->get_error_data();
		Assert::assertSame( self::ID, $data['backend'] );
		Assert::assertNotSame( '', trim( $data['detail'] ) );
		if ( null === $generation ) {
			Assert::assertArrayNotHasKey( 'generation', $data );
		} else {
			Assert::assertSame( $generation, $data['generation'] );
		}
		if ( $sqlite ) {
			Assert::assertIsInt( $data['sqlite_error']['code'] );
			Assert::assertNotSame( '', $data['sqlite_error']['message'] );
		} else {
			Assert::assertArrayNotHasKey( 'sqlite_error', $data );
		}
	}

	/** Verify that user-visible diagnostics omit storage and SQL internals. */
	public static function safe( $message, array $secrets = [] ) {
		Assert::assertNotSame( '', $message );
		$forbidden = array_merge( [ 'jet-ai-search-', 'SQLSTATE', 'SELECT ', 'INSERT INTO ', 'CREATE TABLE ' ], $secrets );
		$token = get_option( self::OPTION )['token'] ?? '';
		if ( preg_match( '/\A[0-9a-f]{32}\z/', $token ) ) {
			$forbidden[] = $token;
		}
		foreach ( $forbidden as $secret ) {
			Assert::assertStringNotContainsString( $secret, $message );
		}
	}
}
