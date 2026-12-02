<?php
namespace JET_AI_Search\Tests\Integration;

use JET_AI_Search\Tests\Test_DB;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Search_Fixtures;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Registry;

/**
 * AC-04 Unusable live generation is reported, not hidden.
 */
class LiveGenerationTest extends Mysql_Test_Case {

	/**
	 * @return array
	 */
	public function breakages() {
		return [
			'missing metadata'    => [ 'metadata', 'metadata' ],
			'table dropped'      => [ 'drop', 'missing' ],
			'schema version 2'   => [ 'schema_version = 2', 'schema' ],
			'different model'    => [ "model = 'text-embedding-ada-002'", 'model' ],
			// A D other than the setting is reported through the embedding status (API-002); only an
			// unsupported D makes the generation unusable.
			'unsupported dimension' => [ 'dimension = 300', 'dimension' ],
		];
	}

	/**
	 * @dataProvider breakages
	 *
	 * @param string $change  'drop' or a SET clause for the live metadata row.
	 * @param string $needle  Word the probe reason must contain.
	 */
	public function test_unusable_live_generation( $change, $needle ) {

		$index = $this->make_live();
		$this->assertNotWPError( $index->replace_post_fragments( 10, Vectors::set( 10, 'post', 2, 1 ) ) );
		update_option( Registry::ACTIVE_OPTION, 'mysql_vector' );

		$live = array_keys( wp_list_filter( $this->metadata(), [ 'state' => 'live' ] ) )[0];

		if ( 'drop' === $change ) {
			$this->db->query( 'DROP TABLE `' . $this->generation_table( $live ) . '`' );
		} elseif ( 'metadata' === $change ) {
			$this->db->query( "DELETE FROM `{$this->prefix}jet_ai_vec_meta`" );
		} else {
			$this->db->query( "UPDATE `{$this->prefix}jet_ai_vec_meta` SET $change WHERE generation = $live" );
		}

		$tables  = Test_DB::tables( $this->db, $this->prefix );
		$adapter = $this->adapter();
		$probe   = $adapter->safe_probe();

		$this->assertFalse( $probe['supported'] );
		$this->assertStringContainsStringIgnoringCase( $needle, $probe['reason'] );
		self::assertSafeMessage( $probe['reason'] );

		$strategy = $adapter->create_index();
		foreach ( [
			'count'   => function () use ( $strategy ) { return $strategy->count_indexed_posts_by_type(); },
			'read'    => function () use ( $strategy ) { return $strategy->read_post_batch( 0, 10 ); },
			'replace' => function () use ( $strategy ) { return $strategy->replace_post_fragments( 11, Vectors::set( 11, 'post', 1, 9 ) ); },
		] as $operation => $call ) {
			$result = $call();
			$this->assertWPError( $result, "$operation must return WP_Error" );
			self::assertSafeMessage( $result->get_error_message() );
		}

		$search = Search_Fixtures::registry( $this->db )->resolve()->search( Search_Fixtures::vector() );
		$this->assertWPError( $search, 'AC-11: search must report the unusable live generation' );
		self::assertSafeMessage( $search->get_error_message() );
		$this->assertSame( $tables, Test_DB::tables( $this->db, $this->prefix ), 'No table may be created' );

	}

}
