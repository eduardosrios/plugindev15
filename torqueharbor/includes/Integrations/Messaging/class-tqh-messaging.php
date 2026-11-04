<?php
/**
 * Guarded explicit consent, transport reservations and correlated delivery facts.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps current consent, external transmission and durable callback effects distinct.
 *
 * @since 1.0.0
 */
final class TQH_Messaging {
	/**
	 * Actual shared initialized services.
	 *
	 * @since 1.0.0
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;
	/**
	 * Translated failure prepared outside guarded transactions.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private static $tqh_failure = 'The messaging operation is invalid or no longer authorized.';
	/**
	 * Fixed bounded response prepared outside guarded transactions.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private static $tqh_reply = '';

	/**
	 * Registers actual trusted commands and deferred integration hooks.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized shared services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_commands' ) );
		add_action( 'init', array( __CLASS__, 'tqh_initialize' ), 5 );
		add_action( 'tqh_notifications_ready', array( __CLASS__, 'tqh_register_reply' ) );
		add_action( 'tqh_notifications_retention', array( __CLASS__, 'tqh_cleanup' ) );
		add_action( 'tqh_messaging_retention', array( __CLASS__, 'tqh_cleanup' ) );
	}

	/**
	 * Prepares translations and actual account controls after WordPress init.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_initialize(): void {
		self::$tqh_failure = TQH_Guarded_Messages::tqh_get( 'The messaging operation is invalid or no longer authorized.', 'torqueharbor' );
		self::$tqh_reply   = TQH_Guarded_Messages::tqh_get( 'This WhatsApp channel is not monitored. Please contact the business using the contact details on its website.', 'torqueharbor' );
		tqh_messaging_register_settings();
	}

	/**
	 * Registers only fixed owned consent, reservation and verified receipt commands.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual shared command bus.
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'messaging.consent.set', array( __CLASS__, 'tqh_consent_set' ), array( __CLASS__, 'tqh_consent_authorize' ) );
		foreach ( array( 'claim', 'finish', 'callback', 'cleanup_command' ) as $operation ) {
			$bus->tqh_register( 'messaging.' . $operation, array( __CLASS__, 'tqh_' . $operation ), array( __CLASS__, 'tqh_internal_authorize' ) );
		}
	}

	/**
	 * Rejects invalid guarded facts without executing translation hooks inside TX.
	 *
	 * @since 1.0.0
	 * @param bool $valid Whether the explicit invariant holds.
	 * @throws TQH_Domain_Exception When the invariant is invalid.
	 */
	private static function tqh_require( bool $valid ): void {
		if ( ! $valid ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_messaging_state', self::$tqh_failure ); }
	}

	/**
	 * Authorizes actual signed-in, matched-form or manager consent requesters.
	 *
	 * @since 1.0.0
	 * @param array     $payload Explicit consent request.
	 * @param TQH_Actor $actor Actual established actor.
	 * @return true|WP_Error Preliminary authorization; ownership is rechecked under guard.
	 */
	public static function tqh_consent_authorize( array $payload, TQH_Actor $actor ) {
		return isset( $payload['customer_id'] ) && ( 0 < $actor->tqh_user_id() || $actor->tqh_can( 'tqh_manage_customers' ) || 'public' === $actor->tqh_kind() ) ? true : tqh_messaging_error( 'consent_access', 403 );
	}

	/**
	 * Restricts internal operations to actual installation-established system purposes.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed operation facts.
	 * @param TQH_Actor $actor Actual system actor.
	 * @return true|WP_Error Actual internal authorization.
	 */
	public static function tqh_internal_authorize( array $payload, TQH_Actor $actor ) {
		$purpose = $actor->tqh_context()['purpose'] ?? '';
		return $payload && 'system' === $actor->tqh_kind() && in_array( $purpose, array( 'messaging_transport', 'messaging_callback', 'messaging_retention' ), true ) ? true : tqh_messaging_error( 'internal_access', 403 );
	}

	/**
	 * Saves an explicit phone-bound opt-in or revocation on the current owned profile.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded current state.
	 * @param array            $payload Exact customer_id,revision,channel,granted,destination.
	 * @param TQH_Actor        $actor Actual owner/form/manager.
	 * @return array Safe current revision and consent choice.
	 */
	public static function tqh_consent_set( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( 5 === count( $payload ) && ! array_diff( array_keys( $payload ), array( 'customer_id', 'revision', 'channel', 'granted', 'destination' ) ) && is_int( $payload['customer_id'] ?? null ) && 0 < $payload['customer_id'] && is_int( $payload['revision'] ?? null ) && in_array( $payload['channel'] ?? null, array( 'sms', 'whatsapp' ), true ) && is_bool( $payload['granted'] ?? null ) && is_string( $payload['destination'] ?? null ) );
		$customer = $unit->tqh_get_record( 'customer', $payload['customer_id'] );
		self::tqh_require( null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] && $customer['revision'] === $payload['revision'] );
		$context   = $actor->tqh_context();
		$owns      = 0 < $actor->tqh_user_id() && $customer['owner_id'] === $actor->tqh_user_id();
		$owns_form = 0 === $customer['owner_id'] && 'public' === $actor->tqh_kind() && is_string( $context['fingerprint'] ?? null ) && '' !== $context['fingerprint'] && is_string( $customer['data']['intake_fingerprint'] ?? null ) && hash_equals( $customer['data']['intake_fingerprint'], $context['fingerprint'] );
		self::tqh_require( $owns || $owns_form || $actor->tqh_can( 'tqh_manage_customers' ) );
		self::tqh_require( $payload['granted'] ? tqh_messaging_is_phone( $payload['destination'] ) && ( $customer['data']['phone'] ?? '' ) === $payload['destination'] : '' === $payload['destination'] || tqh_messaging_is_phone( $payload['destination'] ) );
		$data = $customer['data'];
		$data['messaging_consent'][ $payload['channel'] ] = array(
			'granted'     => $payload['granted'],
			'destination' => $payload['granted'] ? $payload['destination'] : '',
			'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
		);
		$saved = $unit->tqh_save_record(
			'customer',
			array(
				'id'   => $customer['id'],
				'data' => $data,
			),
			$customer['revision']
		);
		return array(
			'customer_id' => $saved['id'],
			'revision'    => $saved['revision'],
			'channel'     => $payload['channel'],
			'granted'     => $payload['granted'],
		);
	}

	/**
	 * Reserves a single outbox attempt before any provider call.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded state.
	 * @param array            $payload Current message, outbox identity and invocation nonce.
	 * @param TQH_Actor        $actor Actual internal transport actor.
	 * @return array Actual reservation, refusing a repeated attempt.
	 */
	public static function tqh_claim( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( 'messaging_transport' === ( $actor->tqh_context()['purpose'] ?? '' ) );
		self::tqh_require( is_int( $payload['attempt'] ?? null ) && 1 <= $payload['attempt'] && 5 >= $payload['attempt'] );
		$message  = $payload['message'];
		$provider = $message['provider'];
		$code     = hash( 'sha256', $provider . '|' . $payload['outbox_id'] . '|' . $payload['attempt'] );
		$prior    = $unit->tqh_find_records( 'message_delivery', array( 'code' => $code ), 1 );
		if ( $prior ) {
			return array( 'proceed' => false ); }
		if ( self::tqh_prior_effect( $unit, $payload['outbox_id'], $payload['attempt'] ) ) {
			return array(
				'proceed' => false,
				'reason'  => 'prior_provider_effect',
			); }
		if ( 'telegram' !== $provider && ! isset( $message['auto_reply_id'] ) ) {
			self::tqh_require( tqh_messaging_has_consent( $unit, $message['customer_id'], 'whatsapp' === $provider ? 'whatsapp' : 'sms', $message['to'] ) );
		}
		if ( isset( $message['auto_reply_id'] ) ) {
			$reply = $unit->tqh_get_record( 'message_reply', $message['auto_reply_id'] );
			$now   = time();
			self::tqh_require( null !== $reply && 'whatsapp' === $provider && ( $message['auto_reply_revision'] ?? null ) === $reply['revision'] && 'pending' === $reply['status'] && $reply['end_at'] > gmdate( 'Y-m-d H:i:s', $now ) && is_int( $reply['data']['received_at'] ?? null ) && $reply['data']['received_at'] > $now - DAY_IN_SECONDS && $reply['data']['received_at'] <= $now + 300 && $reply['data']['destination'] === $message['to'] && $reply['data']['account'] === $payload['account'] );
		}
		$row = $unit->tqh_save_record(
			'message_delivery',
			array(
				'customer_id' => $message['customer_id'] ?? 0,
				'code'        => $code,
				'status'      => 'sending',
				'label'       => 'Message delivery',
				'data'        => array(
					'provider'    => $provider,
					'account'     => $payload['account'],
					'destination' => hash( 'sha256', $message['to'] ),
					'sender'      => $payload['sender'],
					'nonce'       => $payload['nonce'],
					'outbox_id'   => $payload['outbox_id'],
					'attempt'     => $payload['attempt'],
					'message_ids' => array(),
				),
			)
		);
		return array(
			'proceed' => true,
			'id'      => $row['id'],
		);
	}

	/**
	 * Refuses another transmission while an earlier bounded attempt has known effects.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded current state.
	 * @param int              $outbox_id Exact dispatcher identity.
	 * @param int              $attempt Current attempt, limited to the five D13 attempts.
	 * @return bool Whether accepted or unresolved known provider references prevent resending.
	 */
	private static function tqh_prior_effect( TQH_Unit_Of_Work $unit, int $outbox_id, int $attempt ): bool {
		$failed = array( 'failed', 'undelivered', 'rejected', 'expired' );
		foreach ( array( 'twilio', 'vonage', 'whatsapp', 'telegram' ) as $provider ) {
			for ( $previous = 1; $previous < $attempt; ++$previous ) {
				$code = hash( 'sha256', $provider . '|' . $outbox_id . '|' . $previous );
				$rows = $unit->tqh_find_records( 'message_delivery', array( 'code' => $code ), 1 );
				if ( ! $rows ) {
					continue;
				}
				$row        = $rows[0];
				$references = $unit->tqh_find_records( 'message_reference', array( 'parent_id' => $row['id'] ), 11 );
				if ( 10 < count( $references ) || count( $row['data']['message_ids'] ?? array() ) > count( $references ) || ( 'accepted' === $row['status'] && ! $references ) ) {
					return true;
				}
				foreach ( $references as $reference ) {
					if ( ! in_array( $reference['status'], $failed, true ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Records actual acceptance references before callbacks may advance delivery state.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded state.
	 * @param array            $payload Binding ID/nonce and actual provider result.
	 * @param TQH_Actor        $actor Actual internal transport actor.
	 * @return array Safe recorded state.
	 */
	public static function tqh_finish( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( 'messaging_transport' === ( $actor->tqh_context()['purpose'] ?? '' ) );
		$row = $unit->tqh_get_record( 'message_delivery', $payload['id'] );
		self::tqh_require( null !== $row && hash_equals( $row['data']['nonce'], $payload['nonce'] ) && 'sending' === $row['status'] );
		$outcome             = $payload['outcome'];
		$data                = $row['data'];
		$data['message_ids'] = $outcome['message_ids'];
		$data['reason']      = $outcome['reason'];
		if ( isset( $outcome['recipient_id'] ) ) {
			$data['recipient'] = hash( 'sha256', $outcome['recipient_id'] ); }
		foreach ( $data['message_ids'] as $message_id ) {
			$code       = hash( 'sha256', $data['provider'] . '|' . $data['account'] . '|' . $message_id );
			$references = $unit->tqh_find_records( 'message_reference', array( 'code' => $code ), 1 );
			self::tqh_require( ! $references || $references[0]['parent_id'] === $row['id'] );
			if ( $references ) {
				continue; }
			$unit->tqh_save_record(
				'message_reference',
				array(
					'customer_id' => $row['customer_id'],
					'parent_id'   => $row['id'],
					'code'        => $code,
					'status'      => 'accepted',
					'label'       => 'Provider message reference',
					'data'        => array( 'state' => 'accepted' ),
				)
			);
		}
		$unit->tqh_save_record(
			'message_delivery',
			array(
				'id'     => $row['id'],
				'status' => $outcome['state'],
				'data'   => $data,
			),
			$row['revision']
		);
		return array( 'state' => $outcome['state'] );
	}

	/**
	 * Ingests authenticated, account-bound and deduplicated provider facts under guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded current state.
	 * @param array            $payload Verified bounded facts and current explicit response setting.
	 * @param TQH_Actor        $actor Actual internal callback actor.
	 * @return array Number recorded without sending inside the transaction.
	 */
	public static function tqh_callback( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( 'messaging_callback' === ( $actor->tqh_context()['purpose'] ?? '' ) && is_array( $payload['facts'] ?? null ) && 32 >= count( $payload['facts'] ) );
		$count        = 0;
		$next_cleanup = null;
		foreach ( $payload['facts'] as $fact ) {
			$event_code = hash( 'sha256', $fact['provider'] . '|' . $fact['account'] . '|' . $fact['event_id'] );
			if ( $unit->tqh_find_records( 'message_event', array( 'code' => $event_code ), 1 ) ) {
				continue; }
			$customer_id = 0;
			if ( 'status' === $fact['kind'] ) {
				$code       = hash( 'sha256', $fact['provider'] . '|' . $fact['account'] . '|' . $fact['message_id'] );
				$references = $unit->tqh_find_records( 'message_reference', array( 'code' => $code ), 1 );
				$binding_id = $fact['binding_id'] ?? 0;
				if ( ! $references && 0 < $binding_id ) {
					$delivery = $unit->tqh_get_record( 'message_delivery', $binding_id );
					self::tqh_require( null !== $delivery && in_array( $delivery['status'], array( 'sending', 'accepted', 'uncertain' ), true ) && $delivery['data']['account'] === $fact['account'] && $delivery['data']['provider'] === $fact['provider'] );
					if ( null !== $fact['destination'] ) {
						self::tqh_require( hash_equals( $delivery['data']['destination'], $fact['destination'] ) ); }
					if ( null !== $fact['sender'] ) {
						self::tqh_require( hash_equals( $delivery['data']['sender'], $fact['sender'] ) ); }
					$references[] = $unit->tqh_save_record(
						'message_reference',
						array(
							'customer_id' => $delivery['customer_id'],
							'parent_id'   => $delivery['id'],
							'code'        => $code,
							'status'      => 'accepted',
							'label'       => 'Provider message reference',
							'data'        => array( 'state' => 'accepted' ),
						)
					);
				}
				self::tqh_require( 1 === count( $references ) && ( 0 === $binding_id || $references[0]['parent_id'] === $binding_id ) );
				$reference = $references[0];
				$delivery  = $unit->tqh_get_record( 'message_delivery', $reference['parent_id'] );
				self::tqh_require( null !== $delivery && $delivery['data']['account'] === $fact['account'] && $delivery['data']['provider'] === $fact['provider'] );
				if ( null !== $fact['destination'] ) {
					self::tqh_require( hash_equals( $delivery['data']['recipient'] ?? $delivery['data']['destination'], $fact['destination'] ) ); }
				if ( null !== $fact['sender'] ) {
					self::tqh_require( hash_equals( $delivery['data']['sender'], $fact['sender'] ) ); }
				$customer_id = $delivery['customer_id'];
				$ranks       = array(
					'accepted'    => 0,
					'queued'      => 1,
					'submitted'   => 1,
					'buffered'    => 1,
					'sent'        => 2,
					'failed'      => 3,
					'undelivered' => 3,
					'rejected'    => 3,
					'expired'     => 3,
					'delivered'   => 4,
					'read'        => 5,
					'unknown'     => 0,
				);
				$previous    = $reference['data']['state'];
				if ( $ranks[ $fact['state'] ] >= $ranks[ $previous ] ) {
					$unit->tqh_save_record(
						'message_reference',
						array(
							'id'     => $reference['id'],
							'status' => $fact['state'],
							'data'   => array( 'state' => $fact['state'] ),
						),
						$reference['revision']
					);
				}
			} elseif ( 'inbound' === $fact['kind'] && ! empty( $payload['auto_reply'] ) && $fact['timestamp'] > time() - DAY_IN_SECONDS ) {
				$reply_code = hash( 'sha256', $fact['account'] . '|' . $fact['from'] );
				$replies    = $unit->tqh_find_records( 'message_reply', array( 'code' => $reply_code ), 1 );
				if ( ! $replies || $replies[0]['end_at'] <= gmdate( 'Y-m-d H:i:s' ) ) {
					$reply_values = array(
						'code'     => $reply_code,
						'status'   => 'pending',
						'label'    => 'Unmonitored WhatsApp response',
						'start_at' => gmdate( 'Y-m-d H:i:s' ),
						'end_at'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
						'data'     => array(
							'account'     => $fact['account'],
							'destination' => $fact['from'],
							'received_at' => $fact['timestamp'],
						),
					);
					if ( $replies ) {
						$reply_values['id'] = $replies[0]['id']; }
					$reply        = $unit->tqh_save_record( 'message_reply', $reply_values, $replies[0]['revision'] ?? null );
					$next_cleanup = time() + DAY_IN_SECONDS + 1;
					$unit->tqh_enqueue(
						'messaging.whatsapp.unmonitored',
						array(
							'reply_id' => $reply['id'],
							'revision' => $reply['revision'],
						),
						'wa-unmonitored:' . $reply['id'] . ':' . $reply['revision']
					);
				}
			}
			$unit->tqh_save_record(
				'message_event',
				array(
					'customer_id' => $customer_id,
					'code'        => $event_code,
					'label'       => 'Authenticated messaging event',
					'status'      => 'recorded',
					'data'        => array(
						'provider' => $fact['provider'],
						'kind'     => $fact['kind'],
						'state'    => $fact['state'],
					),
				)
			);
			++$count;
		}
		return array(
			'recorded'     => $count,
			'next_cleanup' => $next_cleanup,
		);
	}

	/**
	 * Sends once after a durable reservation and records actual provider references.
	 *
	 * @since 1.0.0
	 * @param array $message Trusted current message resolved by the channel wrapper.
	 * @param array $row Actual D13 claimed outbox identity.
	 * @return array Actual channel outcome; unknown acceptance never authorizes blind retry.
	 */
	public static function tqh_send( array $message, array $row ): array {
		$provider = $message['provider'];
		$config   = tqh_messaging_config( $provider );
		if ( is_wp_error( $config ) || ! tqh_messaging_valid_message( $message, $config ) ) {
			return tqh_messaging_outcome( $provider, 'failed', 'setup_or_message_invalid' ); }
		if ( isset( $message['auto_reply_id'] ) && empty( $config['auto_reply'] ) ) {
			return tqh_messaging_outcome( $provider, 'failed', 'reply_disabled' ); }
		$nonce       = wp_generate_uuid4();
		$actor       = TQH_Actor::tqh_system( 'messaging_transport' );
		$sender      = 'vonage' === $provider ? ltrim( $config['from'], '+' ) : ( $config['from'] ?? '' );
		$reservation = self::$tqh_plugin->tqh_commands()->tqh_execute(
			'messaging.claim',
			array(
				'message'   => $message,
				'outbox_id' => $row['id'],
				'attempt'   => $row['attempts'],
				'nonce'     => $nonce,
				'account'   => tqh_messaging_account( $provider, $config ),
				'sender'    => hash( 'sha256', $sender ),
			),
			$actor,
			$nonce
		);
		if ( is_wp_error( $reservation ) ) {
			return tqh_messaging_outcome( $provider, 'failed', 'reservation_unavailable' ); }
		if ( ! $reservation['proceed'] ) {
			return tqh_messaging_outcome( $provider, 'uncertain', $reservation['reason'] ?? 'attempt_already_reserved' ); }
		try {
			$request = tqh_messaging_request( $message, $config, $reservation['id'] );
			$outcome = tqh_messaging_response( $provider, $config, $message, wp_remote_post( $request['url'], $request['args'] ) );
		} catch ( Throwable $error ) {
			$outcome = tqh_messaging_outcome( $provider, 'uncertain', 'acceptance_unconfirmed' );
		}
		$finished = self::$tqh_plugin->tqh_commands()->tqh_execute(
			'messaging.finish',
			array(
				'id'      => $reservation['id'],
				'nonce'   => $nonce,
				'outcome' => $outcome,
			),
			$actor,
			hash( 'sha256', $nonce . '|finish' )
		);
		return is_wp_error( $finished ) ? tqh_messaging_outcome( $provider, 'uncertain', 'acceptance_persistence_unconfirmed' ) : $outcome;
	}

	/**
	 * Commits verified facts only after protocol authentication has returned.
	 *
	 * @since 1.0.0
	 * @param array $facts Bounded verified provider facts.
	 * @param bool  $auto_reply Current explicit WhatsApp reply choice.
	 * @return array|WP_Error Durable ingestion outcome.
	 */
	public static function tqh_receive( array $facts, bool $auto_reply ) {
		$key    = hash( 'sha256', TQH_Data::tqh_json( array( $facts, $auto_reply ) ) );
		$result = self::$tqh_plugin->tqh_commands()->tqh_execute(
			'messaging.callback',
			array(
				'facts'      => $facts,
				'auto_reply' => $auto_reply,
			),
			TQH_Actor::tqh_system( 'messaging_callback' ),
			$key
		);
		if ( ! is_wp_error( $result ) && is_int( $result['next_cleanup'] ?? null ) ) {
			$scheduled = wp_next_scheduled( 'tqh_messaging_retention' );
			if ( false === $scheduled || $scheduled > $result['next_cleanup'] ) {
				wp_clear_scheduled_hook( 'tqh_messaging_retention' );
				wp_schedule_single_event( $result['next_cleanup'], 'tqh_messaging_retention' );
			}
		}
		return $result;
	}

	/**
	 * Removes expired inbound phone destinations through an owned bounded command.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded writable unit.
	 * @param array            $payload Current operation marker.
	 * @param TQH_Actor        $actor Installation retention actor.
	 * @return array Bounded cleanup progress.
	 */
	public static function tqh_cleanup_command( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( 'messaging_retention' === ( $actor->tqh_context()['purpose'] ?? '' ) );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$rows    = $unit->tqh_find_records(
			'message_reply',
			array(
				'start_before' => $now,
				'order_by'     => 'end_at',
				'order'        => 'ASC',
			),
			100
		);
		$retired = 0;
		foreach ( $rows as $row ) {
			if ( null !== $row['end_at'] && $row['end_at'] <= $now ) {
				$unit->tqh_delete_record( 'message_reply', $row['id'], $row['revision'] );
				++$retired;
			}
		}
		return array(
			'retired'  => $retired,
			'has_more' => 100 === $retired,
		);
	}

	/**
	 * Runs expiry cleanup outside notification delivery and never transmits messages.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_cleanup(): void {
		$result = self::$tqh_plugin->tqh_commands()->tqh_execute( 'messaging.cleanup_command', array( 'cleanup' => true ), TQH_Actor::tqh_system( 'messaging_retention' ), wp_generate_uuid4() );
		if ( ! is_wp_error( $result ) && $result['has_more'] && ! wp_next_scheduled( 'tqh_messaging_retention' ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'tqh_messaging_retention' );
		}
	}

	/**
	 * Registers the only built-in inbound response, without a conversational inbox.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register_reply(): void {
		tqh_notifications_register_event(
			'messaging.whatsapp.unmonitored',
			static function ( TQH_Unit_Of_Work $unit, array $payload ): array {
				$reply = is_int( $payload['reply_id'] ?? null ) ? $unit->tqh_get_record( 'message_reply', $payload['reply_id'] ) : null;
				$now   = time();
				if ( null === $reply || ( $payload['revision'] ?? null ) !== $reply['revision'] || 'pending' !== $reply['status'] || $reply['end_at'] <= gmdate( 'Y-m-d H:i:s', $now ) || ! is_int( $reply['data']['received_at'] ?? null ) || $reply['data']['received_at'] <= $now - DAY_IN_SECONDS || $reply['data']['received_at'] > $now + 300 || '' === self::$tqh_reply ) {
					return array(
						'outcome' => 'suppressed',
						'reason'  => 'reply_ineligible',
					); }
				return array(
					'outcome'         => 'ready',
					'current_version' => $reply['id'] . ':' . $reply['revision'],
					'message'         => array(
						'provider'            => 'whatsapp',
						'to'                  => $reply['data']['destination'],
						'text'                => self::$tqh_reply,
						'auto_reply_id'       => $reply['id'],
						'auto_reply_revision' => $reply['revision'],
					),
				);
			},
			array( __CLASS__, 'tqh_send' )
		);
	}
}
