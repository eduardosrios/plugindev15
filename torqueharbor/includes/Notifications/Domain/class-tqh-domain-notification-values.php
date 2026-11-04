<?php
/**
 * Pure notice identity, import suppression, clock and display helpers.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps guarded notice calculations free from WordPress callbacks.
 *
 * @since 1.0.0
 */
final class TQH_Domain_Notification_Values {

	/**
	 * Returns the selected persisted domain types.
	 *
	 * @since 1.0.0
	 * @return array Fixed record types.
	 */
	public static function tqh_types(): array {
		return array( 'booking', 'assessment_request', 'rental', 'work_order', 'maintenance_due' );
	}

	/**
	 * Returns a fixed safe suppression DTO.
	 *
	 * @since 1.0.0
	 * @param string $reason Authored safe reason.
	 * @return array Explicit non-delivery result.
	 */
	public static function tqh_suppressed( string $reason ): array {
		return array(
			'outcome' => 'suppressed',
			'reason'  => $reason,
		);
	}

	/**
	 * Validates a strict ID-only dispatcher payload.
	 *
	 * @since 1.0.0
	 * @param array $payload Actual committed identifiers.
	 */
	public static function tqh_payload( array $payload ): void {
		$keys = array( 'type', 'id', 'revision', 'event', 'kind', 'anchor', 'due_at', 'channel', 'scope' );
		TQH_Data::tqh_require( is_string( $payload['scope'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $payload['scope'] ) );
		TQH_Data::tqh_require( count( $keys ) === count( $payload ) && ! array_diff( array_keys( $payload ), $keys ) && in_array( $payload['type'], self::tqh_types(), true ) && is_int( $payload['id'] ) && 0 < $payload['id'] && is_int( $payload['revision'] ) && 0 <= $payload['revision'] && is_string( $payload['event'] ) && 1 === preg_match( '/^[a-z_]{1,40}$/D', $payload['event'] ) && in_array( $payload['kind'], array( 'immediate', 'start', 'pickup', 'return', 'maintenance' ), true ) && in_array( $payload['channel'], array( 'email', 'twilio', 'vonage', 'whatsapp', 'telegram' ), true ) );
		foreach ( array( 'anchor', 'due_at' ) as $field ) {
			TQH_Data::tqh_require( null === $payload[ $field ] || tqh_notifications_is_date( $payload[ $field ] ) );
		}
		TQH_Data::tqh_require( ( 'immediate' === $payload['kind'] && 0 < $payload['revision'] && null === $payload['anchor'] && null === $payload['due_at'] ) || ( 'maintenance' === $payload['kind'] && 0 === $payload['revision'] && null === $payload['due_at'] && is_string( $payload['anchor'] ) ) || ( in_array( $payload['kind'], array( 'start', 'pickup', 'return' ), true ) && 0 === $payload['revision'] && is_string( $payload['anchor'] ) && is_string( $payload['due_at'] ) ) );
	}

	/**
	 * Applies scoped import/demo suppression without a global import flag.
	 *
	 * @since 1.0.0
	 * @param array       $row Actual target or its actual source.
	 * @param string      $kind Immediate or timed notice kind.
	 * @param string|null $due_at Actual scheduled instant.
	 * @param string      $event Optional. Actual lifecycle event. Default empty.
	 * @return string Empty when allowed, otherwise a safe reason.
	 */
	public static function tqh_portability( array $row, string $kind, ?string $due_at, string $event = '' ): string {
		$tag = $row['data']['portability'] ?? null;
		if ( null === $tag ) {
			return '';
		}
		if ( is_array( $tag ) && isset( $tag['demo_key'] ) ) {
			return 'demo_notice_suppressed';
		}
		if ( ! is_array( $tag ) || false !== ( $tag['creation_mail'] ?? null ) || ! in_array( $tag['reminders'] ?? null, array( 'off', 'future_only' ), true ) ) {
			return 'import_policy_unavailable';
		}
		if ( 'immediate' === $kind ) {
			return in_array( $event, array( '', 'created' ), true ) ? 'import_creation_suppressed' : '';
		}
		if ( 'off' === $tag['reminders'] ) {
			return 'import_reminders_off';
		}
		$instant = $due_at ?? ( $row['start_at'] ?? null );
		return ! tqh_notifications_is_date( $row['created_at'] ?? null ) || ! tqh_notifications_is_date( $instant ) || $instant <= $row['created_at'] ? 'import_reminder_not_future' : '';
	}

	/**
	 * Binds the actual recipient, service, vehicle, location and compound scope.
	 *
	 * @since 1.0.0
	 * @param array $row Exact current target.
	 * @return string Stable SHA-256 identity without stored personal data.
	 */
	public static function tqh_scope( array $row ): string {
		return hash( 'sha256', TQH_Data::tqh_json( array( $row['type'], $row['id'], $row['customer_id'], $row['vehicle_id'], $row['location_id'], $row['data']['service_id'] ?? 0, $row['data']['return_location_id'] ?? 0, $row['data']['source_type'] ?? '', $row['data']['source_id'] ?? 0, $row['data']['compound'] ?? null, 'maintenance_due' === $row['type'] ? $row['code'] : '' ) ) );
	}

	/**
	 * Displays operational status using customer terminology.
	 *
	 * @since 1.0.0
	 * @param string $status Actual persisted status or approval value.
	 * @return string Prepared translated label or readable current value.
	 */
	public static function tqh_status( string $status ): string {
		$labels = array(
			'requested'     => TQH_Guarded_Messages::tqh_get( 'Request received', 'torqueharbor' ),
			'scheduled'     => TQH_Guarded_Messages::tqh_get( 'Scheduled', 'torqueharbor' ),
			'intake'        => TQH_Guarded_Messages::tqh_get( 'Vehicle intake', 'torqueharbor' ),
			'in_progress'   => TQH_Guarded_Messages::tqh_get( 'Work in progress', 'torqueharbor' ),
			'waiting_parts' => TQH_Guarded_Messages::tqh_get( 'Waiting for parts', 'torqueharbor' ),
			'quality_check' => TQH_Guarded_Messages::tqh_get( 'Quality check', 'torqueharbor' ),
			'ready'         => TQH_Guarded_Messages::tqh_get( 'Ready for pickup', 'torqueharbor' ),
			'completed'     => TQH_Guarded_Messages::tqh_get( 'Completed', 'torqueharbor' ),
			'canceled'      => TQH_Guarded_Messages::tqh_get( 'Canceled', 'torqueharbor' ),
			'started'       => TQH_Guarded_Messages::tqh_get( 'Rental in progress', 'torqueharbor' ),
			'returned'      => TQH_Guarded_Messages::tqh_get( 'Returned', 'torqueharbor' ),
			'approved'      => TQH_Guarded_Messages::tqh_get( 'Approved', 'torqueharbor' ),
			'rejected'      => TQH_Guarded_Messages::tqh_get( 'Rejected', 'torqueharbor' ),
			'pending'       => TQH_Guarded_Messages::tqh_get( 'Awaiting approval', 'torqueharbor' ),
			'no_show'       => TQH_Guarded_Messages::tqh_get( 'Missed appointment', 'torqueharbor' ),
			'expired'       => TQH_Guarded_Messages::tqh_get( 'Expired', 'torqueharbor' ),
			'open'          => TQH_Guarded_Messages::tqh_get( 'Maintenance due or approaching', 'torqueharbor' ),
		);
		return $labels[ $status ] ?? self::tqh_line( str_replace( '_', ' ', $status ), 40 );
	}

	/**
	 * Formats actual thousandths without floating-point rounding.
	 *
	 * @since 1.0.0
	 * @param int $quantity Actual nonnegative thousandths.
	 * @return string Exact decimal quantity.
	 */
	public static function tqh_quantity( int $quantity ): string {
		TQH_Data::tqh_require( 0 <= $quantity );
		return intdiv( $quantity, 1000 ) . '.' . str_pad( (string) ( $quantity % 1000 ), 3, '0', STR_PAD_LEFT );
	}

	/**
	 * Formats a validated UTC instant using the actual location display zone.
	 *
	 * @since 1.0.0
	 * @param string|null $instant Actual persisted instant.
	 * @param string      $zone Actual saved location or maintenance zone.
	 * @return string Explicit local time and zone, or unknown time.
	 */
	public static function tqh_time( ?string $instant, string $zone ): string {
		if ( ! tqh_notifications_is_date( $instant ) ) {
			return TQH_Guarded_Messages::tqh_get( 'Time not scheduled', 'torqueharbor' );
		}
		TQH_Data::tqh_require( 'UTC' === $zone || in_array( $zone, DateTimeZone::listIdentifiers(), true ) );
		return ( new DateTimeImmutable( $instant, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( $zone ) )->format( 'Y-m-d H:i T' ) . ' (' . $zone . ')';
	}

	/**
	 * Formats integer money with the actual shared currency exponent.
	 *
	 * @since 1.0.0
	 * @param int    $amount Exact minor-unit amount.
	 * @param string $currency Actual account currency.
	 * @return string Exact plain monetary amount.
	 */
	public static function tqh_money( int $amount, string $currency ): string {
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $currency );
		TQH_Data::tqh_require( null !== $exponent && 0 <= $amount );
		$digits = (string) $amount;
		if ( 0 < $exponent ) {
			$digits = str_pad( $digits, $exponent + 1, '0', STR_PAD_LEFT );
			$digits = substr( $digits, 0, -$exponent ) . '.' . substr( $digits, -$exponent );
		}
		return $currency . ' ' . $digits;
	}

	/**
	 * Makes plain, bounded one-line display data without weakening output escaping.
	 *
	 * @since 1.0.0
	 * @param string $value Current persisted label.
	 * @param int    $length Optional. Maximum characters. Default 100.
	 * @return string Safe plain message segment.
	 */
	public static function tqh_line( string $value, int $length = 100 ): string {
		return mb_substr( TQH_Guarded_Text::tqh_plain( $value ), 0, $length );
	}
}
