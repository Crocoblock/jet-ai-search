<?php
namespace JET_AI_Search\Tests;

use JET_AI_Search\Data;
use JET_AI_Search\Plugin;
use JET_AI_Search\Secret_Box;
use JET_AI_Search\Settings;
use JET_AI_Search\Vector_Index\Registry;
use PHPUnit\Framework\Assert as A;

/** Real-file cases for the SQLite shared index operations and their WordPress callers. */
class Sqlite_Operations_Scenarios extends Sqlite_Scenarios {

	/** Dispatch the operation scenario or hand off to the lifecycle fixture. */
	protected function scenario() {
		if ( str_starts_with( $this->mode, 'corrupt-' ) ) {
			$this->corrupt();
			return;
		}
		$methods = [
			'operations' => 'operations', 'validation' => 'validation', 'rollback' => 'rollback',
			'export' => 'export', 'isolation' => 'isolation', 'binding' => 'binding', 'stock-copy' => 'stock_copy',
			'wp-search' => 'wordpress_search', 'wp-transaction' => 'wordpress_transaction', 'race' => 'race',
			'locking' => 'locking', 'snapshot' => 'snapshot', 'volume' => 'volume',
		];
		if ( isset( $methods[ $this->mode ] ) ) {
			$this->{ $methods[ $this->mode ] }();
			return;
		}
		return parent::scenario();
	}

	/** @return array Strategy, file path and live generation identifier for this case. */
	private function live() {
		$adapter = Sqlite_Fixture::adapter();
		$n = Sqlite_Fixture::prepare( $adapter, true );
		return [ ( new Registry() )->resolve(), Sqlite_Fixture::path( $this->private, $n ), $n ];
	}

	/** Exercise persisted plane hashing, repeated replacement, delete, counts, clear and reuse. */
	private function operations() {
		$adapter = Sqlite_Fixture::adapter();
		[ , $file, $n ] = $this->live();
		$db = Sqlite_Fixture::db( $file );
		$plan = $db->prepare( 'UPDATE planes SET coordinates = :coordinates WHERE plane_set = :set AND plane_index = :index' );
		for ( $s = 0; $s < 4; ++$s ) {
			for ( $i = 0; $i < 12; ++$i ) {
				$vector = array_fill( 0, 1536, 0 );
				$vector[ $s * 12 + $i ] = 1;
				$plan->bindValue( ':coordinates', pack( 'g*', ...$vector ), \PDO::PARAM_LOB );
				$plan->bindValue( ':set', $s, \PDO::PARAM_INT );
				$plan->bindValue( ':index', $i, \PDO::PARAM_INT );
				$plan->execute();
			}
		}
		$index = ( new Registry() )->resolve();
		A::assertSame( [], $index->count_indexed_posts_by_type() );
		$coordinate = array_fill( 0, 1536, 0.0 );
		$coordinate[0] = -0.125;
		$coordinate[2] = 1.0;
		$coordinate[13] = -0.25;
		$coordinate[47] = -0.5;
		$first = Vectors::set( 10, 'post', 3, 100 );
		$first[0]['embedding'] = $coordinate;
		$first[1]['embedding'] = array_map( static function ( $v ) { return 3.0 * $v; }, $coordinate );
		A::assertTrue( $index->replace_post_fragments( 10, $first ) );
		Sqlite_Fixture::holds( $index, $db, 10, $first );
		$actual = $db->query( 'SELECT m.bucket_code FROM memberships m JOIN fragments f ON f.row_key = m.fragment_row_key WHERE f.post_id = 10 AND f.ordinal < 2 ORDER BY f.ordinal, m.plane_set' )->fetchAll( \PDO::FETCH_COLUMN );
		A::assertSame( [ 4094, 4093, 4095, 2047, 4094, 4093, 4095, 2047 ], $actual );
		$old_keys = $db->query( 'SELECT row_key FROM fragments ORDER BY row_key' )->fetchAll( \PDO::FETCH_COLUMN );

		$single = Vectors::set( 11, 'post', 1, 110 );
		$page = Vectors::set( 12, 'page', 2, 120 );
		A::assertTrue( $index->replace_post_fragments( 11, $single ) );
		A::assertTrue( $index->replace_post_fragments( 12, $page ) );
		$counts = $index->count_indexed_posts_by_type();
		ksort( $counts );
		A::assertSame( [ 'page' => 1, 'post' => 2 ], $counts );
		$b = Vectors::set( 10, 'post', 2, 200 );
		$c = Vectors::set( 10, 'post', 4, 300 );
		A::assertTrue( $index->replace_post_fragments( 10, $b ) );
		Sqlite_Fixture::holds( $index, $db, 10, $b );
		$old_keys = array_merge( $old_keys, $db->query( 'SELECT row_key FROM fragments WHERE post_id = 10' )->fetchAll( \PDO::FETCH_COLUMN ) );
		A::assertTrue( $index->replace_post_fragments( 10, $c ) );
		Sqlite_Fixture::holds( $index, $db, 10, $c );
		$actual = $db->query( 'SELECT DISTINCT fragment_row_key FROM memberships' )->fetchAll( \PDO::FETCH_COLUMN );
		A::assertSame( [], array_values( array_intersect( $actual, $old_keys ) ) );
		A::assertTrue( $index->replace_post_fragments( 10, [] ) );
		A::assertArrayNotHasKey( 10, $index->read_post_batch( 0, 10 )['posts'] );
		A::assertSame( 0, $db->query( 'SELECT COUNT(*) FROM memberships m LEFT JOIN fragments f ON f.row_key = m.fragment_row_key WHERE f.row_key IS NULL' )->fetchColumn() );
		A::assertTrue( $index->delete_post( 10 ) );
		A::assertTrue( $index->delete_post( 10 ) );
		Sqlite_Fixture::holds( $index, $db, 11, $single );
		$meta = $db->query( 'SELECT * FROM metadata' )->fetchAll();
		$planes = $db->query( 'SELECT * FROM planes ORDER BY plane_set, plane_index' )->fetchAll();
		A::assertTrue( $index->clear() );
		A::assertSame( [ [], [] ], Sqlite_Fixture::rows( $db ) );
		A::assertSame( [], $index->count_indexed_posts_by_type() );
		A::assertSame( $meta, $db->query( 'SELECT * FROM metadata' )->fetchAll() );
		A::assertSame( $planes, $db->query( 'SELECT * FROM planes ORDER BY plane_set, plane_index' )->fetchAll() );
		A::assertSame( 'ready', $adapter->get_target_status( $n )['status'] );
		A::assertTrue( $index->replace_post_fragments( 12, $page ) );
		Sqlite_Fixture::holds( $index, $db, 12, $page );
	}

	/** Check all replacement input failures while preserving both indexed posts. */
	private function validation() {
		[ $index, $file, $n ] = $this->live();
		$db = Sqlite_Fixture::db( $file );
		$a = Vectors::set( 10, 'post', 2, 100 );
		$x = Vectors::set( 11, 'page', 1, 110 );
		A::assertTrue( $index->replace_post_fragments( 10, $a ) );
		A::assertTrue( $index->replace_post_fragments( 11, $x ) );
		$bad = [
			[ 'embedding', array_fill( 0, 1535, 0 ) ], [ 'embedding', array_fill( 0, 1537, 0 ) ],
			[ 'source', '' ], [ 'source', str_repeat( 'x', 65 ) ], [ 'post_title', 23 ],
			[ 'post_url', false ], [ 'fragment', [] ],
		];
		foreach ( [ NAN, INF, -INF, 1.0e39, 'x', '0.1' ] as $coordinate ) {
			$vector = array_fill( 0, 1536, 0.0 );
			$vector[21] = $coordinate;
			$bad[] = [ 'embedding', $vector ];
		}
		foreach ( array_merge( $bad, [ [ 'embedding', null ] ] ) as [ $key, $value ] ) {
			$candidate = Vectors::set( 10, 'post', 2, 200 );
			if ( null === $value ) {
				unset( $candidate[1][ $key ] );
			} else {
				$candidate[1][ $key ] = $value;
			}
			Sqlite_Fixture::error( $index->replace_post_fragments( 10, $candidate ), $n );
			Sqlite_Fixture::holds( $index, $db, 10, $a );
			Sqlite_Fixture::holds( $index, $db, 11, $x );
		}
		foreach ( [ 0, -1, '10', 10.5 ] as $id ) {
			Sqlite_Fixture::error( $index->replace_post_fragments( $id, $a ), $n );
			Sqlite_Fixture::holds( $index, $db, 10, $a );
			Sqlite_Fixture::holds( $index, $db, 11, $x );
		}
	}

	/** Trigger SQLite statement failures and compare complete rows on both sides. */
	private function rollback() {
		[ $index, $file, $n ] = $this->live();
		$db = Sqlite_Fixture::db( $file );
		$a = Vectors::set( 10, 'post', 2, 10 );
		$b = Vectors::set( 10, 'post', 3, 20 );
		A::assertTrue( $index->replace_post_fragments( 10, $a ) );
		$before = Sqlite_Fixture::rows( $db );
		$triggers = [
			"CREATE TRIGGER rejected BEFORE INSERT ON fragments WHEN NEW.ordinal = 1 BEGIN SELECT RAISE(ABORT, 'fixture raw insert'); END",
			"CREATE TRIGGER rejected BEFORE INSERT ON memberships WHEN NEW.plane_set = 1 AND (SELECT ordinal FROM fragments WHERE row_key = NEW.fragment_row_key) = 2 BEGIN SELECT RAISE(ABORT, 'fixture raw insert'); END",
		];
		foreach ( $triggers as $trigger ) {
			$db->exec( $trigger );
			Sqlite_Fixture::error( $index->replace_post_fragments( 10, $b ), $n, true, [ 'fixture raw insert', $this->root ] );
			A::assertSame( $before, Sqlite_Fixture::rows( $db ) );
			$db->exec( 'DROP TRIGGER rejected' );
		}
		$db->exec( "CREATE TRIGGER rejected AFTER DELETE ON fragments WHEN OLD.ordinal = 1 BEGIN SELECT RAISE(ABORT, 'fixture raw clear'); END" );
		Sqlite_Fixture::error( $index->clear(), $n, true, [ 'fixture raw clear', $this->root ] );
		A::assertSame( $before, Sqlite_Fixture::rows( $db ) );
		$db->exec( 'DROP TRIGGER rejected' );
		$db->exec( 'ALTER TABLE fragments RENAME TO broken_fragments' );
		Sqlite_Fixture::error( $index->count_indexed_posts_by_type(), $n, true, [ 'no such table', $this->root ] );
	}

	/** Read ordered complete pages and compare precise float32 metadata and magnitudes. */
	private function export() {
		[ $index ] = $this->live();
		A::assertSame( [ 'posts' => [], 'next_cursor' => 0, 'done' => true ], $index->read_post_batch( 0, 2 ) );
		$sets = [];
		foreach ( [ 3 => 1, 5 => 3, 8 => 2, 13 => 1, 21 => 3 ] as $id => $count ) {
			$sets[ $id ] = Vectors::set( $id, 'post', $count, $id );
			$sets[ $id ][0]['embedding'] = array_pad( [ 0.1, 1 / 3, 1.0000001 ], 1536, 0.0 );
		}
		$sets[5][1]['embedding'] = array_pad( [ 37.5 ], 1536, 0.0 );
		foreach ( $sets as $id => $set ) {
			A::assertTrue( $index->replace_post_fragments( $id, $set ) );
		}
		foreach ( [ [ 0, [ 3, 5 ], false ], [ 5, [ 8, 13 ], false ], [ 13, [ 21 ], true ] ] as [ $cursor, $ids, $end ] ) {
			$posts = [];
			foreach ( $ids as $id ) {
				$posts[ $id ] = Sqlite_Fixture::exported( $id, $sets[ $id ] );
			}
			A::assertSame( [ 'posts' => $posts, 'next_cursor' => end( $ids ), 'done' => $end ], $index->read_post_batch( $cursor, 2 ) );
		}
		A::assertSame( [ 'posts' => [], 'next_cursor' => 21, 'done' => true ], $index->read_post_batch( 21, 2 ) );
	}

	/** Damage a required field or BLOB and require an error for the entire batch. */
	private function corrupt() {
		[ $index, $file, $n ] = $this->live();
		foreach ( [ 5, 8, 12 ] as $post ) {
			A::assertTrue( $index->replace_post_fragments( $post, Vectors::set( $post, 'post', 1, $post ) ) );
		}
		$db = Sqlite_Fixture::db( $file );
		$kind = substr( $this->mode, 8 );
		$null = [ 'title' => 'post_title', 'url' => 'post_url', 'text' => 'fragment', 'type' => 'post_type' ];
		if ( isset( $null[ $kind ] ) ) {
			$column = $null[ $kind ];
			// Bypass the required-field constraint only in the fixture to model damaged data.
			$db->exec( 'PRAGMA writable_schema = ON' );
			$ddl = $db->query( "SELECT sql FROM sqlite_schema WHERE name = 'fragments'" )->fetchColumn();
			$ddl = preg_replace( '/\b' . $column . '\s+TEXT\s+NOT\s+NULL/i', $column . ' TEXT', $ddl );
			$update = $db->prepare( "UPDATE sqlite_schema SET sql = ? WHERE name = 'fragments'" );
			$update->execute( [ $ddl ] );
			$version = $db->query( 'PRAGMA schema_version' )->fetchColumn();
			$db->exec( 'PRAGMA schema_version = ' . ( (int) $version + 1 ) );
			$db->exec( 'PRAGMA writable_schema = OFF' );
			$db->exec( "UPDATE fragments SET $column = NULL WHERE post_id = 8" );
		} else {
			$blob = 'nan' === $kind ? pack( 'g', NAN ) . str_repeat( "\0", 6140 ) : str_repeat( "\0", 6140 );
			$update = $db->prepare( 'UPDATE fragments SET embedding = ? WHERE post_id = 8' );
			$update->bindValue( 1, $blob, \PDO::PARAM_LOB );
			$update->execute();
		}
		$error = $index->read_post_batch( 0, 10 );
		Sqlite_Fixture::error( $error, $n, false, [ $this->root ] );
		A::assertStringContainsString( 'post 8', strtolower( $error->get_error_message() ) );
		A::assertArrayNotHasKey( 'posts', $error->get_error_data() );
	}

	/** Compare the effects of two sites and a staging index sharing one directory. */
	private function isolation() {
		global $wpdb;
		$adapter = Sqlite_Fixture::adapter();
		$registry = new Registry();
		$a = Sqlite_Fixture::prepare( $adapter, true );
		$live_a = $registry->resolve();
		A::assertTrue( $live_a->replace_post_fragments( 10, Vectors::set( 10, 'post', 1, 10 ) ) );
		$a_token = get_option( Sqlite_Fixture::OPTION )['token'];
		$staging = Sqlite_Fixture::prepare( $adapter );
		A::assertTrue( $adapter->get_target_index( $staging )->replace_post_fragments( 10, Vectors::set( 10, 'page', 1, 20 ) ) );
		$stage_file = Sqlite_Fixture::path( $this->private, $staging );
		$stage_hash = hash_file( 'sha256', $stage_file );
		$site = $wpdb->blogid;
		$current = get_current_blog_id();
		$options = $wpdb->options;
		$prefix = $wpdb->prefix;
		$other_prefix = 'jtsqlite_' . bin2hex( random_bytes( 4 ) ) . '_';
		$other_options = $other_prefix . 'options';
		A::assertNotFalse( $wpdb->query( "CREATE TABLE `$other_options` LIKE `$options`" ) );
		try {
			$wpdb->set_prefix( $other_prefix );
			$GLOBALS['blog_id'] = $current + 1;
			wp_cache_switch_to_blog( $current + 1 );
			wp_cache_flush();
			$b = Sqlite_Fixture::prepare( $adapter, true );
			$live_b = $registry->resolve();
			A::assertNotSame( $live_a, $live_b );
			A::assertNotSame( $a_token, get_option( Sqlite_Fixture::OPTION )['token'] );
			$other_file = Sqlite_Fixture::path( $this->private, $b );
			A::assertTrue( $live_b->replace_post_fragments( 10, Vectors::set( 10, 'attachment', 1, 30 ) ) );
			unset( $registry, $live_b );
		} finally {
			$wpdb->set_prefix( $prefix );
			$wpdb->set_blog_id( $site );
			$GLOBALS['blog_id'] = $current;
			wp_cache_switch_to_blog( $current );
			wp_cache_flush();
			$wpdb->query( "DROP TABLE `$other_options`" );
		}
		$other_hash = hash_file( 'sha256', $other_file );
		$index = ( new Registry() )->resolve();
		A::assertSame( [ 'post' => 1 ], $index->count_indexed_posts_by_type() );
		A::assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 40 ) ) );
		A::assertSame( [ 10 ], array_keys( $index->read_post_batch( 0, 5 )['posts'] ) );
		A::assertTrue( $index->delete_post( 10 ) );
		A::assertSame( [], $index->read_post_batch( 0, 5 )['posts'] );
		A::assertTrue( $index->clear() );
		A::assertSame( $stage_hash, hash_file( 'sha256', $stage_file ) );
		A::assertSame( $other_hash, hash_file( 'sha256', $other_file ) );
		A::assertFileExists( Sqlite_Fixture::path( $this->private, $a ) );
	}

	/** Round-trip bound arbitrary text bytes and reject hostile record tokens. */
	private function binding() {
		$adapter = Sqlite_Fixture::adapter();
		[ $index, $file ] = $this->live();
		$text = "'\"\\;--\0\tУкраїна雪";
		$set = [ Vectors::fragment( 10, "test'type", 10, [ 'post_title' => $text, 'post_url' => $text, 'fragment' => $text ] ) ];
		A::assertTrue( $index->replace_post_fragments( 10, $set ) );
		Sqlite_Fixture::holds( $index, Sqlite_Fixture::db( $file ), 10, $set );
		unset( $index );
		$before = Sqlite_Fixture::snapshot( $this->root );
		foreach ( [ '../escape', str_repeat( 'f', 31 ) ] as $token ) {
			$record = get_option( Sqlite_Fixture::OPTION );
			$record['token'] = $token;
			update_option( Sqlite_Fixture::OPTION, $record );
			Sqlite_Fixture::error( $adapter->prepare_target(), null, false, [ $token, $this->root ] );
			$probe = $adapter->probe();
			A::assertFalse( $probe['supported'] );
			A::assertStringContainsString( 'stored index identifier is invalid', $probe['reason'] );
			$this->all_fail( ( new Registry() )->resolve(), null, 'record' );
			A::assertSame( $before, Sqlite_Fixture::snapshot( $this->root ) );
		}
	}

	/** Copy real stock batches into a staging strategy and verify the activated representation. */
	private function stock_copy() {
		$stock = $this->stock();
		$adapter = Sqlite_Fixture::adapter();
		$n = Sqlite_Fixture::prepare( $adapter );
		$target = $adapter->get_target_index( $n );
		$cursor = 0;
		$expected = [];
		do {
			$batch = $stock->read_post_batch( $cursor, 1 );
			A::assertIsArray( $batch );
			foreach ( $batch['posts'] as $id => $fragments ) {
				A::assertTrue( $target->replace_post_fragments( $id, $fragments ) );
				$expected[ $id ] = Sqlite_Fixture::exported( $id, $fragments );
			}
			$cursor = $batch['next_cursor'];
		} while ( ! $batch['done'] );
		A::assertTrue( $adapter->activate_target( $n ) );
		update_option( Registry::ACTIVE_OPTION, Sqlite_Fixture::ID );
		$live = ( new Registry() )->resolve();
		$stock_counts = $stock->count_indexed_posts_by_type();
		$target_counts = $live->count_indexed_posts_by_type();
		ksort( $stock_counts );
		ksort( $target_counts );
		A::assertSame( $stock_counts, $target_counts );
		A::assertSame( $expected, $live->read_post_batch( 0, 10 )['posts'] );
		$db = Sqlite_Fixture::db( Sqlite_Fixture::path( $this->private, $n ) );
		A::assertSame( [ 4, 4, 4 ], $db->query( 'SELECT COUNT(*) FROM memberships GROUP BY fragment_row_key ORDER BY fragment_row_key' )->fetchAll( \PDO::FETCH_COLUMN ) );
	}

	/** Check that an unusable index reaches the existing anonymous keyword fallback. */
	private function wordpress_search() {
		[ $index, $file, $generation ] = $this->live();
		$plugin = Plugin::instance();
		$existing_settings = get_option( $plugin->slug() );
		$plugin->data = new class extends Data {
			/** @return float[][] Supply one deterministic vector without an API request. */
			public function get_embeddings( array $inputs, $dimension = null ) {
				return [ Vectors::make( 77 ) ];
			}
		};
		$setting = (array) $existing_settings;
		$setting['api_key'] = Secret_Box::encrypt( 'store-005-fixture' );
		$setting['mode'] = 'all';
		$setting['auto_fetch'] = [];
		update_option( $plugin->slug(), $setting );
		$plugin->settings = new Settings();
		$plugin->vector_index = new Registry();
		wp_set_current_user( 0 );
		$keyword = 'jetaisqlitefixture' . bin2hex( random_bytes( 3 ) );
		$post = wp_insert_post( [ 'post_title' => $keyword, 'post_status' => 'publish' ], true );
		A::assertIsInt( $post );
		A::assertTrue( $index->replace_post_fragments( $post, Vectors::set( $post, 'post', 1, 77 ) ) );
		Sqlite_Fixture::db( $file )->exec( 'DELETE FROM planes WHERE plane_set = 0 AND plane_index = 0' );
		$errors = [];
		$listen = static function ( $error ) use ( &$errors ) { $errors[] = $error; };
		add_action( 'jet-ai-search/search-failed', $listen );
		try {
			$query = new \WP_Query( [ 's' => $keyword, 'post_type' => 'post', 'fields' => 'ids' ] );
			A::assertSame( [ $post ], array_map( 'intval', $query->posts ) );
			A::assertCount( 1, $errors );
			Sqlite_Fixture::error( $errors[0], $generation );
			A::assertStringContainsString( 'planes', strtolower( $errors[0]->get_error_message() ) );
			A::assertSame( $errors[0], $plugin->search_handler->get_last_error() );
		} finally {
			remove_action( 'jet-ai-search/search-failed', $listen );
			wp_delete_post( $post, true );
			if ( false === $existing_settings ) {
				delete_option( $plugin->slug() );
			} else {
				update_option( $plugin->slug(), $existing_settings );
			}
		}
	}

	/** Confirm every resolved SQLite operation leaves the caller's WordPress transaction alone. */
	private function wordpress_transaction() {
		global $wpdb;
		[ $index ] = $this->live();
		A::assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 10 ) ) );
		A::assertTrue( $index->replace_post_fragments( 11, Vectors::set( 11, 'post', 1, 11 ) ) );
		$table = $wpdb->prefix . 'sqlite_scratch_' . bin2hex( random_bytes( 4 ) );
		A::assertNotFalse( $wpdb->query( "CREATE TABLE `$table` (id INT PRIMARY KEY) ENGINE=InnoDB" ) );
		$queries = [];
		$listener = static function ( $query ) use ( &$queries ) { $queries[] = $query; return $query; };
		try {
			A::assertNotFalse( $wpdb->query( 'START TRANSACTION' ) );
			A::assertSame( 1, $wpdb->query( "INSERT INTO `$table` (id) VALUES (1)" ) );
			add_filter( 'query', $listener );
			try {
				A::assertTrue( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 3, 100 ) ) );
				A::assertTrue( $index->delete_post( 11 ) );
				A::assertSame( [ 'post' => 1 ], $index->count_indexed_posts_by_type() );
				A::assertSame( [ 10 ], array_keys( $index->read_post_batch( 0, 10 )['posts'] ) );
				A::assertTrue( $index->clear() );
			} finally {
				remove_filter( 'query', $listener );
				$wpdb->query( 'ROLLBACK' );
			}
			A::assertSame( [], $queries );
			A::assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" ) );
		} finally {
			$wpdb->query( "DROP TABLE `$table`" );
		}
	}

	/** Race two persistent, independently resolved PHP workers for twenty rounds. */
	private function race() {
		[ $index, $file ] = $this->live();
		$db = Sqlite_Fixture::db( $file );
		$b = Vectors::set( 10, 'post', 2, 21 );
		$c = Vectors::set( 10, 'post', 4, 41 );
		$workers = [
			Sqlite_Process::start( [ 'worker-race', $this->root, '2', '21' ] ),
			Sqlite_Process::start( [ 'worker-race', $this->root, '4', '41' ] ),
		];
		for ( $round = 0; $round < 20; ++$round ) {
			A::assertTrue( $index->delete_post( 10 ) );
			foreach ( $workers as $worker ) {
				Sqlite_Process::ready( $worker );
			}
			foreach ( $workers as $worker ) {
				Sqlite_Process::signal( $worker );
			}
			foreach ( $workers as $worker ) {
				A::assertSame( "COMMITTED\n", fgets( $worker[1][1] ) );
			}
			$batch = $index->read_post_batch( 9, 1 );
			A::assertIsArray( $batch );
			$actual = $batch['posts'][10];
			A::assertContains( $actual, [ Sqlite_Fixture::exported( 10, $b ), Sqlite_Fixture::exported( 10, $c ) ] );
			Sqlite_Fixture::holds( $index, $db, 10, count( $actual ) === 2 ? $b : $c );
			A::assertSame( count( $actual ) * 4, $db->query( 'SELECT COUNT(*) FROM memberships' )->fetchColumn() );
		}
		foreach ( $workers as $worker ) {
			A::assertTrue( Sqlite_Process::finish( $worker ) );
		}
	}

	/** Verify SQLite waits for a brief writer and times out on a longer hold. */
	private function locking() {
		[ $index, $file, $n ] = $this->live();
		$a = Vectors::set( 10, 'post', 2, 10 );
		$b = Vectors::set( 10, 'post', 3, 20 );
		$db = Sqlite_Fixture::db( $file );
		foreach ( [ 1, 10 ] as $seconds ) {
			A::assertTrue( $index->replace_post_fragments( 10, $a ) );
			$worker = Sqlite_Process::start( [ 'worker-lock', $this->root, $file, (string) $seconds ] );
			Sqlite_Process::ready( $worker );
			$start = hrtime( true );
			Sqlite_Process::signal( $worker );
			$result = $index->replace_post_fragments( 10, $b );
			$duration = ( hrtime( true ) - $start ) / 1e9;
			if ( 1 === $seconds ) {
				A::assertTrue( $result );
				Sqlite_Fixture::holds( $index, $db, 10, $b );
			} else {
				Sqlite_Fixture::error( $result, $n, true, [ 'database is locked', $this->root ] );
				A::assertSame( 'jet_ai_search_sqlite_lock_timeout', $result->get_error_code() );
				A::assertGreaterThanOrEqual( 4.5, $duration );
				A::assertLessThanOrEqual( 7.0, $duration );
				Sqlite_Fixture::holds( $index, $db, 10, $a );
			}
			A::assertTrue( Sqlite_Process::finish( $worker ) );
		}
	}

	/** Require complete reads while a second process commits at least twenty replacements. */
	private function snapshot() {
		[ $index ] = $this->live();
		foreach ( range( 1, 20 ) as $id ) {
			A::assertTrue( $index->replace_post_fragments( $id, Vectors::set( $id, 'post', $id === 10 ? 2 : 1, $id ) ) );
		}
		$a = Sqlite_Fixture::exported( 10, Vectors::set( 10, 'post', 2, 10 ) );
		$b = Sqlite_Fixture::exported( 10, Vectors::set( 10, 'post', 3, 20 ) );
		$worker = Sqlite_Process::start( [ 'worker-alternate', $this->root ] );
		A::assertSame( "FIRST\n", fgets( $worker[1][1] ) );
		$start = hrtime( true );
		for ( $i = 0; $i < 20; ++$i ) {
			$batch = $index->read_post_batch( 9, 1 );
			A::assertIsArray( $batch );
			A::assertSame( [ 10 ], array_keys( $batch['posts'] ) );
			A::assertContains( $batch['posts'][10], [ $a, $b ] );
			if ( $i < 19 ) {
				usleep( 50000 );
			}
		}
		$end = hrtime( true );
		Sqlite_Process::signal( $worker );
		$times = Sqlite_Process::finish( $worker );
		$between = array_filter( $times, static function ( $time ) use ( $start, $end ) { return $time >= $start && $time <= $end; } );
		A::assertGreaterThanOrEqual( 20, count( $between ) );
	}

	/** Seed a large valid file in SQL and clear it through the live strategy. */
	private function volume() {
		[ $index, $file ] = $this->live();
		$db = Sqlite_Fixture::db( $file );
		foreach ( range( 0, 9 ) as $chunk ) {
			$db->beginTransaction();
			$offset = $chunk * 10000;
			$db->exec( "WITH RECURSIVE data(i) AS (VALUES(1) UNION ALL SELECT i + 1 FROM data WHERE i < 10000)
				INSERT INTO fragments (post_id, ordinal, post_type, post_title, post_url, fragment, embedding)
				SELECT i + $offset, 0, 'post', 'title', 'url', 'text', zeroblob(6144) FROM data" );
			$db->exec( "INSERT INTO memberships (plane_set, bucket_code, post_type, fragment_row_key)
				SELECT s.n, 4095, 'post', f.row_key FROM fragments f CROSS JOIN (SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3) s WHERE f.post_id > $offset" );
			$db->commit();
		}
		A::assertSame( 100000, $db->query( 'SELECT COUNT(*) FROM fragments' )->fetchColumn() );
		A::assertSame( 400000, $db->query( 'SELECT COUNT(*) FROM memberships' )->fetchColumn() );
		A::assertTrue( $index->clear() );
		A::assertSame( [ [], [] ], Sqlite_Fixture::rows( $db ) );
	}

	/** @return mixed Work performed by a second process for one concurrency case. */
	protected function worker() {
		if ( 'worker-seed' === $this->mode ) {
			return parent::worker();
		}
		Sqlite_Fixture::adapter();
		if ( 'worker-lock' === $this->mode ) {
			$db = Sqlite_Fixture::db( $this->args[0] );
			$db->exec( 'BEGIN IMMEDIATE' );
			$this->barrier();
			sleep( (int) $this->args[1] );
			$db->exec( 'ROLLBACK' );
			return true;
		}
		$index = ( new Registry() )->resolve();
		if ( 'worker-race' === $this->mode ) {
			$set = Vectors::set( 10, 'post', (int) $this->args[0], (int) $this->args[1] );
			for ( $round = 0; $round < 20; ++$round ) {
				$this->barrier();
				A::assertTrue( $index->replace_post_fragments( 10, $set ) );
				echo "COMMITTED\n";
				fflush( STDOUT );
			}
			return true;
		}
		$sets = [ Vectors::set( 10, 'post', 3, 20 ), Vectors::set( 10, 'post', 2, 10 ) ];
		$times = [];
		stream_set_blocking( STDIN, false );
		do {
			A::assertTrue( $index->replace_post_fragments( 10, $sets[ count( $times ) % 2 ] ) );
			$times[] = hrtime( true );
			if ( 1 === count( $times ) ) {
				echo "FIRST\n";
				fflush( STDOUT );
			}
		} while ( ! fgets( STDIN ) && ! feof( STDIN ) && count( $times ) < 20000 );
		return $times;
	}

	/** Announce readiness and wait for the parent to release the worker. */
	private function barrier() {
		echo "READY\n";
		fflush( STDOUT );
		A::assertSame( "GO\n", fgets( STDIN ) );
	}
}
