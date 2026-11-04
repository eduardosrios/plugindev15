<?php
/**
 * Guarded financial account and offline settlement commands.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns financial facts independently from booking, approval and payment transport.
 *
 * @since 1.0.0
 */
final class TQH_Finance {

	/**
	 * Actual purchase ID and exact revision.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded producer unit.
	 * @param int              $purchase_id Actual package purchase.
	 * @param int              $purchase_revision Exact current purchase revision.
	 * @param TQH_Actor        $actor Actual audit identity.
	 * @return array Genuine account or current reconciled financial state.
	 */
	public static function tqh_open_package_in_unit( TQH_Unit_Of_Work $unit, int $purchase_id, int $purchase_revision, TQH_Actor $actor ): array {
		return TQH_Finance_Packages::tqh_open( $unit, $purchase_id, $purchase_revision, $actor );
	}

	/**
	 * Actual account ID, exact revision and saved redemption.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded producer unit.
	 * @param int              $account_id Actual booking account.
	 * @param int              $account_revision Exact current account revision.
	 * @param int              $redemption_id Actual saved reciprocal redemption.
	 * @param TQH_Actor        $actor Actual audit identity.
	 * @return array Genuine account or current reconciled financial state.
	 */
	public static function tqh_apply_entitlement_in_unit( TQH_Unit_Of_Work $unit, int $account_id, int $account_revision, int $redemption_id, TQH_Actor $actor ): array {
		return TQH_Finance_Packages::tqh_apply( $unit, $account_id, $account_revision, $redemption_id, $actor );
	}

	/**
	 * Actual account ID, exact revision and restored redemption.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded producer unit.
	 * @param int              $account_id Actual booking account.
	 * @param int              $account_revision Exact current account revision.
	 * @param int              $redemption_id Actual saved reciprocal redemption.
	 * @param TQH_Actor        $actor Actual audit identity.
	 * @return array Genuine account or current reconciled financial state.
	 */
	public static function tqh_restore_entitlement_in_unit( TQH_Unit_Of_Work $unit, int $account_id, int $account_revision, int $redemption_id, TQH_Actor $actor ): array {
		return TQH_Finance_Packages::tqh_restore( $unit, $account_id, $account_revision, $redemption_id, $actor );
	}

	/**
	 * Applies an actual same-unit stored-value spend to its owned current account.
	 *
	 * The voucher producer debits its balance before this call, then records the
	 * returned ledger identity on the spend. Any failure rolls the entire unit
	 * back. Stored value settles due without reducing tax or asserting cash.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing voucher producer unit.
	 * @param int              $account_id Actual financial account identifier.
	 * @param int              $account_revision Exact current account revision.
	 * @param int              $spend_id Actual prepared voucher spend.
	 * @param TQH_Actor        $actor Actual owner or payment manager.
	 * @return array Current account and immutable stored-value ledger identifier.
	 */
	public static function tqh_apply_voucher_in_unit( TQH_Unit_Of_Work $unit, int $account_id, int $account_revision, int $spend_id, TQH_Actor $actor ): array {
		$account = self::tqh_access( $unit, $account_id, $actor );
		$spend   = $unit->tqh_get_record( 'voucher_spend', self::tqh_positive( $spend_id ) );
		TQH_Data::tqh_require( $account_revision === $account['revision'] && null !== $spend && 0 === $spend['archived'] && 'prepared' === $spend['status'] && $spend['customer_id'] === $account['customer_id'] && $spend['currency'] === $account['currency'] && $spend['data']['account_id'] === $account_id && $spend['data']['account_revision'] === $account_revision && null === $spend['data']['applied_at'] && 0 === $spend['data']['ledger_id'] );
		$voucher = $unit->tqh_get_record( 'voucher', $spend['parent_id'] );
		TQH_Data::tqh_require( null !== $voucher && 0 === $voucher['archived'] && $voucher['customer_id'] === $account['customer_id'] && $voucher['currency'] === $account['currency'] );
		$amount  = self::tqh_positive( $spend['amount_minor'], TQH_Money::TQH_MAX_AMOUNT );
		$balance = self::tqh_balance_in_unit( $unit, $account_id );
		$pending = TQH_Financial_Reservations::tqh_reserved( $unit, $account_id, 'payment', 'incoming' );
		if ( $pending > $balance['due_minor'] || $amount > $balance['due_minor'] - $pending ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_voucher_payment_limit', TQH_Guarded_Messages::tqh_get( 'This stored-value amount exceeds the current unreserved balance due.', 'torqueharbor' ) );
		}
		foreach ( self::tqh_entries( $unit, $account_id ) as $existing ) {
			TQH_Data::tqh_require( ( $existing['data']['voucher_spend_id'] ?? 0 ) !== $spend_id );
		}
		$entry = self::tqh_append(
			$unit,
			$account,
			'payment',
			'credit',
			$amount,
			'voucher:' . $spend_id,
			$actor,
			array(
				'method'           => 'voucher',
				'voucher_id'       => $voucher['id'],
				'voucher_spend_id' => $spend_id,
				'stored_value'     => true,
			)
		);
		self::tqh_finish( $unit, $account, $actor );
		return array(
			'account'   => $unit->tqh_get_record( 'financial_account', $account_id ),
			'ledger_id' => $entry['id'],
		);
	}

	/**
	 * Initialized read/command services, retained outside guarded units.
	 *
	 * @var TQH_Plugin|null
	 */
	private static ?TQH_Plugin $tqh_plugin = null;

	/**
	 * Trusted same-unit consumers keyed only by actual fixed producer type.
	 *
	 * @var array
	 */
	private static array $tqh_balance_consumers = array();

	/**
	 * Prevents recursive changes to the same account during producer callbacks.
	 *
	 * @var array
	 */
	private static array $tqh_notifying = array();

	/**
	 * Registers a trusted producer callback outside transactions during bootstrap.
	 *
	 * @since 1.0.0
	 * @param string   $target_type Fixed booking/rental/assessment_request producer type.
	 * @param callable $consumer Callback receiving same unit, saved account and actor.
	 * @throws InvalidArgumentException For unsupported or already registered types.
	 */
	public static function tqh_register_balance_consumer( string $target_type, callable $consumer ): void {
		if ( ! in_array( $target_type, array( 'booking', 'rental', 'assessment_request', 'package_purchase' ), true ) || isset( self::$tqh_balance_consumers[ $target_type ] ) ) {
			throw new InvalidArgumentException( 'Register exactly one financial consumer for an actual supported producer type.' );
		}
		self::$tqh_balance_consumers[ $target_type ] = $consumer;
	}

	/**
	 * Replaces an actual target's quoted charge basis inside its producer guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing producer transaction.
	 * @param int              $account_id Actual current financial account.
	 * @param int              $account_revision Exact financial account revision.
	 * @param int              $new_issued_quote_id Actual replacement issued/consumed quote ID.
	 * @param int              $new_quote_revision Exact current replacement quote revision.
	 * @param TQH_Actor        $actor Actual owning customer or financial manager.
	 * @return array Reconciled financial state; no provider refund is implied.
	 */
	public static function tqh_replace_quote_in_unit( TQH_Unit_Of_Work $unit, int $account_id, int $account_revision, int $new_issued_quote_id, int $new_quote_revision, TQH_Actor $actor ): array {
		return TQH_Finance_Quotes::tqh_replace_in_unit( $unit, $account_id, $account_revision, $new_issued_quote_id, $new_quote_revision, $actor );
	}

	/**
	 * Consumes the actual D07 producer's approved additional repair pricing.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded approval transaction.
	 * @param int              $account_id Actual assessment financial account.
	 * @param int              $account_revision Exact current account revision.
	 * @param int              $estimate_revision_id Actual immutable approved estimate revision ID.
	 * @param int              $estimate_revision Exact immutable estimate record revision.
	 * @param TQH_Actor        $actor Actual approving owner or financial manager.
	 * @return array Reconciled financial state without replacing the assessment fee.
	 */
	public static function tqh_apply_estimate_in_unit( TQH_Unit_Of_Work $unit, int $account_id, int $account_revision, int $estimate_revision_id, int $estimate_revision, TQH_Actor $actor ): array {
		return TQH_Finance_Estimates::tqh_apply_in_unit( $unit, $account_id, $account_revision, $estimate_revision_id, $estimate_revision, $actor );
	}

	/**
	 * Retains services and registers the module's fixed command handlers.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized plugin services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action(
			'tqh_register_commands',
			static function () use ( $plugin ): void {
				self::tqh_register_commands( $plugin->tqh_commands() );
			}
		);
	}

	/**
	 * Registers only selected explicit financial mutations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared guarded command bus.
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ): void {
		$handlers = array(
			'finance.open'            => 'tqh_open',
			'finance.offline.record'  => 'tqh_record_payment',
			'finance.offline.refund'  => 'tqh_refund_payment',
			'finance.adjust'          => 'tqh_adjust',
			'finance.security.record' => 'tqh_record_security',
			'finance.security.refund' => 'tqh_refund_security',
			'finance.security.retain' => 'tqh_retain_security',
		);
		foreach ( $handlers as $command => $method ) {
			$bus->tqh_register( $command, array( __CLASS__, $method ), array( __CLASS__, 'tqh_authorize_manager' ) );
		}
	}

	/**
	 * Checks the actual captured financial-manager capability before guard entry.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed request, checked completely inside its handler.
	 * @param TQH_Actor $actor Actual authenticated actor.
	 * @return true|WP_Error Capability decision; no supplied object ID grants access.
	 */
	public static function tqh_authorize_manager( array $payload, TQH_Actor $actor ): true|WP_Error {
		return $actor->tqh_can( 'tqh_manage_payments' ) && ! array_key_exists( 'actor', $payload ) ? true : new WP_Error( 'tqh_finance_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot manage financial records.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Rejects missing, unknown or malformed command fields before domain use.
	 *
	 * @since 1.0.0
	 * @param array $payload Actual typed command object.
	 * @param array $required Exact required field names.
	 * @param array $optional Optional declared field names.
	 */
	public static function tqh_shape( array $payload, array $required, array $optional = array() ): void {
		if ( array_diff( $required, array_keys( $payload ) ) || array_diff( array_keys( $payload ), array_merge( $required, $optional ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_fields', TQH_Guarded_Messages::tqh_get( 'Submit only the complete declared financial fields.', 'torqueharbor' ) );
		}
	}

	/**
	 * Validates a positive real integer without coercing browser strings or floats.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual typed positive integer.
	 * @param int   $limit Optional. Upper bound. Default PHP_INT_MAX.
	 * @return int Validated positive integer.
	 */
	public static function tqh_positive( $value, int $limit = PHP_INT_MAX ): int {
		$value = TQH_Money::tqh_integer( $value, $limit );
		if ( 0 === $value ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_positive', TQH_Guarded_Messages::tqh_get( 'Enter a positive amount or current record identifier.', 'torqueharbor' ) );
		}
		return $value;
	}

	/**
	 * Validates and normalizes bounded plain audit text without callbacks.
	 *
	 * @since 1.0.0
	 * @param mixed $value Already unslashed typed text.
	 * @param int   $limit Maximum UTF-8 characters.
	 * @param bool  $required Optional. Require nonempty normalized text. Default false.
	 * @return string Validated plain text, preserving Unicode.
	 */
	public static function tqh_text( $value, int $limit, bool $required = false ): string {
		if ( ! is_string( $value ) || mb_strlen( $value ) > $limit || 1 !== preg_match( '//u', $value ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_text', TQH_Guarded_Messages::tqh_get( 'Enter valid bounded financial text.', 'torqueharbor' ) );
		}
		$value = TQH_Guarded_Text::tqh_plain( $value, true );
		if ( $required && '' === $value ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_reason', TQH_Guarded_Messages::tqh_get( 'Enter the reason for this financial action.', 'torqueharbor' ) );
		}
		return $value;
	}

	/**
	 * Resolves a current account and verifies manager or actual customer ownership.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param int              $id Actual financial account identifier.
	 * @param TQH_Actor        $actor Trusted current actor.
	 * @param bool             $manage Optional. Require financial-manager access. Default false.
	 * @return array Current authorized account.
	 */
	public static function tqh_access( TQH_Unit_Of_Work $unit, int $id, TQH_Actor $actor, bool $manage = false ): array {
		$account = $unit->tqh_get_record( 'financial_account', self::tqh_positive( $id ) );
		if ( null === $account || 0 !== $account['archived'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_missing', TQH_Guarded_Messages::tqh_get( 'This financial account is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		if ( $actor->tqh_can( 'tqh_manage_payments' ) ) {
			return $account;
		}
		$customer = 0 < $account['customer_id'] ? $unit->tqh_get_record( 'customer', $account['customer_id'] ) : null;
		if ( $manage || null === $customer || 0 !== $customer['archived'] || ! TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_forbidden', TQH_Guarded_Messages::tqh_get( 'This financial account is unavailable.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		return $account;
	}

	/**
	 * Reads every ledger fact in bounded pages on the caller's same unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param int              $account_id Actual account identifier.
	 * @return array Complete immutable facts ordered by actual ledger ID.
	 */
	public static function tqh_entries( TQH_Unit_Of_Work $unit, int $account_id ): array {
		$entries = array();
		$offset  = 0;
		do {
			$batch = $unit->tqh_find_ledger( $account_id, 500, $offset );
			array_push( $entries, ...$batch );
			$count  = count( $batch );
			$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
		} while ( 500 === $count );
		return $entries;
	}

	/**
	 * Reconciles all current ledger facts without opening another connection.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent guarded/read-only unit.
	 * @param int              $account_id Actual account identifier.
	 * @return array Exact financial state.
	 */
	public static function tqh_balance_in_unit( TQH_Unit_Of_Work $unit, int $account_id ): array {
		$account = $unit->tqh_get_record( 'financial_account', $account_id );
		if ( null === $account ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_missing', TQH_Guarded_Messages::tqh_get( 'This financial account is unavailable.', 'torqueharbor' ) );
		}
		return TQH_Financial_State::tqh_balance( $account, self::tqh_entries( $unit, $account_id ) );
	}

	/**
	 * Supplies an owned customer/manager read projection in one consistent snapshot.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual financial account identifier.
	 * @param TQH_Actor $actor Trusted current actor.
	 * @return array|WP_Error Safe account identity, selected charges and current balance.
	 */
	public static function tqh_get( int $id, TQH_Actor $actor ): array|WP_Error {
		if ( null === self::$tqh_plugin ) {
			return new WP_Error( 'tqh_finance_unavailable', TQH_Guarded_Messages::tqh_get( 'Financial services are unavailable.', 'torqueharbor' ) );
		}
		return self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $actor ): array {
				$account = self::tqh_access( $unit, $id, $actor );
				return array(
					'id'             => $account['id'],
					'revision'       => $account['revision'],
					'target_type'    => $account['data']['target_type'],
					'target_id'      => $account['parent_id'],
					'label'          => $account['label'],
					'pricing'        => $account['data']['pricing'],
					'invoice_due_at' => $account['data']['invoice_due_at'] ?? null,
					'balance'        => self::tqh_balance_in_unit( $unit, $id ),
				);
			}
		);
	}

	/**
	 * Handles a manager's explicit opening request for an actual existing target.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Exact target, quote and policy object.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Opened or matching existing financial account.
	 */
	public static function tqh_open( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_shape( $payload, array( 'target_type', 'target_id', 'quote_id', 'policy' ) );
		if ( ! $actor->tqh_can( 'tqh_manage_payments' ) || ! is_string( $payload['target_type'] ) || ! is_array( $payload['policy'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot open this financial account.', 'torqueharbor' ) );
		}
		return self::tqh_open_in_unit( $unit, $payload['target_type'], self::tqh_positive( $payload['target_id'] ), self::tqh_positive( $payload['quote_id'] ), $payload['policy'], $actor );
	}

	/**
	 * Opens charges from the actual immutable quote within a producer's guard.
	 *
	 * The producer remains responsible for quote consumption and final allocation
	 * within this same transaction. No target, paid fact or capacity is invented.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded write unit.
	 * @param string           $target_type Fixed booking/rental/assessment_request type.
	 * @param int              $target_id Actual persisted domain target ID.
	 * @param int              $quote_id Actual immutable server-priced quote ID.
	 * @param array            $policy Server-selected typed payment/prepayment/tip policy.
	 * @param TQH_Actor        $actor Trusted producing actor.
	 * @return array Current financial account; existing identical opening is reused.
	 */
	public static function tqh_open_in_unit( TQH_Unit_Of_Work $unit, string $target_type, int $target_id, int $quote_id, array $policy, TQH_Actor $actor ): array {
		if ( ! in_array( $target_type, array( 'booking', 'rental', 'assessment_request' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_target', TQH_Guarded_Messages::tqh_get( 'This record cannot receive a booking financial account.', 'torqueharbor' ) );
		}
		$target = $unit->tqh_get_record( $target_type, $target_id );
		$quote  = $unit->tqh_get_record( 'quote', $quote_id );
		if ( null === $target || null === $quote || 0 !== $target['archived'] || 0 !== $quote['archived'] || ! in_array( $quote['status'], array( 'issued', 'consumed' ), true ) || ( $target['data']['quote_id'] ?? null ) !== $quote_id || $target['customer_id'] !== $quote['customer_id'] || $target['vehicle_id'] !== $quote['vehicle_id'] || $target['location_id'] !== $quote['location_id'] || $target['currency'] !== $quote['currency'] || $target['amount_minor'] !== $quote['data']['pricing']['known_charges']['gross_minor'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_quote', TQH_Guarded_Messages::tqh_get( 'The financial target does not match its issued quote and actor.', 'torqueharbor' ) );
		}
		$selection = $quote['data']['selection'];
		$mode_type = array(
			'appointment' => 'booking',
			'session'     => 'booking',
			'rental'      => 'rental',
			'request'     => 'assessment_request',
		);
		$mode      = 'booking' === $target_type ? ( $target['data']['mode'] ?? '' ) : ( 'rental' === $target_type ? 'rental' : 'request' );
		if ( ( $mode_type[ $mode ] ?? null ) !== $target_type ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_target_mode', TQH_Guarded_Messages::tqh_get( 'The actual financial target requires its fixed booking mode.', 'torqueharbor' ) );
		}
		if ( ( $target['data']['service_id'] ?? null ) !== $selection['service_id'] || $target['start_at'] !== $quote['start_at'] || $target['end_at'] !== $quote['end_at'] || ( 'consumed' === $quote['status'] && ( ( $quote['data']['consumption']['type'] ?? null ) !== $target_type || ( $quote['data']['consumption']['id'] ?? null ) !== $target_id ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_binding', TQH_Guarded_Messages::tqh_get( 'The financial target does not match the quoted service and interval.', 'torqueharbor' ) );
		}
		if ( 'issued' === $quote['status'] ) {
			$current = TQH_Quotes::tqh_assert_current( $unit, $quote_id, $quote['revision'], $actor );
			if ( $current['evaluation']['service']['data']['mode'] !== $mode ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_finance_mode', TQH_Guarded_Messages::tqh_get( 'The financial target does not match the quoted booking mode.', 'torqueharbor' ) );
			}
		} else {
			$customer         = $unit->tqh_get_record( 'customer', $target['customer_id'] );
			$producer_manager = 'rental' === $target_type ? $actor->tqh_can( 'tqh_manage_rentals' ) : $actor->tqh_can( 'tqh_manage_bookings' );
			if ( ! $actor->tqh_can( 'tqh_manage_payments' ) && ! $producer_manager && ( null === $customer || ! TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_finance_owner', TQH_Guarded_Messages::tqh_get( 'This financial target is unavailable.', 'torqueharbor' ) );
			}
		}
		$validated = TQH_Financial_State::tqh_policy( $policy, $target['amount_minor'] );
		$existing  = $unit->tqh_find_records( 'financial_account', array( 'parent_id' => $target_id ), 2, 0 );
		if ( array() !== $existing ) {
			$stored_policy = $existing[0]['data']['policy'];
			ksort( $stored_policy, SORT_STRING );
			ksort( $policy, SORT_STRING );
			if ( 1 !== count( $existing ) || $existing[0]['data']['target_type'] !== $target_type || $existing[0]['data']['quote_id'] !== $quote_id || $stored_policy !== $policy ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_finance_account_exists', TQH_Guarded_Messages::tqh_get( 'This target already has a different financial account.', 'torqueharbor' ) );
			}
			return $existing[0];
		}
		$account = $unit->tqh_save_record(
			'financial_account',
			array(
				'parent_id'    => $target_id,
				'owner_id'     => $target['owner_id'],
				'customer_id'  => $target['customer_id'],
				'vehicle_id'   => $target['vehicle_id'],
				'location_id'  => $target['location_id'],
				'label'        => $target['label'],
				'status'       => 'open',
				'currency'     => $quote['currency'],
				'amount_minor' => TQH_Money::tqh_add( $target['amount_minor'], $policy['tip_minor'] ),
				'data'         => array(
					'target_type'      => $target_type,
					'fleet_terms'      => $quote['data']['discount_binding']['fleet'] ?? null,
					'invoice_due_at'   => 0 < ( $quote['data']['discount_binding']['fleet']['invoice_days'] ?? 0 )
						? ( new DateTimeImmutable( $target['data']['booked_at'], new DateTimeZone( 'UTC' ) ) )->modify( '+' . $quote['data']['discount_binding']['fleet']['invoice_days'] . ' days' )->format( 'Y-m-d H:i:s' ) : null,
					'mode'             => $mode,
					'quote_revision'   => $quote['revision'],
					'target_revision'  => $target['revision'],
					'quote_id'         => $quote_id,
					'service_id'       => $quote['data']['selection']['service_id'],
					'pricing'          => $quote['data']['pricing'],
					'agreement'        => $quote['data']['agreement'],
					'policy'           => $policy,
					'prepayment_minor' => $validated['prepayment_minor'],
				),
			)
		);
		if ( 0 < $target['amount_minor'] ) {
			self::tqh_append(
				$unit,
				$account,
				'charge',
				'debit',
				$target['amount_minor'],
				'open:charge',
				$actor,
				array(
					'quote_id' => $quote_id,
					'lines'    => $quote['data']['pricing']['known_charges'],
				)
			);
		}
		if ( 0 < $policy['tip_minor'] ) {
			self::tqh_append( $unit, $account, 'tip', 'debit', $policy['tip_minor'], 'open:tip', $actor, array( 'separate_gratuity' => true ) );
		}
		self::tqh_finish( $unit, $account, $actor );
		return $unit->tqh_get_record( 'financial_account', $account['id'] );
	}

	/**
	 * Appends a checked fact with stable account operation identity and actor audit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $account Actual account record.
	 * @param string           $kind Fixed financial fact kind.
	 * @param string           $direction Bucket-specific debit/credit direction.
	 * @param int              $amount Positive integer minor-unit amount.
	 * @param string           $operation Stable logical operation suffix.
	 * @param TQH_Actor        $actor Trusted acting identity.
	 * @param array            $data Safe immutable audit details.
	 * @param string           $provider Optional. Actual provider ID, empty for offline. Default empty.
	 * @param string           $reference Optional. Correlated external reference. Default empty.
	 * @return array Immutable saved ledger fact.
	 */
	public static function tqh_append( TQH_Unit_Of_Work $unit, array $account, string $kind, string $direction, int $amount, string $operation, TQH_Actor $actor, array $data, string $provider = '', string $reference = '' ): array {
		$data['actor_user_id'] = $actor->tqh_user_id();
		$data['actor_digest']  = $actor->tqh_identity();
		return $unit->tqh_append_ledger(
			array(
				'record_id'          => $account['id'],
				'kind'               => $kind,
				'direction'          => $direction,
				'amount_minor'       => self::tqh_positive( $amount, TQH_Money::TQH_MAX_AMOUNT ),
				'currency'           => $account['currency'],
				'operation_key'      => 'finance:' . $account['id'] . ':' . $operation,
				'provider'           => $provider,
				'provider_reference' => $reference,
				'data'               => $data,
			)
		);
	}

	/**
	 * Resolves an exact manager revision before a financial write.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Typed account_id/revision payload.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Current authorized account at the requested revision.
	 */
	public static function tqh_for_update( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$account = self::tqh_access( $unit, self::tqh_positive( $payload['account_id'] ), $actor, true );
		if ( self::tqh_positive( $payload['revision'] ) !== $account['revision'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_revision', TQH_Guarded_Messages::tqh_get( 'This financial account changed. Reload before saving.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		return $account;
	}

	/**
	 * Advances the account revision and emits a durable scoped change intent.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $account Current financial account.
	 * @param TQH_Actor        $actor Actual captured financial actor.
	 * @return array Current revision and reconciled balance.
	 */
	public static function tqh_finish( TQH_Unit_Of_Work $unit, array $account, TQH_Actor $actor ): array {
		if ( isset( self::$tqh_notifying[ $account['id'] ] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_reentrant', TQH_Guarded_Messages::tqh_get( 'A financial producer cannot recursively mutate this balance.', 'torqueharbor' ) );
		}
		$balance  = self::tqh_balance_in_unit( $unit, $account['id'] );
		$saved    = $unit->tqh_save_record(
			'financial_account',
			array(
				'id'           => $account['id'],
				'status'       => 0 === $balance['due_minor'] ? 'paid' : 'open',
				'amount_minor' => $balance['total_minor'],
			),
			$account['revision']
		);
		$consumer = self::$tqh_balance_consumers[ $saved['data']['target_type'] ] ?? null;
		if ( null !== $consumer ) {
			self::$tqh_notifying[ $account['id'] ] = true;
			try {
				$consumer( $unit, $saved, $actor );
			} finally {
				unset( self::$tqh_notifying[ $account['id'] ] );
			}
		}
		$unit->tqh_enqueue(
			'finance.changed',
			array(
				'version'     => 1,
				'account_id'  => $account['id'],
				'customer_id' => $account['customer_id'],
				'revision'    => $saved['revision'],
			),
			'finance:' . $account['id'] . ':' . $saved['revision']
		);
		return array(
			'id'       => $saved['id'],
			'revision' => $saved['revision'],
			'balance'  => $balance,
		);
	}

	/**
	 * Records an explicit actual offline/outside collected payment.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Typed amount, method, reference and note.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Current revision and reconciled balance.
	 */
	public static function tqh_record_payment( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		return self::tqh_record_cash( $unit, $payload, $actor, false );
	}

	/**
	 * Records actual refundable cash security separately from revenue.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Typed amount, method, reference and note.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Current revision and reconciled balance.
	 */
	public static function tqh_record_security( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		return self::tqh_record_cash( $unit, $payload, $actor, true );
	}

	/**
	 * Shares explicit cash validation without combining its financial buckets.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Typed collected cash fact.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @param bool             $security Whether this is refundable cash liability.
	 * @return array Current revision and reconciled balance.
	 */
	private static function tqh_record_cash( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor, bool $security ): array {
		self::tqh_shape( $payload, array( 'account_id', 'revision', 'amount_minor', 'method', 'reference', 'note' ) );
		$account = self::tqh_for_update( $unit, $payload, $actor );
		$balance = self::tqh_balance_in_unit( $unit, $account['id'] );
		$amount  = self::tqh_positive( $payload['amount_minor'], TQH_Money::TQH_MAX_AMOUNT );
		$limit   = $security ? max( 0, $account['data']['pricing']['security_minor'] - $balance['security_liability_minor'] - $balance['security_authorization_minor'] ) : $balance['due_minor'];
		$limit   = max( 0, $limit - TQH_Financial_Reservations::tqh_reserved( $unit, $account['id'], $security ? 'security' : 'payment', 'incoming' ) );
		if ( ! in_array( $payload['method'], array( 'cash', 'bank', 'outside' ), true ) || $amount > $limit ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_collection', TQH_Guarded_Messages::tqh_get( 'The collected amount exceeds the remaining due or selected security requirement.', 'torqueharbor' ) );
		}
		$kind = $security ? 'security_cash' : 'payment';
		self::tqh_append(
			$unit,
			$account,
			$kind,
			'credit',
			$amount,
			'revision:' . $account['revision'] . ':' . $kind,
			$actor,
			array(
				'method'    => $payload['method'],
				'reference' => self::tqh_text( $payload['reference'], 191 ),
				'note'      => self::tqh_text( $payload['note'], 2000 ),
			)
		);
		return self::tqh_finish( $unit, $account, $actor );
	}

	/**
	 * Appends a bounded partial/full actual offline refund linked to its payment.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Typed payment fact, amount, reference and note.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Current revision and reconciled balance.
	 */
	public static function tqh_refund_payment( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_shape( $payload, array( 'account_id', 'revision', 'payment_entry_id', 'amount_minor', 'reference', 'note' ) );
		$account    = self::tqh_for_update( $unit, $payload, $actor );
		$payment_id = self::tqh_positive( $payload['payment_entry_id'] );
		$amount     = self::tqh_positive( $payload['amount_minor'], TQH_Money::TQH_MAX_AMOUNT );
		$payment    = null;
		$refunded   = 0;
		foreach ( self::tqh_entries( $unit, $account['id'] ) as $entry ) {
			if ( $entry['id'] === $payment_id && 'payment' === $entry['kind'] ) {
				$payment = $entry;
			}
			if ( 'refund' === $entry['kind'] && ( $entry['data']['payment_entry_id'] ?? null ) === $payment_id ) {
				$refunded = TQH_Money::tqh_add( $refunded, $entry['amount_minor'] );
			}
		}
		if ( null !== $payment && ! in_array( $payment['data']['method'] ?? '', array( 'cash', 'bank', 'outside', 'voucher' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_refund_provider', TQH_Guarded_Messages::tqh_get( 'Refund this payment through its original payment provider so the returned funds remain correlated.', 'torqueharbor' ) );
		}
		if ( null === $payment || $refunded > $payment['amount_minor'] || $amount > $payment['amount_minor'] - $refunded ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_refund', TQH_Guarded_Messages::tqh_get( 'This refund exceeds the remaining original payment.', 'torqueharbor' ) );
		}
		if ( 0 < TQH_Financial_Reservations::tqh_reserved( $unit, $account['id'], 'payment', 'outgoing' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_refund_pending', TQH_Guarded_Messages::tqh_get( 'Reconcile the pending provider refund before recording an outside refund.', 'torqueharbor' ) );
		}
		$stored_value = 'voucher' === ( $payment['data']['method'] ?? '' );
		$customer     = $unit->tqh_get_record( 'customer', $account['customer_id'] );
		$erased       = null !== $customer && ( in_array( $customer['status'], array( 'erasure_pending', 'redacted' ), true ) || true === ( $customer['data']['privacy_redacted'] ?? false ) );
		if ( $erased && ! $stored_value ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_privacy_refund', TQH_Guarded_Messages::tqh_get( 'Only restoration to the original stored-value voucher is available through this erased identity.', 'torqueharbor' ) );
		}
		if ( $stored_value && ( ! class_exists( 'TQH_Vouchers', false ) || ! method_exists( 'TQH_Vouchers', 'tqh_restore_in_unit' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_voucher_restore_unavailable', TQH_Guarded_Messages::tqh_get( 'Stored-value restoration is unavailable. Keep the original payment unchanged.', 'torqueharbor' ) );
		}
		$reference = self::tqh_text( $payload['reference'], 191 );
		$note      = self::tqh_text( $payload['note'], 2000, ! $erased );
		$refund    = self::tqh_append(
			$unit,
			$account,
			'refund',
			'debit',
			$amount,
			'revision:' . $account['revision'] . ':refund',
			$actor,
			array(
				'payment_entry_id' => $payment_id,
				'method'           => $stored_value ? 'voucher' : 'outside',
				'voucher_id'       => $stored_value ? $payment['data']['voucher_id'] : 0,
				'voucher_spend_id' => $stored_value ? $payment['data']['voucher_spend_id'] : 0,
				'reference'        => $erased ? '' : $reference,
				'note'             => $erased ? 'Stored-value restoration after identity erasure.' : $note,
			)
		);
		if ( $erased ) {
			$unit->tqh_prepare_privacy_refund( $account['id'], $refund['id'] );
		}
		if ( $stored_value ) {
			TQH_Vouchers::tqh_restore_in_unit( $unit, $payment['data']['voucher_spend_id'], $amount, $refund['id'], $actor );
		}
		return self::tqh_finish( $unit, $account, $actor );
	}

	/**
	 * Records an actual return of refundable held cash, never a revenue refund.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Typed amount, reference and note.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Current revision and reconciled balance.
	 */
	public static function tqh_refund_security( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_shape( $payload, array( 'account_id', 'revision', 'amount_minor', 'reference', 'note' ) );
		$account = self::tqh_for_update( $unit, $payload, $actor );
		$balance = self::tqh_balance_in_unit( $unit, $account['id'] );
		$amount  = self::tqh_positive( $payload['amount_minor'], TQH_Money::TQH_MAX_AMOUNT );
		if ( $amount > max( 0, $balance['security_liability_minor'] - TQH_Financial_Reservations::tqh_reserved( $unit, $account['id'], 'security', 'outgoing' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_security', TQH_Guarded_Messages::tqh_get( 'This action exceeds the remaining refundable security.', 'torqueharbor' ) );
		}
		self::tqh_append(
			$unit,
			$account,
			'security_refund',
			'debit',
			$amount,
			'revision:' . $account['revision'] . ':security-refund',
			$actor,
			array(
				'reference' => self::tqh_text( $payload['reference'], 191 ),
				'note'      => self::tqh_text( $payload['note'], 2000, true ),
			)
		);
		return self::tqh_finish( $unit, $account, $actor );
	}

	/**
	 * Transfers held security to settlement of an existing authorized charge.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Typed amount and mandatory reason.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Current revision and reconciled balance.
	 */
	public static function tqh_retain_security( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_shape( $payload, array( 'account_id', 'revision', 'amount_minor', 'reason' ) );
		$account = self::tqh_for_update( $unit, $payload, $actor );
		$balance = self::tqh_balance_in_unit( $unit, $account['id'] );
		$amount  = self::tqh_positive( $payload['amount_minor'], TQH_Money::TQH_MAX_AMOUNT );
		if ( $amount > min( max( 0, $balance['security_liability_minor'] - TQH_Financial_Reservations::tqh_reserved( $unit, $account['id'], 'security', 'outgoing' ) ), max( 0, $balance['due_minor'] - TQH_Financial_Reservations::tqh_reserved( $unit, $account['id'], 'payment', 'incoming' ) ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_retention', TQH_Guarded_Messages::tqh_get( 'Retained security must not exceed held cash or existing charges due.', 'torqueharbor' ) );
		}
		$audit = array( 'reason' => self::tqh_text( $payload['reason'], 2000, true ) );
		self::tqh_append( $unit, $account, 'security_retained', 'debit', $amount, 'revision:' . $account['revision'] . ':security-retained', $actor, $audit );
		$audit['method'] = 'security_transfer';
		self::tqh_append( $unit, $account, 'payment', 'credit', $amount, 'revision:' . $account['revision'] . ':security-payment', $actor, $audit );
		return self::tqh_finish( $unit, $account, $actor );
	}

	/**
	 * Appends an authorized tax-preserving charge adjustment with explicit audit.
	 *
	 * Existing selected line rates/tax treatment are reused; clients never supply
	 * a tax rate. A non-taxable adjustment requires the explicit `none` tax source.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $payload Typed amount/direction/reason and selected tax_source_line_id.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Current revision and reconciled balance.
	 */
	public static function tqh_adjust( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_shape( $payload, array( 'account_id', 'revision', 'direction', 'amount_minor', 'reason', 'tax_source_line_id' ) );
		$account = self::tqh_for_update( $unit, $payload, $actor );
		if ( ! in_array( $payload['direction'], array( 'increase', 'decrease' ), true ) || ! is_string( $payload['tax_source_line_id'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_adjustment', TQH_Guarded_Messages::tqh_get( 'Choose an explicit adjustment direction and existing tax treatment.', 'torqueharbor' ) );
		}
		$tax = 'none' === $payload['tax_source_line_id'] ? array(
			'tax_mode' => 'exclusive',
			'taxes'    => array(),
		) : null;
		foreach ( $account['data']['pricing']['known_charges']['lines'] as $line ) {
			if ( $line['id'] === $payload['tax_source_line_id'] ) {
				$tax = $line;
			}
		}
		if ( null === $tax ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_adjustment_tax', TQH_Guarded_Messages::tqh_get( 'Choose the existing line whose tax treatment applies to this adjustment.', 'torqueharbor' ) );
		}
		$reason  = self::tqh_text( $payload['reason'], 2000, true );
		$lines   = TQH_Quote_Math::tqh_totals(
			array(
				array(
					'id'                => 'adjustment:' . $account['revision'],
					'label'             => $reason,
					'amount_minor'      => self::tqh_positive( $payload['amount_minor'], TQH_Money::TQH_MAX_AMOUNT ),
					'discount_minor'    => 0,
					'discount_eligible' => false,
					'tax_mode'          => $tax['tax_mode'],
					'taxes'             => $tax['taxes'],
				),
			)
		);
		$balance = self::tqh_balance_in_unit( $unit, $account['id'] );
		if ( 'decrease' === $payload['direction'] && $lines['gross_minor'] > $balance['charges_minor'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_adjustment_credit', TQH_Guarded_Messages::tqh_get( 'A charge reduction cannot exceed the current charges.', 'torqueharbor' ) );
		}
		self::tqh_append(
			$unit,
			$account,
			'adjustment',
			'increase' === $payload['direction'] ? 'debit' : 'credit',
			$lines['gross_minor'],
			'revision:' . $account['revision'] . ':adjustment',
			$actor,
			array(
				'reason'             => $reason,
				'tax_source_line_id' => $payload['tax_source_line_id'],
				'lines'              => $lines,
			)
		);
		return self::tqh_finish( $unit, $account, $actor );
	}
}
