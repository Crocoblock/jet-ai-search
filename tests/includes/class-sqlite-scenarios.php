<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Vector_Index\Registry;
use PHPUnit\Framework\Assert as A;

/** WordPress-backed probe, filesystem and lifecycle cases for STORE-005. */
class Sqlite_Scenarios {

	/** @var string Case identifier. */
	protected $mode;
	/** @var string Owned temporary fixture root. */
	protected $root;
	/** @var string[] Optional worker parameters. */
	protected $args;
	/** @var string Directory used in private mode. */
	protected $private;
	/** @var string Uploads basedir supplied by the WordPress filter. */
	protected $uploads;
	/** @var mixed Configured directory value for this process. */
	protected $configuration;
	/** @var string[] Additional fixture paths to remove. */
	protected $cleanup = [];

	/** Initialize a fresh request or connect to the parent case's filesystem. */
	public function __construct( string $mode, string $root, array $args ) {
		$this->mode = $mode;
		$this->root = $root;
		$this->args = $args;
		$this->private = $root . '/private';
		$this->uploads = $root . '/uploads';
		$this->configuration = $this->private;
		foreach ( [ $this->private, $this->uploads, $root . '/moved' ] as $directory ) {
			if ( ! is_dir( $directory ) ) {
				mkdir( $directory, 0700 );
			}
		}
	}

	/** @return mixed Run the selected case and restore site options and fixtures. */
	public function run() {
		if ( str_starts_with( $this->mode, 'worker-' ) ) {
			$this->configure();
			return $this->worker();
		}
		delete_option( Sqlite_Fixture::OPTION );
		delete_option( Registry::ACTIVE_OPTION );
		$_SERVER['DOCUMENT_ROOT'] = '';
		try {
			$this->fixture_configuration();
			$this->configure();
			$result = $this->scenario();
			return $result ?? true;
		} finally {
			delete_option( Sqlite_Fixture::OPTION );
			delete_option( Registry::ACTIVE_OPTION );
			foreach ( $this->cleanup as $path ) {
				Sqlite_Fixture::remove( $path );
			}
		}
	}

	/** Define WordPress's constant once for this request and redirect uploads to owned fixtures. */
	protected function configure() {
		if ( null !== $this->configuration ) {
			define( 'JET_AI_SEARCH_SQLITE_DIR', $this->configuration );
		}
		add_filter( 'upload_dir', function ( $upload ) {
			$upload['basedir'] = $this->uploads;
			$upload['baseurl'] = 'http://example.test/media';
			$upload['subdir'] = '/2099/12';
			$upload['path'] = $this->uploads . $upload['subdir'];
			$upload['url'] = $upload['baseurl'] . $upload['subdir'];
			$upload['error'] = false;
			return $upload;
		} );
	}

	/** Select the path, permissions, and symlinks needed before the constant is defined. */
	private function fixture_configuration() {
		if ( preg_match( '/probe-public|probe-uploads|probe-folder|^protected$|^protection-|^http$|relocation-public/', $this->mode ) ) {
			$this->configuration = 'public';
		}
		if ( str_starts_with( $this->mode, 'canonical-' ) ) {
			$this->canonical_fixture( substr( $this->mode, 10 ) );
		}
		switch ( $this->mode ) {
			case 'probe-undefined':
				$this->configuration = null;
				break;
			case 'probe-empty':
				$this->configuration = '';
				break;
			case 'probe-number':
				$this->configuration = 123;
				break;
			case 'probe-relative':
				$this->configuration = 'relative/dir';
				break;
			case 'probe-absent':
				$this->configuration = $this->root . '/absent';
				break;
			case 'probe-file':
				$this->configuration = $this->root . '/plain';
				file_put_contents( $this->configuration, 'fixture' );
				break;
			case 'probe-no-write':
				chmod( $this->private, 0500 );
				break;
			case 'probe-no-execute':
				chmod( $this->private, 0600 );
				break;
			case 'probe-uploads-missing':
				$this->uploads .= '/missing';
				break;
			case 'probe-uploads-no-write':
				chmod( $this->uploads, 0500 );
				break;
			case 'probe-folder-file':
			case 'probe-folder-link':
				$folder = $this->seed_public_record();
				if ( 'probe-folder-link' === $this->mode ) {
					symlink( $this->private, $folder );
				} else {
					file_put_contents( $folder, 'fixture' );
				}
				break;
			case 'probe-invalid-token':
				update_option( Sqlite_Fixture::OPTION, [ 'token' => '../escape', 'generations' => [] ] );
				break;
			case 'open-basedir-outside':
				$this->configuration = '/';
				break;
			case 'open-basedir-inside':
			case 'open-basedir-unset':
				$this->configuration = $this->root . '/nonexistent';
				break;
			case 'failure-boundary':
				$this->configuration = ABSPATH;
				break;
			case 'damage-live-empty-location':
			case 'damage-live-other-generation':
			case 'damage-staging-empty-location':
			case 'damage-staging-other-generation':
			case 'relocation-copy':
			case 'relocation-alias':
				$this->setup_relocation();
				break;
		}
	}

	/** Set up canonical web roots and overlapping comparisons without using an installed site. */
	private function canonical_fixture( $case ) {
		$word = rtrim( ABSPATH, '/' ) . '/jet-sqlite-fixture-' . basename( $this->root );
		$content = WP_CONTENT_DIR . '/' . basename( $word );
		$this->uploads = $content . '/uploads';
		mkdir( $word, 0700 );
		mkdir( $content, 0700 );
		mkdir( $this->uploads, 0700 );
		$this->cleanup = [ $word, $content ];
		$_SERVER['DOCUMENT_ROOT'] = ABSPATH;
		switch ( $case ) {
			case 'wordpress':
				$this->configuration = ABSPATH;
				break;
			case 'wordpress-child':
				$this->configuration = $word;
				break;
			case 'content':
				$this->configuration = $content;
				break;
			case 'uploads':
				$this->configuration = $this->uploads . '/child';
				mkdir( $this->configuration );
				break;
			case 'docroot':
			case 'docroot-nested':
				$_SERVER['DOCUMENT_ROOT'] = 'docroot' === $case ? $this->root : $this->uploads . '/docroot';
				$this->configuration = $_SERVER['DOCUMENT_ROOT'] . '/child';
				mkdir( $this->configuration, 0700, true );
				break;
			case 'link-inside':
			case 'link-outside':
				$this->configuration = $this->root . '/alias';
				symlink( 'link-inside' === $case ? $word : $this->private, $this->configuration );
				break;
			case 'parent':
				$this->configuration = dirname( rtrim( ABSPATH, '/' ) );
				$_SERVER['DOCUMENT_ROOT'] = '';
				break;
			case 'equal':
				$this->uploads = $this->root . '/uploads-alias';
				symlink( WP_CONTENT_DIR, $this->uploads );
				$this->configuration = WP_CONTENT_DIR;
				break;
		}
	}

	/** @return string Public fixture path for a known, valid site token. */
	private function seed_public_record() {
		$token = str_repeat( 'a', 32 );
		update_option( Sqlite_Fixture::OPTION, [ 'token' => $token, 'generations' => [] ] );
		return $this->uploads . '/jet-ai-search-' . $token;
	}

	/** Dispatch filesystem and lifecycle cases after selecting the storage mode. */
	protected function scenario() {
		if ( preg_match( '/^probe-|^canonical-|^open-basedir-/', $this->mode ) ) {
			$this->probe_case();
			return;
		}
		if ( str_starts_with( $this->mode, 'damage-' ) ) {
			$this->damage_case();
			return;
		}
		if ( 'protection-staging' === $this->mode ) {
			$this->staging_protection();
			return;
		}
		if ( str_starts_with( $this->mode, 'protection-' ) ) {
			$this->protection_case();
			return;
		}
		switch ( $this->mode ) {
			case 'lifecycle':
				$this->lifecycle();
				break;
			case 'protected':
				$this->protected_folder();
				break;
			case 'failure-boundary':
				$this->failure_boundary();
				break;
			case 'activation':
				$this->activation();
				break;
			case 'older-files':
				$this->older_files();
				break;
			case 'relocation-copy':
			case 'relocation-alias':
			case 'relocation-public':
				$this->relocation();
				break;
			case 'http':
				return $this->http_fixture();
			default:
				throw new \LogicException( 'Unrecognized SQLite test scenario ' . $this->mode );
		}
	}

	/** Check all probe variants against the order, reasons and read-only contract. */
	private function probe_case() {
		$adapter = Sqlite_Fixture::adapter();
		$options = $this->options();
		$before = Sqlite_Fixture::snapshot( $this->root );
		if ( str_starts_with( $this->mode, 'open-basedir-' ) && 'open-basedir-unset' !== $this->mode ) {
			// The test bootstrap loads the plugin from its repository, outside the core checkout.
			foreach ( [ 'Storage', 'Database', 'Planes', 'Index' ] as $class ) {
				class_exists( 'JET_AI_Search\\Vector_Index\\Adapters\\Sqlite_Buckets\\' . $class );
			}
			// Load lazily evaluated assertions before restricting filesystem access.
			A::assertNotFalse( true );
			A::assertFalse( false );
			A::assertSame( '', '' );
			A::assertNotSame( '', 'x' );
			A::assertStringContainsString( 'x', 'x' );
			A::assertStringNotContainsString( 'x', 'y' );
			A::assertMatchesRegularExpression( '/x/', 'x' );
			A::assertNotFalse( ini_set( 'open_basedir', ABSPATH . PATH_SEPARATOR . dirname( $this->root ) ) );
		}
		$probe = $adapter->probe();
		if ( in_array( $this->mode, [ 'probe-private', 'probe-public', 'canonical-link-outside', 'canonical-parent' ], true ) ) {
			A::assertSame( [ 'supported' => true, 'reason' => '' ], $probe );
		} else {
			$expected = [
				'probe-undefined' => 'wp-config.php', 'probe-empty' => 'absolute directory path',
				'probe-number' => 'absolute directory path', 'probe-relative' => 'absolute directory path',
				'probe-absent' => 'does not exist or cannot be resolved', 'probe-file' => 'does not exist or cannot be resolved',
				'probe-no-write' => 'write and execute', 'probe-no-execute' => 'write and execute',
				'probe-uploads-missing' => 'uploads directory is unavailable', 'probe-folder-file' => 'regular directory',
				'probe-folder-link' => 'regular directory', 'probe-uploads-no-write' => 'write and execute',
				'probe-invalid-token' => 'stored index identifier is invalid',
				'canonical-wordpress' => 'WordPress directory', 'canonical-wordpress-child' => 'WordPress directory',
				'canonical-content' => 'content directory', 'canonical-uploads' => 'uploads directory',
				'canonical-docroot' => 'document root', 'canonical-docroot-nested' => 'document root',
				'canonical-link-inside' => 'WordPress directory', 'canonical-equal' => 'uploads directory',
				'open-basedir-outside' => 'open_basedir', 'open-basedir-inside' => 'does not exist or cannot be resolved',
				'open-basedir-unset' => 'does not exist or cannot be resolved',
			];
			A::assertFalse( $probe['supported'] );
			A::assertStringContainsString( $expected[ $this->mode ], $probe['reason'] );
			if ( 'open-basedir-outside' === $this->mode ) {
				A::assertMatchesRegularExpression( '/add .*open_basedir.*or use public/i', $probe['reason'] );
			} elseif ( str_starts_with( $this->mode, 'open-basedir-' ) ) {
				A::assertStringNotContainsString( 'open_basedir', $probe['reason'] );
			}
			Sqlite_Fixture::safe( $probe['reason'], [ $this->root, ABSPATH ] );
		}
		A::assertSame( $before, Sqlite_Fixture::snapshot( $this->root ) );
		A::assertSame( $options, $this->options() );
	}

	/** @return array Authoritative plugin option bytes, including non-autoloaded values. */
	private function options() {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name = %s ORDER BY option_name", $wpdb->esc_like( 'jet_ai_search' ) . '%', 'jet-ai-search' ),
			ARRAY_A
		);
	}

	/** Verify generation metadata, secure file mode, persisted projections and an unchanged stock index. */
	private function lifecycle() {
		$adapter = Sqlite_Fixture::adapter();
		$stock = $this->stock();
		$source = $stock->read_post_batch( 0, 10 );
		$mask = umask( 0000 );
		try {
			$n = Sqlite_Fixture::prepare( $adapter );
		} finally {
			umask( $mask );
		}
		$record = get_option( Sqlite_Fixture::OPTION );
		A::assertMatchesRegularExpression( '/\A[0-9a-f]{32}\z/', $record['token'] );
		A::assertSame( [ $n => 'staging' ], $record['generations'] );
		A::assertArrayNotHasKey( Sqlite_Fixture::OPTION, wp_load_alloptions() );
		$file = Sqlite_Fixture::path( $this->private, $n );
		A::assertSame( 0600, fileperms( $file ) & 0777 );
		$db = Sqlite_Fixture::db( $file );
		A::assertSame( 'wal', $db->query( 'PRAGMA journal_mode' )->fetchColumn() );
		$metadata = $db->query( 'SELECT schema_version, embedding_model, dimension, projection_version, plane_sets, planes_per_set, site_token, generation FROM metadata' )->fetch( \PDO::FETCH_NUM );
		A::assertSame( [ 1, 'text-embedding-3-small', 1536, 1, 4, 12, $record['token'], $n ], $metadata );
		A::assertSame( [ [], [] ], Sqlite_Fixture::rows( $db ) );
		$indexes = [
			'fragments' => [ [ [ 'post_id', 'ordinal' ], 1 ] ],
			'memberships' => [
				[ [ 'plane_set', 'bucket_code', 'fragment_row_key' ], 1 ],
				[ [ 'plane_set', 'bucket_code', 'post_type', 'fragment_row_key' ], 0 ],
			],
		];
		foreach ( $indexes as $table => $required ) {
			$actual = [];
			foreach ( $db->query( "PRAGMA index_list($table)" )->fetchAll( \PDO::FETCH_ASSOC ) as $index ) {
				$columns = $db->query( 'PRAGMA index_info(' . $db->quote( $index['name'] ) . ')' )->fetchAll( \PDO::FETCH_ASSOC );
				$actual[] = [ array_column( $columns, 'name' ), $index['unique'] ];
			}
			foreach ( $required as $index ) {
				A::assertContains( $index, $actual );
			}
			if ( 'memberships' === $table ) {
				A::assertContains( 'fragment_row_key', array_map( static function ( $row ) { return $row[0][0]; }, $actual ) );
			}
		}
		$foreign = $db->query( 'PRAGMA foreign_key_list(memberships)' )->fetch( \PDO::FETCH_ASSOC );
		A::assertSame( [ 'fragments', 'fragment_row_key', 'row_key', 'CASCADE' ], [ $foreign['table'], $foreign['from'], $foreign['to'], $foreign['on_delete'] ] );
		$planes = $db->query( 'SELECT * FROM planes ORDER BY plane_set, plane_index' )->fetchAll( \PDO::FETCH_ASSOC );
		A::assertCount( 48, $planes );
		$values = [];
		foreach ( $planes as $i => $plane ) {
			A::assertSame( [ intdiv( $i, 12 ), $i % 12 ], [ $plane['plane_set'], $plane['plane_index'] ] );
			A::assertSame( 6144, strlen( $plane['coordinates'] ) );
			$coordinates = unpack( 'g*', $plane['coordinates'] );
			A::assertEqualsWithDelta( 1.0, sqrt( array_sum( array_map( static function ( $v ) { return $v * $v; }, $coordinates ) ) ), 1.0e-5 );
			foreach ( $coordinates as $value ) {
				$values[] = $value * sqrt( 1536 );
			}
		}
		$mean = array_sum( $values ) / count( $values );
		$sum2 = $sum4 = 0.0;
		foreach ( $values as $value ) {
			$square = ( $value - $mean ) ** 2;
			$sum2 += $square;
			$sum4 += $square ** 2;
		}
		$variance = $sum2 / count( $values );
		A::assertEqualsWithDelta( 0.0, $mean, 0.05 );
		A::assertEqualsWithDelta( 1.0, sqrt( $variance ), 0.05 );
		A::assertEqualsWithDelta( 0.0, $sum4 / count( $values ) / ( $variance ** 2 ) - 3, 0.2 );
		A::assertSame( 'ready', $adapter->get_target_status( $n )['status'] );
		$index = $adapter->get_target_index( $n );
		A::assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 1000, 10 ) ) );
		A::assertSame( 1000, $db->query( 'SELECT COUNT(*) FROM fragments' )->fetchColumn() );
		A::assertSame( 'ready', $adapter->get_target_status( $n )['status'] );
		$second = Sqlite_Fixture::prepare( $adapter );
		A::assertGreaterThan( $n, $second );
		$other = Sqlite_Fixture::db( Sqlite_Fixture::path( $this->private, $second ) );
		A::assertNotSame( array_column( $planes, 'coordinates' ), $other->query( 'SELECT coordinates FROM planes ORDER BY plane_set, plane_index' )->fetchAll( \PDO::FETCH_COLUMN ) );
		A::assertSame( 'mysql_scan', get_option( Registry::ACTIVE_OPTION ) );
		A::assertSame( $source, $stock->read_post_batch( 0, 10 ) );
	}

	/** @return object Seed the disposable WordPress database with stock fragments of two types. */
	protected function stock() {
		update_option( Registry::ACTIVE_OPTION, 'mysql_scan' );
		$stock = ( new Registry() )->resolve();
		A::assertTrue( $stock->clear() );
		A::assertTrue( $stock->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 11 ) ) );
		A::assertTrue( $stock->replace_post_fragments( 12, Vectors::set( 12, 'page', 1, 12 ) ) );
		return $stock;
	}

	/** Verify new public folders and refuse unsafe pre-existing paths without writing through them. */
	private function protected_folder() {
		$adapter = Sqlite_Fixture::adapter();
		$mask = umask( 0000 );
		try {
			$n = Sqlite_Fixture::prepare( $adapter );
		} finally {
			umask( $mask );
		}
		$token = get_option( Sqlite_Fixture::OPTION )['token'];
		$folder = $this->uploads . '/jet-ai-search-' . $token;
		A::assertSame( 0700, fileperms( $folder ) & 0777 );
		A::assertSame( [ basename( $folder ) ], array_keys( Sqlite_Fixture::snapshot( $this->uploads ) ) );
		$basename = basename( Sqlite_Fixture::path( $folder, $n ) );
		A::assertFileExists( $folder . '/' . $basename );
		foreach ( array_keys( Sqlite_Fixture::snapshot( $folder ) ) as $name ) {
			A::assertContains( $name, [ '.htaccess', 'index.php', $basename, $basename . '-wal', $basename . '-shm' ] );
		}
		foreach ( [ '.htaccess' => Sqlite_Fixture::HTACCESS, 'index.php' => Sqlite_Fixture::INDEX ] as $file => $bytes ) {
			A::assertTrue( is_file( $folder . '/' . $file ) && ! is_link( $folder . '/' . $file ) );
			A::assertSame( $bytes, file_get_contents( $folder . '/' . $file ) );
		}
		ob_start();
		include $folder . '/index.php';
		A::assertSame( '', ob_get_clean() );

		$folder = $this->seed_public_record();
		$external = $this->private . '/outside';
		file_put_contents( $external, 'external bytes' );
		symlink( $this->private, $folder );
		foreach ( [ 'folder-link', 'htaccess', 'index-link' ] as $condition ) {
			$before = Sqlite_Fixture::snapshot( $this->root );
			Sqlite_Fixture::error( $adapter->prepare_target(), null, false, [ $this->root ] );
			A::assertSame( [], get_option( Sqlite_Fixture::OPTION )['generations'] );
			A::assertSame( $before, Sqlite_Fixture::snapshot( $this->root ) );
			if ( 'folder-link' === $condition ) {
				unlink( $folder );
				mkdir( $folder );
				file_put_contents( $folder . '/.htaccess', 'external override' );
			} elseif ( 'htaccess' === $condition ) {
				unlink( $folder . '/.htaccess' );
				symlink( $external, $folder . '/index.php' );
			}
		}
	}

	/** Refuse a web-served private path without modifying the selection or stock index. */
	private function failure_boundary() {
		$adapter = Sqlite_Fixture::adapter();
		$stock = $this->stock();
		$source = $stock->read_post_batch( 0, 10 );
		Sqlite_Fixture::error( $adapter->prepare_target(), null, false, [ ABSPATH ] );
		A::assertFalse( get_option( Sqlite_Fixture::OPTION ) );
		A::assertSame( 'mysql_scan', get_option( Registry::ACTIVE_OPTION ) );
		A::assertSame( $source, $stock->read_post_batch( 0, 10 ) );
	}

	/** Check activation refusal, option-save failure, and a one-record state change. */
	private function activation() {
		$adapter = Sqlite_Fixture::adapter();
		$live = Sqlite_Fixture::prepare( $adapter, true );
		$index = $adapter->create_index();
		A::assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 10 ) ) );
		unset( $index );
		$old = Sqlite_Fixture::prepare( $adapter );
		$record = get_option( Sqlite_Fixture::OPTION );
		$file = Sqlite_Fixture::path( $this->private, $old + 1 );
		file_put_contents( $file, 'preexisting' );
		$option_filter = static function ( $value ) use ( $old, $file ) {
			if ( ( $value['generations'][ $old + 2 ] ?? '' ) === 'provisioning' ) {
				file_put_contents( dirname( $file ) . '/' . preg_replace( '/-g[0-9]+\.sqlite\z/', '-g' . ( $old + 2 ) . '.sqlite', basename( $file ) ), 'collision after reservation' );
			}
			return $value;
		};
		add_filter( 'pre_update_option_' . Sqlite_Fixture::OPTION, $option_filter );
		$failed = $adapter->prepare_target();
		remove_filter( 'pre_update_option_' . Sqlite_Fixture::OPTION, $option_filter );
		Sqlite_Fixture::error( $failed, $old + 2, false, [ $this->root ] );
		A::assertSame( 'preexisting', file_get_contents( $file ) );
		$record = get_option( Sqlite_Fixture::OPTION );
		A::assertSame( 'failed', $record['generations'][ $old + 2 ] );
		A::assertSame( 'ready', $adapter->get_target_status( $old )['status'] );
		Sqlite_Fixture::error( $adapter->activate_target( $old ), $old );
		A::assertSame( $record, get_option( Sqlite_Fixture::OPTION ) );

		$target = Sqlite_Fixture::prepare( $adapter );
		A::assertGreaterThan( $old + 2, $target );
		$index = $adapter->get_target_index( $target );
		A::assertTrue( $index->replace_post_fragments( 20, Vectors::set( 20, 'page', 1, 20 ) ) );
		unset( $index );
		$record = get_option( Sqlite_Fixture::OPTION );
		$reject = static function ( $new, $old ) { return $old; };
		add_filter( 'pre_update_option_' . Sqlite_Fixture::OPTION, $reject, 10, 2 );
		Sqlite_Fixture::error( $adapter->activate_target( $target ), $target );
		remove_filter( 'pre_update_option_' . Sqlite_Fixture::OPTION, $reject, 10 );
		A::assertSame( $record, get_option( Sqlite_Fixture::OPTION ) );
		$live_file = Sqlite_Fixture::path( $this->private, $live );
		$hash = hash_file( 'sha256', $live_file );
		update_option( Registry::ACTIVE_OPTION, 'mysql_scan' );
		A::assertTrue( $adapter->activate_target( $target ) );
		A::assertSame( 'mysql_scan', get_option( Registry::ACTIVE_OPTION ) );
		$record['generations'][ $live ] = 'retired';
		$record['generations'][ $target ] = 'live';
		A::assertSame( $record, get_option( Sqlite_Fixture::OPTION ) );
		update_option( Registry::ACTIVE_OPTION, Sqlite_Fixture::ID );
		$index = ( new Registry() )->resolve();
		A::assertSame( [ 'page' => 1 ], $index->count_indexed_posts_by_type() );
		A::assertTrue( $index->replace_post_fragments( 30, Vectors::set( 30, 'page', 1, 30 ) ) );
		A::assertSame( $hash, hash_file( 'sha256', $live_file ) );
	}

	/** Provision a new empty generation while retaining earlier populated files byte for byte. */
	private function older_files() {
		$adapter = Sqlite_Fixture::adapter();
		$first = Sqlite_Fixture::prepare( $adapter, true );
		A::assertTrue( $adapter->create_index()->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 10 ) ) );
		Sqlite_Fixture::prepare( $adapter, true );
		$staging = Sqlite_Fixture::prepare( $adapter );
		A::assertTrue( $adapter->get_target_index( $staging )->replace_post_fragments( 20, Vectors::set( 20, 'post', 1, 20 ) ) );
		update_option( Registry::ACTIVE_OPTION, 'mysql_scan' );
		$record = get_option( Sqlite_Fixture::OPTION );
		$paths = [ Sqlite_Fixture::path( $this->private, $first ), Sqlite_Fixture::path( $this->private, $staging ) ];
		$hashes = array_map( static function ( $path ) { return hash_file( 'sha256', $path ); }, $paths );
		$next = Sqlite_Fixture::prepare( $adapter );
		A::assertGreaterThan( $staging, $next );
		A::assertSame( [], $adapter->get_target_index( $next )->count_indexed_posts_by_type() );
		$record['generations'][ $next ] = 'staging';
		A::assertSame( $record, get_option( Sqlite_Fixture::OPTION ) );
		A::assertSame( $hashes, array_map( static function ( $path ) { return hash_file( 'sha256', $path ); }, $paths ) );
	}

	/** Return one populated live or staging generation and the corresponding SQLite filename. */
	protected function populated( $adapter, $live = true ) {
		$n = Sqlite_Fixture::prepare( $adapter, $live );
		$index = $live ? $adapter->create_index() : $adapter->get_target_index( $n );
		A::assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 10 ) ) );
		$directory = 'public' === $this->configuration ? $this->uploads . '/jet-ai-search-' . get_option( Sqlite_Fixture::OPTION )['token'] : $this->configuration;
		return [ $n, Sqlite_Fixture::path( $directory, $n ) ];
	}

	/** Assert all strategy operations fail without creating a generation file. */
	protected function all_fail( $index, $number, $part, $sqlite = false ) {
		$results = [
			$index->count_indexed_posts_by_type(),
			$index->read_post_batch( 0, 10 ),
			$index->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 10 ) ),
			$index->delete_post( 10 ),
			$index->clear(),
			$index->search( Vectors::make( 10 ) ),
		];
		foreach ( $results as $error ) {
			Sqlite_Fixture::error( $error, $number, $sqlite, [ $this->root ] );
			A::assertStringContainsString( $part, $error->get_error_message() );
		}
	}

	/** Check ordered live and readiness failures using actual filesystem and schema damage. */
	private function damage_case() {
		[ , $state, $damage ] = explode( '-', $this->mode, 3 );
		$live = 'live' === $state;
		$adapter = Sqlite_Fixture::adapter();
		if ( in_array( $damage, [ 'empty-location', 'other-generation' ], true ) ) {
			[ $n, $file ] = json_decode( file_get_contents( $this->root . '/initial.json' ), true );
			$file = Sqlite_Fixture::path( $this->configuration, $n );
		} else {
			[ $n, $file ] = $this->populated( $adapter, $live );
		}
		$expected = 'file';
		$number = $n;
		switch ( $damage ) {
			case 'record':
			case 'provisioning':
			case 'failed':
				$expected = 'record';
				$record = get_option( Sqlite_Fixture::OPTION );
				if ( 'record' === $damage ) {
					unset( $record['generations'][ $n ] );
				} else {
					$record['generations'][ $n ] = $damage;
				}
				$number = $live || 'record' === $damage ? null : $n;
				update_option( Sqlite_Fixture::OPTION, $record );
				break;
			case 'deleted':
				unlink( $file );
				break;
			case 'symlink':
				$copy = $this->root . '/copy.sqlite';
				rename( $file, $copy );
				symlink( $copy, $file );
				break;
			case 'unreadable':
				chmod( $file, 0200 );
				break;
			case 'database':
				$expected = 'database';
				file_put_contents( $file, 'this is not a database' );
				break;
			case 'empty-location':
			case 'other-generation':
				break;
			default:
				$statements = [
					'journal' => [ 'database', 'PRAGMA journal_mode = DELETE' ],
					'table' => [ 'database', 'DROP TABLE memberships' ],
					'index' => [ 'database', 'DROP INDEX memberships_fragment' ],
					'schema-version' => [ 'metadata', 'UPDATE metadata SET schema_version = 2' ],
					'model' => [ 'metadata', "UPDATE metadata SET embedding_model = 'other-model'" ],
					'dimension' => [ 'metadata', 'UPDATE metadata SET dimension = 1024' ],
					'projection' => [ 'metadata', 'UPDATE metadata SET projection_version = 2' ],
					'token' => [ 'metadata', "UPDATE metadata SET site_token = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'" ],
					'number' => [ 'metadata', 'UPDATE metadata SET generation = generation + 100' ],
					'plane-count' => [ 'planes', 'DELETE FROM planes WHERE plane_set = 0 AND plane_index = 1' ],
					'plane-size' => [ 'planes', 'UPDATE planes SET coordinates = zeroblob(100) WHERE plane_set = 0 AND plane_index = 0' ],
				];
				[ $expected, $sql ] = $statements[ $damage ];
				$db = Sqlite_Fixture::db( $file );
				$db->exec( $sql );
				unset( $db );
		}
		clearstatcache();
		$old = file_exists( $file );
		if ( $live ) {
			$probe = $adapter->probe();
			A::assertFalse( $probe['supported'] );
			A::assertStringContainsString( $expected, $probe['reason'] );
			Sqlite_Fixture::safe( $probe['reason'], [ $this->root ] );
			$this->all_fail( ( new Registry() )->resolve(), $number, $expected, 'database' === $damage );
		} else {
			$status = $adapter->get_target_status( $n );
			A::assertSame( 'failed', $status['status'] );
			A::assertSame( 'failed', $adapter->get_target_status( $n )['status'] );
			A::assertStringContainsString( $expected, $status['reason'] );
			Sqlite_Fixture::error( $status['error'], $number, 'database' === $damage, [ $this->root ] );
			$record = get_option( Sqlite_Fixture::OPTION );
			Sqlite_Fixture::error( $adapter->activate_target( $n ), $number, 'database' === $damage, [ $this->root ] );
			A::assertSame( $record, get_option( Sqlite_Fixture::OPTION ) );
		}
		A::assertSame( $old, file_exists( $file ) );
	}

	/** Verify repair, incompatible-file refusal, and read-only staging protection checks. */
	private function protection_case() {
		$adapter = Sqlite_Fixture::adapter();
		[ $n, $file ] = $this->populated( $adapter );
		$folder = dirname( $file );
		$index_protection = in_array( $this->mode, [ 'protection-missing-index', 'protection-link' ], true );
		$path = $folder . ( $index_protection ? '/index.php' : '/.htaccess' );
		$bytes = $index_protection ? Sqlite_Fixture::INDEX : Sqlite_Fixture::HTACCESS;
		$outside = $this->root . '/external';
		unlink( $path );
		$reason = 'directory';
		if ( 'protection-incompatible' === $this->mode ) {
			file_put_contents( $path, $bytes . 'x' );
			$reason = '.htaccess';
		} elseif ( 'protection-link' === $this->mode ) {
			file_put_contents( $outside, $bytes );
			symlink( $outside, $path );
			$reason = 'index.php';
		} elseif ( 'protection-unwritable' === $this->mode ) {
			chmod( $folder, 0500 );
			$reason = 'write and execute';
		}
		$before = Sqlite_Fixture::snapshot( $folder );
		$probe = $adapter->probe();
		A::assertFalse( $probe['supported'] );
		A::assertStringContainsString( $reason, $probe['reason'] );
		A::assertSame( $before, Sqlite_Fixture::snapshot( $folder ) );
		Sqlite_Fixture::safe( $probe['reason'], [ $this->root ] );
		$status = $adapter->get_target_status( $n );
		A::assertSame( 'failed', $status['status'] );
		A::assertStringContainsString( 'directory', $status['reason'] );
		A::assertSame( $before, Sqlite_Fixture::snapshot( $folder ) );
		if ( str_starts_with( $this->mode, 'protection-missing' ) ) {
			A::assertFileDoesNotExist( $path );
		} else {
			$this->all_fail( ( new Registry() )->resolve(), $n, 'directory' );
			A::assertSame( $before, Sqlite_Fixture::snapshot( $folder ) );
			if ( 'protection-unwritable' === $this->mode ) {
				chmod( $folder, 0700 );
			} else {
				A::assertStringContainsString( 'recreate', $probe['reason'] );
				if ( is_link( $path ) ) {
					A::assertSame( $bytes, file_get_contents( $outside ) );
				}
				unlink( $path );
			}
		}
		A::assertSame( [ 'post' => 1 ], ( new Registry() )->resolve()->count_indexed_posts_by_type() );
		A::assertSame( $bytes, file_get_contents( $path ) );
	}

	/** Reject unusable staging protection without repairing files during readiness or activation. */
	private function staging_protection() {
		$adapter = Sqlite_Fixture::adapter();
		[ $number, $file ] = $this->populated( $adapter, false );
		$directory = dirname( $file );
		$htaccess = $directory . '/.htaccess';
		$index = $directory . '/index.php';
		$outside = $this->root . '/external-index';
		file_put_contents( $outside, Sqlite_Fixture::INDEX );
		$record = get_option( Sqlite_Fixture::OPTION );
		unlink( $htaccess );
		foreach ( [ 'missing', 'appended', 'symlink' ] as $problem ) {
			$before = Sqlite_Fixture::snapshot( $directory );
			$status = $adapter->get_target_status( $number );
			A::assertSame( 'failed', $status['status'] );
			A::assertStringContainsString( 'directory', $status['reason'] );
			Sqlite_Fixture::error( $status['error'], $number );
			Sqlite_Fixture::error( $adapter->activate_target( $number ), $number );
			A::assertSame( $before, Sqlite_Fixture::snapshot( $directory ) );
			A::assertSame( $record, get_option( Sqlite_Fixture::OPTION ) );
			if ( 'missing' === $problem ) {
				file_put_contents( $htaccess, Sqlite_Fixture::HTACCESS . 'x' );
			} elseif ( 'appended' === $problem ) {
				file_put_contents( $htaccess, Sqlite_Fixture::HTACCESS );
				unlink( $index );
				symlink( $outside, $index );
			}
		}
		A::assertSame( Sqlite_Fixture::INDEX, file_get_contents( $outside ) );
	}

	/** Seed relocation and missing-file cases in a separate request before defining this constant. */
	private function setup_relocation() {
		$live = ! str_contains( $this->mode, 'staging' );
		$result = Sqlite_Process::finish( Sqlite_Process::start( [ 'worker-seed', $this->root, $live ? 'live' : 'staging' ] ) );
		wp_cache_flush();
		file_put_contents( $this->root . '/initial.json', json_encode( $result ) );
		$this->configuration = $this->root . '/moved';
		if ( 'relocation-alias' === $this->mode ) {
			$this->configuration = $this->root . '/alias';
			symlink( $this->private, $this->configuration );
		} elseif ( 'relocation-copy' === $this->mode ) {
			foreach ( glob( $this->private . '/jet-ai-search-*' ) as $file ) {
				copy( $file, $this->configuration . '/' . basename( $file ) );
			}
		} elseif ( str_ends_with( $this->mode, 'other-generation' ) ) {
			[ $first, $path, $other ] = $result;
			copy( $other, $this->configuration . '/' . basename( $other ) );
		}
	}

	/** Verify relocation through private copy, canonical alias, and a changed uploads base. */
	private function relocation() {
		$adapter = Sqlite_Fixture::adapter();
		if ( 'relocation-public' === $this->mode ) {
			[ $n, $file ] = $this->populated( $adapter );
			$old = $this->uploads;
			$this->uploads = $this->root . '/moved';
			$folder = $this->uploads . '/' . basename( dirname( $file ) );
			mkdir( $folder, 0700 );
			foreach ( new \FilesystemIterator( dirname( $file ) ) as $item ) {
				copy( $item->getPathname(), $folder . '/' . $item->getFilename() );
			}
		} else {
			$old = $this->private;
		}
		$before = Sqlite_Fixture::snapshot( $old );
		$record = get_option( Sqlite_Fixture::OPTION );
		A::assertSame( [ 'supported' => true, 'reason' => '' ], $adapter->probe() );
		$index = ( new Registry() )->resolve();
		A::assertSame( [ 'post' => 1 ], $index->count_indexed_posts_by_type() );
		A::assertSame( Sqlite_Fixture::exported( 10, Vectors::set( 10, 'post', 2, 10 ) ), $index->read_post_batch( 0, 10 )['posts'][10] );
		A::assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'page', 1, 20 ) ) );
		$index = null;
		if ( 'relocation-alias' === $this->mode ) {
			A::assertNotSame( $before, Sqlite_Fixture::snapshot( $old ) );
		} else {
			A::assertSame( $before, Sqlite_Fixture::snapshot( $old ) );
		}
		A::assertSame( $record, get_option( Sqlite_Fixture::OPTION ) );
	}

	/** @return array Public path and exact descriptor rule for the disposable HTTP fixture. */
	private function http_fixture() {
		$adapter = Sqlite_Fixture::adapter();
		$n = Sqlite_Fixture::prepare( $adapter );
		$index = $adapter->get_target_index( $n );
		foreach ( [ 10, 20 ] as $post ) {
			A::assertTrue( $index->replace_post_fragments( $post, Vectors::set( $post, 'post', 1, $post ) ) );
		}
		A::assertTrue( $adapter->activate_target( $n ) );
		update_option( Registry::ACTIVE_OPTION, Sqlite_Fixture::ID );
		A::assertSame( [ 'post' => 2 ], ( new Registry() )->resolve()->count_indexed_posts_by_type() );
		$directory = $this->uploads . '/jet-ai-search-' . get_option( Sqlite_Fixture::OPTION )['token'];
		preg_match( '/location \^~ [^\r\n]+?\{ deny all; \}/', implode( "\n", $adapter->get_setup_instructions() ), $rule );
		A::assertNotEmpty( $rule );
		return [ 'folder' => basename( $directory ), 'file' => basename( Sqlite_Fixture::path( $directory, $n ) ), 'rule' => $rule[0] ];
	}

	/** @return mixed Run a separate request whose parent owns the test options and files. */
	protected function worker() {
		$adapter = Sqlite_Fixture::adapter();
		if ( 'worker-seed' === $this->mode ) {
			[ $number, $file ] = $this->populated( $adapter, 'live' === $this->args[0] );
			$other = Sqlite_Fixture::prepare( $adapter );
			return [ $number, $file, Sqlite_Fixture::path( $this->private, $other ) ];
		}
		throw new \LogicException( 'Unknown SQLite worker mode ' . $this->mode );
	}
}
