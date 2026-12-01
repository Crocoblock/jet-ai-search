<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Vector_Index\Adapters\Sqlite_Buckets\Adapter;
use JET_AI_Search\Vector_Index\Registry;
use PHPUnit\Framework\TestCase;

/** PDO fault injection and descriptor checks without WordPress's database. */
class SqliteBucketsUnitTest extends TestCase {

	/** @var string Per-test uploads base. */
	private $root;

	/** Set up a fresh public-mode fixture with scripted WordPress options. */
	protected function setUp(): void {
		$this->root = Sqlite_Fixture::root();
		if ( ! defined( 'JET_AI_SEARCH_SQLITE_DIR' ) ) {
			define( 'JET_AI_SEARCH_SQLITE_DIR', 'public' );
		}
		$GLOBALS['sqlite_fixture_options'] = [];
		$GLOBALS['sqlite_fixture_uploads'] = [
			'basedir' => $this->root,
			'baseurl' => 'https://example.test/wp-content/uploads',
			'error'   => false,
		];
	}

	/** Release the isolated uploads tree and option filters. */
	protected function tearDown(): void {
		unset( $GLOBALS['sqlite_fixture_option_filter'] );
		Sqlite_Fixture::remove( $this->root );
	}

	/** AC-01. The default registry supplies localized setup data with the actual URL path. */
	public function test_descriptor_from_registry_snapshot(): void {
		foreach ( [ '/wp-content/uploads', '/media' ] as $path ) {
			$GLOBALS['sqlite_fixture_uploads']['baseurl'] = 'https://example.test' . $path;
			$snapshot = ( new Registry() )->get_admin_snapshot();
			$rows = array_values( array_filter( $snapshot['adapters'], static function ( $row ) {
				return Sqlite_Fixture::ID === $row['id'];
			} ) );
			self::assertCount( 1, $rows );
			self::assertTrue( $rows[0]['implemented'], 'SQLite descriptor must be implemented' );
			self::assertSame( 'SQLite with PHP vector buckets', $rows[0]['name'] );
			self::assertNotSame( '', trim( $rows[0]['description'] ) );
			$setup = implode( "\n", $rows[0]['setup'] );
			foreach ( [
				'PDO SQLite', 'JET_AI_SEARCH_SQLITE_DIR', 'absolute', 'private', 'public', 'document root',
				'WordPress directory', 'wp-content', 'uploads', 'write', 'traverse', 'open_basedir', '.htaccess',
				'Caddy', 'IIS', 'local disk', 'network filesystem', 'copy of', 'stop writes',
				'jet-ai-search-*', '-wal', 'Enable', 'approximate',
				'location ^~ ' . $path . '/jet-ai-search- { deny all; }',
			] as $text ) {
				self::assertStringContainsString( $text, $setup );
			}
		}
		self::assertSame( [], Sqlite_Fixture::snapshot( $this->root ) );
		self::assertSame( [], $GLOBALS['sqlite_fixture_options'] );
	}

	/** AC-04 and AC-27. An absent driver takes precedence over uploads errors. */
	public function test_missing_driver_and_upload_lookup_failure(): void {
		$adapter = $this->adapter();
		$GLOBALS['sqlite_fixture_uploads']['error'] = 'raw fixture warning ' . $this->root;
		$adapter->drivers = [];
		$probe = $adapter->probe();
		self::assertFalse( $probe['supported'] );
		self::assertStringContainsString( 'PDO SQLite', $probe['reason'] );
		Sqlite_Fixture::safe( $probe['reason'], [ $this->root ] );

		$adapter->drivers = [ 'sqlite' ];
		$probe = $adapter->probe();
		self::assertFalse( $probe['supported'] );
		self::assertStringContainsString( 'uploads directory is unavailable', strtolower( $probe['reason'] ) );
		Sqlite_Fixture::safe( $probe['reason'], [ $this->root ] );
		self::assertSame( [], Sqlite_Fixture::snapshot( $this->root ) );
		self::assertSame( [], $GLOBALS['sqlite_fixture_options'] );
	}

	/** AC-10 and AC-27. Each provisioning fault leaves the expected state and allows a clean retry. */
	public function test_prepare_faults(): void {
		$adapter = $this->adapter();
		foreach ( [ 'reserve', 'planes', 'locking', 'staging', 'file', 'file-and-failed' ] as $fault ) {
			$before = get_option( Sqlite_Fixture::OPTION );
			$GLOBALS['sqlite_fixture_option_filter'] = function ( $key, $value ) use ( $fault ) {
				if ( Sqlite_Fixture::OPTION !== $key ) {
					return true;
				}
				$generation = max( array_keys( $value['generations'] ) );
				$state = $value['generations'][ $generation ];
				if ( in_array( $fault, [ 'file', 'file-and-failed' ], true ) && 'provisioning' === $state ) {
					$directory = $this->root . '/jet-ai-search-' . $value['token'];
					chmod( $directory, 0500 );
				}
				return ! ( ( 'reserve' === $fault && 'provisioning' === $state )
					|| ( 'staging' === $fault && 'staging' === $state )
					|| ( 'file-and-failed' === $fault && 'failed' === $state ) );
			};
			$adapter->fault = $fault;
			$adapter->opens = 0;
			$error = $adapter->prepare_target();
			unset( $GLOBALS['sqlite_fixture_option_filter'] );
			$record = get_option( Sqlite_Fixture::OPTION );
			$generation = 'reserve' === $fault ? null : max( array_keys( $record['generations'] ) );
			Sqlite_Fixture::error( $error, $generation, 'planes' === $fault, [ $this->root, 'missing_fixture_table' ] );
			self::assertFalse( get_option( Registry::ACTIVE_OPTION ) );
			if ( null === $generation ) {
				self::assertSame( $before, $record );
			} else {
				$folder = $this->root . '/jet-ai-search-' . $record['token'];
				chmod( $folder, 0700 );
				self::assertSame( 'file-and-failed' === $fault ? 'provisioning' : 'failed', $record['generations'][ $generation ] );
				Sqlite_Fixture::error( $adapter->activate_target( $generation ), $generation );
				self::assertSame( 'failed', $adapter->get_target_status( $generation )['status'] );
				if ( in_array( $fault, [ 'planes', 'locking', 'staging' ], true ) ) {
					self::assertFileExists( Sqlite_Fixture::path( $folder, $generation ) );
				}
			}
			$adapter->fault = '';
			$next = Sqlite_Fixture::prepare( $adapter );
			if ( null !== $generation ) {
				self::assertGreaterThan( $generation, $next );
			}
			self::assertSame( 'ready', $adapter->get_target_status( $next )['status'] );
			self::assertSame( [], $adapter->get_target_index( $next )->count_indexed_posts_by_type() );
		}
	}

	/** AC-06 and AC-09. A view containing the expected metadata cannot replace the required table. */
	public function test_view_cannot_replace_a_generation_table(): void {
		$adapter = Sqlite_Fixture::adapter();
		$generation = Sqlite_Fixture::prepare( $adapter, true );
		$directory = $this->root . '/jet-ai-search-' . get_option( Sqlite_Fixture::OPTION )['token'];
		$db = Sqlite_Fixture::db( Sqlite_Fixture::path( $directory, $generation ) );
		$db->exec( 'ALTER TABLE metadata RENAME TO original_metadata' );
		$db->exec( 'CREATE VIEW metadata AS SELECT * FROM original_metadata' );
		$probe = $adapter->probe();
		self::assertFalse( $probe['supported'], 'A generation must contain the required SQLite tables' );
		self::assertStringContainsString( 'database', $probe['reason'] );
		self::assertSame( 'failed', $adapter->get_target_status( $generation )['status'] );
		Sqlite_Fixture::error( $adapter->create_index()->count_indexed_posts_by_type(), $generation );
	}

	/** AC-16 and AC-30. Validation and the retrieval stub issue no statements on the bound connection. */
	public function test_validation_and_search_issue_no_statements(): void {
		$adapter = $this->adapter();
		$generation = Sqlite_Fixture::prepare( $adapter, true );
		$index = $adapter->create_index();
		$pdo = $adapter->last;
		self::assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 10 ) ) );
		$pdo->statements = [];
		$bad = Vectors::set( 10, 'post', 2, 20 );
		$bad[1]['embedding'][0] = '0.1';
		Sqlite_Fixture::error( $index->replace_post_fragments( 10, $bad ), $generation );
		$error = $index->search( Vectors::make( 100 ) );
		Sqlite_Fixture::error( $error, $generation );
		self::assertStringContainsString( 'semantic search is not yet available for this backend', strtolower( $error->get_error_message() ) );
		self::assertSame( [], $pdo->statements );
	}

	/** AC-18 and AC-27. Exhaust the connection's SQLite page budget during replacement. */
	public function test_full_disk_preserves_the_previous_rows(): void {
		$adapter = $this->adapter();
		$generation = Sqlite_Fixture::prepare( $adapter, true );
		$index = $adapter->create_index();
		$pdo = $adapter->last;
		$a = Vectors::set( 10, 'post', 2, 20 );
		self::assertTrue( $index->replace_post_fragments( 10, $a ) );
		$before = Sqlite_Fixture::rows( $pdo );
		$pages = (int) $pdo->query( 'PRAGMA page_count' )->fetchColumn();
		$pdo->exec( 'PRAGMA max_page_count = ' . $pages );
		$error = $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 30, 30 ) );
		Sqlite_Fixture::error( $error, $generation, true, [ 'database or disk is full' ] );
		self::assertSame( 13, $error->get_error_data()['sqlite_error']['code'] & 255 );
		self::assertSame( 'jet_ai_search_sqlite_full', $error->get_error_code() );
		self::assertSame( $before, Sqlite_Fixture::rows( $pdo ) );
	}

	/** @return Adapter Adapter using real SQLite connections with controlled fault injection. */
	private function adapter() {
		Sqlite_Fixture::adapter();
		return new class extends Adapter {
			/** @var string[] Scripted list of PDO drivers. */
			public $drivers = [ 'sqlite' ];
			/** @var string One provisioning fault to inject. */
			public $fault = '';
			/** @var int Open count since the start of the test case. */
			public $opens = 0;
			/** @var Tracing_Sqlite_Pdo Most recently opened SQLite connection. */
			public $last;

			/** @return string[] Scripted PDO drivers. */
			protected function available_drivers(): array {
				return $this->drivers;
			}

			/** Open the requested SQLite file and install a fixture fault when configured. */
			protected function connect( string $path, bool $readonly ): \PDO {
				$this->last = new Tracing_Sqlite_Pdo( $path, $readonly );
				++$this->opens;
				$this->last->fault = 'planes' === $this->fault || ( 'locking' === $this->fault && 2 === $this->opens ) ? $this->fault : '';
				return $this->last;
			}
		};
	}
}

/** Real SQLite connection with statement recording and narrowly scripted failures. */
class Tracing_Sqlite_Pdo extends \PDO {

	/** @var string[] SQL attempted on this connection. */
	public $statements = [];
	/** @var string Fault for the current fixture. */
	public $fault = '';

	/** Open an existing fixture file using the same PDO flags and settings as the backend. */
	public function __construct( string $path, bool $readonly ) {
		$attribute = class_exists( \Pdo\Sqlite::class ) ? \Pdo\Sqlite::ATTR_OPEN_FLAGS : \PDO::SQLITE_ATTR_OPEN_FLAGS;
		$flags = class_exists( \Pdo\Sqlite::class )
			? ( $readonly ? \Pdo\Sqlite::OPEN_READONLY : \Pdo\Sqlite::OPEN_READWRITE )
			: ( $readonly ? \PDO::SQLITE_OPEN_READONLY : \PDO::SQLITE_OPEN_READWRITE );
		parent::__construct( 'sqlite:' . $path, null, null, [
			$attribute => $flags,
			\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
		] );
		parent::exec( 'PRAGMA foreign_keys = ON' );
		parent::exec( 'PRAGMA busy_timeout = 5000' );
	}

	/** Record the SQL and simulate an incorrectly acquired second lock when requested. */
	public function exec( string $statement ): int|false {
		$this->statements[] = $statement;
		if ( 'locking' === $this->fault && in_array( $statement, [ 'BEGIN IMMEDIATE', 'ROLLBACK' ], true ) ) {
			return 0;
		}
		return parent::exec( $statement );
	}

	/** Record prepared SQL and let SQLite reject the scripted plane insert. */
	public function prepare( string $query, array $options = [] ): \PDOStatement|false {
		$this->statements[] = $query;
		if ( 'planes' === $this->fault && preg_match( '/INSERT\s+INTO\s+planes\b/i', $query ) ) {
			$query = 'INSERT INTO missing_fixture_table VALUES (1)';
		}
		return parent::prepare( $query, $options );
	}

	/** Record a query before sending it to SQLite. */
	public function query( string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs ): \PDOStatement|false {
		$this->statements[] = $query;
		return parent::query( $query, $fetchMode, ...$fetchModeArgs );
	}
}
