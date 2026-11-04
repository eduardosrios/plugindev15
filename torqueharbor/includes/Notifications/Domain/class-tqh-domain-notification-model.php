<?php
/**
 * Actual current-domain notice facts and recipient eligibility.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves real persisted relationships within one read-only snapshot.
 *
 * @since 1.0.0
 */
final class TQH_Domain_Notification_Model {

	/**
	 * Reads a live record without callbacks or exception constructors.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current snapshot.
	 * @param string           $type Fixed record type.
	 * @param int              $id Actual identifier, or zero when absent.
	 * @return array|null Actual unarchived record.
	 */
	public static function tqh_live( TQH_Unit_Of_Work $unit, string $type, int $id ): ?array {
		$row = 0 < $id ? $unit->tqh_get_record( $type, $id ) : null;
		return null !== $row && 0 === $row['archived'] ? $row : null;
	}

	/**
	 * Checks actual reciprocal capacity and its current hold expiry.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current snapshot.
	 * @param array            $row Actual appointment or rental.
	 * @param string           $now Actual UTC time.
	 * @return bool Whether real current occupancy remains live.
	 */
	private static function tqh_capacity_live( TQH_Unit_Of_Work $unit, array $row, string $now ): bool {
		$capacity = self::tqh_live( $unit, 'capacity_reservation', $row['data']['capacity_reservation_id'] ?? 0 );
		return null !== $capacity && $capacity['parent_id'] === $row['id'] && ( $capacity['data']['owner_type'] ?? '' ) === $row['type'] && $capacity['customer_id'] === $row['customer_id'] && $capacity['vehicle_id'] === $row['vehicle_id'] && in_array( $capacity['status'], array( 'held', 'confirmed', 'started' ), true ) && ( 'held' !== $capacity['status'] || ( tqh_notifications_is_date( $capacity['data']['expires_at'] ?? null ) && $capacity['data']['expires_at'] > $now ) );
	}

	/**
	 * Reconstructs current scope rather than trusting saved contact snapshots.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current snapshot.
	 * @param string           $type Selected target type.
	 * @param int              $id Actual target identifier.
	 * @return array Current facts or a suppressed DTO.
	 */
	public static function tqh_facts( TQH_Unit_Of_Work $unit, string $type, int $id ): array {
		$row = self::tqh_live( $unit, $type, $id );
		if ( null === $row ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'target_unavailable' );
		}
		$source   = $row;
		$schedule = null;
		$state    = null;
		if ( 'work_order' === $type ) {
			$source_type = $row['data']['source_type'] ?? '';
			if ( ! in_array( $source_type, array( 'booking', 'assessment_request' ), true ) ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'source_unavailable' );
			}
			$source = self::tqh_live( $unit, $source_type, $row['data']['source_id'] ?? 0 );
			if ( null === $source || $row['parent_id'] !== $source['id'] || $row['customer_id'] !== $source['customer_id'] || $row['vehicle_id'] !== $source['vehicle_id'] || $row['data']['financial_account_id'] !== $source['data']['financial_account_id'] ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'source_scope_changed' );
			}
		}
		if ( 'maintenance_due' === $type ) {
			$schedule = self::tqh_live( $unit, 'maintenance_schedule', $row['parent_id'] );
			if ( null === $schedule || 'open' !== $row['status'] || 'active' !== $schedule['status'] || $schedule['vehicle_id'] !== $row['vehicle_id'] || ! $schedule['data']['config']['enabled'] || ! $schedule['data']['config']['notify_owner'] || TQH_Maintenance_Values::tqh_episode( $schedule ) !== $row['code'] ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'episode_resolved' );
			}
			$state = TQH_Maintenance::tqh_status_in_unit( $unit, $schedule, gmdate( 'Y-m-d H:i:s' ) );
			if ( ! $state['upcoming'] ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'threshold_not_reached' );
			}
		}
		$customer   = self::tqh_live( $unit, 'customer', $row['customer_id'] );
		$vehicle    = self::tqh_live( $unit, 'vehicle', $row['vehicle_id'] );
		$service_id = null === $schedule ? ( $source['data']['service_id'] ?? 0 ) : $schedule['data']['service_id'];
		$service    = self::tqh_live( $unit, 'service', $service_id );
		if ( null === $customer || 'active' !== $customer['status'] || null === $vehicle || 'active' !== $vehicle['status'] || null === $service || 'active' !== $service['status'] || ( 'rental' !== $type && ( $vehicle['customer_id'] !== $customer['id'] || 'customer' !== ( $vehicle['data']['ownership'] ?? '' ) ) ) || ( 'rental' === $type && ( 0 !== $vehicle['customer_id'] || 'company' !== ( $vehicle['data']['ownership'] ?? '' ) ) ) ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'current_owner_unavailable' );
		}
		$appointment = $source;
		if ( 'assessment_request' === $source['type'] && 0 < ( $source['data']['booking_id'] ?? 0 ) ) {
			$appointment = self::tqh_live( $unit, 'booking', $source['data']['booking_id'] );
			if ( null === $appointment || ( $appointment['data']['assessment_request_id'] ?? 0 ) !== $source['id'] || $appointment['customer_id'] !== $source['customer_id'] || $appointment['vehicle_id'] !== $source['vehicle_id'] ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'linked_appointment_scope_changed' );
			}
		}
		$location        = self::tqh_live( $unit, 'location', $appointment['location_id'] );
		$return_location = 'rental' === $type ? self::tqh_live( $unit, 'location', $row['data']['return_location_id'] ?? 0 ) : null;
		$zone            = null !== $location ? ( $location['data']['timezone'] ?? 'UTC' ) : ( $schedule['data']['config']['timezone'] ?? 'UTC' );
		$balance         = null;
		$account         = null;
		if ( null === $schedule ) {
			$account = self::tqh_live( $unit, 'financial_account', $source['data']['financial_account_id'] ?? 0 );
			if ( null === $account || $account['parent_id'] !== $source['id'] || ( $account['data']['target_type'] ?? '' ) !== $source['type'] || $account['customer_id'] !== $customer['id'] || $account['vehicle_id'] !== $vehicle['id'] || $account['currency'] !== $source['currency'] ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'account_scope_changed' );
			}
			$balance = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		}
		return array(
			'row'             => $row,
			'source'          => $source,
			'appointment'     => $appointment,
			'customer'        => $customer,
			'vehicle'         => $vehicle,
			'service'         => $service,
			'location'        => $location,
			'return_location' => $return_location,
			'zone'            => $zone,
			'account'         => $account,
			'balance'         => $balance,
			'schedule'        => $schedule,
			'state'           => $state,
			'policy'          => TQH_Domain_Notification_Policy::tqh_current( $unit, $service_id ),
		);
	}

	/**
	 * Checks exact current event, reminder, scope and portability eligibility.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current snapshot.
	 * @param array            $payload Strict stored payload.
	 * @param string           $now Actual UTC time.
	 * @return array Eligible facts or explicit suppression.
	 */
	public static function tqh_current( TQH_Unit_Of_Work $unit, array $payload, string $now ): array {
		TQH_Domain_Notification_Values::tqh_payload( $payload );
		$facts = self::tqh_facts( $unit, $payload['type'], $payload['id'] );
		if ( isset( $facts['outcome'] ) ) {
			return $facts;
		}
		$row    = $facts['row'];
		$policy = $facts['policy']['data'];
		$kind   = $payload['kind'];
		if ( 'assessment_request' === $row['type'] && 'scheduled' === $row['status'] && in_array( $facts['appointment']['status'], array( 'canceled', 'rejected', 'expired', 'no_show' ), true ) ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'linked_appointment_no_longer_live' );
		}
		foreach ( array( $row, $facts['source'] ) as $scope ) {
			$reason = TQH_Domain_Notification_Values::tqh_portability( $scope, $kind, $payload['due_at'], $payload['event'] );
			if ( '' !== $reason ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( $reason );
			}
		}
		if ( isset( $facts['customer']['data']['portability']['demo_key'] ) ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'demo_notice_suppressed' );
		}
		if ( 'immediate' === $kind && $payload['revision'] !== $row['revision'] ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'superseded_event' );
		}
		if ( ! hash_equals( $payload['scope'], TQH_Domain_Notification_Values::tqh_scope( $row ) ) ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'notice_scope_changed' );
		}
		if ( 'immediate' === $kind && 'scheduled' === $row['status'] && in_array( $row['type'], array( 'booking', 'rental' ), true ) && ! self::tqh_capacity_live( $unit, $row, $now ) ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'reservation_no_longer_live' );
		}
		if ( 'maintenance' === $kind && ( 'maintenance_due' !== $row['type'] || $payload['anchor'] !== $row['start_at'] ) ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'superseded_episode' );
		}
		if ( in_array( $kind, array( 'start', 'pickup', 'return' ), true ) ) {
			$anchor = 'return' === $kind ? $row['end_at'] : $row['start_at'];
			$due    = tqh_notifications_is_date( $anchor ) ? gmdate( 'Y-m-d H:i:s', strtotime( $anchor . ' UTC' ) - $policy['reminder_minutes'] * 60 ) : null;
			$live   = 'return' === $kind ? array( 'scheduled', 'started' ) : array( 'scheduled' );
			if ( ! in_array( $row['status'], $live, true ) || $payload['anchor'] !== $anchor || $payload['due_at'] !== $due || $now < $due || $now >= $anchor || 'rejected' === ( $row['data']['approval'] ?? '' ) || ( 'approved_only' === $policy['reminder_approval'] && 'approved' !== ( $row['data']['approval'] ?? '' ) ) ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'reminder_no_longer_current' );
			}
			if ( ! self::tqh_capacity_live( $unit, $row, $now ) ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'reservation_no_longer_live' );
			}
		}
		$channel = $payload['channel'];
		$allowed = 'email' === $channel ? $policy[ 'immediate' === $kind ? 'email_immediate' : ( 'maintenance' === $kind ? 'maintenance_email' : 'email_reminders' ) ] : ( in_array( $channel, array( 'twilio', 'vonage' ), true ) ? $policy['sms'] === $channel : $policy[ $channel ] );
		if ( ! $allowed ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'service_channel_off' );
		}
		return $facts;
	}

	/**
	 * Produces minimal current customer and operational facts for all transports.
	 *
	 * @since 1.0.0
	 * @param array $facts Actual current scope.
	 * @param array $payload Strict current notice identity.
	 * @return array Subject, body and four approved-template parameters.
	 */
	public static function tqh_content( array $facts, array $payload ): array {
		$row         = $facts['row'];
		$source      = $facts['source'];
		$kind_labels = array(
			'immediate'   => TQH_Guarded_Messages::tqh_get( 'Service update', 'torqueharbor' ),
			'start'       => TQH_Guarded_Messages::tqh_get( 'Appointment reminder', 'torqueharbor' ),
			'pickup'      => TQH_Guarded_Messages::tqh_get( 'Vehicle pickup reminder', 'torqueharbor' ),
			'return'      => TQH_Guarded_Messages::tqh_get( 'Vehicle return reminder', 'torqueharbor' ),
			'maintenance' => TQH_Guarded_Messages::tqh_get( 'Vehicle maintenance reminder', 'torqueharbor' ),
		);
		$subject     = $kind_labels[ $payload['kind'] ];
		$service     = TQH_Domain_Notification_Values::tqh_line( $facts['service']['label'], 80 );
		$instant     = 'return' === $payload['kind'] ? $facts['appointment']['end_at'] : $facts['appointment']['start_at'];
		$zone        = 'return' === $payload['kind'] && null !== $facts['return_location'] ? $facts['return_location']['data']['timezone'] : $facts['zone'];
		if ( 'maintenance' === $payload['kind'] ) {
			$instant = null;
			foreach ( $facts['state']['triggers'] as $trigger ) {
				if ( isset( $trigger['at'] ) && ( null === $instant || $trigger['at'] < $instant ) ) {
					$instant = $trigger['at'];
				}
			}
		}
		$time = TQH_Domain_Notification_Values::tqh_time( $instant, $zone );
		if ( 'maintenance' === $payload['kind'] ) {
			$quantities = array();
			foreach ( array( 'odometer', 'engine' ) as $kind ) {
				$trigger = $facts['state']['triggers'][ $kind ] ?? null;
				if ( null === $trigger ) {
					continue;
				}
				$label        = 'odometer' === $kind ? TQH_Guarded_Messages::tqh_get( 'Odometer', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Engine hours', 'torqueharbor' );
				$unit_label   = 'engine' === $kind ? TQH_Guarded_Messages::tqh_get( 'hours', 'torqueharbor' ) : ( in_array( $facts['vehicle']['data']['odometer_unit'] ?? '', array( 'km', 'mi' ), true ) ? $facts['vehicle']['data']['odometer_unit'] : TQH_Guarded_Messages::tqh_get( 'distance units', 'torqueharbor' ) );
				$quantities[] = $label . ': ' . TQH_Domain_Notification_Values::tqh_quantity( $trigger['threshold_milli'] ) . ' ' . $unit_label;
			}
			if ( $quantities ) {
				$time .= '; ' . implode( '; ', $quantities );
			}
		}
		$price    = null === $facts['account'] ? TQH_Guarded_Messages::tqh_get( 'No repair quote issued by this reminder', 'torqueharbor' ) : TQH_Domain_Notification_Values::tqh_money( $facts['balance']['total_minor'], $facts['account']['currency'] );
		$status   = TQH_Domain_Notification_Values::tqh_status( $row['status'] );
		$approval = $source['data']['approval'] ?? '';
		if ( '' !== $approval ) {
			$status .= ' / ' . TQH_Domain_Notification_Values::tqh_status( $approval );
		}
		if ( in_array( $source['data']['occupancy'] ?? '', array( 'held', 'confirmed' ), true ) ) {
			$status .= ' / ' . ( 'held' === $source['data']['occupancy'] ? TQH_Guarded_Messages::tqh_get( 'Temporary reservation hold', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Confirmed reservation', 'torqueharbor' ) );
		}
		$location = null === $facts['location'] ? TQH_Guarded_Messages::tqh_get( 'Location not scheduled', 'torqueharbor' ) : TQH_Domain_Notification_Values::tqh_line( $facts['location']['label'], 80 );
		if ( 'return' === $payload['kind'] && null !== $facts['return_location'] ) {
			$location = TQH_Domain_Notification_Values::tqh_line( $facts['return_location']['label'], 80 );
		}
		/* translators: 1: notice title, 2: service, 3: customer, 4: vehicle, 5: local time, 6: location, 7: actual price or unpriced statement, 8: persisted status. */
		$text = sprintf( TQH_Guarded_Messages::tqh_get( '%1$s. Service: %2$s. Customer: %3$s. Vehicle: %4$s. Time: %5$s. Location: %6$s. Current total: %7$s. Status: %8$s.', 'torqueharbor' ), $subject, $service, TQH_Domain_Notification_Values::tqh_line( $facts['customer']['data']['name'] ?? $facts['customer']['label'], 80 ), TQH_Domain_Notification_Values::tqh_line( $facts['vehicle']['label'], 80 ), $time, $location, $price, $status );
		if ( null !== $facts['balance'] ) {
			if ( $facts['appointment']['id'] !== $source['id'] ) {
				/* translators: %s: actual reciprocally linked booking service label. */
				$text .= ' ' . sprintf( TQH_Guarded_Messages::tqh_get( 'Linked appointment: %s. Its service account is separate from this request account.', 'torqueharbor' ), TQH_Domain_Notification_Values::tqh_line( $facts['appointment']['label'], 80 ) );
			}
			/* translators: %s: actual current monetary balance, excluding security custody. */
			$text .= ' ' . sprintf( TQH_Guarded_Messages::tqh_get( 'Balance due: %s. Security holds are separate.', 'torqueharbor' ), TQH_Domain_Notification_Values::tqh_money( $facts['balance']['due_minor'], $facts['account']['currency'] ) );
		}
		$customer = TQH_Domain_Notification_Values::tqh_line( $facts['customer']['data']['name'] ?? $facts['customer']['label'], 40 );
		$vehicle  = TQH_Domain_Notification_Values::tqh_line( $facts['vehicle']['label'], 40 );
		/* translators: 1: service, 2: customer, 3: vehicle, 4: local time, 5: location, 6: price, 7: status. */
		$sms = sprintf( TQH_Guarded_Messages::tqh_get( 'TorqueHarbor: %1$s. Customer: %2$s. Vehicle: %3$s. %4$s. Location: %5$s. Total: %6$s. Status: %7$s.', 'torqueharbor' ), mb_substr( $service, 0, 40 ), $customer, $vehicle, $time, mb_substr( $location, 0, 40 ), $price, $status );
		return array(
			'subject'    => $subject . ': ' . $service,
			'text'       => $text,
			'sms'        => $sms,
			'parameters' => array( $service . ' / ' . $vehicle, $customer . ' / ' . $time, $location . ' / ' . $price, $status ),
		);
	}
}
