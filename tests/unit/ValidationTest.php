<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Tests\Fake_Wpdb;
use JET_AI_Search\Tests\Mysql_Test_Case;
use JET_AI_Search\Tests\Vectors;
use JET_AI_Search\Vector_Index\Adapters\Mysql_Vector\Index;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * AC-11 Validation before commit (unit level): invalid sets return WP_Error and send no SQL.
 */
class ValidationTest extends TestCase {

	/**
	 * @return array<string, array{0: callable}>
	 */
	public function invalid_sets() {

		$mutate = function ( callable $change ) {
			return function () use ( $change ) {
				$set = Vectors::set( 10, 'post', 3, 500 );
				$change( $set[1] );
				return $set;
			};
		};

		return [
			'1535 numbers' => [ $mutate( function ( &$f ) { array_pop( $f['embedding'] ); } ) ],
			'NaN'          => [ $mutate( function ( &$f ) { $f['embedding'][7] = NAN; } ) ],
			'INF'          => [ $mutate( function ( &$f ) { $f['embedding'][7] = INF; } ) ],
			'-INF'         => [ $mutate( function ( &$f ) { $f['embedding'][7] = -INF; } ) ],
			'1e39'         => [ $mutate( function ( &$f ) { $f['embedding'][7] = 1e39; } ) ],
			'non-numeric'  => [ $mutate( function ( &$f ) { $f['embedding'][7] = 'abc'; } ) ],
			'no embedding' => [ $mutate( function ( &$f ) { unset( $f['embedding'] ); } ) ],
		];

	}

	/**
	 * @dataProvider invalid_sets
	 *
	 * @param callable $make_set
	 */
	public function test_invalid_set_is_rejected_before_any_sql( $make_set ) {

		$db    = new Fake_Wpdb();
		$db->on( '/.*/', [] );
		$index = new Index( $db, [ 'generation' => 1, 'dimension' => Vectors::D ] );

		$result = $index->replace_post_fragments( 10, $make_set() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		Mysql_Test_Case::assertSafeMessage( $result->get_error_message() );
		$this->assertSame( [], $db->log, 'Validation must fail before any query' );

	}

	public function test_invalid_post_id_is_rejected() {
		$db    = new Fake_Wpdb();
		$index = new Index( $db, [ 'generation' => 1, 'dimension' => Vectors::D ] );
		$this->assertInstanceOf( \WP_Error::class, $index->replace_post_fragments( 0, Vectors::set( 0, 'post', 1, 1 ) ) );
		$this->assertSame( [], $db->log );
	}

}
