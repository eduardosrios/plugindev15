<?php
/**
 * Opt-in repeatable demonstrations backed by genuine guarded domain producers.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps training data isolated and records truthful planned/advanced outcomes.
 *
 * @since 1.0.0
 */
final class TQH_Demo {
	/**
	 * Requires every actual domain authority used by the example.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Current authenticated native manager.
	 */
	public static function tqh_authority( TQH_Actor $actor ): void {
		TQH_Portability_Values::tqh_authority( $actor );
		foreach ( array( 'tqh_manage_customers', 'tqh_manage_vehicles', 'tqh_manage_catalog', 'tqh_manage_bookings', 'tqh_manage_rentals', 'tqh_manage_work_orders' ) as $capability ) {
			TQH_Data::tqh_require( $actor->tqh_can( $capability ) ); }
	}

	/**
	 * Registers fixed create/advance commands outside all units.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual guarded bus.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$authorize = static function ( array $payload, TQH_Actor $actor ): bool {
			if ( 'user' !== $actor->tqh_kind() || ! $actor->tqh_can( 'tqh_manage_imports' ) ) {
				return false; }
			foreach ( array( 'tqh_manage_customers', 'tqh_manage_vehicles', 'tqh_manage_catalog', 'tqh_manage_bookings', 'tqh_manage_rentals', 'tqh_manage_work_orders' ) as $capability ) {
				if ( ! $actor->tqh_can( $capability ) ) {
					return false; }
			}
			return true;
		};
		$bus->tqh_register( 'demo.load', array( __CLASS__, 'tqh_create' ), $authorize );
		$bus->tqh_register( 'demo.advance', array( __CLASS__, 'tqh_advance' ), $authorize );
	}

	/**
	 * Creates exactly one stable example without modifying existing entities.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded example unit.
	 * @param array            $payload Fixed demo_key and explicit consent.
	 * @param TQH_Actor        $actor Actual current manager.
	 * @return array Actual created or existing example projection.
	 */
	public static function tqh_create( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_authority( $actor );
		TQH_Portability_Values::tqh_shape( $payload, array( 'demo_key', 'consent' ) );
		$key      = $payload['demo_key'];
		$examples = TQH_Demo_Definitions::tqh_examples();
		TQH_Data::tqh_require( true === $payload['consent'] && is_string( $key ) && isset( $examples[ $key ] ) );
		$prior = $unit->tqh_find_records( 'demo_example', array( 'code' => $key ), 2 );
		TQH_Data::tqh_require( 2 > count( $prior ) );
		if ( array() !== $prior ) {
			return self::tqh_project( $unit, $prior[0] ); }
		$batch    = $unit->tqh_save_record(
			'portability_batch',
			array(
				'owner_id' => $actor->tqh_user_id(),
				'code'     => 'demo',
				'status'   => 'training',
				'label'    => $examples[ $key ]['label'],
				'data'     => array( 'demo_key' => $key ),
			)
		);
		$metadata = array(
			'batch_id'      => $batch['id'],
			'row_number'    => 1,
			'creation_mail' => false,
			'reminders'     => 'off',
			'demo_key'      => $key,
		);
		$created  = TQH_Demo_Definitions::tqh_create( $unit, $key, $examples[ $key ], $metadata, $actor );
		$quote    = TQH_Quotes::tqh_create( $unit, array( 'selection' => $created['selection'] ), $actor );
		$type     = 'rental' === $examples[ $key ]['mode'] ? 'rental' : ( 'request' === $examples[ $key ]['mode'] ? 'assessment_request' : 'booking' );
		$input    = array(
			'quote_id'       => $quote['id'],
			'quote_revision' => $quote['revision'],
		);
		$made     = 'rental' === $type ? TQH_Rentals::tqh_create( $unit, $input, $actor ) : TQH_Bookings::tqh_create_in_unit( $unit, $input, $actor );
		$target   = TQH_Portability_Values::tqh_record( $unit, $type, $made['id'] );
		$target   = TQH_Demo_Definitions::tqh_tag( $unit, $target, $metadata );
		$links    = array();
		foreach ( array( 'customer', 'vehicle', 'service', 'location', 'category', 'resource', 'model', 'fleet' ) as $name ) {
			$links[ $name ] = null === $created[ $name ] ? 0 : $created[ $name ]['id']; }
		$row = $unit->tqh_save_record(
			'demo_example',
			array(
				'parent_id'   => $target['id'],
				'owner_id'    => $actor->tqh_user_id(),
				'customer_id' => $target['customer_id'],
				'vehicle_id'  => $target['vehicle_id'],
				'label'       => $examples[ $key ]['label'],
				'code'        => $key,
				'status'      => 'planned',
				'data'        => array(
					'mode'            => $examples[ $key ]['mode'],
					'target_type'     => $type,
					'target_revision' => $target['revision'],
					'target_digest'   => hash( 'sha256', TQH_Data::tqh_json( $target ) ),
					'metadata'        => $metadata,
					'links'           => $links,
					'work_order_id'   => 0,
					'advanced_at'     => null,
				),
			)
		);
		return self::tqh_project( $unit, $row );
	}

	/**
	 * Advances only unchanged training-owned targets through real lifecycle rules.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded lifecycle unit.
	 * @param array            $payload Actual demo identity/revision and explicit consent.
	 * @param TQH_Actor        $actor Current actual domain manager.
	 * @return array Actual current example, never a provider or notification claim.
	 */
	public static function tqh_advance( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_authority( $actor );
		TQH_Portability_Values::tqh_shape( $payload, array( 'id', 'revision', 'consent' ) );
		$row = TQH_Portability_Values::tqh_record( $unit, 'demo_example', TQH_Portability_Values::tqh_integer( $payload['id'], 1 ) );
		TQH_Data::tqh_require( true === $payload['consent'] && TQH_Portability_Values::tqh_integer( $payload['revision'], 1 ) === $row['revision'] );
		if ( 'advanced' === $row['status'] ) {
			return self::tqh_project( $unit, $row ); }
		$data   = $row['data'];
		$target = TQH_Portability_Values::tqh_record( $unit, $data['target_type'], $row['parent_id'] );
		TQH_Data::tqh_require( $data['target_revision'] === $target['revision'] && hash( 'sha256', TQH_Data::tqh_json( $target ) ) === $data['target_digest'] && ( $target['data']['portability']['demo_key'] ?? '' ) === $row['code'] );
		if ( 'rental' === $data['mode'] ) {
			if ( $target['start_at'] > gmdate( 'Y-m-d H:i:s' ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_demo_not_due', TQH_Guarded_Messages::tqh_get( 'This training rental has not reached its planned pickup. Use Advance after the displayed UTC start.', 'torqueharbor' ) ); }
			self::tqh_rental( $unit, $target, $actor );
		} else {
			$job                   = TQH_Demo_Work::tqh_run( $unit, $row, $target, $actor );
			$data['work_order_id'] = $job['id'];
		}
		$target                  = TQH_Portability_Values::tqh_record( $unit, $data['target_type'], $row['parent_id'] );
		$data['target_revision'] = $target['revision'];
		$data['target_digest']   = hash( 'sha256', TQH_Data::tqh_json( $target ) );
		$data['advanced_at']     = gmdate( 'Y-m-d H:i:s' );
		$row                     = $unit->tqh_save_record(
			'demo_example',
			array(
				'id'     => $row['id'],
				'status' => 'advanced',
				'data'   => $data,
			),
			$row['revision']
		);
		return self::tqh_project( $unit, $row );
	}

	/**
	 * Records simulated training pickup/return using current normal-time rules.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $rental Actual unchanged training rental.
	 * @param TQH_Actor        $actor Current rental manager.
	 */
	private static function tqh_rental( TQH_Unit_Of_Work $unit, array $rental, TQH_Actor $actor ): void {
		if ( 'pending' === $rental['data']['approval'] ) {
			TQH_Rental_Lifecycle::tqh_approval(
				$unit,
				array(
					'id'       => $rental['id'],
					'revision' => $rental['revision'],
					'decision' => 'approved',
					'reason'   => 'Explicit training approval.',
				),
				$actor
			);
			$rental = TQH_Portability_Values::tqh_record( $unit, 'rental', $rental['id'] );
		}
		$input = array(
			'id'             => $rental['id'],
			'revision'       => $rental['revision'],
			'occurred_at'    => gmdate( 'Y-m-d H:i:s' ),
			'checklist'      => array_fill_keys( array_column( $rental['data']['policy']['pickup_checklist'], 'key' ), true ),
			'odometer_milli' => 100000,
			'fuel_milli'     => 1000,
			'damage'         => array(),
			'photo_ids'      => array(),
		);
		TQH_Rental_Returns::tqh_pickup( $unit, $input, $actor );
		$rental                        = TQH_Portability_Values::tqh_record( $unit, 'rental', $rental['id'] );
		$input['revision']             = $rental['revision'];
		$input['occurred_at']          = gmdate( 'Y-m-d H:i:s' );
		$input['checklist']            = array_fill_keys( array_column( $rental['data']['policy']['return_checklist'], 'key' ), true );
		$input['odometer_milli']       = 100000;
		$input['maintenance_required'] = false;
		$input['maintenance_reason']   = '';
		TQH_Rental_Returns::tqh_return( $unit, $input, $actor );
	}

	/**
	 * Projects current real identities and states without raw internal records.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $row Actual demonstration registry row.
	 * @return array Safe useful actual training states.
	 */
	public static function tqh_project( TQH_Unit_Of_Work $unit, array $row ): array {
		$target = $unit->tqh_get_record( $row['data']['target_type'], $row['parent_id'] );
		$job    = 0 < $row['data']['work_order_id'] ? $unit->tqh_get_record( 'work_order', $row['data']['work_order_id'] ) : null;
		return array(
			'id'                   => $row['id'],
			'revision'             => $row['revision'],
			'demo_key'             => $row['code'],
			'label'                => $row['label'],
			'mode'                 => $row['data']['mode'],
			'state'                => $row['status'],
			'target_type'          => $row['data']['target_type'],
			'target_id'            => $row['parent_id'],
			'target_status'        => null === $target ? 'missing' : ( 0 === $target['archived'] ? $target['status'] : 'archived' ),
			'start_at'             => $target['start_at'] ?? null,
			'end_at'               => $target['end_at'] ?? null,
			'due'                  => null !== $target && ( null === $target['start_at'] || $target['start_at'] <= gmdate( 'Y-m-d H:i:s' ) ),
			'work_order_id'        => null === $job ? 0 : $job['id'],
			'work_order_status'    => $job['status'] ?? '',
			'pickup_inspection_id' => $target['data']['pickup_inspection_id'] ?? 0,
			'return_inspection_id' => $target['data']['return_inspection_id'] ?? 0,
			'financial_account_id' => $target['data']['financial_account_id'] ?? 0,
			'links'                => $row['data']['links'],
			'advanced_at'          => $row['data']['advanced_at'],
		);
	}

	/**
	 * Lists only the eight fixed actual example registries for permitted managers.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Current authenticated manager.
	 * @return array|WP_Error Actual examples, with no invented missing rows.
	 */
	public static function tqh_list( TQH_Actor $actor ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $actor ): array {
				self::tqh_authority( $actor );
				$items = array();
				foreach ( TQH_Demo_Definitions::tqh_examples() as $key => $definition ) {
					$rows = $unit->tqh_find_records( 'demo_example', array( 'code' => $key ), 2 );
					TQH_Data::tqh_require( 2 > count( $rows ) );
					if ( array() !== $rows ) {
						$items[] = self::tqh_project( $unit, $rows[0] ); }
				}
				return $items;
			}
		);
	}
}
