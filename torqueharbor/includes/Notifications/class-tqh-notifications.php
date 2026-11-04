<?php
/**
 * Durable global outbox dispatcher and trusted channel registration.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Dispatches committed intents without network or mail inside a transaction.
 *
 * @since 1.0.0
 */
final class TQH_Notifications {
	/**
	 * Actual shared service container.
	 *
	 * @since 1.0.0
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;
	/**
	 * Fixed trusted event resolvers and channel transports.
	 *
	 * @since 1.0.0
	 * @var array
	 */
	private static $tqh_events = array();

	/**
	 * Initializes services and hooks without dispatching or scheduling during bootstrap.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Shared services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_dispatch_outbox', array( __CLASS__, 'tqh_run' ) );
		add_action( 'tqh_notifications_retention', array( __CLASS__, 'tqh_retire' ) );
		add_action( 'init', array( __CLASS__, 'tqh_schedule' ), 20 );
		add_action( 'shutdown', array( __CLASS__, 'tqh_schedule' ) );
		add_action( 'tqh_notifications_watchdog', array( __CLASS__, 'tqh_run' ) );
	}

	/**
	 * Schedules bounded due-intent dispatch and terminal metadata retention.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_schedule(): void {
		if ( ! wp_next_scheduled( 'tqh_notifications_watchdog' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'tqh_notifications_watchdog' );
		}
		$next = self::tqh_records()->tqh_next_outbox_at();
		if ( ! is_wp_error( $next ) && null !== $next ) {
			$due      = max( time() + 1, strtotime( $next . ' UTC' ) );
			$existing = wp_next_scheduled( 'tqh_dispatch_outbox' );
			if ( false === $existing || $existing > $due ) {
				if ( false !== $existing ) {
					wp_unschedule_event( $existing, 'tqh_dispatch_outbox' );
				}
				wp_schedule_single_event( $due, 'tqh_dispatch_outbox' );
			}
		}
		if ( ! wp_next_scheduled( 'tqh_notifications_retention' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'tqh_notifications_retention' );
		}
	}

	/**
	 * Registers one actual domain resolver with an optional non-email delivery callback.
	 *
	 * @since 1.0.0
	 * @param string        $event Fixed event identifier.
	 * @param callable      $resolve Read-only current-state resolver.
	 * @param callable|null $deliver Optional. Trusted channel sender. Default null uses email.
	 * @return true|WP_Error Registration success or duplicate/invalid name.
	 */
	public static function tqh_register_event( string $event, callable $resolve, ?callable $deliver = null ) {
		if ( ! preg_match( '/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*){1,5}$/D', $event ) || 100 < strlen( $event ) || isset( self::$tqh_events[ $event ] ) ) {
			return tqh_notifications_error( 'registration' );
		}
		self::$tqh_events[ $event ] = array(
			'resolve' => $resolve,
			'deliver' => $deliver,
		);
		return true;
	}

	/**
	 * Checks registration without invoking hooks or performing I/O.
	 *
	 * @since 1.0.0
	 * @param string $event Fixed event identifier.
	 * @return bool Whether its actual handler is registered.
	 */
	public static function tqh_has_event( string $event ): bool {
		return isset( self::$tqh_events[ $event ] );
	}

	/**
	 * Returns the initialized facade for owned integration controllers.
	 *
	 * @since 1.0.0
	 * @return TQH_Records Shared strict record/outbox facade.
	 */
	public static function tqh_records(): TQH_Records {
		return self::$tqh_plugin->tqh_records();
	}

	/**
	 * Resolves a committed intent in one read-only current-state snapshot.
	 *
	 * @since 1.0.0
	 * @param array $row Current claimed outbox row.
	 * @return array|WP_Error Current eligibility/message or safe failure.
	 */
	public static function tqh_prepare( array $row ) {
		if ( ! isset( self::$tqh_events[ $row['event'] ] ) ) {
			return tqh_notifications_error( 'consumer_unavailable' );
		}
		$resolve = self::$tqh_events[ $row['event'] ]['resolve'];
		$payload = $row['payload'];
		if ( 'booking.action_link' === $row['event'] && class_exists( 'TQH_Booking_Action_Links', false ) ) {
			TQH_Booking_Action_Links::tqh_prepare_recipient( $payload );
		}
		$result = self::tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $resolve, $payload ): array {
				return $resolve( $unit, $payload );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( 'suppressed' === ( $result['outcome'] ?? '' ) && is_string( $result['reason'] ?? null ) && preg_match( '/^[a-z0-9_]{1,64}$/D', $result['reason'] ) ) {
			return $result;
		}
		if ( 'ready' !== ( $result['outcome'] ?? '' ) || ! is_string( $result['current_version'] ?? null ) || '' === $result['current_version'] || 256 < strlen( $result['current_version'] ) || ! is_array( $result['message'] ?? null ) ) {
			return tqh_notifications_error( 'current_state' );
		}
		return $result;
	}

	/**
	 * Finds the beginning of the actual attempt window, including scheduled events.
	 *
	 * @since 1.0.0
	 * @param array $row Existing outbox row with retained attempt history.
	 * @return string Strict UTC first-attempt time or now for an unattempted row.
	 */
	public static function tqh_retry_started( array $row ): string {
		foreach ( $row['result']['history'] ?? array() as $entry ) {
			$started = $entry['result']['retry_started_at'] ?? null;
			if ( tqh_notifications_is_date( $started ) ) {
				return $started;
			}
		}
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Dispatches one owning claim exactly once before recording its real outcome.
	 *
	 * @since 1.0.0
	 * @param array  $row Claimed current intent.
	 * @param string $worker Owning worker identifier.
	 * @return array|WP_Error Durable finish or explicit persistence uncertainty.
	 */
	public static function tqh_dispatch( array $row, string $worker ) {
		$prepared = self::tqh_prepare( $row );
		$outcome  = array(
			'state'     => 'failed',
			'reason'    => 'current_state',
			'retryable' => false,
		);
		if ( is_wp_error( $prepared ) ) {
			$outcome['reason']    = 'consumer_unavailable' === substr( $prepared->get_error_code(), strlen( 'tqh_notification_' ) ) ? 'consumer_unavailable' : 'current_state';
			$outcome['retryable'] = true === ( $prepared->get_error_data()['retryable'] ?? false );
		} elseif ( 'suppressed' === $prepared['outcome'] ) {
			$outcome['reason']  = $prepared['reason'];
			$outcome['outcome'] = 'suppressed';
		} else {
			$deliver = self::$tqh_events[ $row['event'] ]['deliver'];
			try {
				$outcome = null === $deliver ? tqh_mail_send( $prepared['message'], $row ) : $deliver( $prepared['message'], $row );
			} catch ( Throwable $error ) {
				$outcome = array(
					'state'     => 'uncertain',
					'reason'    => 'transport_exception',
					'retryable' => false,
				);
			}
		}
		if ( ! is_array( $outcome ) || ! in_array( $outcome['state'] ?? null, array( 'accepted', 'failed', 'uncertain' ), true ) || ! is_string( $outcome['reason'] ?? null ) || ! preg_match( '/^[a-z0-9_]{1,64}$/D', $outcome['reason'] ) || ! is_bool( $outcome['retryable'] ?? null ) ) {
			$outcome = array(
				'state'     => 'uncertain',
				'reason'    => 'transport_unconfirmed',
				'retryable' => false,
			);
		}
		$status   = 'accepted' === $outcome['state'] ? 'sent' : $outcome['state'];
		$started  = self::tqh_retry_started( $row );
		$deadline = strtotime( $started . ' UTC' ) + DAY_IN_SECONDS;
		$next     = null;
		if ( 'failed' === $status && $outcome['retryable'] && 5 > $row['attempts'] && time() + MINUTE_IN_SECONDS < $deadline ) {
			$delay = min( 7200, MINUTE_IN_SECONDS * ( 5 ** max( 0, $row['attempts'] - 1 ) ) );
			$next  = gmdate( 'Y-m-d H:i:s', min( time() + $delay, $deadline - 1 ) );
		}
		$result = array(
			'outcome'                     => 'suppressed' === ( $outcome['outcome'] ?? '' ) ? 'suppressed' : $outcome['state'],
			'reason'                      => $outcome['reason'],
			'retry_started_at'            => $started,
			'recipient_delivery_verified' => false,
		);
		if ( isset( $outcome['provider'] ) && in_array( $outcome['provider'], array( 'wp_mail', 'mailgun', 'sendgrid', 'amazon_ses' ), true ) ) {
			$result['provider'] = $outcome['provider'];
		}
		if ( isset( $outcome['message_id'] ) && is_string( $outcome['message_id'] ) ) {
			$result['message_fingerprint'] = hash( 'sha256', $outcome['message_id'] );
		}
		return self::tqh_records()->tqh_finish_outbox( $row['id'], $worker, $status, hash( 'sha256', $worker . '|' . $row['id'] . '|finish' ), 'sent' === $status ? '' : $outcome['reason'], $result, $next );
	}

	/**
	 * Runs a small bounded worker batch; each next row is claimed only when needed.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_run(): void {
		$worker  = wp_generate_uuid4();
		$started = microtime( true );
		for ( $index = 0; 5 > $index; ++$index ) {
			if ( 20 <= microtime( true ) - $started ) {
				break;
			}
			$claimed = self::tqh_records()->tqh_claim_outbox( $worker, wp_generate_uuid4(), 1, 120 );
			if ( is_wp_error( $claimed ) || ! $claimed ) {
				return;
			}
			$result = self::tqh_dispatch( $claimed[0], $worker );
			if ( is_wp_error( $result ) ) {
				return;
			}
		}
	}

	/**
	 * Checks bounded explicit retry eligibility without retrying known success.
	 *
	 * @since 1.0.0
	 * @param array $row Current delivery intent.
	 * @return bool Whether an operator may explicitly retry this unsent intent.
	 */
	public static function tqh_can_retry( array $row ): bool {
		if ( ! in_array( $row['status'], array( 'failed', 'uncertain' ), true ) || 5 <= $row['attempts'] || ! self::tqh_has_event( $row['event'] ) ) {
			return false;
		}
		return time() < strtotime( self::tqh_retry_started( $row ) . ' UTC' ) + DAY_IN_SECONDS;
	}

	/**
	 * Explicitly retries only current bounded unsent intents chosen by an operator.
	 *
	 * @since 1.0.0
	 * @param array     $ids At most twenty selected IDs.
	 * @param TQH_Actor $actor Actual authorized operator.
	 * @param string    $key Stable retry request identity.
	 * @param bool      $confirm_uncertain Optional. Explicit duplicate-risk confirmation. Default false.
	 * @return array|WP_Error Durable retry result, without sending inside the command.
	 */
	public static function tqh_retry( array $ids, TQH_Actor $actor, string $key, bool $confirm_uncertain = false ) {
		if ( ! $actor->tqh_can( 'tqh_manage_settings' ) || ! $ids || 20 < count( $ids ) ) {
			return tqh_notifications_error( 'retry_access' );
		}
		foreach ( array_unique( $ids ) as $id ) {
			if ( ! is_int( $id ) || 0 >= $id ) {
				return tqh_notifications_error( 'retry_request' );
			}
			$rows = self::tqh_records()->tqh_find_outbox( array( 'id' => $id ), 1 );
			if ( is_wp_error( $rows ) || 1 !== count( $rows ) || ! self::tqh_can_retry( $rows[0] ) || ( 'uncertain' === $rows[0]['status'] && ! $confirm_uncertain ) ) {
				return tqh_notifications_error( 'retry_ineligible' );
			}
			$current = self::tqh_prepare( $rows[0] );
			if ( is_wp_error( $current ) || 'ready' !== $current['outcome'] ) {
				return tqh_notifications_error( 'retry_current_state' );
			}
		}
		return self::tqh_records()->tqh_retry_outbox( $ids, $actor, $key );
	}

	/**
	 * Redacts one bounded batch of old terminal metadata while preserving tombstones.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_retire(): void {
		$settings = tqh_notifications_settings();
		if ( is_wp_error( $settings ) ) {
			return;
		}
		$before = gmdate( 'Y-m-d H:i:s', time() - $settings['retention_days'] * DAY_IN_SECONDS );
		$result = self::tqh_records()->tqh_retire_outbox( $before, TQH_Actor::tqh_system( 'notification_retention' ), wp_generate_uuid4(), 100 );
		if ( ! is_wp_error( $result ) && ! empty( $result['has_more'] ) && ! wp_next_scheduled( 'tqh_notifications_retention', array( 'continuation' ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'tqh_notifications_retention', array( 'continuation' ) );
		}
	}
}
