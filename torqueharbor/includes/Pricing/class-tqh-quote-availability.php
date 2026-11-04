<?php
/**
 * Trusted availability evaluation without allocating resources from a quote.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns one explicit internal checker rather than transaction-time hooks.
 *
 * @since 1.0.0
 */
final class TQH_Quote_Availability {
	/**
	 * Trusted checker installed during module registration outside units.
	 *
	 * @var callable|null
	 */
	private static $tqh_checker = null;

	/**
	 * Registers exactly one trusted module evaluator during bootstrap.
	 *
	 * @since 1.0.0
	 * @param callable $checker Same-unit read-only availability evaluator.
	 * @return void
	 * @throws LogicException When a second module tries to replace the checker.
	 */
	public static function tqh_register( callable $checker ): void {
		if ( null !== self::$tqh_checker ) {
			throw new LogicException( 'The TorqueHarbor quote availability checker is already registered.' );
		}
		self::$tqh_checker = $checker;
	}

	/**
	 * Evaluates a canonical request and verifies exact returned revision records.
	 *
	 * The checker must use only the supplied unit, perform no writes or external
	 * effects, and return current resource/schedule/downtime references. Booking
	 * consumption invokes it again under its own guard and allocates separately.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent read/write unit.
	 * @param array            $evaluation Current canonical catalog and price evaluation.
	 * @param TQH_Actor        $actor Actual trusted actor.
	 * @return array Availability state, safe reason and internal revision references.
	 * @throws TQH_Domain_Exception When a checker result is malformed or stale.
	 */
	public static function tqh_check( TQH_Unit_Of_Work $unit, array $evaluation, TQH_Actor $actor ): array {
		$service = $evaluation['service'];
		if ( 'request' === $service['data']['mode'] ) {
			return array(
				'state'      => 'not_applicable',
				'reason'     => '',
				'references' => array(),
			);
		}
		if ( null === self::$tqh_checker ) {
			return array(
				'state'      => 'unchecked',
				'reason'     => TQH_Guarded_Messages::tqh_get( 'Availability has not been checked.', 'torqueharbor' ),
				'references' => array(),
			);
		}
		$request = self::tqh_request( $evaluation );
		$result  = call_user_func( self::$tqh_checker, $unit, $request, $actor, $evaluation['compound_reschedule_context'] ?? array() );
		if ( ! is_array( $result ) || array_diff( array_keys( $result ), array( 'state', 'reason', 'references' ) ) || ! in_array( $result['state'] ?? null, array( 'available', 'unavailable', 'configuration_required' ), true ) || ! is_string( $result['reason'] ?? null ) || 500 < strlen( $result['reason'] ) || ! is_array( $result['references'] ?? null ) || ! array_is_list( $result['references'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_quote_availability_result', TQH_Guarded_Messages::tqh_get( 'Availability could not be verified safely.', 'torqueharbor' ) );
		}
		$references   = array();
		$has_resource = false;
		foreach ( $result['references'] as $reference ) {
			if ( ! is_array( $reference ) || 3 !== count( $reference ) || ! in_array( $reference['type'] ?? null, array( 'resource', 'schedule', 'resource_downtime', 'vehicle', 'rental_fleet_unit', 'rental_model', 'rental', 'rental_block', 'maintenance_schedule', 'maintenance_due' ), true ) || ! is_int( $reference['id'] ?? null ) || 1 > $reference['id'] || ! is_int( $reference['revision'] ?? null ) || 1 > $reference['revision'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_quote_availability_reference', TQH_Guarded_Messages::tqh_get( 'Availability references are incomplete.', 'torqueharbor' ) );
			}
			$record = $unit->tqh_get_record( $reference['type'], $reference['id'] );
			if ( null === $record || $record['revision'] !== $reference['revision'] || 0 !== $record['archived'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_quote_availability_stale', TQH_Guarded_Messages::tqh_get( 'Availability changed. Check the selection again.', 'torqueharbor' ) );
			}
			$key = $reference['type'] . ':' . $reference['id'];
			if ( isset( $references[ $key ] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_quote_availability_reference', TQH_Guarded_Messages::tqh_get( 'Availability references must be unique.', 'torqueharbor' ) );
			}
			$references[ $key ] = $reference;
			$has_resource       = $has_resource || 'resource' === $reference['type'];
		}
		if ( 'available' === $result['state'] && ! $has_resource ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_quote_availability_reference', TQH_Guarded_Messages::tqh_get( 'Available capacity must identify its current resource revisions.', 'torqueharbor' ) );
		}
		ksort( $references, SORT_STRING );
		$result['references'] = array_values( $references );
		return $result;
	}

	/**
	 * Builds the server-owned canonical availability request without effects.
	 *
	 * @since 1.0.0
	 * @param array $evaluation Current authorized Catalog and price evaluation.
	 * @return array Canonical resource, stock, interval and identity requirements.
	 */
	public static function tqh_request( array $evaluation ): array {
		$service   = $evaluation['service'];
		$selection = $evaluation['selection'];
		$stock     = array();
		foreach ( $evaluation['extras'] as $extra ) {
			if ( 'managed' === $extra['record']['data']['stock_mode'] ) {
				$stock[] = array(
					'id'             => $extra['record']['id'],
					'revision'       => $extra['record']['revision'],
					'quantity'       => $extra['quantity'],
					'stock_quantity' => $extra['record']['data']['stock_quantity'],
				);
			}
		}
		$request = array(
			'reschedule_rental_id'        => $selection['reschedule_rental_id'] ?? 0,
			'reschedule_rental_revision'  => $selection['reschedule_rental_revision'] ?? 0,
			'reschedule_booking_id'       => $selection['reschedule_booking_id'] ?? 0,
			'reschedule_booking_revision' => $selection['reschedule_booking_revision'] ?? 0,
			'service_id'                  => $service['id'],
			'service_revision'            => $service['revision'],
			'after_hours_allowed'         => 'rental' === $service['data']['mode'] && $service['data']['rental']['after_hours_allowed'],
			'mode'                        => $service['data']['mode'],
			'start_at'                    => $selection['start_at'],
			'end_at'                      => $evaluation['end_at'],
			'location_id'                 => $selection['location_id'],
			'return_location_id'          => $selection['return_location_id'],
			'customer_id'                 => $selection['customer_id'],
			'vehicle_id'                  => $selection['vehicle_id'],
			'vehicle_category_id'         => $selection['vehicle_category_id'],
			'staff_id'                    => $selection['staff_id'],
			'duration_seconds'            => $evaluation['duration_seconds'],
			'buffer_before_seconds'       => $service['data']['buffer_before_seconds'],
			'buffer_after_seconds'        => $service['data']['buffer_after_seconds'],
			'participant_count'           => $selection['participant_count'],
			'session_units'               => $service['data']['session_units'],
			'requested_capacity_units'    => $evaluation['requested_capacity_units'],
			'resource_requirements'       => $evaluation['resource_requirements'],
			'managed_extras'              => $stock,
		);
		return $request;
	}
}
