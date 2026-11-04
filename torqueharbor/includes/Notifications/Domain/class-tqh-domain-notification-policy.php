<?php
/**
 * Current per-service operational notification choices.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores explicit service policy in the existing guarded records store.
 *
 * @since 1.0.0
 */
final class TQH_Domain_Notification_Policy {

	/**
	 * Returns safe local defaults; optional external channels remain off.
	 *
	 * @since 1.0.0
	 * @return array Typed service choices.
	 */
	public static function tqh_defaults(): array {
		return array(
			'email_immediate'   => true,
			'email_reminders'   => true,
			'maintenance_email' => true,
			'sms'               => 'none',
			'whatsapp'          => false,
			'telegram'          => false,
			'calendar'          => true,
			'reminder_minutes'  => 1440,
			'reminder_approval' => 'approved_only',
		);
	}

	/**
	 * Rejects unknown fields and malformed typed policy without callbacks.
	 *
	 * @since 1.0.0
	 * @param array $data Complete service policy.
	 * @return array Validated unchanged values.
	 */
	public static function tqh_validate( array $data ): array {
		TQH_Data::tqh_require( count( $data ) === count( self::tqh_defaults() ) && ! array_diff_key( $data, self::tqh_defaults() ) );
		foreach ( array( 'email_immediate', 'email_reminders', 'maintenance_email', 'whatsapp', 'telegram', 'calendar' ) as $key ) {
			TQH_Data::tqh_require( is_bool( $data[ $key ] ) );
		}
		TQH_Data::tqh_require( in_array( $data['sms'], array( 'none', 'twilio', 'vonage' ), true ) && in_array( $data['reminder_approval'], array( 'approved_only', 'any_live' ), true ) && is_int( $data['reminder_minutes'] ) && 5 <= $data['reminder_minutes'] && 10080 >= $data['reminder_minutes'] );
		return $data;
	}

	/**
	 * Reads the one authoritative service policy within its caller's unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param int              $service_id Actual service identifier.
	 * @return array Policy record or unsaved defaults.
	 */
	public static function tqh_current( TQH_Unit_Of_Work $unit, int $service_id ): array {
		$rows = $unit->tqh_find_records(
			'notification_service_policy',
			array(
				'parent_id' => $service_id,
				'archived'  => 0,
			),
			2
		);
		TQH_Data::tqh_require( 1 >= count( $rows ) );
		$row = $rows[0] ?? array(
			'id'        => 0,
			'revision'  => 0,
			'parent_id' => $service_id,
			'data'      => self::tqh_defaults(),
		);
		self::tqh_validate( $row['data'] );
		return $row;
	}

	/**
	 * Saves a real manager's exact service revision without sending messages.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Exact service_id, revision and data.
	 * @param TQH_Actor        $actor Actual settings manager.
	 * @return array Persisted policy.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_settings' ) && 3 === count( $payload ) && ! array_diff( array_keys( $payload ), array( 'service_id', 'revision', 'data' ) ) && is_int( $payload['service_id'] ) && 0 < $payload['service_id'] && is_int( $payload['revision'] ) && is_array( $payload['data'] ) );
		$service = $unit->tqh_get_record( 'service', $payload['service_id'] );
		TQH_Data::tqh_require( null !== $service && 0 === $service['archived'] && 'active' === $service['status'] );
		$current = self::tqh_current( $unit, $service['id'] );
		TQH_Data::tqh_require( $current['revision'] === $payload['revision'] );
		$values = array(
			'parent_id' => $service['id'],
			'status'    => 'active',
			'label'     => $service['label'],
			'data'      => self::tqh_validate( $payload['data'] ),
		);
		if ( 0 < $current['id'] ) {
			$values['id'] = $current['id'];
		}
		return $unit->tqh_save_record( 'notification_service_policy', $values, 0 < $current['id'] ? $current['revision'] : null );
	}
}
