<?php
/**
 * Guarded field definitions and ownership-aware answer validation.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shares one definition contract across profiles, bookings and driver intake.
 *
 * @since 1.0.0
 */
final class TQH_Fields {

	/**
	 * Checks field access against one exact current assigned booking scope.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param array            $service_ids Actual service field scope.
	 * @param int              $customer_id Actual customer.
	 * @param int              $vehicle_id Actual customer vehicle.
	 * @param TQH_Actor        $actor Actual staff identity with explicit own-booking grant.
	 * @return bool Whether this exact booking field scope is assigned.
	 */
	private static function tqh_assigned_booking( TQH_Unit_Of_Work $unit, array $service_ids, int $customer_id, int $vehicle_id, TQH_Actor $actor ): bool {
		if ( 1 !== count( $service_ids ) || 0 >= $customer_id || 0 >= $vehicle_id || ! $actor->tqh_can( 'tqh_manage_own_bookings' ) || ! class_exists( 'TQH_Access', false ) ) {
			return false;
		}
		$offset = 0;
		do {
			$rows = $unit->tqh_find_records(
				'booking',
				array(
					'customer_id' => $customer_id,
					'vehicle_id'  => $vehicle_id,
					'status'      => array( 'scheduled', 'in_progress' ),
					'archived'    => 0,
				),
				100,
				$offset
			);
			foreach ( $rows as $row ) {
				if ( in_array( $row['data']['service_id'], $service_ids, true ) && TQH_Access::tqh_staff_booking( $unit, $row, $actor ) ) {
					return true;
				}
			}
			$count  = count( $rows );
			$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
		} while ( 100 === $count );
		return false;
	}

	/**
	 * Shared application services.
	 *
	 * @var TQH_Plugin
	 */
	private $tqh_plugin;

	/**
	 * Registers only capability-protected field definition commands.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized application.
	 */
	public function __construct( TQH_Plugin $plugin ) {
		$this->tqh_plugin = $plugin;
		$plugin->tqh_commands()->tqh_register( 'field.save', array( $this, 'tqh_save' ), array( $this, 'tqh_authorize' ) );
		$plugin->tqh_commands()->tqh_register( 'field.archive', array( $this, 'tqh_archive' ), array( $this, 'tqh_authorize' ) );
	}

	/**
	 * Authorizes manager commands before their transaction begins.
	 *
	 * @since 1.0.0
	 * @param array     $payload Submitted typed command object.
	 * @param TQH_Actor $actor Actual captured actor.
	 * @return bool Whether the actor can manage customer field definitions.
	 */
	public function tqh_authorize( $payload, TQH_Actor $actor ) {
		return $actor->tqh_can( 'tqh_manage_customers' );
	}

	/**
	 * Converts an actual stored definition into its pure validation DTO.
	 *
	 * @since 1.0.0
	 * @param array $record Actual custom_field record.
	 * @return array Complete checked definition.
	 */
	public static function tqh_definition( array $record ) {
		return TQH_Field_Values::tqh_definition(
			array_merge(
				$record['data'],
				array(
					'key'        => $record['code'],
					'label'      => $record['label'],
					'scope'      => $record['status'],
					'sort_order' => $record['sort_order'],
				)
			)
		);
	}

	/**
	 * Reads all bounded active definitions for a scope from the caller's unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing read snapshot or guarded operation.
	 * @param string           $scope Profile, booking or driver.
	 * @return array Complete definitions, ordered by chosen display position.
	 */
	public static function tqh_definitions( TQH_Unit_Of_Work $unit, $scope ) {
		TQH_Data::tqh_require( in_array( $scope, array( 'profile', 'booking', 'driver' ), true ) );
		$records = $unit->tqh_find_records(
			'custom_field',
			array(
				'status'   => $scope,
				'archived' => 0,
				'order_by' => 'sort_order',
			),
			101
		);
		TQH_Data::tqh_require( 100 >= count( $records ) );
		return array_map( array( self::class, 'tqh_definition' ), $records );
	}

	/**
	 * Validates and stores a definition without changing its historical identity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Definition plus optional id/revision.
	 * @param TQH_Actor        $actor Actual manager actor.
	 * @return array Saved record with current revision.
	 */
	public function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( $this->tqh_authorize( $payload, $actor ) );
		$id       = $payload['id'] ?? 0;
		$revision = $payload['revision'] ?? null;
		unset( $payload['id'], $payload['revision'] );
		TQH_Data::tqh_require( is_int( $id ) && 0 <= $id );
		$field    = TQH_Field_Values::tqh_definition( $payload );
		$existing = 0 < $id ? $unit->tqh_get_record( 'custom_field', $id ) : null;
		if ( 0 < $id ) {
			TQH_Data::tqh_require( null !== $existing && 0 === $existing['archived'] && $existing['code'] === $field['key'] && $existing['status'] === $field['scope'] && $existing['data']['type'] === $field['type'] && is_int( $revision ) );
			if ( $existing['revision'] !== $revision ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_stale_revision', TQH_Guarded_Messages::tqh_get( 'This field changed after you opened it. Reload the current field before saving.', 'torqueharbor' ), array( 'status' => 409 ) );
			}
		} else {
			TQH_Data::tqh_require(
				null === $revision && ! $unit->tqh_find_records(
					'custom_field',
					array(
						'status' => $field['scope'],
						'code'   => $field['key'],
					),
					1
				)
			);
		}
		foreach ( $field['service_ids'] as $service_id ) {
			$service = $unit->tqh_get_record( 'service', $service_id );
			TQH_Data::tqh_require( null !== $service && 0 === $service['archived'] );
		}
		$definitions = array();
		foreach ( self::tqh_definitions( $unit, $field['scope'] ) as $current ) {
			if ( $current['key'] !== $field['key'] ) {
				$definitions[] = $current;
			}
		}
		$definitions[] = $field;
		TQH_Field_Values::tqh_order( $definitions );
		$data = $field;
		unset( $data['key'], $data['scope'], $data['label'], $data['sort_order'] );
		$record = array(
			'code'       => $field['key'],
			'status'     => $field['scope'],
			'label'      => $field['label'],
			'sort_order' => $field['sort_order'],
			'data'       => $data,
		);
		if ( 0 < $id ) {
			$record['id'] = $id;
		}
		return $unit->tqh_save_record( 'custom_field', $record, $revision );
	}

	/**
	 * Archives a definition after checking that active rules do not require it.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Exact id and revision.
	 * @param TQH_Actor        $actor Actual manager actor.
	 * @return array Archived record; historical answers remain unchanged.
	 */
	public function tqh_archive( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( $this->tqh_authorize( $payload, $actor ) && 2 === count( $payload ) && isset( $payload['id'], $payload['revision'] ) && is_int( $payload['id'] ) && 0 < $payload['id'] && is_int( $payload['revision'] ) );
		$record = $unit->tqh_get_record( 'custom_field', $payload['id'] );
		TQH_Data::tqh_require( null !== $record && 0 === $record['archived'] && $record['revision'] === $payload['revision'] );
		$remaining = array_filter(
			self::tqh_definitions( $unit, $record['status'] ),
			static function ( $field ) use ( $record ) {
				return $field['key'] !== $record['code'];
			}
		);
		TQH_Field_Values::tqh_order( array_values( $remaining ) );
		return $unit->tqh_save_record(
			'custom_field',
			array(
				'id'       => $record['id'],
				'archived' => 1,
			),
			$payload['revision']
		);
	}

	/**
	 * Validates actual owned answers inside the caller's guarded operation.
	 *
	 * Profile values belong on the customer. Booking and driver values belong
	 * on their respective domain records; this helper never moves between them.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded operation.
	 * @param string           $scope Profile, booking or driver.
	 * @param array            $service_ids Actual selected services.
	 * @param array            $submitted Newly submitted typed answers.
	 * @param array            $existing Previously saved answers in the same scope.
	 * @param TQH_Actor        $actor Actual authenticated or verified form actor.
	 * @param int              $customer_id Actual customer, or zero before explicit creation.
	 * @param int              $vehicle_id Optional. Constrained current vehicle. Default 0.
	 * @param bool             $reuse_profile Optional. Booking ask-once collection. Default false.
	 * @return array Validated values, visible keys and visible definition snapshot.
	 */
	public static function tqh_validate( TQH_Unit_Of_Work $unit, $scope, array $service_ids, array $submitted, array $existing, TQH_Actor $actor, $customer_id, $vehicle_id = 0, $reuse_profile = false ) {
		TQH_Data::tqh_require( is_int( $customer_id ) && 0 <= $customer_id && is_int( $vehicle_id ) && 0 <= $vehicle_id );
		$rental_services = 'booking' === $scope && $actor->tqh_can( 'tqh_manage_rentals' ) && array() !== $service_ids;
		if ( $rental_services ) {
			foreach ( $service_ids as $service_id ) {
				$service = is_int( $service_id ) && 0 < $service_id ? $unit->tqh_get_record( 'service', $service_id ) : null;
				if ( null === $service || 0 !== $service['archived'] || 'rental' !== ( $service['data']['mode'] ?? '' ) ) {
					$rental_services = false;
					break;
				}
			}
		}
		$manager = ( 'booking' === $scope && self::tqh_assigned_booking( $unit, $service_ids, $customer_id, $vehicle_id, $actor ) ) || $actor->tqh_can( 'tqh_manage_customers' ) || $rental_services || ( 'booking' === $scope && $actor->tqh_can( 'tqh_manage_bookings' ) ) || ( 'driver' === $scope && $actor->tqh_can( 'tqh_manage_rentals' ) );
		$context = $actor->tqh_context();
		$public  = 'public' === $actor->tqh_kind() && isset( $context['fingerprint'] ) && is_string( $context['fingerprint'] ) && '' !== $context['fingerprint'];
		if ( 0 < $customer_id ) {
			$customer = $unit->tqh_get_record( 'customer', $customer_id );
			$owns     = null !== $customer && 0 < $actor->tqh_user_id() && $actor->tqh_user_id() === $customer['owner_id'];
			$form     = $public && null !== $customer && 0 === $customer['owner_id'] && isset( $customer['data']['intake_fingerprint'] ) && is_string( $customer['data']['intake_fingerprint'] ) && hash_equals( $customer['data']['intake_fingerprint'], $context['fingerprint'] );
			TQH_Data::tqh_require( null !== $customer && 0 === $customer['archived'] && ( $manager || $owns || $form ) );
		} else {
			TQH_Data::tqh_require( $manager || $public || 0 < $actor->tqh_user_id() );
		}
		if ( 0 < $vehicle_id ) {
			$vehicle = $unit->tqh_get_record( 'vehicle', $vehicle_id );
			TQH_Data::tqh_require( null !== $vehicle && 0 === $vehicle['archived'] && ( $vehicle['customer_id'] === $customer_id || ( 0 === $vehicle['customer_id'] && 'company' === ( $vehicle['data']['ownership'] ?? '' ) ) ) );
		}
		foreach ( $service_ids as $id ) {
			TQH_Data::tqh_require( is_int( $id ) && 0 < $id );
			$service = $unit->tqh_get_record( 'service', $id );
			TQH_Data::tqh_require( null !== $service && 0 === $service['archived'] );
		}
		$definitions = self::tqh_definitions( $unit, $scope );
		$result      = TQH_Field_Values::tqh_validate( $definitions, $scope, $service_ids, $submitted, $existing, $manager, $reuse_profile );
		$visible     = TQH_Field_Values::tqh_visible( $definitions, $scope, $service_ids, $result['values'], $manager, $reuse_profile, $existing );
		foreach ( $visible as $key => $field ) {
			$file_id = $result['values'][ $key ] ?? null;
			if ( 'file' !== $field['type'] || null === $file_id ) {
				continue;
			}
			TQH_Data::tqh_require( is_int( $file_id ) && 0 < $file_id );
			$file = $unit->tqh_get_record( 'private_file', $file_id );
			TQH_Data::tqh_require( 0 < $customer_id && null !== $file && $file['customer_id'] === $customer_id && ( 0 === $vehicle_id || $file['vehicle_id'] === $vehicle_id ) && 'active' === $file['status'] && 0 === $file['archived'] && 'custom_field' === $file['code'] );
		}
		$result['definitions'] = array_values( $visible );
		return $result;
	}
}
