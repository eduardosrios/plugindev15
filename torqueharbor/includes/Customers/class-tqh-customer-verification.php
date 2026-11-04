<?php
/**
 * Expiring one-use contact verification and transaction-bound verification proofs.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verifies entered contact details without linking accounts by an unverified email.
 *
 * @since 1.0.0
 */
final class TQH_Customer_Verification {
	/**
	 * Initialized shared services.
	 *
	 * @since 1.0.0
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;

	/**
	 * Installation secret resolved outside any guarded transaction.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private static $tqh_secret = '';

	/**
	 * Registers verification commands without sending email during initialization.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized shared services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ) {
		self::$tqh_plugin = $plugin;
		self::$tqh_secret = wp_salt( 'auth' );
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_commands' ) );
		add_action( 'tqh_lead_retention', array( __CLASS__, 'tqh_run_cleanup' ) );
	}

	/**
	 * Registers explicit issue, verify and expired-metadata cleanup commands.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Guarded dispatcher.
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ) {
		$bus->tqh_register( 'customers.verification.issue', array( __CLASS__, 'tqh_issue_command' ), array( __CLASS__, 'tqh_authorize' ) );
		$bus->tqh_register( 'customers.verification.verify', array( __CLASS__, 'tqh_verify_command' ), array( __CLASS__, 'tqh_authorize' ) );
		$bus->tqh_register( 'customers.verification.cleanup', array( __CLASS__, 'tqh_cleanup' ), array( __CLASS__, 'tqh_authorize_cleanup' ) );
	}

	/**
	 * Allows an authenticated actor or an internally authenticated public form.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed verification operation.
	 * @param TQH_Actor $actor Actual server-established requester.
	 * @return true|WP_Error Initial authorization; current object access is checked under the guard.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ) {
		$context = $actor->tqh_context();
		return $actor->tqh_can( 'tqh_manage_customers' ) || 0 < $actor->tqh_user_id() || ( 'public' === $actor->tqh_kind() && isset( $context['fingerprint'] ) && '' !== $context['fingerprint'] ) ? true : new WP_Error( 'tqh_verification_forbidden', TQH_Guarded_Messages::tqh_get( 'Restart the customer form before continuing.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Derives an unpredictable retry-stable code before its guarded issue.
	 *
	 * The trusted caller supplies the real user/form actor and a stable operation
	 * scope; no HTTP boundary accepts a client-selected actor or prepared code.
	 * Email transport belongs to the outbox dispatcher after commit.
	 *
	 * @since 1.0.0
	 * @param int       $customer_id Explicit customer profile.
	 * @param string    $scope Server-established form/quote operation identity.
	 * @param TQH_Actor $actor Trusted requesting identity.
	 * @param string    $key Stable command retry identity.
	 * @return array|WP_Error Issued reference without the secret code, or a safe failure.
	 */
	public static function tqh_issue( $customer_id, $scope, TQH_Actor $actor, $key ) {
		if ( ! is_int( $customer_id ) || 0 >= $customer_id || ! is_string( $scope ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $scope ) || ! is_string( $key ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $key ) || '' === self::$tqh_secret ) {
			return new WP_Error( 'tqh_verification_request', TQH_Guarded_Messages::tqh_get( 'Submit a valid customer verification request.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$material = TQH_Data::tqh_json( array( 'issue', $customer_id, $scope, $actor->tqh_identity(), $key ) );
		$number   = hexdec( substr( hash_hmac( 'sha256', $material, self::$tqh_secret ), 0, 8 ) ) % 1000000;
		$code     = str_pad( (string) $number, 6, '0', STR_PAD_LEFT );
		return self::$tqh_plugin->tqh_commands()->tqh_execute(
			'customers.verification.issue',
			array(
				'customer_id' => $customer_id,
				'scope'       => $scope,
				'code'        => $code,
			),
			$actor,
			$key
		);
	}

	/**
	 * Issues a rate-limited ten-minute code and its durable email outbox event.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Server-prepared customer_id, scope and six-digit code.
	 * @param TQH_Actor        $actor Trusted requesting identity.
	 * @return array Public issue reference; the code appears only in the private outbox payload.
	 * @throws TQH_Domain_Exception When input, object access or rate limits are invalid.
	 */
	public static function tqh_issue_command( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		self::tqh_validate_payload( $payload );
		$customer = self::tqh_customer( $unit, $payload['customer_id'], $actor );
		$digest   = self::tqh_contact_digest( $customer );
		$email_id = hash( 'sha256', strtolower( $customer['data']['email'] ) );
		$recent   = $unit->tqh_find_records(
			'customer_verification',
			array(
				'code'        => $email_id,
				'start_after' => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
			),
			1
		);
		$hourly   = $unit->tqh_count_records(
			'customer_verification',
			array(
				'code'        => $email_id,
				'start_after' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);
		if ( $recent || 5 <= $hourly ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_verification_rate', TQH_Guarded_Messages::tqh_get( 'Wait before requesting another verification code.', 'torqueharbor' ), array( 'status' => 429 ) );
		}
		$now     = gmdate( 'Y-m-d H:i:s' );
		$expires = gmdate( 'Y-m-d H:i:s', time() + 10 * MINUTE_IN_SECONDS );
		$data    = array(
			'scope'          => $payload['scope'],
			'email'          => $customer['data']['email'],
			'contact_digest' => $digest,
			'code_hash'      => self::tqh_code_hash( $customer['id'], $payload['scope'], $digest, $payload['code'] ),
			'attempts'       => 0,
		);
		$token   = $unit->tqh_save_record(
			'customer_verification',
			array(
				'customer_id' => $customer['id'],
				'owner_id'    => $customer['owner_id'],
				'code'        => $email_id,
				'label'       => TQH_Guarded_Messages::tqh_get( 'Email verification', 'torqueharbor' ),
				'status'      => 'pending',
				'start_at'    => $now,
				'end_at'      => $expires,
				'data'        => $data,
			)
		);
		$unit->tqh_enqueue(
			'customer.verification',
			array(
				'customer_id'     => $customer['id'],
				'verification_id' => $token['id'],
				'to'              => $customer['data']['email'],
				'code'            => $payload['code'],
				'expires_at'      => $expires,
			),
			'customer-verification:' . $token['id']
		);
		return array(
			'status'          => 'queued',
			'verification_id' => $token['id'],
			'expires_at'      => $expires,
		);
	}

	/**
	 * Validates a code and converts committed failed attempts into a caller error.
	 *
	 * @since 1.0.0
	 * @param int       $customer_id Explicit customer identity.
	 * @param string    $scope Server-established operation scope.
	 * @param string    $code Entered six-digit code, without numeric normalization.
	 * @param TQH_Actor $actor Trusted real user/form identity.
	 * @param string    $key Stable retry identity for this entered code attempt.
	 * @return array|WP_Error Verified public reference or handled invalid-code response.
	 */
	public static function tqh_verify( $customer_id, $scope, $code, TQH_Actor $actor, $key ) {
		$result = self::$tqh_plugin->tqh_commands()->tqh_execute(
			'customers.verification.verify',
			array(
				'customer_id' => $customer_id,
				'scope'       => $scope,
				'code'        => $code,
			),
			$actor,
			$key
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return isset( $result['status'] ) && 'verified' === $result['status'] ? $result : new WP_Error( 'tqh_verification_code', TQH_Guarded_Messages::tqh_get( 'The verification code is invalid, expired or already used.', 'torqueharbor' ), array( 'status' => 400 ) );
	}

	/**
	 * Commits each failed attempt, consumes a valid code once and verifies current details.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Typed customer_id, operation scope and entered code.
	 * @param TQH_Actor        $actor Trusted actual user/form identity.
	 * @return array Verified or invalid result; invalid attempts must commit rather than roll back.
	 * @throws TQH_Domain_Exception When the actual identity or request shape is invalid.
	 */
	public static function tqh_verify_command( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		self::tqh_validate_payload( $payload );
		$customer = self::tqh_customer( $unit, $payload['customer_id'], $actor );
		$token    = self::tqh_scope_token( $unit, $customer['id'], $payload['scope'] );
		if ( null === $token ) {
			return array( 'status' => 'invalid' );
		}
		$data = $token['data'];
		if ( 'pending' !== $token['status'] || $token['end_at'] <= gmdate( 'Y-m-d H:i:s' ) || $data['scope'] !== $payload['scope'] || $data['email'] !== $customer['data']['email'] || self::tqh_contact_digest( $customer ) !== $data['contact_digest'] || 5 <= $data['attempts'] ) {
			return array( 'status' => 'invalid' );
		}
		++$data['attempts'];
		$matches = hash_equals( $data['code_hash'], self::tqh_code_hash( $customer['id'], $payload['scope'], $data['contact_digest'], $payload['code'] ) );
		if ( ! $matches ) {
			$changes = array(
				'id'   => $token['id'],
				'data' => $data,
			);
			if ( 5 <= $data['attempts'] ) {
				$changes['status'] = 'locked';
				unset( $data['code_hash'] );
				$changes['data'] = $data;
			}
			$unit->tqh_save_record( 'customer_verification', $changes, $token['revision'] );
			return array( 'status' => 'invalid' );
		}
		unset( $data['code_hash'] );
		$data['verified_at'] = gmdate( 'Y-m-d H:i:s' );
		$unit->tqh_save_record(
			'customer_verification',
			array(
				'id'     => $token['id'],
				'status' => 'verified',
				'data'   => $data,
			),
			$token['revision']
		);
		$profile                                  = $customer['data'];
		$profile['email_verified']                = true;
		$profile['email_verified_at']             = $data['verified_at'];
		$profile['email_verified_contact_digest'] = $data['contact_digest'];
		$saved                                    = $unit->tqh_save_record(
			'customer',
			array(
				'id'   => $customer['id'],
				'data' => $profile,
			),
			$customer['revision']
		);
		if ( class_exists( 'TQH_Marketing', false ) ) {
			TQH_Marketing::tqh_sync_customer( $unit, $saved );
		}
		return array(
			'status'          => 'verified',
			'customer_id'     => $customer['id'],
			'verification_id' => $token['id'],
			'verified_at'     => $data['verified_at'],
		);
	}

	/**
	 * Reports whether current contact details need a fresh code for this context.
	 *
	 * This read never consumes or extends a proof. Final business commands still
	 * enforce the same policy inside their guarded transaction.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent read unit.
	 * @param array            $customer Actual authorized customer record.
	 * @param string           $policy Saved always or changed policy.
	 * @param string           $scope Server-derived operation identity.
	 * @return bool Whether a fresh verified proof is required.
	 */
	public static function tqh_required( TQH_Unit_Of_Work $unit, array $customer, string $policy, string $scope ): bool {
		TQH_Data::tqh_require( in_array( $policy, array( 'always', 'changed' ), true ) && 0 === $customer['archived'] );
		$digest = self::tqh_contact_digest( $customer );
		if ( 'changed' === $policy && true === ( $customer['data']['email_verified'] ?? false ) && is_string( $customer['data']['email_verified_contact_digest'] ?? null ) && hash_equals( $digest, $customer['data']['email_verified_contact_digest'] ) ) {
			return false;
		}
		$token = self::tqh_scope_token( $unit, $customer['id'], $scope );
		return null === $token || 'verified' !== $token['status'] || $token['data']['contact_digest'] !== $digest || $token['end_at'] <= gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Enforces changed-details or per-operation verification inside the final business command.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded booking/intake transaction.
	 * @param array            $customer Current customer loaded inside that transaction.
	 * @param string           $policy Trusted saved policy, always or changed.
	 * @param string           $scope Server-established operation/quote identity.
	 * @throws TQH_Domain_Exception When current details have not been verified for the policy.
	 */
	public static function tqh_consume( TQH_Unit_Of_Work $unit, array $customer, $policy, $scope ) {
		if ( 1 === $customer['archived'] || ! in_array( $policy, array( 'always', 'changed' ), true ) || ! is_string( $scope ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $scope ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_verification_policy', TQH_Guarded_Messages::tqh_get( 'The customer verification policy is invalid.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$digest = self::tqh_contact_digest( $customer );
		if ( 'changed' === $policy && isset( $customer['data']['email_verified'], $customer['data']['email_verified_contact_digest'] ) && true === $customer['data']['email_verified'] && hash_equals( $digest, $customer['data']['email_verified_contact_digest'] ) ) {
			return;
		}
		$selected = self::tqh_scope_token( $unit, $customer['id'], $scope );
		if ( null === $selected || 'verified' !== $selected['status'] || $selected['data']['contact_digest'] !== $digest || $selected['end_at'] <= gmdate( 'Y-m-d H:i:s' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_verification_required', TQH_Guarded_Messages::tqh_get( 'Verify your current contact details before continuing.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$unit->tqh_save_record(
			'customer_verification',
			array(
				'id'     => $selected['id'],
				'status' => 'consumed',
			),
			$selected['revision']
		);
	}

	/**
	 * Finds the latest proof for exactly one trusted operation scope.
	 *
	 * A newer proof for another form cannot invalidate this form. A newer
	 * expired, revoked or pending proof in the same scope supersedes older
	 * proofs, so callers must validate its state rather than search past it.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param int              $customer_id Explicit customer identity.
	 * @param string           $scope Trusted operation scope.
	 * @return array|null Latest scoped proof, or null when no proof exists.
	 */
	private static function tqh_scope_token( TQH_Unit_Of_Work $unit, $customer_id, $scope ) {
		$offset = 0;
		do {
			$tokens = $unit->tqh_find_records(
				'customer_verification',
				array(
					'customer_id' => $customer_id,
					'order_by'    => 'id',
					'order'       => 'DESC',
				),
				100,
				$offset
			);
			foreach ( $tokens as $token ) {
				if ( $token['data']['scope'] === $scope ) {
					return $token;
				}
			}
			$page_count = count( $tokens );
			$offset    += $page_count;
		} while ( 100 === $page_count );
		return null;
	}
	/**
	 * Validates the exact shape while preserving leading zeroes in codes.
	 *
	 * @since 1.0.0
	 * @param array $payload Customer identifier, operation scope and six-digit code.
	 * @throws TQH_Domain_Exception When the request is malformed.
	 */
	private static function tqh_validate_payload( array $payload ) {
		if ( array_diff( array_keys( $payload ), array( 'customer_id', 'scope', 'code' ) ) || ! isset( $payload['customer_id'], $payload['scope'], $payload['code'] ) || ! is_int( $payload['customer_id'] ) || 0 >= $payload['customer_id'] || ! is_string( $payload['scope'] ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $payload['scope'] ) || ! is_string( $payload['code'] ) || 1 !== preg_match( '/^[0-9]{6}$/D', $payload['code'] ) || '' === self::$tqh_secret ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_verification_request', TQH_Guarded_Messages::tqh_get( 'Submit a valid customer verification request.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
	}

	/**
	 * Resolves actual ownership from current records inside the guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param int              $id Explicit customer identifier.
	 * @param TQH_Actor        $actor Trusted requester.
	 * @return array Authorized current customer.
	 * @throws TQH_Domain_Exception When actual current ownership is absent.
	 */
	private static function tqh_customer( TQH_Unit_Of_Work $unit, $id, TQH_Actor $actor ) {
		$customer  = $unit->tqh_get_record( 'customer', $id );
		$context   = $actor->tqh_context();
		$owns      = null !== $customer && 0 < $actor->tqh_user_id() && $actor->tqh_user_id() === $customer['owner_id'];
		$owns_form = null !== $customer && 0 === $customer['owner_id'] && 'public' === $actor->tqh_kind() && isset( $context['fingerprint'], $customer['data']['intake_fingerprint'] ) && is_string( $customer['data']['intake_fingerprint'] ) && hash_equals( $customer['data']['intake_fingerprint'], $context['fingerprint'] );
		if ( null === $customer || 1 === $customer['archived'] || ( ! $actor->tqh_can( 'tqh_manage_customers' ) && ! $owns && ! $owns_form ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_verification_missing', TQH_Guarded_Messages::tqh_get( 'The customer verification request is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		return $customer;
	}

	/**
	 * Hashes the identity fields whose changes require fresh verification.
	 *
	 * @since 1.0.0
	 * @param array $customer Current internal customer representation.
	 * @return string Stable SHA256 contact digest, never a capability token.
	 */
	private static function tqh_contact_digest( array $customer ) {
		return hash(
			'sha256',
			TQH_Data::tqh_json(
				array(
					'name'  => $customer['data']['name'],
					'email' => $customer['data']['email'],
					'phone' => isset( $customer['data']['phone'] ) ? $customer['data']['phone'] : '',
				)
			)
		);
	}

	/**
	 * Binds the one-use code to the exact customer, scope and entered contact details.
	 *
	 * @since 1.0.0
	 * @param int    $customer_id Current customer identifier.
	 * @param string $scope Trusted operation identity.
	 * @param string $digest Current contact digest.
	 * @param string $code Exact six-digit code.
	 * @return string Keyed code hash; plaintext remains only in the delivery outbox.
	 */
	private static function tqh_code_hash( $customer_id, $scope, $digest, $code ) {
		return hash_hmac( 'sha256', $customer_id . "\n" . $scope . "\n" . $digest . "\n" . $code, self::$tqh_secret );
	}

	/**
	 * Allows only the exact internal verification-retention purpose.
	 *
	 * @since 1.0.0
	 * @param array     $payload Bounded cleanup values.
	 * @param TQH_Actor $actor Trusted requester.
	 * @return true|WP_Error Initial authorization result.
	 */
	public static function tqh_authorize_cleanup( array $payload, TQH_Actor $actor ) {
		$context = $actor->tqh_context();
		return 'system' === $actor->tqh_kind() && isset( $context['purpose'] ) && 'verification_retention' === $context['purpose'] ? true : new WP_Error( 'tqh_verification_cleanup_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot clear verification records.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Deletes at most one hundred already expired verification records older than one day.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Explicit before timestamp no newer than one day ago.
	 * @param TQH_Actor        $actor Dedicated internal actor.
	 * @return array Removed count and bounded continuation flag.
	 * @throws TQH_Domain_Exception When actor or cutoff is invalid.
	 */
	public static function tqh_cleanup( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		$access = self::tqh_authorize_cleanup( $payload, $actor );
		$date   = isset( $payload['before'] ) && is_string( $payload['before'] ) ? DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $payload['before'], new DateTimeZone( 'UTC' ) ) : false;
		if ( is_wp_error( $access ) || array_diff( array_keys( $payload ), array( 'before' ) ) || false === $date || $date->format( 'Y-m-d H:i:s' ) !== $payload['before'] || $date->getTimestamp() > time() - DAY_IN_SECONDS ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_verification_retention', TQH_Guarded_Messages::tqh_get( 'The verification retention request is invalid.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$rows = $unit->tqh_find_records(
			'customer_verification',
			array(
				'start_before' => $payload['before'],
				'order_by'     => 'id',
				'order'        => 'ASC',
			),
			100
		);
		foreach ( $rows as $row ) {
			$unit->tqh_delete_record( 'customer_verification', $row['id'], $row['revision'] );
		}
		return array(
			'removed'  => count( $rows ),
			'has_more' => 100 === count( $rows ),
		);
	}

	/**
	 * Runs one bounded metadata cleanup batch after the shared lead-retention event.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_run_cleanup() {
		$before = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$result = self::$tqh_plugin->tqh_commands()->tqh_execute( 'customers.verification.cleanup', array( 'before' => $before ), TQH_Actor::tqh_system( 'verification_retention' ), wp_generate_uuid4() );
		if ( ! is_wp_error( $result ) && ! empty( $result['has_more'] ) && ! wp_next_scheduled( 'tqh_lead_retention', array( 'verification_continuation' ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'tqh_lead_retention', array( 'verification_continuation' ) );
		}
	}
}
