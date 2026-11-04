<?php
/**
 * Durable payment reservations and correlated provider orchestration.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Separates guarded financial effects from authenticated outside-unit transport.
 *
 * @since 1.0.0
 */
final class TQH_Payment_Operations {

	/**
	 * Initialized services, never accessed from a guard.
	 *
	 * @var TQH_Plugin|null
	 */
	private static ?TQH_Plugin $tqh_plugin = null;

	/**
	 * Safe account descriptions captured before command entry.
	 *
	 * @var array
	 */
	private static array $tqh_providers = array();

	/**
	 * Registers fixed commands and the verified adapter receipt consumer.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized application services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		if ( did_action( 'tqh_register_commands' ) ) {
			self::tqh_register( $plugin->tqh_commands() );
		} else {
			add_action(
				'tqh_register_commands',
				static function () use ( $plugin ): void {
					self::tqh_register( $plugin->tqh_commands() );
				}
			);
		}
	}

	/**
	 * Registers the fixed online commands after all module services exist.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual shared guarded command bus.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		foreach ( array(
			'finance.online.prepare'        => 'tqh_prepare',
			'finance.online.prepare_action' => 'tqh_prepare_action',
			'finance.online.dispatch'       => 'tqh_dispatch',
		) as $command => $method ) {
			$bus->tqh_register( $command, array( __CLASS__, $method ), array( __CLASS__, 'tqh_authorize_customer' ) );
		}
		$bus->tqh_register( 'finance.online.apply', array( __CLASS__, 'tqh_apply' ), array( __CLASS__, 'tqh_authorize_fact' ) );
		$bus->tqh_register( 'finance.online.reject', array( __CLASS__, 'tqh_reject' ), array( __CLASS__, 'tqh_authorize_fact' ) );
		if ( function_exists( 'tqh_payments_set_event_handler' ) ) {
			tqh_payments_set_event_handler( array( __CLASS__, 'tqh_receive' ) );
		}
	}

	/**
	 * Accepts only identities established by the installation's actual endpoints.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed command payload.
	 * @param TQH_Actor $actor Captured current identity.
	 * @return true|WP_Error Identity gate; actual account ownership is checked inside.
	 */
	public static function tqh_authorize_customer( array $payload, TQH_Actor $actor ): true|WP_Error {
		return in_array( $actor->tqh_kind(), array( 'user', 'api', 'public' ), true ) && ! array_key_exists( 'actor', $payload ) ? true : new WP_Error( 'tqh_payment_identity', TQH_Guarded_Messages::tqh_get( 'This payment identity is unavailable.', 'torqueharbor' ) );
	}

	/**
	 * Binds authenticated adapter facts to their prepared immutable receipt digest.
	 *
	 * @since 1.0.0
	 * @param array     $payload Actual trusted provider result, not a browser object.
	 * @param TQH_Actor $actor Provider identity created after protocol verification.
	 * @return true|WP_Error Exact protocol-context decision outside the guard.
	 */
	public static function tqh_authorize_fact( array $payload, TQH_Actor $actor ): true|WP_Error {
		$context = $actor->tqh_context();
		return 'provider' === $actor->tqh_kind() && ( $context['provider'] ?? null ) === ( $payload['provider'] ?? null ) && hash_equals( self::tqh_digest( $payload ), $context['reference'] ?? '' ) ? true : new WP_Error( 'tqh_payment_fact', TQH_Guarded_Messages::tqh_get( 'This payment result has not been authenticated.', 'torqueharbor' ) );
	}

	/**
	 * Computes a deterministic digest without callbacks or permissive coercion.
	 *
	 * @since 1.0.0
	 * @param array $value Trusted normalized scalar structure.
	 * @return string SHA256 of canonical JSON.
	 */
	public static function tqh_digest( array $value ): string {
		return TQH_Financial_State::tqh_digest( $value );
	}

	/**
	 * Captures provider configuration outside a transaction before preparation.
	 *
	 * @since 1.0.0
	 * @param string $provider Selected fixed adapter identifier.
	 * @return array|WP_Error Safe account configuration, never credentials.
	 */
	public static function tqh_configure( string $provider ): array|WP_Error {
		if ( ! function_exists( 'tqh_payments_describe' ) ) {
			return new WP_Error( 'tqh_payment_unavailable', TQH_Guarded_Messages::tqh_get( 'Payment transport is unavailable.', 'torqueharbor' ) );
		}
		$description = tqh_payments_describe( $provider );
		if ( ! $description instanceof WP_Error ) {
			self::$tqh_providers[ $provider ] = $description;
		}
		return $description;
	}

	/**
	 * Reads every operation belonging to one real financial account.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param int              $account_id Actual account identifier.
	 * @return array Complete operations in stable ID order.
	 */
	public static function tqh_operations( TQH_Unit_Of_Work $unit, int $account_id ): array {
		return TQH_Financial_Reservations::tqh_operations( $unit, $account_id );
	}

	/**
	 * Computes pending collection/refund reservations under the same scheduler lock.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param int              $account_id Actual financial account identifier.
	 * @param string           $purpose payment or security.
	 * @param string           $direction incoming or outgoing.
	 * @param int              $source_id Optional. Restrict outgoing source operation. Default zero.
	 * @return int Reserved amount, including uncertain dispatched operations.
	 */
	public static function tqh_reserved( TQH_Unit_Of_Work $unit, int $account_id, string $purpose, string $direction, int $source_id = 0 ): int {
		return TQH_Financial_Reservations::tqh_reserved( $unit, $account_id, $purpose, $direction, $source_id );
	}

	/**
	 * Prepares one real incoming payment/security operation with durable limits.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Typed account/revision/provider/purpose/amount/intent.
	 * @param TQH_Actor        $actor Actual manager or owning customer.
	 * @return array Prepared operation identity and updated account revision.
	 */
	public static function tqh_prepare( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'account_id', 'revision', 'provider', 'purpose', 'amount_minor', 'intent' ) );
		$account = TQH_Finance::tqh_access( $unit, TQH_Finance::tqh_positive( $payload['account_id'] ), $actor );
		if ( TQH_Finance::tqh_positive( $payload['revision'] ) !== $account['revision'] || ! is_string( $payload['provider'] ) || ! in_array( $payload['purpose'], array( 'payment', 'security' ), true ) || ! in_array( $payload['intent'], array( 'collect', 'authorize' ), true ) || ( 'authorize' === $payload['intent'] && 'security' !== $payload['purpose'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_selection', TQH_Guarded_Messages::tqh_get( 'Reload and choose a valid current payment action.', 'torqueharbor' ) );
		}
		$config = self::$tqh_providers[ $payload['provider'] ] ?? null;
		if ( ! is_array( $config ) || true !== ( $config['enabled'] ?? false ) || ! is_string( $config['account_scope'] ?? null ) || 64 !== strlen( $config['account_scope'] ) || ! in_array( $config['environment'] ?? '', array( 'sandbox', 'live' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_setup', TQH_Guarded_Messages::tqh_get( 'This payment provider is unavailable or not configured.', 'torqueharbor' ) );
		}
		$balance   = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		$amount    = TQH_Finance::tqh_positive( $payload['amount_minor'], TQH_Money::TQH_MAX_AMOUNT );
		$available = 'payment' === $payload['purpose'] ? $balance['due_minor'] : max( 0, $account['data']['pricing']['security_minor'] - $balance['security_liability_minor'] - $balance['security_authorization_minor'] );
		$reserved  = self::tqh_reserved( $unit, $account['id'], $payload['purpose'], 'incoming' );
		if ( $reserved > $available || $amount > $available - $reserved || ( ! $actor->tqh_can( 'tqh_manage_payments' ) && 'online' !== $account['data']['policy']['payment_mode'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_limit', TQH_Guarded_Messages::tqh_get( 'This amount is already paid, held or reserved for another payment.', 'torqueharbor' ) );
		}
		$operation = self::tqh_create( $unit, $account, $payload['provider'], $config, 'checkout', $payload['purpose'], $amount, $payload['intent'], 0 );
		$state     = TQH_Finance::tqh_finish( $unit, $account, $actor );
		return array(
			'operation_id' => $operation['id'],
			'account'      => $state,
		);
	}

	/**
	 * Creates a deterministic reserved operation before any network request.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $account Actual current account.
	 * @param string           $provider Fixed provider identifier.
	 * @param array            $config Safe captured scope/environment configuration.
	 * @param string           $action Fixed adapter action.
	 * @param string           $purpose payment or security.
	 * @param int              $amount Real expected minor-unit amount.
	 * @param string           $intent collect or authorize.
	 * @param int              $source_id Actual existing operation for later actions, or zero.
	 * @return array Persisted prepared operation.
	 */
	private static function tqh_create( TQH_Unit_Of_Work $unit, array $account, string $provider, array $config, string $action, string $purpose, int $amount, string $intent, int $source_id ): array {
		$identity = hash( 'sha256', 'tqh|' . $account['id'] . '|' . $account['revision'] . '|' . $provider . '|' . $action . '|' . $source_id );
		return $unit->tqh_save_record(
			'payment_operation',
			array(
				'parent_id'    => $account['id'],
				'customer_id'  => $account['customer_id'],
				'owner_id'     => $account['owner_id'],
				'status'       => 'prepared',
				'code'         => substr( $identity, 0, 20 ),
				'currency'     => $account['currency'],
				'amount_minor' => $amount,
				'data'         => array(
					'provider'         => $provider,
					'environment'      => $config['environment'],
					'account_scope'    => $config['account_scope'],
					'action'           => $action,
					'purpose'          => $purpose,
					'intent'           => $intent,
					'source_id'        => $source_id,
					'idempotency_key'  => substr( $identity, 0, 40 ),
					'reference'        => substr( $identity, 0, 20 ),
					'object_id'        => '',
					'object_type'      => '',
					'captured_minor'   => 0,
					'refunded_minor'   => 0,
					'authorized_minor' => 0,
					'released_minor'   => 0,
					'payment_entry_id' => 0,
					'facts'            => array(),
				),
			)
		);
	}

	/**
	 * Reserves a bounded action against an actual scoped provider object.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Source operation/revision/action/amount.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Prepared action and revised account.
	 */
	public static function tqh_prepare_action( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'account_id', 'revision', 'operation_id', 'action', 'amount_minor' ) );
		$account = TQH_Finance::tqh_for_update( $unit, $payload, $actor );
		$source  = $unit->tqh_get_record( 'payment_operation', TQH_Finance::tqh_positive( $payload['operation_id'] ) );
		if ( null === $source || $source['parent_id'] !== $account['id'] || '' === $source['data']['object_id'] || ! in_array( $payload['action'], array( 'capture', 'cancel', 'refund', 'retrieve', 'authorize' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_source', TQH_Guarded_Messages::tqh_get( 'Choose an existing correlated payment operation.', 'torqueharbor' ) );
		}
		$root = self::tqh_root( $unit, $source );
		if ( ( 'authorize' === $payload['action'] && '' !== ( $root['data']['authorization_object_id'] ?? '' ) ) || ( 'capture' === $payload['action'] && true === ( $root['data']['capture_final'] ?? false ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_action_finished', TQH_Guarded_Messages::tqh_get( 'This authorization or final capture was already completed. Reconcile its existing transaction.', 'torqueharbor' ) );
		}
		$amount = in_array( $payload['action'], array( 'cancel', 'retrieve' ), true ) ? TQH_Money::tqh_integer( $payload['amount_minor'] ) : TQH_Finance::tqh_positive( $payload['amount_minor'], TQH_Money::TQH_MAX_AMOUNT );
		if ( in_array( $payload['action'], array( 'cancel', 'retrieve' ), true ) && 0 !== $amount ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_action_amount', TQH_Guarded_Messages::tqh_get( 'Retrieval and cancellation do not accept an amount.', 'torqueharbor' ) );
		}
		foreach ( self::tqh_operations( $unit, $account['id'] ) as $other ) {
			if ( 'checkout' !== $other['data']['action'] && ( $other['data']['root_id'] ?? $other['data']['source_id'] ?? 0 ) === $root['id'] && in_array( $other['status'], array( 'prepared', 'dispatched', 'pending', 'review' ), true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_payment_pending', TQH_Guarded_Messages::tqh_get( 'Reconcile the existing pending action before starting another.', 'torqueharbor' ) );
			}
		}
		$maximum = 'refund' === $payload['action'] ? $root['data']['captured_minor'] - $root['data']['refunded_minor'] : $root['amount_minor'] - $root['data']['captured_minor'];
		if ( 'capture' === $payload['action'] && 0 < $root['data']['authorized_minor'] ) {
			$maximum = min( $maximum, $root['data']['authorized_minor'] - $root['data']['released_minor'] );
		}
		if ( 'refund' === $payload['action'] && 'payment' === $source['data']['purpose'] ) {
			$remaining   = 0;
			$payment_ids = $root['data']['payment_entry_ids'] ?? array();
			foreach ( TQH_Finance::tqh_entries( $unit, $account['id'] ) as $entry ) {
				if ( 'payment' === $entry['kind'] && in_array( $entry['id'], $payment_ids, true ) ) {
					$remaining = TQH_Money::tqh_add( $remaining, $entry['amount_minor'] );
				} elseif ( 'refund' === $entry['kind'] && in_array( $entry['data']['payment_entry_id'] ?? 0, $payment_ids, true ) ) {
					$remaining -= $entry['amount_minor'];
				}
			}
			$maximum = min( $maximum, $remaining );
		}
		if ( ! in_array( $payload['action'], array( 'cancel', 'retrieve' ), true ) && $amount > $maximum ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_action_limit', TQH_Guarded_Messages::tqh_get( 'This action exceeds the remaining original payment or authorization.', 'torqueharbor' ) );
		}
		if ( 'refund' === $payload['action'] && 'security' === $source['data']['purpose'] && $amount > max( 0, TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] )['security_liability_minor'] - self::tqh_reserved( $unit, $account['id'], 'security', 'outgoing' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_security_limit', TQH_Guarded_Messages::tqh_get( 'This security has already been returned or retained.', 'torqueharbor' ) );
		}
		$config                           = array(
			'environment'   => $source['data']['environment'],
			'account_scope' => $source['data']['account_scope'],
		);
		$operation                        = self::tqh_create( $unit, $account, $source['data']['provider'], $config, $payload['action'], $source['data']['purpose'], $amount, $source['data']['intent'], $source['id'] );
		$details                          = $operation['data'];
		$details['root_id']               = $root['id'];
		$details['source_object_id']      = $source['data']['object_id'];
		$details['source_object_type']    = $source['data']['object_type'];
		$details['source_reference']      = $root['data']['reference'];
		$details['source_captured_minor'] = $root['data']['captured_minor'];
		$details['source_refunded_minor'] = $root['data']['refunded_minor'];
		$details['root_amount_minor']     = $root['amount_minor'];
		$operation                        = $unit->tqh_save_record(
			'payment_operation',
			array(
				'id'   => $operation['id'],
				'data' => $details,
			),
			$operation['revision']
		);
		return array(
			'operation_id' => $operation['id'],
			'account'      => TQH_Finance::tqh_finish( $unit, $account, $actor ),
		);
	}

	/**
	 * Resolves the original financial intent independently of transport children.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same consistent guarded unit.
	 * @param array            $operation Existing correlated original or child action.
	 * @return array Actual original checkout operation with cumulative counters.
	 */
	private static function tqh_root( TQH_Unit_Of_Work $unit, array $operation ): array {
		$id   = $operation['data']['root_id'] ?? $operation['data']['source_id'] ?? 0;
		$root = 0 < $id ? $unit->tqh_get_record( 'payment_operation', $id ) : $operation;
		if ( null === $root || 'checkout' !== $root['data']['action'] || $root['parent_id'] !== $operation['parent_id'] || $root['currency'] !== $operation['currency'] || $root['data']['provider'] !== $operation['data']['provider'] || $root['data']['account_scope'] !== $operation['data']['account_scope'] || $root['data']['environment'] !== $operation['data']['environment'] || $root['data']['purpose'] !== $operation['data']['purpose'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_root', TQH_Guarded_Messages::tqh_get( 'The original financial payment intent is unavailable.', 'torqueharbor' ) );
		}
		return $root;
	}

	/**
	 * Claims a prepared action once before transport; crash/uncertainty stays closed.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Exact operation_id payload.
	 * @param TQH_Actor        $actor Actual owning customer or manager.
	 * @return array Safe trusted transport context, never returned by a public generic route.
	 */
	public static function tqh_dispatch( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'operation_id' ) );
		$operation = $unit->tqh_get_record( 'payment_operation', TQH_Finance::tqh_positive( $payload['operation_id'] ) );
		if ( null === $operation || 'prepared' !== $operation['status'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_dispatched', TQH_Guarded_Messages::tqh_get( 'This request was already dispatched. Reconcile its existing operation.', 'torqueharbor' ) );
		}
		TQH_Finance::tqh_access( $unit, $operation['parent_id'], $actor, 'checkout' !== $operation['data']['action'] );
		$data    = $operation['data'];
		$context = array(
			'idempotency_key' => $data['idempotency_key'],
			'reference'       => $data['reference'],
			'amount'          => $operation['amount_minor'],
			'currency'        => $operation['currency'],
			'intent'          => $data['intent'],
			'environment'     => $data['environment'],
			'account_scope'   => $data['account_scope'],
		);
		if ( 0 < $data['source_id'] ) {
			$source                 = $unit->tqh_get_record( 'payment_operation', $data['source_id'] );
			$context['object_id']   = $source['data']['object_id'];
			$context['object_type'] = $source['data']['object_type'];
			if ( '' !== ( $source['data']['parent_object_id'] ?? '' ) ) {
				$context['parent_id'] = $source['data']['parent_object_id'];
			}
			$context['reference'] = $data['source_reference'];
		}
		$unit->tqh_save_record(
			'payment_operation',
			array(
				'id'     => $operation['id'],
				'status' => 'dispatched',
			),
			$operation['revision']
		);
		return array(
			'operation_id' => $operation['id'],
			'provider'     => $data['provider'],
			'action'       => $data['action'],
			'context'      => $context,
		);
	}

	/**
	 * Executes an already reserved operation outside all guarded transactions.
	 *
	 * Transient card tokens and hosted return URLs exist only in this call. An
	 * interrupted dispatch cannot be repeated by this entry point with a new key.
	 *
	 * @since 1.0.0
	 * @param int       $operation_id Persisted operation identifier.
	 * @param TQH_Actor $actor Actual owning customer or financial manager.
	 * @param array     $transient Optional. source_token or return_url/cancel_url only. Default empty.
	 * @return array|WP_Error Actual adapter instructions and committed financial disposition.
	 */
	public static function tqh_run( int $operation_id, TQH_Actor $actor, array $transient = array() ): array|WP_Error {
		if ( null === self::$tqh_plugin || ! function_exists( 'tqh_payments_execute' ) || array_diff( array_keys( $transient ), array( 'source_token', 'return_url', 'cancel_url' ) ) ) {
			return new WP_Error( 'tqh_payment_transport', TQH_Guarded_Messages::tqh_get( 'Payment transport is unavailable.', 'torqueharbor' ) );
		}
		foreach ( $transient as $value ) {
			if ( ! is_string( $value ) || 8192 < strlen( $value ) ) {
				return new WP_Error( 'tqh_payment_fields', TQH_Guarded_Messages::tqh_get( 'Submit valid payment setup fields.', 'torqueharbor' ) );
			}
		}
		$claim = self::$tqh_plugin->tqh_commands()->tqh_execute( 'finance.online.dispatch', array( 'operation_id' => $operation_id ), $actor, 'payment-dispatch-' . $operation_id . '-' . wp_generate_uuid4() );
		if ( $claim instanceof WP_Error ) {
			return $claim;
		}
		$fact = tqh_payments_execute( $claim['provider'], $claim['action'], array_merge( $claim['context'], $transient ) );
		if ( $fact instanceof WP_Error ) {
			$details = $fact->get_error_data();
			if ( is_array( $details ) && false === ( $details['uncertain'] ?? null ) ) {
				$rejection = array(
					'operation_id'  => $operation_id,
					'provider'      => $claim['provider'],
					'environment'   => $claim['context']['environment'],
					'account_scope' => $claim['context']['account_scope'],
				);
				$identity  = TQH_Actor::tqh_provider( $claim['provider'], self::tqh_digest( $rejection ) );
				$recorded  = self::$tqh_plugin->tqh_commands()->tqh_execute( 'finance.online.reject', $rejection, $identity, 'payment-rejected-' . $operation_id );
				if ( $recorded instanceof WP_Error ) {
					return $recorded;
				}
			}
			return $fact;
		}
		$receipt = array(
			'provider'      => $claim['provider'],
			'environment'   => $fact['environment'],
			'account_scope' => $fact['account_scope'],
			'event_id'      => 'response-' . $operation_id . '-' . self::tqh_digest( self::tqh_safe_fact( $fact ) ),
			'event_type'    => 'authenticated_response',
			'object_id'     => $fact['object_id'],
			'object_type'   => $fact['object_type'],
			'fact'          => self::tqh_safe_fact( $fact ),
			'operation_id'  => $operation_id,
		);
		$result  = self::tqh_commit_fact( $receipt );
		return $result instanceof WP_Error ? $result : array(
			'payment'   => $fact,
			'financial' => $result,
		);
	}

	/**
	 * Keeps only authenticated financial fields; hosted tokens never enter storage.
	 *
	 * @since 1.0.0
	 * @param array $fact Actual normalized adapter result.
	 * @return array Allowlisted immutable safe financial projection.
	 */
	public static function tqh_safe_fact( array $fact ): array {
		return array_intersect_key( $fact, array_flip( array( 'provider', 'environment', 'account_scope', 'object_id', 'object_type', 'parent_id', 'reference', 'currency', 'amount', 'status', 'provider_status', 'captured_amount', 'refunded_amount', 'authorization_expires_at', 'version_token' ) ) );
	}

	/**
	 * Builds an exact scoped lookup identity for an actual provider object.
	 *
	 * @since 1.0.0
	 * @param string $provider Actual fixed provider.
	 * @param string $scope Stored receiving-account scope.
	 * @param string $type Actual provider object type.
	 * @param string $id Actual provider object identifier.
	 * @return string Stable SHA256 lookup code.
	 */
	public static function tqh_object_code( string $provider, string $scope, string $type, string $id ): string {
		return hash( 'sha256', $provider . '|' . $scope . '|' . $type . '|' . $id );
	}

	/**
	 * Accepts original-intent aliases only through actual previously correlated maps.
	 *
	 * Child action amount/parent checks remain strict. A genuine refund callback
	 * may reference an earlier capture child while its original intent still
	 * stores the PayPal order or hosted session as its transport object.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same consistent unit.
	 * @param array            $operation Actual original intent or strict child action.
	 * @param array            $fact Authenticated normalized provider fact.
	 * @return bool Exact intent or a proven existing scoped object relationship.
	 */
	private static function tqh_correlates( TQH_Unit_Of_Work $unit, array $operation, array $fact ): bool {
		if ( self::tqh_matches( $operation, $fact ) ) {
			return true;
		}
		if ( 0 < $operation['data']['source_id'] || ! is_string( $fact['parent_id'] ?? null ) || '' === $fact['parent_id'] ) {
			return false;
		}
		foreach ( array( 'order', 'payment', 'authorization', 'capture' ) as $type ) {
			$code = self::tqh_object_code( $operation['data']['provider'], $operation['data']['account_scope'], $type, $fact['parent_id'] );
			$maps = $unit->tqh_find_records( 'payment_object', array( 'code' => $code ), 2, 0 );
			if ( 1 !== count( $maps ) ) {
				continue;
			}
			$mapped = $unit->tqh_get_record( 'payment_operation', $maps[0]['parent_id'] );
			if ( null === $mapped || self::tqh_root( $unit, $mapped )['id'] !== $operation['id'] ) {
				continue;
			}
			$alias                        = $operation;
			$alias['data']['object_id']   = $fact['parent_id'];
			$alias['data']['object_type'] = $type;
			if ( self::tqh_matches( $alias, $fact ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolves scoped actual objects and unambiguous locally pending child actions.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same consistent read unit.
	 * @param array            $event Authenticated allowlisted receipt.
	 * @return array Existing correlated operation or an empty unmatched result.
	 */
	private static function tqh_resolve( TQH_Unit_Of_Work $unit, array $event ): array {
		$event_code = hash( 'sha256', $event['provider'] . '|' . $event['account_scope'] . '|' . $event['event_id'] );
		$receipts   = $unit->tqh_find_records( 'provider_event', array( 'code' => $event_code ), 2, 0 );
		if ( 1 === count( $receipts ) ) {
			return 0 < $receipts[0]['parent_id'] ? ( $unit->tqh_get_record( 'payment_operation', $receipts[0]['parent_id'] ) ?? array() ) : array();
		}
		$fact       = $event['fact'];
		$candidates = array();
		if ( '' !== ( $fact['reference'] ?? '' ) ) {
			foreach ( $unit->tqh_find_records( 'payment_operation', array( 'code' => $fact['reference'] ), 2, 0 ) as $operation ) {
				if ( self::tqh_matches( $operation, $fact ) ) {
					$candidates[ $operation['id'] ] = $operation;
				}
			}
		}
		$objects = array( array( $fact['object_type'], $fact['object_id'] ) );
		if ( '' !== ( $fact['parent_id'] ?? '' ) ) {
			foreach ( array( 'session', 'order', 'payment', 'authorization', 'capture' ) as $type ) {
				$objects[] = array( $type, $fact['parent_id'] );
			}
		}
		foreach ( $objects as $object ) {
			$code = self::tqh_object_code( $event['provider'], $event['account_scope'], $object[0], $object[1] );
			$maps = $unit->tqh_find_records( 'payment_object', array( 'code' => $code ), 2, 0 );
			if ( 1 !== count( $maps ) ) {
				continue;
			}
			$operation = $unit->tqh_get_record( 'payment_operation', $maps[0]['parent_id'] );
			if ( null !== $operation ) {
				$root = self::tqh_root( $unit, $operation );
				if ( self::tqh_correlates( $unit, $root, $fact ) ) {
					$candidates[ $root['id'] ] = $root;
				}
			}
		}
		if ( array() === $candidates ) {
			return array();
		}
		$roots = array();
		foreach ( $candidates as $candidate ) {
			$root                 = self::tqh_root( $unit, $candidate );
			$roots[ $root['id'] ] = $root;
		}
		if ( 1 !== count( $roots ) ) {
			return array();
		}
		$root    = reset( $roots );
		$pending = array();
		foreach ( self::tqh_operations( $unit, $root['parent_id'] ) as $operation ) {
			if ( 'checkout' !== $operation['data']['action'] && ( $operation['data']['root_id'] ?? 0 ) === $root['id'] && in_array( $operation['status'], array( 'dispatched', 'pending', 'review' ), true ) && self::tqh_matches( $operation, $fact ) ) {
				$pending[] = $operation;
			}
		}
		if ( 1 === count( $pending ) ) {
			return $pending[0];
		}
		return 1 === count( $candidates ) ? reset( $candidates ) : $root;
	}

	/**
	 * Resolves a verified callback to existing locally prepared financial intent.
	 *
	 * @since 1.0.0
	 * @param array $event Authenticated adapter receipt, never raw browser JSON.
	 * @return array|WP_Error Durable applied/unmatched acknowledgment or retryable failure.
	 */
	public static function tqh_receive( array $event ): array|WP_Error {
		if ( null === self::$tqh_plugin || ! is_string( $event['provider'] ?? null ) || ! is_string( $event['event_id'] ?? null ) || ! is_string( $event['account_scope'] ?? null ) || ! in_array( $event['provider'], array( 'stripe', 'paypal', 'authorize_net', 'square' ), true ) ) {
			return new WP_Error( 'tqh_payment_receipt', TQH_Guarded_Messages::tqh_get( 'This payment receipt is unavailable.', 'torqueharbor' ), array( 'status' => 503 ) );
		}
		$event['operation_id'] = 0;
		if ( is_array( $event['fact'] ?? null ) ) {
			$event['fact'] = self::tqh_safe_fact( $event['fact'] );
			$resolved      = self::$tqh_plugin->tqh_records()->tqh_snapshot(
				static function ( TQH_Unit_Of_Work $unit ) use ( $event ): array {
					return self::tqh_resolve( $unit, $event );
				}
			);
			if ( $resolved instanceof WP_Error ) {
				return $resolved;
			}
			if ( array() !== $resolved ) {
				$event['operation_id'] = $resolved['id'];
			}
		}
		return self::tqh_commit_fact( $event );
	}

	/**
	 * Releases only a proven rejected dispatch, never an uncertain provider mutation.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Digest-bound actual adapter rejection context.
	 * @param TQH_Actor        $actor Trusted provider identity after actual transport rejection.
	 * @return array Current account after releasing the rejected reservation.
	 */
	public static function tqh_reject( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'operation_id', 'provider', 'environment', 'account_scope' ) );
		$operation = $unit->tqh_get_record( 'payment_operation', TQH_Finance::tqh_positive( $payload['operation_id'] ) );
		if ( null === $operation || 'dispatched' !== $operation['status'] || $payload['provider'] !== $operation['data']['provider'] || $payload['environment'] !== $operation['data']['environment'] || $payload['account_scope'] !== $operation['data']['account_scope'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_rejection', TQH_Guarded_Messages::tqh_get( 'This rejection does not match a current dispatched payment.', 'torqueharbor' ) );
		}
		$account = $unit->tqh_get_record( 'financial_account', $operation['parent_id'] );
		if ( null === $account ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_account', TQH_Guarded_Messages::tqh_get( 'The original financial account is unavailable.', 'torqueharbor' ) );
		}
		$unit->tqh_save_record(
			'payment_operation',
			array(
				'id'     => $operation['id'],
				'status' => 'failed',
			),
			$operation['revision']
		);
		return TQH_Finance::tqh_finish( $unit, $account, $actor );
	}

	/**
	 * Creates a provider actor only after correlation checks or verified unmatched disposition.
	 *
	 * @since 1.0.0
	 * @param array $receipt Verified normalized receipt plus resolved existing operation ID.
	 * @return array|WP_Error Committed immutable receipt and financial effects.
	 */
	private static function tqh_commit_fact( array $receipt ): array|WP_Error {
		if ( 0 < $receipt['operation_id'] && is_array( $receipt['fact'] ) ) {
			$checked = self::$tqh_plugin->tqh_records()->tqh_snapshot(
				static function ( TQH_Unit_Of_Work $unit ) use ( $receipt ): array {
					$operation = $unit->tqh_get_record( 'payment_operation', $receipt['operation_id'] );
					return array( 'matched' => null !== $operation && self::tqh_correlates( $unit, $operation, $receipt['fact'] ) );
				}
			);
			if ( $checked instanceof WP_Error || true !== ( $checked['matched'] ?? false ) ) {
				return $checked instanceof WP_Error ? $checked : new WP_Error( 'tqh_payment_correlation', TQH_Guarded_Messages::tqh_get( 'The provider result does not match the original payment.', 'torqueharbor' ) );
			}
		}
		$actor = TQH_Actor::tqh_provider( $receipt['provider'], self::tqh_digest( $receipt ) );
		$key   = 'payment-receipt-' . hash( 'sha256', $receipt['provider'] . '|' . $receipt['account_scope'] . '|' . $receipt['event_id'] );
		return self::$tqh_plugin->tqh_commands()->tqh_execute( 'finance.online.apply', $receipt, $actor, $key );
	}

	/**
	 * Checks scope, reference, existing object relationship and bounded exact money.
	 *
	 * @since 1.0.0
	 * @param array $operation Existing persisted intent.
	 * @param array $fact Actual authenticated normalized provider result.
	 * @return bool Whether the fact belongs to this real intent.
	 */
	public static function tqh_matches( array $operation, array $fact ): bool {
		$data = $operation['data'];
		if ( ( $fact['provider'] ?? null ) !== $data['provider'] || ( $fact['environment'] ?? null ) !== $data['environment'] || ( $fact['account_scope'] ?? null ) !== $data['account_scope'] || ( $fact['currency'] ?? null ) !== $operation['currency'] || ! is_int( $fact['amount'] ?? null ) || 0 > $fact['amount'] || TQH_Money::TQH_MAX_AMOUNT < $fact['amount'] || ! is_string( $fact['object_id'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $fact['object_id'] ) || ! in_array( $fact['object_type'] ?? '', array( 'session', 'order', 'payment', 'authorization', 'capture', 'refund' ), true ) ) {
			return false;
		}
		$maximum = $data['root_amount_minor'] ?? $operation['amount_minor'];
		if ( $fact['amount'] > $maximum ) {
			return false;
		}
		if ( 'refund' === $data['action'] && ( 'refund' !== $fact['object_type'] || $operation['amount_minor'] !== $fact['amount'] || ( $fact['parent_id'] ?? '' ) !== $data['source_object_id'] ) ) {
			return false;
		}
		if ( 'capture' === $data['action'] && in_array( $fact['status'] ?? '', array( 'captured', 'partially_refunded', 'refunded' ), true ) ) {
			$expected = 'capture' === $fact['object_type'] ? $operation['amount_minor'] : TQH_Money::tqh_add( $data['source_captured_minor'], $operation['amount_minor'] );
			$actual   = $fact['captured_amount'] ?? $fact['amount'];
			if ( $actual !== $expected ) {
				return false;
			}
		}
		$reference = $fact['reference'] ?? '';
		if ( '' !== $reference && $reference !== $data['reference'] && ( $data['source_reference'] ?? '' ) !== $reference ) {
			return false;
		}
		$parent  = $fact['parent_id'] ?? '';
		$related = 0 < $data['source_id'] && ( ( $data['source_object_id'] ?? '' ) === $fact['object_id'] || ( '' !== $parent && ( $data['source_object_id'] ?? '' ) === $parent ) );
		if ( '' === $data['object_id'] ) {
			return 0 < $data['source_id'] ? $related : '' !== $reference;
		}
		return $data['object_id'] === $fact['object_id'] || ( '' !== $parent && $parent === $data['object_id'] ) || $related || ( '' !== $reference && $reference === $data['reference'] && in_array( $fact['object_type'], array( 'session', 'order', 'payment', 'authorization', 'capture' ), true ) );
	}

	/**
	 * Applies authenticated facts and durable event deduplication atomically.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Verified receipt and resolved existing operation ID.
	 * @param TQH_Actor        $actor Digest-bound actual provider actor.
	 * @return array Durable acknowledgment; never inferred from a redirect.
	 */
	public static function tqh_apply( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'provider', 'environment', 'account_scope', 'event_id', 'event_type', 'object_id', 'object_type', 'fact', 'operation_id' ) );
		$code     = hash( 'sha256', $payload['provider'] . '|' . $payload['account_scope'] . '|' . $payload['event_id'] );
		$existing = $unit->tqh_find_records( 'provider_event', array( 'code' => $code ), 2, 0 );
		$digest   = self::tqh_digest( $payload );
		if ( array() !== $existing ) {
			if ( 1 !== count( $existing ) || $existing[0]['data']['digest'] !== $digest ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_payment_event_conflict', TQH_Guarded_Messages::tqh_get( 'This payment receipt conflicts with its immutable original.', 'torqueharbor' ) );
			}
			return array(
				'accepted'    => true,
				'disposition' => $existing[0]['status'],
			);
		}
		$operation = 0 < $payload['operation_id'] ? $unit->tqh_get_record( 'payment_operation', $payload['operation_id'] ) : null;
		if ( null === $operation || ! is_array( $payload['fact'] ) ) {
			$unit->tqh_save_record(
				'provider_event',
				array(
					'code'   => $code,
					'status' => 'unmatched',
					'data'   => array(
						'digest'        => $digest,
						'provider'      => $payload['provider'],
						'event_id'      => $payload['event_id'],
						'event_type'    => $payload['event_type'],
						'account_scope' => $payload['account_scope'],
						'environment'   => $payload['environment'],
						'object_id'     => $payload['object_id'],
						'object_type'   => $payload['object_type'],
					),
				)
			);
			return array(
				'accepted'    => true,
				'disposition' => 'unmatched',
			);
		}
		$fact = $payload['fact'];
		if ( ! self::tqh_correlates( $unit, $operation, $fact ) || $payload['provider'] !== $fact['provider'] || $payload['environment'] !== $fact['environment'] || $payload['account_scope'] !== $fact['account_scope'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_correlation', TQH_Guarded_Messages::tqh_get( 'The provider result does not match the original payment.', 'torqueharbor' ) );
		}
		$account = $unit->tqh_get_record( 'financial_account', $operation['parent_id'] );
		$data    = $operation['data'];
		$source  = self::tqh_root( $unit, $operation );
		if ( null === $account || null === $source || $source['parent_id'] !== $account['id'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_account', TQH_Guarded_Messages::tqh_get( 'The original financial account is unavailable.', 'torqueharbor' ) );
		}
		$source = TQH_Payment_Facts::tqh_reconcile( $unit, $account, $source, $operation, $fact, $actor );
		if ( $source['id'] !== $operation['id'] ) {
			$source_status = ( true === ( $source['data']['capture_final'] ?? false ) || in_array( $fact['status'], array( 'released', 'failed' ), true ) ) ? 'completed' : $source['status'];
			$unit->tqh_save_record(
				'payment_operation',
				array(
					'id'     => $source['id'],
					'status' => $source_status,
					'data'   => $source['data'],
				),
				$source['revision']
			);
		} else {
			$data = $source['data'];
		}
		if ( 'refund' !== $fact['object_type'] || 0 < $data['source_id'] || '' === $data['object_id'] ) {
			$data['object_id']        = $fact['object_id'];
			$data['object_type']      = $fact['object_type'];
			$data['parent_object_id'] = $fact['parent_id'] ?? '';
		}
		$data['last_fact'] = $fact;
		$status            = in_array( $fact['status'], array( 'unknown', 'review', 'reversed', 'partially_refunded' ), true ) ? 'review' : ( in_array( $fact['status'], array( 'checkout_pending', 'capture_pending', 'refund_pending' ), true ) ? 'pending' : 'completed' );
		$unit->tqh_save_record(
			'payment_operation',
			array(
				'id'     => $operation['id'],
				'status' => $status,
				'data'   => $data,
			),
			$operation['revision']
		);
		$map_code = self::tqh_object_code( $payload['provider'], $payload['account_scope'], $fact['object_type'], $fact['object_id'] );
		$maps     = $unit->tqh_find_records( 'payment_object', array( 'code' => $map_code ), 2, 0 );
		if ( 1 < count( $maps ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_payment_map_conflict', TQH_Guarded_Messages::tqh_get( 'This provider object has conflicting local associations.', 'torqueharbor' ) );
		}
		if ( 1 === count( $maps ) ) {
			$mapped = $unit->tqh_get_record( 'payment_operation', $maps[0]['parent_id'] );
			if ( null === $mapped || self::tqh_root( $unit, $mapped )['id'] !== $source['id'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_payment_map_owner', TQH_Guarded_Messages::tqh_get( 'This provider object belongs to another financial intent.', 'torqueharbor' ) );
			}
		}
		if ( array() === $maps ) {
			$unit->tqh_save_record(
				'payment_object',
				array(
					'code'        => $map_code,
					'parent_id'   => $operation['id'],
					'customer_id' => $account['customer_id'],
					'data'        => array(
						'provider'      => $payload['provider'],
						'account_scope' => $payload['account_scope'],
						'object_type'   => $fact['object_type'],
						'object_id'     => $fact['object_id'],
					),
				)
			);
		}
		$unit->tqh_save_record(
			'provider_event',
			array(
				'code'        => $code,
				'parent_id'   => $operation['id'],
				'customer_id' => $account['customer_id'],
				'status'      => 'applied',
				'data'        => array(
					'digest'   => $digest,
					'event_id' => $payload['event_id'],
					'fact'     => $fact,
				),
			)
		);
		return array(
			'accepted'    => true,
			'disposition' => 'applied',
			'account'     => TQH_Finance::tqh_finish( $unit, $account, $actor ),
		);
	}
}
