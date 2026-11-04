<?php
/**
 * Trusted domain registry and existing mail/messaging/calendar integration.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connects current facts to existing delivery engines outside transactions.
 *
 * @since 1.0.0
 */
final class TQH_Domain_Notifications {
	/**
	 * Request-local nonsecret administrator-authorized Telegram destination.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private static $tqh_staff_chat = '';

	/**
	 * Prepares safe routing outside all units; secrets are not retained.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_routes(): void {
		self::$tqh_staff_chat = '';
		if ( function_exists( 'tqh_admin_get_service_config' ) ) {
			$config = tqh_admin_get_service_config( 'telegram' );
			if ( ! is_wp_error( $config ) && true === ( $config['enabled'] ?? false ) && true === ( $config['staff_destination'] ?? false ) && is_string( $config['chat_id'] ?? null ) && 1 === preg_match( '/^-?[1-9][0-9]{0,19}$/D', $config['chat_id'] ) ) {
				self::$tqh_staff_chat = $config['chat_id'];
			}
		}
	}

	/**
	 * Registers fixed domain consumers only after the actual dispatcher exists.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register_events(): void {
		tqh_notifications_register_event( 'domain.email', array( __CLASS__, 'tqh_resolve' ), array( __CLASS__, 'tqh_deliver_email' ) );
		foreach ( array( 'twilio', 'vonage', 'whatsapp', 'telegram' ) as $channel ) {
			if ( function_exists( 'tqh_messaging_register_event' ) ) {
				tqh_messaging_register_event( 'domain.' . $channel, array( __CLASS__, 'tqh_resolve' ) );
			}
		}
		foreach ( array(
			'booking.changed',
			'rental.changed',
			'customer.changed',
			'location.changed',
			'vehicle.changed',
			'catalog.changed',
			'finance.changed',
			'reservation.changed',
			'rental.fleet.changed',
			'vehicle.reading.recorded',
		) as $event ) {
			if ( ! TQH_Notifications::tqh_has_event( $event ) ) {
				tqh_notifications_register_event( $event, array( __CLASS__, 'tqh_generic' ) );
			}
		}
	}

	/**
	 * Records generic changes as non-notices instead of fabricating email effects.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current snapshot.
	 * @param array            $payload Actual generic event identifiers.
	 * @return array Explicit selected non-delivery result.
	 */
	public static function tqh_generic( TQH_Unit_Of_Work $unit, array $payload ): array {
		if ( is_int( $payload['customer_id'] ?? null ) && 0 < $payload['customer_id'] ) {
			$customer = $unit->tqh_get_record( 'customer', $payload['customer_id'] );
			if ( null !== $customer && isset( $customer['data']['portability'] ) ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'import_customer_notice_suppressed' );
			}
		}
		return TQH_Domain_Notification_Values::tqh_suppressed( 'generic_change_not_a_notice' );
	}

	/**
	 * Exposes the exact fixed producer API for parent-owned domain integration.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing producer unit.
	 * @param string           $type Fixed target type.
	 * @param array            $current Exact current persisted target.
	 * @param string           $event Actual authored lifecycle event.
	 */
	public static function tqh_changed_in_unit( TQH_Unit_Of_Work $unit, string $type, array $current, string $event ): void {
		TQH_Domain_Notification_Intents::tqh_changed( $unit, $type, $current, $event );
	}

	/**
	 * Applies current service/import policy before the existing maintenance email.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing maintenance resolver snapshot.
	 * @param array            $payload Actual due_id and episode identifiers.
	 * @return string Empty means continue existing resolver; otherwise suppress.
	 */
	public static function tqh_maintenance_email_reason( TQH_Unit_Of_Work $unit, array $payload ): string {
		$id = $payload['due_id'] ?? 0;
		if ( ! is_int( $id ) || 0 >= $id ) {
			return 'episode_unavailable';
		}
		$facts = TQH_Domain_Notification_Model::tqh_facts( $unit, 'maintenance_due', $id );
		if ( isset( $facts['outcome'] ) ) {
			return $facts['reason'];
		}
		if ( ! $facts['policy']['data']['maintenance_email'] ) {
			return 'service_channel_off';
		}
		if ( isset( $facts['customer']['data']['portability']['demo_key'] ) ) {
			return 'demo_notice_suppressed';
		}
		return TQH_Domain_Notification_Values::tqh_portability( $facts['row'], 'maintenance', null );
	}

	/**
	 * Resolves only current contacts and current persisted domain facts.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing dispatcher read-only snapshot.
	 * @param array            $payload Strict committed ID-only payload.
	 * @return array Actual message or explicit suppression.
	 */
	public static function tqh_resolve( TQH_Unit_Of_Work $unit, array $payload ): array {
		$facts = TQH_Domain_Notification_Model::tqh_current( $unit, $payload, gmdate( 'Y-m-d H:i:s' ) );
		if ( isset( $facts['outcome'] ) ) {
			return $facts;
		}
		$content  = TQH_Domain_Notification_Model::tqh_content( $facts, $payload );
		$customer = $facts['customer'];
		$channel  = $payload['channel'];
		$version  = hash( 'sha256', TQH_Data::tqh_json( array( $payload, $facts, self::$tqh_staff_chat ) ) );
		if ( 'email' === $channel ) {
			$email = $customer['data']['email'] ?? '';
			if ( ! is_string( $email ) || ! TQH_Guarded_Text::tqh_email( $email ) || 254 < strlen( $email ) || preg_match( '/[\x00-\x20\x7f]/', $email ) ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'current_email_unavailable' );
			}
			$mail     = array(
				'to'      => $email,
				'subject' => $content['subject'],
				'text'    => $content['text'],
			);
			$binding  = null;
			$row      = $facts['row'];
			$calendar = class_exists( 'TQH_Protocol_Policy', false ) ? TQH_Protocol_Policy::tqh_current( $unit ) : null;
			if ( $facts['policy']['data']['calendar'] && true === ( $calendar['data']['calendar_enabled'] ?? false ) && true === ( $calendar['data']['attachments_enabled'] ?? false ) && in_array( $row['type'], array( 'booking', 'assessment_request', 'rental' ), true ) && tqh_notifications_is_date( $row['start_at'] ) && tqh_notifications_is_date( $row['end_at'] ) ) {
				$binding = array(
					'target_type'   => $row['type'],
					'target_id'     => $row['id'],
					'audience'      => 'customer',
					'customer_id'   => $customer['id'],
					'staff_user_id' => 0,
					'resource_id'   => 0,
					'recipient'     => $email,
				);
			}
			$version = hash( 'sha256', TQH_Data::tqh_json( array( $version, $calendar ) ) );
			$message = array(
				'mail'    => $mail,
				'binding' => $binding,
				'version' => $version,
			);
		} else {
			$phone = $customer['data']['phone'] ?? '';
			if ( 'telegram' === $channel ) {
				if ( '' === self::$tqh_staff_chat ) {
					return TQH_Domain_Notification_Values::tqh_suppressed( 'authorized_staff_destination_missing' );
				}
			} elseif ( ! tqh_messaging_is_phone( $phone ) ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'current_phone_unavailable' );
			}
			$kind = in_array( $payload['kind'], array( 'maintenance', 'pickup', 'return' ), true ) ? $payload['kind'] : ( in_array( $payload['event'], array( 'picked_up', 'returned' ), true ) ? ( 'returned' === $payload['event'] ? 'return' : 'pickup' ) : 'booking' );
			if ( 'work_order' === $payload['type'] && 'ready' === $facts['row']['status'] ) {
				$kind = 'pickup';
			}
			$message = array(
				'provider'      => $channel,
				'to'            => 'telegram' === $channel ? self::$tqh_staff_chat : $phone,
				'customer_id'   => $customer['id'],
				'text'          => $content['text'],
				'template_kind' => $kind,
				'parameters'    => $content['parameters'],
				'staff_alert'   => 'telegram' === $channel,
			);
			if ( in_array( $channel, array( 'twilio', 'vonage' ), true ) ) {
				$message['text'] = $content['sms'];
			}
			if ( in_array( $channel, array( 'twilio', 'vonage' ), true ) && 600 < mb_strlen( $message['text'] ) ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'sms_content_too_long' );
			}
		}
		return array(
			'outcome'         => 'ready',
			'message'         => $message,
			'current_version' => $version,
		);
	}

	/**
	 * Attaches only actual Calendar bytes outside units, then uses existing mail.
	 *
	 * @since 1.0.0
	 * @param array $message Trusted current email envelope.
	 * @param array $row Actual owning claimed outbox row.
	 * @return array Real transport result or safe pre-transport failure.
	 */
	public static function tqh_deliver_email( array $message, array $row ): array {
		$current = TQH_Notifications::tqh_prepare( $row );
		if ( is_wp_error( $current ) || 'ready' !== ( $current['outcome'] ?? '' ) || ! hash_equals( $message['version'], $current['current_version'] ) ) {
			return array(
				'state'     => 'failed',
				'reason'    => 'current_state_changed',
				'retryable' => false,
			);
		}
		$mail    = $current['message']['mail'];
		$binding = $current['message']['binding'];
		if ( null !== $binding ) {
			if ( ! class_exists( 'TQH_Calendar', false ) ) {
				return array(
					'state'     => 'failed',
					'reason'    => 'calendar_consumer_unavailable',
					'retryable' => true,
				);
			}
			$attachment = TQH_Calendar::tqh_attachment_for_notification( $binding );
			if ( is_wp_error( $attachment ) ) {
				return array(
					'state'     => 'failed',
					'reason'    => 'calendar_scope_changed',
					'retryable' => true,
				);
			}
			$mail['attachments'] = array( $attachment );
			$again               = TQH_Notifications::tqh_prepare( $row );
			if ( is_wp_error( $again ) || 'ready' !== ( $again['outcome'] ?? '' ) || ! hash_equals( $message['version'], $again['current_version'] ) ) {
				return array(
					'state'     => 'failed',
					'reason'    => 'current_state_changed',
					'retryable' => false,
				);
			}
		}
		return tqh_mail_send( $mail, $row );
	}

	/**
	 * Schedules the bounded watchdog only after explicit parent integration.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_schedule(): void {
		if ( false === wp_next_scheduled( 'tqh_domain_notifications_scan' ) ) {
			wp_schedule_event( time() + 60, 'hourly', 'tqh_domain_notifications_scan' );
		}
	}

	/**
	 * Clears owned scan and typed continuation events for the actual plugin.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_deactivate(): void {
		wp_unschedule_hook( 'tqh_domain_notifications_scan' );
		wp_unschedule_hook( 'tqh_domain_notifications_continue' );
	}

	/**
	 * Runs one page per selected type; continuation remains bounded and event driven.
	 *
	 * @since 1.0.0
	 * @param string $only Optional. Fixed continuation type, otherwise all five. Default empty.
	 */
	public static function tqh_run( string $only = '' ): void {
		$types = TQH_Domain_Notification_Values::tqh_types();
		if ( '' !== $only && ! in_array( $only, $types, true ) ) {
			return;
		}
		self::tqh_routes();
		$actor = TQH_Actor::tqh_system( 'notification_domain' );
		foreach ( '' === $only ? $types : array( $only ) as $type ) {
			$result = tqh_plugin()->tqh_commands()->tqh_execute( 'notifications.domain.scan', array( 'type' => $type ), $actor, 'domain:scan:' . wp_generate_uuid4() );
			if ( ! is_wp_error( $result ) && true === ( $result['has_more'] ?? false ) && false === wp_next_scheduled( 'tqh_domain_notifications_continue', array( $type ) ) ) {
				wp_schedule_single_event( time() + 10, 'tqh_domain_notifications_continue', array( $type ) );
			}
		}
	}
}
