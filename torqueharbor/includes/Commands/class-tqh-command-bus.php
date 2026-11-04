<?php
/**
 * Guarded command execution and durable receipt resolution.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Executes whole domain commands without replaying individual statements.
 *
 * @since 1.0.0
 */
final class TQH_Command_Bus {
	/**
	 * Registered handler and pre-transaction authorizer pairs.
	 *
	 * @var array
	 */
	private $tqh_handlers = array();

	/**
	 * Trusted current-authority guards, never selected by request payloads.
	 *
	 * @var array<string,callable>
	 */
	private array $tqh_actor_guards = array();
	/**
	 * Trusted dedicated connection factory.
	 *
	 * @var callable
	 */
	private $tqh_factory;
	/**
	 * Prevents nested transactions across bus instances.
	 *
	 * @var bool
	 */
	private static $tqh_executing = false;

	/**
	 * Whether a raised domain failure invalidated the current whole attempt.
	 *
	 * @var bool
	 */
	private static $tqh_attempt_poisoned = false;

	/**
	 * Invalidates the current attempt even when a handler catches its failure.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_poison_current() {
		if ( self::$tqh_executing ) {
			self::$tqh_attempt_poisoned = true;
		}
	}

	/**
	 * Reports a failure that prevents further unit work or commit.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the active whole attempt is poisoned.
	 */
	public static function tqh_is_poisoned() {
		return self::$tqh_executing && self::$tqh_attempt_poisoned;
	}

	/**
	 * Recognizes only the reserved exact versioned receipt wrapper.
	 *
	 * @since 1.0.0
	 * @param array $stored Decoded current or legacy receipt result.
	 * @return array|null Subject identifiers, empty for a tombstone, or null for legacy results.
	 */
	public static function tqh_receipt_subjects( array $stored ) {
		if ( 1 !== count( $stored ) || ! isset( $stored['tqh_receipt_v1'] ) || ! is_array( $stored['tqh_receipt_v1'] ) ) {
			return null;
		}
		$wrapper = $stored['tqh_receipt_v1'];
		if ( 1 !== ( $wrapper['version'] ?? null ) ) {
			return null;
		}
		if ( 2 === count( $wrapper ) && true === ( $wrapper['redacted'] ?? false ) ) {
			return array();
		}
		if ( 3 !== count( $wrapper ) || ! isset( $wrapper['subjects'], $wrapper['value_json'] ) || ! is_array( $wrapper['subjects'] ) || ! is_string( $wrapper['value_json'] ) || ! array_is_list( $wrapper['subjects'] ) ) {
			return null;
		}
		foreach ( $wrapper['subjects'] as $subject ) {
			if ( ! is_int( $subject ) || 0 >= $subject ) {
				return null;
			}
		}
		return $wrapper['subjects'];
	}

	/**
	 * Returns the original typed result or an explicitly committed privacy tombstone.
	 *
	 * Callers must complete the normal actor, command, key and payload checks first.
	 *
	 * @since 1.0.0
	 * @param array $stored Decoded persisted receipt representation.
	 * @return array|WP_Error Original result, or a non-retryable committed redaction notice.
	 */
	public static function tqh_receipt_value( array $stored ) {
		if ( null === self::tqh_receipt_subjects( $stored ) ) {
			return $stored;
		}
		if ( true === ( $stored['tqh_receipt_v1']['redacted'] ?? false ) ) {
			return new WP_Error(
				'tqh_receipt_redacted',
				TQH_Guarded_Messages::tqh_get( 'This operation committed previously. Its personal response was erased; repeating the operation will not recreate it.', 'torqueharbor' ),
				array(
					'committed'      => true,
					'retry_same_key' => false,
				)
			);
		}
		return TQH_Data::tqh_decode( $stored['tqh_receipt_v1']['value_json'] );
	}

	/**
	 * Wraps validated result JSON without reducing its original nesting or size limit.
	 *
	 * @since 1.0.0
	 * @param array $result Original validated handler result.
	 * @param array $subjects Actual customer identifiers resolved from that result.
	 * @return string Reserved versioned envelope with the unchanged canonical result JSON.
	 */
	public static function tqh_receipt_pack( array $result, array $subjects ) {
		$json = wp_json_encode(
			array(
				'tqh_receipt_v1' => array(
					'version'    => 1,
					'subjects'   => $subjects,
					'value_json' => TQH_Data::tqh_json( $result ),
				),
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		TQH_Data::tqh_require( is_string( $json ) );
		return $json;
	}

	/**
	 * Initializes an execution service with a dedicated connection factory.
	 *
	 * @since 1.0.0
	 *
	 * @param callable|null $connection_factory Optional. Trusted internal connection factory. Default null uses TQH_Connection.
	 */
	public function __construct( $connection_factory = null ) {
		$this->tqh_factory = $connection_factory ?? static function () {
			return new TQH_Connection();
		};
		TQH_Data::tqh_require( is_callable( $this->tqh_factory ) );
	}

	/**
	 * Registers a trusted domain handler and its required authorizer.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $command Unique command identifier.
	 * @param callable $handler Handler receiving unit, payload and actor.
	 * @param callable $authorize Pre-transaction authorizer returning true or WP_Error.
	 */
	public function tqh_register( $command, $handler, $authorize ) {
		TQH_Data::tqh_key( $command );
		TQH_Data::tqh_require( is_callable( $handler ) && is_callable( $authorize ) && ! isset( $this->tqh_handlers[ $command ] ) && ! self::$tqh_executing );
		$this->tqh_handlers[ $command ] = array(
			'handler'   => $handler,
			'authorize' => $authorize,
		);
	}

	/**
	 * Registers the fixed API actor's current-credential guard outside execution.
	 *
	 * The trusted callback reads only this unit and throws on stale authority.
	 *
	 * @since 1.0.0
	 * @param string   $kind Fixed api actor kind.
	 * @param callable $guard Current-row checker receiving unit, actor and command.
	 * @return void
	 */
	public function tqh_register_actor_guard( string $kind, callable $guard ): void {
		TQH_Data::tqh_require( 'api' === $kind && ! self::$tqh_executing && ! isset( $this->tqh_actor_guards[ $kind ] ) );
		$this->tqh_actor_guards[ $kind ] = $guard;
	}

	/**
	 * Executes or resolves one actor-bound idempotent command.
	 *
	 * @since 1.0.0
	 *
	 * @param string    $command Registered command identifier.
	 * @param array     $payload Validated domain input, without external effects.
	 * @param TQH_Actor $actor Verified internal actor.
	 * @param string    $key Stable logical operation key, 1 through 128 bytes.
	 * @return array|WP_Error Committed handler result, or a safe failure/explicit unresolved outcome.
	 */
	public function tqh_execute( $command, array $payload, TQH_Actor $actor, $key ) {
		if ( self::$tqh_executing ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_nested_command', TQH_Guarded_Messages::tqh_get( 'A nested operation cannot start another transaction.', 'torqueharbor' ) );
		}
		TQH_Guarded_Messages::tqh_prime();
		$owns_execution = false;
		try {
			TQH_Data::tqh_key( $command );
			TQH_Data::tqh_require( is_string( $key ) && 0 < strlen( $key ) && 128 >= strlen( $key ) );
			if ( ! isset( $this->tqh_handlers[ $command ] ) ) {
				return new WP_Error( 'tqh_unknown_command', TQH_Guarded_Messages::tqh_get( 'This operation is unavailable.', 'torqueharbor' ) );
			}
			$definition = $this->tqh_handlers[ $command ];
			$authorized = call_user_func( $definition['authorize'], $payload, $actor );
			if ( is_wp_error( $authorized ) ) {
				return $authorized;
			}
			if ( true !== $authorized ) {
				return new WP_Error( 'tqh_forbidden', TQH_Guarded_Messages::tqh_get( 'You are not allowed to perform this operation.', 'torqueharbor' ) );
			}
			$digest              = hash( 'sha256', TQH_Data::tqh_json( $payload ) );
			$actor_identity      = $actor->tqh_identity();
			$key_digest          = hash( 'sha256', $key );
			$identity            = hash( 'sha256', $actor_identity . ':' . $command . ':' . $key_digest );
			self::$tqh_executing = true;
			$owns_execution      = true;
			$uncertain           = false;
			for ( $attempt = 0; 2 > $attempt; ++$attempt ) {
				self::$tqh_attempt_poisoned = false;
				$connection                 = null;
				$unit                       = null;
				$committing                 = false;
				try {
					$connection = call_user_func( $this->tqh_factory );
					TQH_Data::tqh_require( $connection instanceof TQH_Connection );
					$connection->tqh_verify_schema();
					$connection->tqh_begin();
					$unit = new TQH_Unit_Of_Work( $connection, true, $command );
					if ( 'api' === $actor->tqh_kind() ) {
						if ( ! isset( $this->tqh_actor_guards['api'] ) ) {
							TQH_Domain_Exception::tqh_raise( 'tqh_api_unavailable', TQH_Guarded_Messages::tqh_get( 'This API credential cannot be validated currently.', 'torqueharbor' ), array( 'status' => 403 ) );
						}
						$guarded = call_user_func( $this->tqh_actor_guards['api'], $unit, $actor, $command );
						TQH_Data::tqh_require( null === $guarded || true === $guarded );
					}
					$receipt = $connection->get_row( $connection->prepare( 'SELECT id,command_identity,actor_identity,command,key_digest,payload_digest,result,created_at FROM %i WHERE command_identity = %s FOR UPDATE', $connection->tqh_table( 'receipts' ), $identity ), ARRAY_A );
					if ( null !== $receipt ) {
						if ( ! hash_equals( $receipt['payload_digest'], $digest ) || ! hash_equals( $receipt['actor_identity'], $actor_identity ) || $receipt['command'] !== $command || ! hash_equals( $receipt['key_digest'], $key_digest ) ) {
							TQH_Domain_Exception::tqh_raise( 'tqh_idempotency_mismatch', TQH_Guarded_Messages::tqh_get( 'This action key was already used with different values.', 'torqueharbor' ) );
						}
						$stored = TQH_Data::tqh_decode( $receipt['result'] );
						$connection->tqh_abort();
						return self::tqh_receipt_value( $stored );
					}
					// A fresh guard proves the previous attempt ended before absence is acted on.
					$uncertain = false;
					$result    = call_user_func( $definition['handler'], $unit, $payload, $actor );
					TQH_Data::tqh_require( is_array( $result ) );
					if ( self::$tqh_attempt_poisoned ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_transaction_failed', TQH_Guarded_Messages::tqh_get( 'The operation could not be completed safely. Retry the complete action.', 'torqueharbor' ) );
					}
					$result = TQH_Data::tqh_decode( TQH_Data::tqh_json( $result ) );
					$connection->insert(
						$connection->tqh_table( 'receipts' ),
						array(
							'command_identity' => $identity,
							'actor_identity'   => $actor_identity,
							'command'          => $command,
							'key_digest'       => $key_digest,
							'payload_digest'   => $digest,
							'result'           => self::tqh_receipt_pack( $result, $unit->tqh_privacy_subjects( $result ) ),
							'created_at'       => gmdate( 'Y-m-d H:i:s' ),
						)
					);
					$committing = true;
					$connection->query( 'COMMIT' );
					return $result;
				} catch ( Throwable $error ) {
					$uncertain = $uncertain || $committing;
					if ( $connection instanceof TQH_Connection ) {
						if ( $committing ) {
							$connection->tqh_close();
						} else {
							$connection->tqh_abort();
						}
					}
					if ( $uncertain && ! $committing && 1 === $attempt ) {
						return new WP_Error( 'tqh_commit_unresolved', TQH_Guarded_Messages::tqh_get( 'The saved outcome could not yet be confirmed. Retry the same action key before making another booking or payment.', 'torqueharbor' ), array( 'retry_same_key' => true ) );
					}
					if ( $error instanceof TQH_Domain_Exception && ! $committing && ! in_array( $error->tqh_category(), array( 'tqh_database_statement', 'tqh_transaction_failed', 'tqh_database_unavailable' ), true ) ) {
						return $error->tqh_error();
					}
					if ( 1 === $attempt ) {
						if ( $uncertain ) {
							return new WP_Error( 'tqh_commit_unresolved', TQH_Guarded_Messages::tqh_get( 'The saved outcome could not yet be confirmed. Retry the same action key before making another booking or payment.', 'torqueharbor' ), array( 'retry_same_key' => true ) );
						}
						return $error instanceof TQH_Domain_Exception ? $error->tqh_error() : new WP_Error( 'tqh_command_failed', TQH_Guarded_Messages::tqh_get( 'The operation could not be completed safely.', 'torqueharbor' ) );
					}
				} finally {
					if ( $unit instanceof TQH_Unit_Of_Work ) {
						$unit->tqh_close();
					}
					if ( $connection instanceof TQH_Connection ) {
						$connection->tqh_close();
					}
				}
			}
			return new WP_Error( 'tqh_command_failed', TQH_Guarded_Messages::tqh_get( 'The operation could not be completed safely.', 'torqueharbor' ) );
		} catch ( TQH_Domain_Exception $error ) {
			return $error->tqh_error();
		} catch ( Throwable $error ) {
			return new WP_Error( 'tqh_command_failed', TQH_Guarded_Messages::tqh_get( 'The operation could not be completed safely.', 'torqueharbor' ) );
		} finally {
			if ( $owns_execution ) {
				self::$tqh_executing        = false;
				self::$tqh_attempt_poisoned = false;
			}
		}
	}
}
