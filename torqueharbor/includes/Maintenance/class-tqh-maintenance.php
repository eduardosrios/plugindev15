<?php
/**
 * Guarded maintenance schedules, current due facts and inspectable resolutions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns maintenance records without inventing performed services or rental allocation.
 *
 * @since 1.0.0
 */
final class TQH_Maintenance {
	/**
	 * Actual installation services, initialized only by the parent bootstrap.
	 *
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;

	/**
	 * Registers hooks while leaving scheduling and transport outside units.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual installation services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_commands' ) );
		add_action( 'tqh_notifications_ready', array( 'TQH_Maintenance_Reminders', 'tqh_register' ) );
		add_action( 'init', array( 'TQH_Maintenance_Reminders', 'tqh_schedule' ), 30 );
		add_action( 'tqh_maintenance_daily', array( 'TQH_Maintenance_Reminders', 'tqh_batch' ) );
		add_action( 'tqh_maintenance_continue', array( 'TQH_Maintenance_Reminders', 'tqh_batch' ) );
	}

	/**
	 * Registers fixed operations; no client-selected callback is accepted.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual guarded command bus.
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'maintenance.schedule.save', array( __CLASS__, 'tqh_save' ), array( __CLASS__, 'tqh_authorize_owner' ) );
		$bus->tqh_register( 'maintenance.schedule.archive', array( __CLASS__, 'tqh_archive' ), array( __CLASS__, 'tqh_authorize_manager' ) );
		$bus->tqh_register( 'maintenance.evaluate', array( __CLASS__, 'tqh_evaluate_command' ), array( __CLASS__, 'tqh_authorize_evaluation' ) );
		$bus->tqh_register( 'maintenance.due.resolve', array( __CLASS__, 'tqh_resolve' ), array( __CLASS__, 'tqh_authorize_owner' ) );
		$bus->tqh_register( 'maintenance.completed_service', array( 'TQH_Maintenance_Completion', 'tqh_command' ), array( 'TQH_Maintenance_Completion', 'tqh_authorize' ) );
	}

	/**
	 * Allows actual account owners or vehicle managers through the outer boundary.
	 *
	 * Object ownership is always rechecked inside the unit. Public token actors
	 * cannot configure maintenance; API actors also require their own-view scope.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed command payload.
	 * @param TQH_Actor $actor Captured authenticated identity.
	 * @return bool Whether guarded ownership inspection may proceed.
	 */
	public static function tqh_authorize_owner( array $payload, TQH_Actor $actor ): bool {
		return is_array( $payload ) && ( $actor->tqh_can( 'tqh_manage_vehicles' ) || ( 0 < $actor->tqh_user_id() && $actor->tqh_can( 'tqh_view_own' ) ) );
	}

	/**
	 * Requires an actual vehicle manager for archive and safety-policy changes.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed command payload.
	 * @param TQH_Actor $actor Captured identity.
	 * @return bool Whether the manager capability is present.
	 */
	public static function tqh_authorize_manager( array $payload, TQH_Actor $actor ): bool {
		return is_array( $payload ) && $actor->tqh_can( 'tqh_manage_vehicles' );
	}

	/**
	 * Allows the fixed evaluator or an authenticated object owner.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed command payload.
	 * @param TQH_Actor $actor Captured identity.
	 * @return bool Whether evaluation may enter the guard.
	 */
	public static function tqh_authorize_evaluation( array $payload, TQH_Actor $actor ): bool {
		return self::tqh_authorize_owner( $payload, $actor ) || ( 'system' === $actor->tqh_kind() && 'maintenance_evaluation' === ( $actor->tqh_context()['purpose'] ?? null ) );
	}

	/**
	 * Reads an actual active vehicle, rejecting deleted or inactive identities.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param int              $id Actual vehicle identity.
	 * @return array Active vehicle record.
	 */
	public static function tqh_vehicle( TQH_Unit_Of_Work $unit, int $id ): array {
		$vehicle = $unit->tqh_get_record( 'vehicle', TQH_Maintenance_Values::tqh_integer( $id, 1 ) );
		TQH_Data::tqh_require( null !== $vehicle && 0 === $vehicle['archived'] && 'active' === $vehicle['status'] );
		return $vehicle;
	}

	/**
	 * Enforces current actual ownership without consulting copied owner identifiers.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $vehicle Current active vehicle.
	 * @param TQH_Actor        $actor Captured identity.
	 */
	public static function tqh_assert_owner( TQH_Unit_Of_Work $unit, array $vehicle, TQH_Actor $actor ): void {
		TQH_Data::tqh_require( self::tqh_authorize_owner( array(), $actor ) );
		TQH_Vehicles::tqh_assert_owner( $unit, $vehicle, $actor );
		if ( ! $actor->tqh_can( 'tqh_manage_vehicles' ) ) {
			$customer = $unit->tqh_get_record( 'customer', $vehicle['customer_id'] );
			TQH_Data::tqh_require( null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] );
		}
	}

	/**
	 * Saves explicit thresholds with current vehicle/service revision checks.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Exact schedule payload from the contract.
	 * @param TQH_Actor        $actor Captured owner or vehicle manager.
	 * @return array Saved schedule and its current evaluated state.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Maintenance_Values::tqh_shape( $payload, array( 'id', 'revision', 'vehicle_id', 'vehicle_revision', 'service_id', 'service_revision', 'label', 'config' ) );
		foreach ( array( 'id', 'revision', 'vehicle_id', 'vehicle_revision', 'service_id', 'service_revision' ) as $key ) {
			TQH_Maintenance_Values::tqh_integer( $payload[ $key ], in_array( $key, array( 'id', 'revision' ), true ) ? 0 : 1 );
		}
		TQH_Data::tqh_require( is_array( $payload['config'] ) );
		$config  = TQH_Maintenance_Values::tqh_config( $payload['config'] );
		$label   = TQH_Maintenance_Values::tqh_text( $payload['label'], 200 );
		$vehicle = self::tqh_vehicle( $unit, $payload['vehicle_id'] );
		self::tqh_assert_owner( $unit, $vehicle, $actor );
		TQH_Data::tqh_require( $vehicle['revision'] === $payload['vehicle_revision'] );
		$service  = $unit->tqh_get_record( 'service', $payload['service_id'] );
		$existing = 0 < $payload['id'] ? $unit->tqh_get_record( 'maintenance_schedule', $payload['id'] ) : null;
		TQH_Data::tqh_require( null !== $service && 0 === $service['archived'] && 'active' === $service['status'] && 'rental' !== $service['data']['mode'] && $payload['service_revision'] === $service['revision'] );
		if ( ! $actor->tqh_can( 'tqh_manage_vehicles' ) ) {
			TQH_Data::tqh_require( TQH_Catalog::tqh_visible( $unit, $service, $actor, array( $vehicle['customer_id'] ) ) );
			TQH_Data::tqh_require( null === $existing ? ! $config['block_rentals'] : $existing['data']['config']['block_rentals'] === $config['block_rentals'] );
			// A customer cannot neutralize an existing configured safety schedule.
			TQH_Data::tqh_require( null === $existing || ! $existing['data']['config']['block_rentals'] );
			TQH_Data::tqh_require( null === $existing || $existing['customer_id'] === $vehicle['customer_id'] );
		}
		if ( null === $existing ) {
			TQH_Data::tqh_require( 0 === $payload['id'] && 0 === $payload['revision'] );
			$data = array(
				'cycle'             => 0,
				'last_completed_at' => null,
				'unresolved'        => array(),
			);
		} else {
			TQH_Data::tqh_require( 0 === $existing['archived'] && $existing['revision'] === $payload['revision'] && $existing['vehicle_id'] === $vehicle['id'] && $existing['data']['service_id'] === $service['id'] );
			$data = $existing['data'];
		}
		$data['config']           = $config;
		$data['service_id']       = $service['id'];
		$data['service_revision'] = $service['revision'];
		$record                   = array(
			'vehicle_id'  => $vehicle['id'],
			'customer_id' => $vehicle['customer_id'],
			'label'       => $label,
			'status'      => 'active',
			'data'        => $data,
		);
		if ( null !== $existing ) {
			$record['id'] = $existing['id'];
		}
		$saved = $unit->tqh_save_record( 'maintenance_schedule', $record, null === $existing ? null : $existing['revision'] );
		return array(
			'schedule' => $saved,
			'state'    => self::tqh_evaluate_in_unit( $unit, $saved, gmdate( 'Y-m-d H:i:s' ) ),
		);
	}

	/**
	 * Archives or restores a manager-owned schedule without deleting its history.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $payload Exact id, revision and archived flag.
	 * @param TQH_Actor        $actor Captured vehicle manager.
	 * @return array Saved schedule.
	 */
	public static function tqh_archive( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Maintenance_Values::tqh_shape( $payload, array( 'id', 'revision', 'archived' ) );
		TQH_Data::tqh_require( self::tqh_authorize_manager( $payload, $actor ) && is_bool( $payload['archived'] ) );
		$schedule = $unit->tqh_get_record( 'maintenance_schedule', TQH_Maintenance_Values::tqh_integer( $payload['id'], 1 ) );
		TQH_Data::tqh_require( null !== $schedule && TQH_Maintenance_Values::tqh_integer( $payload['revision'], 1 ) === $schedule['revision'] );
		self::tqh_vehicle( $unit, $schedule['vehicle_id'] );
		$saved = $unit->tqh_save_record(
			'maintenance_schedule',
			array(
				'id'       => $schedule['id'],
				'archived' => $payload['archived'] ? 1 : 0,
				'status'   => $payload['archived'] ? 'archived' : 'active',
			),
			$schedule['revision']
		);
		if ( $payload['archived'] ) {
			self::tqh_supersede( $unit, $schedule, '', 'schedule_archived' );
		}
		return $saved;
	}

	/**
	 * Reads the latest actual nonfuture immutable reading of the requested kind.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current read or write unit.
	 * @param array            $vehicle Actual current vehicle.
	 * @param string           $kind Fixed odometer or engine_hours kind.
	 * @param string           $now Strict UTC upper bound, inclusive.
	 * @return array|null Valid reading, or explicit unknown.
	 */
	public static function tqh_reading( TQH_Unit_Of_Work $unit, array $vehicle, string $kind, string $now ): ?array {
		TQH_Data::tqh_require( in_array( $kind, array( 'odometer', 'engine_hours' ), true ) );
		$upper = TQH_Maintenance_Values::tqh_instant( $now )->modify( '+1 second' )->format( 'Y-m-d H:i:s' );
		$rows  = $unit->tqh_find_records(
			'vehicle_reading',
			array(
				'vehicle_id'   => $vehicle['id'],
				'code'         => $kind,
				'status'       => 'recorded',
				'archived'     => 0,
				'start_before' => $upper,
				'order_by'     => 'start_at',
				'order'        => 'DESC',
			),
			1
		);
		if ( array() === $rows ) {
			return null;
		}
		$reading = $rows[0];
		return self::tqh_valid_reading( $reading, $vehicle, $kind, $now ) ? $reading : null;
	}

	/**
	 * Checks an actual reading's vehicle, unit, scale, quantity and measured time.
	 *
	 * @since 1.0.0
	 * @param array  $reading Actual persisted reading.
	 * @param array  $vehicle Current matching vehicle.
	 * @param string $kind Expected D02 kind.
	 * @param string $at Latest allowed UTC time.
	 * @return bool Whether this reading proves the requested fact.
	 */
	public static function tqh_valid_reading( array $reading, array $vehicle, string $kind, string $at ): bool {
		$unit   = 'odometer' === $kind ? $vehicle['data']['odometer_unit'] : 'h';
		$date   = $reading['start_at'];
		$parsed = is_string( $date ) ? DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $date, new DateTimeZone( 'UTC' ) ) : false;
		return $vehicle['id'] === $reading['vehicle_id'] && $kind === $reading['code'] && 0 === $reading['archived'] && 'recorded' === $reading['status'] && 1000 === ( $reading['data']['scale'] ?? null ) && ( $reading['data']['unit'] ?? null ) === $unit && is_int( $reading['quantity'] ) && 0 <= $reading['quantity'] && 9000000000000 >= $reading['quantity'] && is_string( $date ) && $date <= $at && false !== $parsed && $date === $parsed->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Evaluates current threshold facts without storing derived safety decisions.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current read or write unit.
	 * @param array            $schedule Actual schedule record.
	 * @param string           $now Actual current strict UTC time.
	 * @return array Current threshold facts and stable episode.
	 */
	public static function tqh_status_in_unit( TQH_Unit_Of_Work $unit, array $schedule, string $now ): array {
		$vehicle  = self::tqh_vehicle( $unit, $schedule['vehicle_id'] );
		$readings = array();
		foreach ( array(
			'odometer' => 'odometer',
			'engine'   => 'engine_hours',
		) as $key => $kind ) {
			$reading          = self::tqh_reading( $unit, $vehicle, $kind, $now );
			$readings[ $key ] = null === $reading ? null : $reading['quantity'];
		}
		$config = $schedule['data']['config'];
		if ( 0 !== $schedule['archived'] || 'active' !== $schedule['status'] ) {
			$config['enabled'] = false;
		}
		$state            = TQH_Maintenance_Values::tqh_evaluate( $config, $now, $readings );
		$state['episode'] = TQH_Maintenance_Values::tqh_episode( $schedule );
		return $state;
	}

	/**
	 * Supersedes older episodes, retaining each original row and resolution.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current write unit.
	 * @param array            $schedule Actual schedule.
	 * @param string           $keep Episode to retain, or empty for none.
	 * @param string           $reason Fixed internal reason.
	 */
	public static function tqh_supersede( TQH_Unit_Of_Work $unit, array $schedule, string $keep, string $reason ): void {
		$offset = 0;
		do {
			$rows = $unit->tqh_find_records(
				'maintenance_due',
				array(
					'parent_id' => $schedule['id'],
					'order_by'  => 'id',
					'order'     => 'ASC',
				),
				100,
				$offset
			);
			foreach ( $rows as $row ) {
				if ( $row['code'] !== $keep && in_array( $row['status'], array( 'open', 'handled', 'dismissed' ), true ) ) {
					$data                      = $row['data'];
					$data['superseded_reason'] = $reason;
					$data['superseded_at']     = gmdate( 'Y-m-d H:i:s' );
					$unit->tqh_save_record(
						'maintenance_due',
						array(
							'id'     => $row['id'],
							'status' => 'superseded',
							'data'   => $data,
						),
						$row['revision']
					);
				}
			}
			$count   = count( $rows );
			$offset += $count;
		} while ( 100 === $count );
	}

	/**
	 * Materializes at most one current episode and one owned-email intent.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current write unit.
	 * @param array            $schedule Actual schedule.
	 * @param string           $now Current UTC time.
	 * @return array Evaluated facts and current due record if any.
	 */
	public static function tqh_evaluate_in_unit( TQH_Unit_Of_Work $unit, array $schedule, string $now ): array {
		$state = self::tqh_status_in_unit( $unit, $schedule, $now );
		self::tqh_supersede( $unit, $schedule, $state['episode'], 'threshold_changed' );
		$rows = $unit->tqh_find_records(
			'maintenance_due',
			array(
				'parent_id' => $schedule['id'],
				'code'      => $state['episode'],
			),
			1
		);
		$due  = $rows[0] ?? null;
		if ( $state['upcoming'] && null === $due ) {
			$vehicle = self::tqh_vehicle( $unit, $schedule['vehicle_id'] );
			$due     = $unit->tqh_save_record(
				'maintenance_due',
				array(
					'parent_id'   => $schedule['id'],
					'vehicle_id'  => $vehicle['id'],
					'customer_id' => $vehicle['customer_id'],
					'code'        => $state['episode'],
					'label'       => $schedule['label'],
					'status'      => 'open',
					'start_at'    => $now,
					'data'        => array(
						'episode'            => $state['episode'],
						'first_observed'     => $state,
						'intent_id'          => 0,
						'clear_rental_block' => false,
					),
				)
			);
		}
		if ( null !== $due && 'open' === $due['status'] && $state['upcoming'] && $schedule['data']['config']['notify_owner'] && 0 === $due['data']['intent_id'] && 0 < $due['customer_id'] ) {
			$data              = $due['data'];
			$data['intent_id'] = tqh_notifications_enqueue(
				$unit,
				'maintenance.owner_due',
				array(
					'due_id'  => $due['id'],
					'episode' => $state['episode'],
				),
				'maintenance:owner:' . $due['id'] . ':' . $state['episode']
			);
			$due               = $unit->tqh_save_record(
				'maintenance_due',
				array(
					'id'   => $due['id'],
					'data' => $data,
				),
				$due['revision']
			);
		}
		if ( null !== $due ) {
			TQH_Domain_Notifications::tqh_changed_in_unit( $unit, 'maintenance_due', $due, 'due' );
		}
		$state['record'] = $due;
		return $state;
	}

	/**
	 * Reconciles a single schedule under the command guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $payload Exact schedule_id.
	 * @param TQH_Actor        $actor Fixed evaluator or authenticated owner.
	 * @return array Current evaluated facts.
	 */
	public static function tqh_evaluate_command( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Maintenance_Values::tqh_shape( $payload, array( 'schedule_id' ) );
		TQH_Data::tqh_require( self::tqh_authorize_evaluation( $payload, $actor ) );
		$schedule = $unit->tqh_get_record( 'maintenance_schedule', TQH_Maintenance_Values::tqh_integer( $payload['schedule_id'], 1 ) );
		TQH_Data::tqh_require( null !== $schedule );
		if ( 'system' !== $actor->tqh_kind() ) {
			$vehicle = self::tqh_vehicle( $unit, $schedule['vehicle_id'] );
			self::tqh_assert_owner( $unit, $vehicle, $actor );
			TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_vehicles' ) || $schedule['customer_id'] === $vehicle['customer_id'] );
		}
		return self::tqh_evaluate_in_unit( $unit, $schedule, gmdate( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Retains manual resolutions without fabricating a performed service.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $payload Exact due resolution contract.
	 * @param TQH_Actor        $actor Current actual owner or manager.
	 * @return array Updated due record and immutable resolution history.
	 */
	public static function tqh_resolve( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Maintenance_Values::tqh_shape( $payload, array( 'due_id', 'revision', 'action', 'note', 'clear_rental_block' ) );
		TQH_Data::tqh_require( in_array( $payload['action'], array( 'handled', 'dismissed' ), true ) && is_bool( $payload['clear_rental_block'] ) );
		$due = $unit->tqh_get_record( 'maintenance_due', TQH_Maintenance_Values::tqh_integer( $payload['due_id'], 1 ) );
		TQH_Data::tqh_require( null !== $due && TQH_Maintenance_Values::tqh_integer( $payload['revision'], 1 ) === $due['revision'] && in_array( $due['status'], array( 'open', 'handled', 'dismissed' ), true ) );
		$vehicle = self::tqh_vehicle( $unit, $due['vehicle_id'] );
		self::tqh_assert_owner( $unit, $vehicle, $actor );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_vehicles' ) || $due['customer_id'] === $vehicle['customer_id'] );
		$schedule = $unit->tqh_get_record( 'maintenance_schedule', $due['parent_id'] );
		TQH_Data::tqh_require( null !== $schedule && 0 === $schedule['archived'] && hash_equals( TQH_Maintenance_Values::tqh_episode( $schedule ), $due['code'] ) );
		TQH_Data::tqh_require( ! $payload['clear_rental_block'] || $actor->tqh_can( 'tqh_manage_vehicles' ) );
		$note                       = TQH_Maintenance_Values::tqh_text( $payload['note'], 4000, true );
		$data                       = $due['data'];
		$data['clear_rental_block'] = $data['clear_rental_block'] || $payload['clear_rental_block'];
		$history                    = $unit->tqh_save_record(
			'maintenance_history',
			array(
				'parent_id'   => $due['id'],
				'vehicle_id'  => $due['vehicle_id'],
				'customer_id' => $due['customer_id'],
				'owner_id'    => $actor->tqh_user_id(),
				'status'      => $payload['action'],
				'start_at'    => gmdate( 'Y-m-d H:i:s' ),
				'data'        => array(
					'schedule_id'        => $schedule['id'],
					'episode'            => $due['code'],
					'note'               => $note,
					'clear_rental_block' => $payload['clear_rental_block'],
				),
			)
		);
		$saved                      = $unit->tqh_save_record(
			'maintenance_due',
			array(
				'id'     => $due['id'],
				'status' => $payload['action'],
				'data'   => $data,
			),
			$due['revision']
		);
		return array(
			'due'     => $saved,
			'history' => $history,
		);
	}

	/**
	 * Computes rental safety from current schedule/readings inside the caller's guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current allocation/read unit.
	 * @param int              $vehicle_id Actual individual vehicle.
	 * @param string           $now Actual current UTC time.
	 * @return array Blocked/unknown flags and exact schedule references/reasons.
	 */
	public static function tqh_rental_block_in_unit( TQH_Unit_Of_Work $unit, int $vehicle_id, string $now ): array {
		self::tqh_vehicle( $unit, $vehicle_id );
		$result = array(
			'blocked'    => false,
			'unknown'    => false,
			'references' => array(),
			'reasons'    => array(),
		);
		$offset = 0;
		do {
			$rows = $unit->tqh_find_records(
				'maintenance_schedule',
				array(
					'vehicle_id' => $vehicle_id,
					'archived'   => 0,
					'status'     => 'active',
				),
				100,
				$offset
			);
			foreach ( $rows as $schedule ) {
				if ( ! $schedule['data']['config']['enabled'] || ! $schedule['data']['config']['block_rentals'] ) {
					continue;
				}
				$state = self::tqh_status_in_unit( $unit, $schedule, $now );
				$due   = $unit->tqh_find_records(
					'maintenance_due',
					array(
						'parent_id' => $schedule['id'],
						'code'      => $state['episode'],
					),
					1
				);
				if ( isset( $due[0] ) && in_array( $due[0]['status'], array( 'open', 'handled', 'dismissed' ), true ) && true === $due[0]['data']['clear_rental_block'] ) {
					continue;
				}
				if ( $state['due'] || $state['unknown'] ) {
					$result['blocked']      = true;
					$result['unknown']      = $result['unknown'] || $state['unknown'];
					$result['references'][] = array(
						'schedule_id' => $schedule['id'],
						'revision'    => $schedule['revision'],
						'episode'     => $state['episode'],
					);
					$result['reasons'][]    = $state['due'] ? 'maintenance_due' : 'maintenance_reading_unknown';
				}
			}
			$count   = count( $rows );
			$offset += $count;
		} while ( 100 === $count );
		return $result;
	}

	/**
	 * Applies an authenticated actual completion within the caller's existing unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Parent completion's current unit.
	 * @param int              $history_id Actual completed service history.
	 * @param int              $history_revision Exact persisted revision.
	 * @param TQH_Actor        $actor Captured actual completion identity.
	 * @return array Applied, ignored and unresolved schedule receipts.
	 */
	public static function tqh_apply_completion_in_unit( TQH_Unit_Of_Work $unit, int $history_id, int $history_revision, TQH_Actor $actor ): array {
		return TQH_Maintenance_Completion::tqh_apply( $unit, $history_id, $history_revision, $actor );
	}

	/**
	 * Supplies a scoped native-UI page from one consistent read-only snapshot.
	 *
	 * @since 1.0.0
	 * @param int       $vehicle_id Actual currently owned vehicle.
	 * @param string    $type Fixed schedule, due, history or completion record type.
	 * @param TQH_Actor $actor Captured actual viewer.
	 * @param int       $limit Optional. Page length from one through one hundred. Default 50.
	 * @param int       $offset Optional. Nonnegative page offset. Default zero.
	 * @return array|WP_Error Scoped records and total, or guarded failure.
	 */
	public static function tqh_page( int $vehicle_id, string $type, TQH_Actor $actor, int $limit = 50, int $offset = 0 ) {
		TQH_Data::tqh_require( null !== self::$tqh_plugin && in_array( $type, array( 'maintenance_schedule', 'maintenance_due', 'maintenance_history', 'maintenance_completion' ), true ) );
		TQH_Maintenance_Values::tqh_integer( $limit, 1, 100 );
		TQH_Maintenance_Values::tqh_integer( $offset );
		return self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $vehicle_id, $type, $actor, $limit, $offset ): array {
				$vehicle = self::tqh_vehicle( $unit, $vehicle_id );
				self::tqh_assert_owner( $unit, $vehicle, $actor );
				$filters = array(
					'vehicle_id' => $vehicle_id,
					'order_by'   => 'id',
					'order'      => 'DESC',
				);
				if ( ! $actor->tqh_can( 'tqh_manage_vehicles' ) ) {
					$filters['customer_id'] = $vehicle['customer_id'];
				}
				$items = $unit->tqh_find_records( $type, $filters, $limit, $offset );
				if ( 'maintenance_schedule' === $type ) {
					foreach ( $items as &$item ) {
						$item['current_state'] = self::tqh_status_in_unit( $unit, $item, gmdate( 'Y-m-d H:i:s' ) );
					}
					unset( $item );
				}
				return array(
					'items'  => $items,
					'total'  => $unit->tqh_count_records( $type, $filters ),
					'limit'  => $limit,
					'offset' => $offset,
				);
			}
		);
	}
}
