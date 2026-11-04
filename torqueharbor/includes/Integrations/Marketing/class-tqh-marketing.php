<?php
/**
 * Current-consent contact synchronization with durable, ID-only delivery intents.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Separates local preference changes from installation-owned Mailchimp transport.
 *
 * @since 1.0.0
 */
final class TQH_Marketing {
	/**
	 * Shared services.
	 *
	 * @var TQH_Plugin
	 */
	private static $tqh_plugin;
	/**
	 * Failure translated before any guarded operation.
	 *
	 * @var string
	 */
	private static $tqh_failure = 'The marketing preference or contact is no longer eligible.';

	/**
	 * Registers fixed callbacks without performing account or provider operations.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'init', array( __CLASS__, 'tqh_initialize' ), 5 );
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register' ) );
		add_action( 'tqh_notifications_ready', array( __CLASS__, 'tqh_events' ) );
	}

	/**
	 * Prepares the domain error outside transactions.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_initialize(): void {
		self::$tqh_failure = __( 'The marketing preference or contact is no longer eligible.', 'torqueharbor' );
	}

	/**
	 * Raises a plain typed domain error without hooks or output-context encoding.
	 *
	 * @since 1.0.0
	 * @param bool $valid Actual invariant.
	 */
	private static function tqh_require( bool $valid ): void {
		if ( ! $valid ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_marketing_state', self::$tqh_failure );
		}
	}

	/**
	 * Registers only selected explicit preference and transport commands.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Guarded dispatcher.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'marketing.preference', array( __CLASS__, 'tqh_preference' ), array( __CLASS__, 'tqh_authorize' ) );
		foreach ( array( 'claim', 'finish' ) as $operation ) {
			$bus->tqh_register( 'marketing.' . $operation, array( __CLASS__, 'tqh_' . $operation ), array( __CLASS__, 'tqh_transport_authorize' ) );
		}
	}

	/**
	 * Allows established owners/forms/managers to request a guarded ownership check.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed preference request.
	 * @param TQH_Actor $actor Established identity.
	 * @return true|WP_Error Preliminary access result.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ) {
		return $payload && ( 0 < $actor->tqh_user_id() || 'public' === $actor->tqh_kind() || $actor->tqh_can( 'tqh_manage_customers' ) ) ? true : tqh_d18_error( 'marketing_access' );
	}

	/**
	 * Restricts network bookkeeping to the actual internal transport purpose.
	 *
	 * @since 1.0.0
	 * @param array     $payload Current transport facts.
	 * @param TQH_Actor $actor Internal actor established outside TX.
	 * @return true|WP_Error Preliminary internal access result.
	 */
	public static function tqh_transport_authorize( array $payload, TQH_Actor $actor ) {
		return $payload && 'system' === $actor->tqh_kind() && 'marketing_transport' === ( $actor->tqh_context()['purpose'] ?? '' ) ? true : tqh_d18_error( 'marketing_internal' );
	}

	/**
	 * Saves explicit current-owner consent and queues only current eligible contacts.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Exact customer_id, revision and granted.
	 * @param TQH_Actor        $actor Actual owner/form/manager.
	 * @return array Safe saved revision and synchronization count.
	 */
	public static function tqh_preference( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( 3 === count( $payload ) && ! array_diff( array_keys( $payload ), array( 'customer_id', 'revision', 'granted' ) ) && is_int( $payload['customer_id'] ?? null ) && is_int( $payload['revision'] ?? null ) && is_bool( $payload['granted'] ?? null ) );
		$customer = $unit->tqh_get_record( 'customer', $payload['customer_id'] );
		self::tqh_require( null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] && $payload['revision'] === $customer['revision'] );
		$fingerprint = $actor->tqh_context()['fingerprint'] ?? '';
		$owns_form   = 'public' === $actor->tqh_kind() && 0 === $customer['owner_id'] && is_string( $fingerprint ) && '' !== $fingerprint && hash_equals( $customer['data']['intake_fingerprint'] ?? '', $fingerprint );
		self::tqh_require( ( 0 < $actor->tqh_user_id() && $customer['owner_id'] === $actor->tqh_user_id() ) || $owns_form || $actor->tqh_can( 'tqh_manage_customers' ) );
		$data                      = $customer['data'];
		$data['consent_marketing'] = $payload['granted'];
		$customer                  = $unit->tqh_save_record(
			'customer',
			array(
				'id'   => $customer['id'],
				'data' => $data,
			),
			$customer['revision']
		);
		$result                    = self::tqh_sync_customer( $unit, $customer );
		return array(
			'customer_id' => $customer['id'],
			'revision'    => $customer['revision'],
			'granted'     => $payload['granted'],
			'queued'      => $result['queued'],
		);
	}

	/**
	 * Synchronizes one current profile inside its already-authorized domain command.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $customer Actual freshly saved current customer, never browser data.
	 * @return array Number of durable intents queued.
	 */
	public static function tqh_sync_customer( TQH_Unit_Of_Work $unit, array $customer ): array {
		$email       = $customer['data']['email'] ?? '';
		$eligible    = 0 === $customer['archived'] && 'active' === $customer['status'] && true === ( $customer['data']['consent_marketing'] ?? false ) && true === ( $customer['data']['email_verified'] ?? false ) && is_string( $email ) && TQH_Guarded_Text::tqh_email( $email );
		$code        = $eligible ? hash( 'sha256', $customer['id'] . '|' . strtolower( $email ) ) : '';
		$member_hash = $eligible ? hash( 'md5', strtolower( $email ) ) : '';
		$queued      = 0;
		$offset      = 0;
		$found       = false;
		do {
			$rows = $unit->tqh_find_records( 'marketing_contact', array( 'customer_id' => $customer['id'] ), 100, $offset );
			foreach ( $rows as $row ) {
				$desired = $eligible && ( $row['data']['member_hash'] ?? null ) === $member_hash ? 'subscribe' : 'remove';
				$found   = $found || 'subscribe' === $desired;
				if ( ( $row['data']['desired'] ?? '' ) === $desired ) {
					continue;
				}
				$data            = $row['data'];
				$data['desired'] = $desired;
				if ( 'subscribe' === $desired ) {
					$data['email'] = $email;
				} else {
					unset( $data['email'] );
				}
				$row = $unit->tqh_save_record(
					'marketing_contact',
					array(
						'id'     => $row['id'],
						'status' => $desired,
						'data'   => $data,
					),
					$row['revision']
				);
				self::tqh_enqueue( $unit, $row );
				++$queued;
			}
			$count   = count( $rows );
			$offset += $count;
		} while ( 100 === $count );
		if ( $eligible && ! $found ) {
			$row = $unit->tqh_save_record(
				'marketing_contact',
				array(
					'customer_id' => $customer['id'],
					'code'        => $code,
					'status'      => 'subscribe',
					'label'       => 'Consented promotion contact',
					'data'        => array(
						'email'       => $email,
						'member_hash' => hash( 'md5', strtolower( $email ) ),
						'desired'     => 'subscribe',
					),
				)
			);
			self::tqh_enqueue( $unit, $row );
			++$queued;
		}
		return array( 'queued' => $queued );
	}

	/**
	 * Creates an ID-only desired-state intent after a real contact revision changes.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $row Actual current contact.
	 */
	private static function tqh_enqueue( TQH_Unit_Of_Work $unit, array $row ): void {
		$unit->tqh_enqueue(
			'marketing.mailchimp',
			array(
				'customer_id' => $row['customer_id'],
				'contact_id'  => $row['id'],
			),
			'mailchimp:' . $row['id'] . ':' . $row['revision']
		);
	}

	/**
	 * Registers the actual current-consent resolver with D13.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_events(): void {
		tqh_notifications_register_event( 'marketing.mailchimp', array( __CLASS__, 'tqh_resolve' ), array( __CLASS__, 'tqh_send' ) );
	}

	/**
	 * Rechecks current contact intent without hooks, network or writes.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Read-only snapshot.
	 * @param array            $payload ID-only durable intent.
	 * @return array Current eligibility and IDs only.
	 */
	public static function tqh_resolve( TQH_Unit_Of_Work $unit, array $payload ): array {
		$row = is_int( $payload['contact_id'] ?? null ) ? $unit->tqh_get_record( 'marketing_contact', $payload['contact_id'] ) : null;
		if ( null === $row || ( $payload['customer_id'] ?? null ) !== $row['customer_id'] || ! in_array( $row['status'], array( 'subscribe', 'remove' ), true ) ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'contact_superseded',
			);
		}
		return array(
			'outcome'         => 'ready',
			'current_version' => $row['id'] . ':' . $row['revision'],
			'message'         => array(
				'contact_id' => $row['id'],
				'revision'   => $row['revision'],
			),
		);
	}

	/**
	 * Serializes actual external work and rechecks subscription consent under guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current records.
	 * @param array            $payload Exact contact/revision, attempt identity, account and nonce.
	 * @param TQH_Actor        $actor Internal transport identity.
	 * @return array Current provider request facts, never a browser response.
	 */
	public static function tqh_claim( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( 'system' === $actor->tqh_kind() && 'marketing_transport' === ( $actor->tqh_context()['purpose'] ?? '' ) && 6 === count( $payload ) );
		foreach ( array( 'contact_id', 'revision', 'outbox_id', 'attempt' ) as $key ) {
			self::tqh_require( is_int( $payload[ $key ] ?? null ) && 0 < $payload[ $key ] );
		}
		self::tqh_require( is_string( $payload['nonce'] ?? null ) && 1 === preg_match( '/^[a-f0-9-]{36}$/D', $payload['nonce'] ) && is_string( $payload['account'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $payload['account'] ) );
		$row = $unit->tqh_get_record( 'marketing_contact', $payload['contact_id'] );
		self::tqh_require( null !== $row && $payload['revision'] === $row['revision'] && in_array( $row['status'], array( 'subscribe', 'remove' ), true ) );
		$outbox = $unit->tqh_find_outbox( array( 'id' => $payload['outbox_id'] ), 1 );
		self::tqh_require( 1 === count( $outbox ) && 'marketing.mailchimp' === $outbox[0]['event'] && 'processing' === $outbox[0]['status'] && $outbox[0]['attempts'] === $payload['attempt'] && 2 === count( $outbox[0]['payload'] ) && ( $outbox[0]['payload']['customer_id'] ?? null ) === $row['customer_id'] && ( $outbox[0]['payload']['contact_id'] ?? null ) === $row['id'] );
		$data = $row['data'];
		self::tqh_require( in_array( $data['desired'] ?? null, array( 'subscribe', 'remove' ), true ) && 0 === $row['archived'] && true !== ( $data['privacy_redacted'] ?? false ) );
		$code = hash( 'sha256', $payload['outbox_id'] . '|' . $payload['attempt'] );
		if ( $unit->tqh_find_records( 'marketing_attempt', array( 'code' => $code ), 1 ) || ( $data['flight_until'] ?? 0 ) > time() ) {
			return array( 'proceed' => false );
		}
		self::tqh_require( ! isset( $data['account'] ) || $payload['account'] === $data['account'] );
		if ( 'subscribe' === $data['desired'] ) {
			$customer = $unit->tqh_get_record( 'customer', $row['customer_id'] );
			self::tqh_require( null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] && true === ( $customer['data']['consent_marketing'] ?? false ) && true === ( $customer['data']['email_verified'] ?? false ) && ( $customer['data']['email'] ?? null ) === ( $data['email'] ?? null ) );
		}
		$data['account']      = $payload['account'];
		$data['flight_nonce'] = $payload['nonce'];
		$data['flight_until'] = time() + MINUTE_IN_SECONDS;
		$unit->tqh_save_record(
			'marketing_contact',
			array(
				'id'   => $row['id'],
				'data' => $data,
			),
			$row['revision']
		);
		$attempt = $unit->tqh_save_record(
			'marketing_attempt',
			array(
				'customer_id' => $row['customer_id'],
				'parent_id'   => $row['id'],
				'code'        => $code,
				'status'      => 'sending',
				'label'       => 'Promotion contact synchronization',
				'data'        => array(
					'nonce'   => $payload['nonce'],
					'desired' => $data['desired'],
				),
			)
		);
		return array(
			'proceed'     => true,
			'id'          => $attempt['id'],
			'customer_id' => $row['customer_id'],
			'contact_id'  => $row['id'],
			'desired'     => $data['desired'],
			'member_hash' => $data['member_hash'],
			'email'       => $data['email'] ?? '',
		);
	}

	/**
	 * Retains actual provider facts and requeues a concurrent revocation after transmission.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Attempt ID/nonce and non-secret outcome.
	 * @param TQH_Actor        $actor Internal transport identity.
	 * @return array Safe outcome.
	 */
	public static function tqh_finish( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( 'system' === $actor->tqh_kind() && 'marketing_transport' === ( $actor->tqh_context()['purpose'] ?? '' ) && 3 === count( $payload ) && is_int( $payload['id'] ?? null ) && is_string( $payload['nonce'] ?? null ) && is_array( $payload['outcome'] ?? null ) );
		$outcome = $payload['outcome'];
		self::tqh_require( array() === array_diff( array_keys( $outcome ), array( 'state', 'reason', 'retryable', 'provider_status' ) ) && in_array( $outcome['state'] ?? null, array( 'accepted', 'failed', 'uncertain' ), true ) && in_array( $outcome['reason'] ?? null, array( 'mailchimp_acceptance_unconfirmed', 'contact_archived', 'contact_state_recorded', 'mailchimp_rate_limited', 'mailchimp_rejected' ), true ) && is_bool( $outcome['retryable'] ?? null ) && in_array( $outcome['provider_status'] ?? 'unconfirmed', array( 'unconfirmed', 'archived', 'pending', 'subscribed', 'unsubscribed', 'cleaned', 'transactional' ), true ) );
		$attempt = $unit->tqh_get_record( 'marketing_attempt', $payload['id'] );
		self::tqh_require( null !== $attempt && 'sending' === $attempt['status'] && hash_equals( $attempt['data']['nonce'], $payload['nonce'] ) );
		$unit->tqh_save_record(
			'marketing_attempt',
			array(
				'id'     => $attempt['id'],
				'status' => $payload['outcome']['state'],
				'data'   => array_merge( $attempt['data'], array( 'reason' => $payload['outcome']['reason'] ) ),
			),
			$attempt['revision']
		);
		$row = $unit->tqh_get_record( 'marketing_contact', $attempt['parent_id'] );
		if ( null !== $row && ( $row['data']['flight_nonce'] ?? '' ) === $payload['nonce'] ) {
			$data     = $row['data'];
			$customer = $unit->tqh_get_record( 'customer', $row['customer_id'] );
			if ( null === $customer || in_array( $customer['status'], array( 'erasure_pending', 'redacted' ), true ) || true === ( $customer['data']['privacy_redacted'] ?? false ) ) {
				$data['desired'] = 'remove';
				unset( $data['email'] );
			}
			unset( $data['flight_nonce'], $data['flight_until'] );
			$data['provider_status'] = $payload['outcome']['provider_status'] ?? 'unconfirmed';
			$same                    = $data['desired'] === $attempt['data']['desired'];
			$status                  = $same && 'accepted' === $payload['outcome']['state'] ? ( 'remove' === $data['desired'] ? 'removed' : 'synced' ) : $data['desired'];
			$row                     = $unit->tqh_save_record(
				'marketing_contact',
				array(
					'id'     => $row['id'],
					'status' => $status,
					'data'   => $data,
				),
				$row['revision']
			);
			if ( ! $same ) {
				self::tqh_enqueue( $unit, $row );
			}
		}
		return array( 'state' => $payload['outcome']['state'] );
	}

	/**
	 * Applies an idempotent desired contact state outside all guarded transactions.
	 *
	 * @since 1.0.0
	 * @param array $message Current contact identity/revision resolved by D13.
	 * @param array $outbox Actual claimed D13 attempt.
	 * @return array Actual local transport outcome, never proof of campaign delivery.
	 */
	public static function tqh_send( array $message, array $outbox ): array {
		$config = tqh_d18_config( 'mailchimp' );
		if ( is_wp_error( $config ) ) {
			return array(
				'state'     => 'failed',
				'reason'    => 'mailchimp_setup',
				'retryable' => false,
			);
		}
		$prefix = substr( $config['api_key'], strrpos( $config['api_key'], '-' ) + 1 );
		$nonce  = wp_generate_uuid4();
		$actor  = TQH_Actor::tqh_system( 'marketing_transport' );
		$claim  = self::$tqh_plugin->tqh_commands()->tqh_execute(
			'marketing.claim',
			array_merge(
				$message,
				array(
					'outbox_id' => $outbox['id'],
					'attempt'   => $outbox['attempts'],
					'nonce'     => $nonce,
					'account'   => hash( 'sha256', $prefix . '|' . $config['audience_id'] ),
				)
			),
			$actor,
			$nonce
		);
		if ( is_wp_error( $claim ) || ! $claim['proceed'] ) {
			return array(
				'state'     => 'failed',
				'reason'    => 'contact_changed_or_busy',
				'retryable' => ! is_wp_error( $claim ),
			);
		}
		$outcome = tqh_mailchimp_transport( $config, $prefix, $claim );
		$finish  = self::$tqh_plugin->tqh_commands()->tqh_execute(
			'marketing.finish',
			array(
				'id'      => $claim['id'],
				'nonce'   => $nonce,
				'outcome' => $outcome,
			),
			$actor,
			hash( 'sha256', $nonce . '|finish' )
		);
		return is_wp_error( $finish ) ? array(
			'state'     => 'uncertain',
			'reason'    => 'contact_persistence_unconfirmed',
			'retryable' => false,
		) : $outcome;
	}
}
