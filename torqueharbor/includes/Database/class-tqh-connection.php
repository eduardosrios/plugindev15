<?php
/**
 * Dedicated strict WordPress database connection.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prevents WordPress connection replacement and statement replay.
 *
 * @since 1.0.0
 */
class TQH_Connection extends wpdb {
	/**
	 * Whether explicit initial connection creation is permitted.
	 *
	 * @var bool
	 */
	private $tqh_initializing = true;
	/**
	 * Whether initialization has already attempted a connection.
	 *
	 * @var bool
	 */
	private $tqh_connection_attempted = false;
	/**
	 * Whether a strict statement failure has poisoned this attempt.
	 *
	 * @var bool
	 */
	private $tqh_poisoned = false;
	/**
	 * Whether the rollback-only cleanup path is active.
	 *
	 * @var bool
	 */
	private $tqh_cleaning = false;
	/**
	 * Validated installation table prefix.
	 *
	 * @var string
	 */
	private $tqh_prefix;

	/**
	 * Whether this connection verified its participating transactional tables.
	 *
	 * @var bool
	 */
	private $tqh_schema_verified = false;

	/**
	 * Whether this live attempt holds the permanent scheduler guard.
	 *
	 * @var bool
	 */
	private $tqh_guarded = false;

	/**
	 * Random per-connection SQL percent escape token.
	 *
	 * @var string
	 */
	private $tqh_placeholder = '';

	/**
	 * Opens one dedicated connection without the parent's early display path.
	 *
	 * @since 1.0.0
	 *
	 * @throws TQH_Domain_Exception When initialization cannot be verified.
	 */
	public function __construct() {
		global $wpdb;
		$this->tqh_placeholder = '{tqh-' . bin2hex( random_bytes( 24 ) ) . '}';
		$this->dbuser          = DB_USER;
		$this->dbpassword      = DB_PASSWORD;
		$this->dbname          = DB_NAME;
		$this->dbhost          = DB_HOST;
		$this->hide_errors();
		$this->suppress_errors( true );
		$this->tqh_prefix = $wpdb->prefix;
		TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9_]+$/D', $this->tqh_prefix ) );
		try {
			$connected              = $this->db_connect( false );
			$this->tqh_initializing = false;
			if ( ! $connected || ! $this->ready ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_database_unavailable', TQH_Guarded_Messages::tqh_get( 'The vehicle records database is unavailable.', 'torqueharbor' ) );
			}
			$this->set_charset( $this->dbh, 'utf8mb4', 'utf8mb4_unicode_ci' );
			$this->query( "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'" );
			$actual = $this->get_row( 'SELECT DATABASE() AS database_name, @@character_set_connection AS connection_charset', ARRAY_A );
			if ( ! is_array( $actual ) || DB_NAME !== $actual['database_name'] || 'utf8mb4' !== $actual['connection_charset'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_database_configuration', TQH_Guarded_Messages::tqh_get( 'The vehicle records database configuration must be repaired.', 'torqueharbor' ) );
			}
		} catch ( TQH_Domain_Exception $error ) {
			$this->tqh_initializing = false;
			$this->tqh_close();
			throw $error;
		} catch ( Throwable $error ) {
			$this->tqh_initializing = false;
			$this->tqh_close();
			TQH_Domain_Exception::tqh_raise( 'tqh_database_unavailable', TQH_Guarded_Messages::tqh_get( 'The vehicle records database is unavailable.', 'torqueharbor' ) );
		}
	}

	/**
	 * Permits only the explicit initial connection attempt.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $allow_bail Optional. Inherited signature; display bail is never allowed. Default true.
	 * @return bool Whether initial connection setup succeeded.
	 */
	public function db_connect( $allow_bail = true ) {
		if ( ! $this->tqh_initializing || $this->tqh_connection_attempted ) {
			return false;
		}
		$this->tqh_connection_attempted = true;
		$driver                         = new mysqli_driver();
		$report_mode                    = $driver->report_mode;
		try {
			return parent::db_connect( false );
		} finally {
			$driver->report_mode = $report_mode;
		}
	}

	/**
	 * Refuses every implicit reconnect and replay request.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $allow_bail Optional. Inherited signature; unused. Default true.
	 * @return false Reconnection is never permitted.
	 */
	public function check_connection( $allow_bail = true ) {
		return false;
	}

	/**
	 * Executes a statement once and poisons the attempt on any failure.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query Prepared database statement.
	 * @return int|bool Successful affected-row count or DDL result, including zero.
	 * @throws TQH_Domain_Exception When this or an earlier statement failed.
	 */
	public function query( $query ) {
		if ( $this->tqh_poisoned && ! $this->tqh_cleaning ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_transaction_failed', TQH_Guarded_Messages::tqh_get( 'The operation could not be completed safely. Retry the complete action.', 'torqueharbor' ) );
		}
		try {
			if ( ! is_string( $query ) || '' === trim( $query ) || 1 !== preg_match( '//u', $query ) || ( ! $this->ready && ! $this->tqh_initializing ) || ! $this->dbh instanceof mysqli ) {
				$this->tqh_invalid_statement();
			}
			$query = $this->remove_placeholder_escape( $query );
			// Valid UTF-8 is preserved exactly; the strict session rejects invalid stored values.
			$this->check_current_query = false;
			$result                    = parent::query( $query );
			if ( false === $result ) {
				$this->tqh_poisoned = true;
				TQH_Domain_Exception::tqh_raise( 'tqh_database_statement', TQH_Guarded_Messages::tqh_get( 'The operation could not be completed safely. Retry the complete action.', 'torqueharbor' ) );
			}
			if ( 1 === preg_match( '/^\s*(COMMIT|ROLLBACK)\b/i', $query ) ) {
				$this->tqh_guarded = false;
			}
			return $result;
		} catch ( Throwable $error ) {
			$this->tqh_poisoned = true;
			TQH_Domain_Exception::tqh_raise( 'tqh_database_statement', TQH_Guarded_Messages::tqh_get( 'The operation could not be completed safely. Retry the complete action.', 'torqueharbor' ) );
		}
	}



	/**
	 * Keeps SQL errors out of global diagnostics and customer output.
	 *
	 * The query wrapper converts the parent's false result into a safe failure.
	 *
	 * @since 1.0.0
	 *
	 * @param string $str Optional. Database error text, deliberately unused. Default empty.
	 * @return false Error details are never copied or displayed.
	 */
	public function print_error( $str = '' ) {
		return false;
	}

	/**
	 * Retains opt-in query timing without recording personal SQL values.
	 *
	 * The standard logging filter receives only the redacted diagnostic record.
	 * Ordinary query filters retain their normal WordPress API behavior.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query Executed SQL, deliberately omitted from diagnostics.
	 * @param float  $query_time Time spent executing the statement.
	 * @param string $query_callstack Caller summary, deliberately omitted.
	 * @param float  $query_start Query start time.
	 * @param array  $query_data Custom diagnostic data, deliberately omitted.
	 */
	public function log_query( $query, $query_time, $query_callstack, $query_start, $query_data ) {
		parent::log_query( '/* TorqueHarbor SQL values redacted */', $query_time, '', $query_start, array() );
	}

	/**
	 * Keeps preparation errors outside WordPress callback-bearing diagnostics.
	 *
	 * Only ordinary owned-query placeholders are accepted. Unsupported formats
	 * fail the complete attempt instead of invoking a global error callback.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query SQL template with ordinary placeholders.
	 * @param mixed  ...$args Scalar arguments, or one argument array.
	 * @return string Prepared statement.
	 */
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		if ( ! is_string( $query ) || '' === $query || 1 !== preg_match( '//u', $query ) || ! array_is_list( $args ) || ( ! $this->ready && ! $this->tqh_initializing ) || ! $this->dbh instanceof mysqli || $this->tqh_poisoned ) {
			$this->tqh_invalid_statement();
		}
		$parts = preg_split( '/(%[%sdfFi])/', $query, -1, PREG_SPLIT_DELIM_CAPTURE );
		$index = 0;
		foreach ( $parts as $position => $part ) {
			if ( 0 === $position % 2 ) {
				if ( str_contains( $part, '%' ) ) {
					$this->tqh_invalid_statement();
				}
				continue;
			}
			if ( '%%' === $part ) {
				continue;
			}
			if ( ! array_key_exists( $index, $args ) ) {
				$this->tqh_invalid_statement();
			}
			$value = $args[ $index ];
			if ( null !== $value && ! is_scalar( $value ) ) {
				$this->tqh_invalid_statement();
			}
			if ( is_string( $value ) && 1 !== preg_match( '//u', $value ) ) {
				$this->tqh_invalid_statement();
			}
			if ( is_float( $value ) && ! is_finite( $value ) ) {
				$this->tqh_invalid_statement();
			}
			if ( '%i' === $part && ( ! is_string( $value ) || 1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $value ) ) ) {
				$this->tqh_invalid_statement();
			}
			++$index;
		}
		if ( 0 === $index || count( $args ) !== $index ) {
			$this->tqh_invalid_statement();
		}
		return parent::prepare( $query, $args );
	}

	/**
	 * Supplies a connection-local escape token without registering a query hook.
	 *
	 * @since 1.0.0
	 *
	 * @return string Random token established before transactional work.
	 */
	public function placeholder_escape() {
		return $this->tqh_placeholder;
	}

	/**
	 * Avoids callback-bearing collation discovery on the verified UTF-8 session.
	 *
	 * Strict server validation rejects invalid or oversized text atomically.
	 * The connection never strips text or silently retries another statement.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query Prepared statement, unused by this fixed-session check.
	 * @return false No dynamic collation lookup is performed.
	 */
	protected function check_safe_collation( $query ) {
		return false;
	}

	/**
	 * Validates owned write fields without WordPress metadata filters.
	 *
	 * @since 1.0.0
	 *
	 * @param string       $table Owned table name.
	 * @param array        $data Values keyed by safe column identifiers.
	 * @param string|array $format Ordinary WordPress value formats.
	 * @return array|false Validated value/format pairs, or failure.
	 */
	protected function process_fields( $table, $data, $format ) {
		$owned = array();
		foreach ( TQH_Schema::tqh_tables() as $suffix ) {
			$owned[] = $this->tqh_table( $suffix );
		}
		if ( ! in_array( $table, $owned, true ) || ! is_array( $data ) || ! $data ) {
			return false;
		}
		foreach ( $data as $column => $value ) {
			if ( ! is_string( $column ) || 1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $column ) || ( null !== $value && ! is_scalar( $value ) ) ) {
				return false;
			}
			if ( ( is_string( $value ) && 1 !== preg_match( '//u', $value ) ) || ( is_float( $value ) && ! is_finite( $value ) ) ) {
				return false;
			}
		}
		$fields = $this->process_field_formats( $data, $format );
		foreach ( $fields as $field ) {
			if ( ! in_array( $field['format'], array( '%s', '%d', '%f', '%F' ), true ) ) {
				return false;
			}
		}
		return $fields;
	}

	/**
	 * Rejects invalid preparation without exposing SQL or executing callbacks.
	 *
	 * @since 1.0.0
	 *
	 * @return never This method always rejects the complete attempt.
	 * @throws TQH_Domain_Exception Always, with a safe statement category.
	 */
	private function tqh_invalid_statement(): never {
		$this->tqh_poisoned = true;
		TQH_Domain_Exception::tqh_raise( 'tqh_database_statement', TQH_Guarded_Messages::tqh_get( 'The operation could not be completed safely. Retry the complete action.', 'torqueharbor' ) );
	}

	/**
	 * Resolves an allowlisted owned table identifier.
	 *
	 * @since 1.0.0
	 *
	 * @param string $suffix Owned schema table suffix.
	 * @return string Validated full table name.
	 */
	public function tqh_table( $suffix ) {
		TQH_Data::tqh_require( in_array( $suffix, TQH_Schema::tqh_tables(), true ) );
		return $this->tqh_prefix . 'tqh_' . $suffix;
	}

	/**
	 * Inserts strictly, including validation failures before query execution.
	 *
	 * @since 1.0.0
	 *
	 * @param string       $table Owned table identifier.
	 * @param array        $data Column values.
	 * @param array|string $format Optional. WordPress field formats. Default null.
	 * @return int Inserted row count.
	 * @throws TQH_Domain_Exception When validation or SQL fails.
	 */
	public function insert( $table, $data, $format = null ) {
		$result = parent::insert( $table, $data, $format );
		return $this->tqh_write_result( $result );
	}

	/**
	 * Updates strictly without mistaking zero affected rows for failure.
	 *
	 * @since 1.0.0
	 *
	 * @param string            $table Owned table identifier.
	 * @param array             $data Changed column values.
	 * @param array             $where Exact matching columns.
	 * @param array|string|null $format Optional. Value formats. Default null.
	 * @param array|string|null $where_format Optional. Predicate formats. Default null.
	 * @return int Affected row count, including zero.
	 */
	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$result = parent::update( $table, $data, $where, $format, $where_format );
		return $this->tqh_write_result( $result );
	}

	/**
	 * Deletes strictly while preserving an exact zero-row success.
	 *
	 * @since 1.0.0
	 *
	 * @param string            $table Owned table identifier.
	 * @param array             $where Exact matching columns.
	 * @param array|string|null $where_format Optional. Predicate formats. Default null.
	 * @return int Deleted row count, including zero.
	 */
	public function delete( $table, $where, $where_format = null ) {
		$result = parent::delete( $table, $where, $where_format );
		return $this->tqh_write_result( $result );
	}

	/**
	 * Poisons failures from wpdb field validation as well as statements.
	 *
	 * @since 1.0.0
	 *
	 * @param int|false $result WordPress write result.
	 * @return int Successful row count.
	 * @throws TQH_Domain_Exception When a write failed before query execution.
	 */
	private function tqh_write_result( $result ) {
		if ( false === $result ) {
			$this->tqh_poisoned = true;
			TQH_Domain_Exception::tqh_raise( 'tqh_database_statement', TQH_Guarded_Messages::tqh_get( 'The operation could not be completed safely. Retry the complete action.', 'torqueharbor' ) );
		}
		return $result;
	}

	/**
	 * Verifies all participating engines and the permanent guard before writes.
	 *
	 * @since 1.0.0
	 *
	 * @throws TQH_Domain_Exception When a transaction prerequisite is absent.
	 */
	public function tqh_verify_schema() {
		foreach ( TQH_Schema::tqh_tables() as $suffix ) {
			$engine = $this->get_var( $this->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $this->tqh_table( $suffix ) ) );
			if ( 'InnoDB' !== $engine ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_schema_unavailable', TQH_Guarded_Messages::tqh_get( 'Repair the TorqueHarbor database tables before changing records.', 'torqueharbor' ) );
			}
		}
		$unique = $this->get_var( $this->prepare( "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = 'command_identity' AND NON_UNIQUE = 0", $this->tqh_table( 'receipts' ) ) );
		if ( 1 !== (int) $unique ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_schema_unavailable', TQH_Guarded_Messages::tqh_get( 'Repair the TorqueHarbor command receipt index before changing records.', 'torqueharbor' ) );
		}
		$this->tqh_schema_verified = true;
	}

	/**
	 * Starts a complete command transaction and locks its permanent guard.
	 *
	 * @since 1.0.0
	 */
	public function tqh_begin() {
		TQH_Data::tqh_require( $this->tqh_schema_verified && ! $this->tqh_guarded && ! $this->tqh_poisoned );
		$this->query( 'START TRANSACTION' );
		$guard = $this->get_var( $this->prepare( 'SELECT id FROM %i WHERE id = 1 FOR UPDATE', $this->tqh_table( 'scheduler_guard' ) ) );
		if ( 1 !== (int) $guard ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_guard_unavailable', TQH_Guarded_Messages::tqh_get( 'Repair the TorqueHarbor scheduling guard before changing records.', 'torqueharbor' ) );
		}
		$this->tqh_guarded = true;
	}

	/**
	 * Reports whether guarded writes remain valid on this exact attempt.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the verified guard is held and the attempt is healthy.
	 */
	public function tqh_is_guarded() {
		return $this->tqh_guarded && ! $this->tqh_poisoned && $this->ready;
	}

	/**
	 * Rolls back only the existing connection and discards it.
	 *
	 * @since 1.0.0
	 */
	public function tqh_abort() {
		$this->tqh_cleaning = true;
		try {
			$this->query( 'ROLLBACK' );
		} catch ( Throwable $error ) {
			// Cleanup cannot replace the original failure or establish rollback success.
			$this->tqh_poisoned = true;
		}
		$this->tqh_close();
	}

	/**
	 * Closes this attempt without changing the global WordPress connection.
	 *
	 * @since 1.0.0
	 */
	public function tqh_close() {
		$this->tqh_guarded = false;
		try {
			parent::close();
		} catch ( Throwable $error ) {
			// Discarding a failed handle must not expose connection details.
			$this->ready = false;
		}
		$this->tqh_poisoned = true;
	}
}
