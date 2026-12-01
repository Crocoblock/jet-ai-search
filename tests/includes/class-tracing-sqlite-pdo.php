<?php
namespace JET_AI_Search\Tests;

/** Real SQLite connection with statement recording and narrowly scripted failures. */
class Tracing_Sqlite_Pdo extends \PDO {

	/** @var string[] SQL attempted on this connection. */
	public $statements = [];
	/** @var string Fault for the current fixture. */
	public $fault = '';
	/** @var array Executed SQL and its typed parameters when tracing is enabled. */
	public $executed = [];
	/** @var callable|null Callback before an executed statement, or null to disable tracing. */
	public $observe;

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
		$this->setAttribute( \PDO::ATTR_STATEMENT_CLASS, [ Tracing_Sqlite_Statement::class, [ $this ] ] );
	}

	/** Record the SQL and simulate an incorrectly acquired second lock when requested. */
	public function exec( string $statement ): int|false {
		$this->statements[] = $statement;
		$this->record( $statement, [] );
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
		$this->record( $query, [] );
		return parent::query( $query, $fetchMode, ...$fetchModeArgs );
	}
	/**
	 * Record an execution and let tests inject a fault before SQLite runs it.
	 *
	 * @param string $sql Statement text.
	 * @param array $parameters Bound values and PDO types in placeholder order.
	 */
	public function record( string $sql, array $parameters ): void {
		if ( null !== $this->observe ) {
			$this->executed[] = [ $sql, $parameters ];
			( $this->observe )( $sql, $parameters );
		}
	}
}

/** Capture prepared statements when they run, including repeated executions. */
class Tracing_Sqlite_Statement extends \PDOStatement {

	/** @var Tracing_Sqlite_Pdo Connection that owns this statement. */
	private $connection;

	/** @var array Values and PDO types most recently bound to each placeholder. */
	private $bindings = [];

	/** @param Tracing_Sqlite_Pdo $connection Connection used to record execution. */
	protected function __construct( Tracing_Sqlite_Pdo $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Bind a value and record its type.
	 *
	 * @param string|int $param Placeholder.
	 * @param mixed $value Bound value.
	 * @param int $type PDO parameter type.
	 * @return bool Whether PDO bound the value.
	 */
	public function bindValue( string|int $param, mixed $value, int $type = \PDO::PARAM_STR ): bool {
		$this->bindings[ $param ] = [ $value, $type ];
		return parent::bindValue( $param, $value, $type );
	}

	/**
	 * Record and run the prepared statement.
	 *
	 * @param array|null $params Values passed directly to PDO, which treats them as strings.
	 * @return bool Whether the execution succeeded.
	 */
	public function execute( ?array $params = null ): bool {
		$bindings = $this->bindings;
		ksort( $bindings );
		if ( null !== $params ) {
			$bindings = array_map( static function ( $value ) { return [ $value, \PDO::PARAM_STR ]; }, $params );
		}
		$this->connection->record( $this->queryString, array_values( $bindings ) );
		return parent::execute( $params );
	}
}
