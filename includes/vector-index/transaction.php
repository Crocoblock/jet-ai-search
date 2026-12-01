<?php
namespace JET_AI_Search\Vector_Index;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Guard against committing a transaction the caller left open on the shared connection.
 *
 * START TRANSACTION implicitly commits an open transaction. MySQL has no `@@in_transaction`, and
 * INNODB_TRX and performance_schema need privileges the WordPress account may lack. A one-shot
 * SET TRANSACTION statement is refused (error 1568) while a transaction is open, commits nothing
 * and needs no privilege, so it is issued right before every START TRANSACTION. MariaDB refuses
 * it the same way. Used by mysql_scan (STORE-002) and mysql_vector (STORE-003).
 */
class Transaction {

	/**
	 * Characteristic for writes. It leaves the session's isolation level unchanged.
	 */
	const READ_WRITE = 'READ WRITE';

	/**
	 * Characteristic for snapshot reads, which must be consistent on READ COMMITTED sites too.
	 */
	const SNAPSHOT = 'ISOLATION LEVEL REPEATABLE READ';

	/**
	 * Refusal because the caller has a transaction open on the connection.
	 */
	const OPEN = 'open';

	/**
	 * Refusal because the statement failed for another reason or a `query` filter canceled it.
	 */
	const FAILED = 'failed';

	/**
	 * MySQL error number for a SET TRANSACTION refused inside a transaction.
	 */
	const ER_CANT_CHANGE_TX_CHARACTERISTICS = 1568;

	/**
	 * Set the next transaction's characteristic, unless a transaction is already open.
	 *
	 * @param  \wpdb  $wpdb           Connection that will start the transaction.
	 * @param  string $characteristic self::READ_WRITE or self::SNAPSHOT.
	 * @return string|null Null when the transaction may start, otherwise self::OPEN or self::FAILED.
	 *                     On a refusal the caller must not issue START TRANSACTION, COMMIT or ROLLBACK.
	 */
	public static function prepare( \wpdb $wpdb, $characteristic ) {

		if ( self::READ_WRITE !== $characteristic && self::SNAPSHOT !== $characteristic ) {
			return self::FAILED;
		}

		// A refusal is an expected outcome, so wpdb must not log or print it.
		$suppressed = $wpdb->suppress_errors( true );
		try {
			if ( false !== $wpdb->query( 'SET TRANSACTION ' . $characteristic ) ) {
				return null;
			}

			// A canceled statement leaves the previous statement's error number, which is not 1568.
			$open = $wpdb->dbh instanceof \mysqli && self::ER_CANT_CHANGE_TX_CHARACTERISTICS === $wpdb->dbh->errno;

			return $open ? self::OPEN : self::FAILED;
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}

	}

}
