<?php
/**
 * Guarded reservation ownership, grouped writes and retained allocation history.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Mutates capacity only after a complete same-unit plan succeeds.
 *
 * @since 1.0.0
 */
final class TQH_Reservations {
	/**
	 * Reserves ordinary targets through the existing single shared writer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded write unit.
	 * @param array            $requests Canonical authorized requests.
	 * @param array            $targets Actual type/id owners.
	 * @param TQH_Actor        $actor Actual domain identity.
	 * @param string           $group Stable group key.
	 * @param string           $state Held or confirmed.
	 * @param string|null      $expires Actual hold deadline.
	 * @param array            $replacements Exact existing capacity identities/revisions.
	 * @return array Saved reservations and allocations.
	 */
	public static function tqh_reserve_in_unit( TQH_Unit_Of_Work $unit, array $requests, array $targets, TQH_Actor $actor, string $group, string $state = 'held', ?string $expires = null, array $replacements = array() ): array {
		return self::tqh_reserve( $unit, $requests, $targets, $actor, $group, $state, $expires, $replacements, null );
	}

	/**
	 * Reserves one genuine compound root with all actual component allocations.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing producer guard.
	 * @param array            $compiled Server-compiled current facts.
	 * @param array            $target Actual single booking descriptor.
	 * @param TQH_Actor        $actor Current original actor.
	 * @param string           $group Server group key.
	 * @param string           $state Held or confirmed state.
	 * @param string|null      $expires Future hold deadline or null.
	 * @param array|null       $replacement Exact existing reservation or null.
	 * @return array One reservation and every real component allocation.
	 */
	public static function tqh_reserve_compound_in_unit( TQH_Unit_Of_Work $unit, array $compiled, array $target, TQH_Actor $actor, string $group, string $state, ?string $expires, ?array $replacement = null ): array {
		TQH_Data::tqh_require( 'booking' === ( $target['type'] ?? '' ) && isset( $compiled['components'][0]['request'] ) );
		$owner = $unit->tqh_get_record( 'booking', $target['id'] );
		TQH_Data::tqh_require( null !== $owner && TQH_Data::tqh_json( $owner['data']['compound']['compiled'] ?? array() ) === TQH_Data::tqh_json( $compiled ) && $owner['start_at'] === $compiled['start_at'] && $owner['end_at'] === $compiled['end_at'] );
		$request                     = $compiled['components'][0]['request'];
		$request['start_at']         = $compiled['start_at'];
		$request['end_at']           = $compiled['end_at'];
		$request['duration_seconds'] = TQH_Resource_Promises::tqh_time( $request['end_at'] ) - TQH_Resource_Promises::tqh_time( $request['start_at'] );
		return self::tqh_reserve( $unit, array( $request ), array( $target ), $actor, $group, $state, $expires, null === $replacement ? array() : array( $replacement ), $compiled );
	}

	/**
	 * Resolves narrow assigned-booking authority from actual reciprocal records.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $record Actual booking owner or capacity reservation.
	 * @param TQH_Actor        $actor Actual current staff account.
	 * @return bool Current explicit own-booking grant and assignment.
	 */
	private static function tqh_staff_owner( TQH_Unit_Of_Work $unit, array $record, TQH_Actor $actor ): bool {
		if ( ! class_exists( 'TQH_Access', false ) ) {
			return false;
		}
		if ( 'booking' === $record['type'] ) {
			return TQH_Access::tqh_staff_booking( $unit, $record, $actor );
		}
		if ( 'capacity_reservation' !== $record['type'] || 'booking' !== ( $record['data']['owner_type'] ?? '' ) ) {
			return false;
		}
		$owner = $unit->tqh_get_record( 'booking', $record['parent_id'] );
		return null !== $owner && ( $owner['data']['capacity_reservation_id'] ?? 0 ) === $record['id'] && $owner['customer_id'] === $record['customer_id'] && $owner['vehicle_id'] === $record['vehicle_id'] && TQH_Access::tqh_staff_booking( $unit, $owner, $actor );
	}

	/**
	 * Binds management authority to the actual booking or rental producer type.
	 *
	 * @since 1.0.0
	 * @param array     $record Actual owner or capacity record.
	 * @param TQH_Actor $actor Actual captured management identity.
	 * @return bool Producer-specific management permission.
	 */
	private static function tqh_manager_owner( array $record, TQH_Actor $actor ): bool {
		$type = 'capacity_reservation' === $record['type'] ? ( $record['data']['owner_type'] ?? '' ) : $record['type'];
		return ( 'booking' === $type && $actor->tqh_can( 'tqh_manage_bookings' ) ) || ( 'rental' === $type && $actor->tqh_can( 'tqh_manage_rentals' ) );
	}

	/**
	 * Trusted actual producer expiry consumers, registered outside units.
	 *
	 * @var array
	 */
	private static array $tqh_expiry_consumers = array();

	/**
	 * Retains one trusted expiry consumer per actual producer outside units.
	 *
	 * @since 1.0.0
	 * @param string   $type Actual booking, rental or cart_item producer.
	 * @param callable $consumer Same-unit saved-capacity and actor callback.
	 * @return void
	 * @throws InvalidArgumentException For unsupported or duplicate producers.
	 */
	public static function tqh_register_expiry_consumer( string $type, callable $consumer ): void {
		if ( ! in_array( $type, array( 'booking', 'rental', 'cart_item' ), true ) || isset( self::$tqh_expiry_consumers[ $type ] ) ) {
			throw new InvalidArgumentException( 'Register one expiry consumer for an actual supported producer.' );
		}
		self::$tqh_expiry_consumers[ $type ] = $consumer;
	}

	/**
	 * Registers bounded expiration; customer mutations use domain-owned callers.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared dispatcher.
	 * @return void
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'reservations.expire', array( __CLASS__, 'tqh_expire' ), array( __CLASS__, 'tqh_authorize_expiry' ) );
	}

	/**
	 * Requires the explicit internal expiration purpose or actual management.
	 *
	 * @since 1.0.0
	 * @param array     $payload Empty fixed command input.
	 * @param TQH_Actor $actor Actual captured actor.
	 * @return bool Whether this actor can run bounded expiration.
	 */
	public static function tqh_authorize_expiry( array $payload, TQH_Actor $actor ): bool {
		return array() === $payload && ( $actor->tqh_can( 'tqh_manage_bookings' ) || ( 'system' === $actor->tqh_kind() && 'reservations.expire' === ( $actor->tqh_context()['purpose'] ?? '' ) ) );
	}

	/**
	 * Allocates or replaces the entire group after current ownership and planning.
	 *
	 * This internal API accepts server-produced quote availability requests.
	 * Domain callers validate/consume their quotes and financial requirements
	 * in the same command. No browser route accepts these requests directly.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded write unit.
	 * @param array            $requests Canonical authorized availability requests.
	 * @param array            $targets Actual owner descriptors: type, id.
	 * @param TQH_Actor        $actor Actual domain actor.
	 * @param string           $group Stable server-generated group key.
	 * @param string           $state Initial held or confirmed state.
	 * @param string|null      $expires Optional. Required future deadline for held.
	 * @param array            $replacements Optional. Matching id/revision per request.
	 * @param array|null       $compound Trusted compound compiler facts, or ordinary requests.
	 * @return array Saved capacity owner records and allocation rows.
	 */
	private static function tqh_reserve( TQH_Unit_Of_Work $unit, array $requests, array $targets, TQH_Actor $actor, string $group, string $state, ?string $expires, array $replacements, ?array $compound ): array {
		TQH_Data::tqh_key( $group );
		TQH_Data::tqh_require( array_is_list( $targets ) && count( $targets ) === count( $requests ) && in_array( $state, array( 'held', 'confirmed' ), true ) && ( array() === $replacements || ( array_is_list( $replacements ) && count( $replacements ) === count( $requests ) ) ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		if ( 'held' === $state ) {
			TQH_Data::tqh_require( null !== $expires && $expires > $now );
			TQH_Data::tqh_date( $expires );
			TQH_Data::tqh_require( 1800 >= TQH_Resource_Promises::tqh_time( $expires ) - TQH_Resource_Promises::tqh_time( $now ) );
		} else {
			TQH_Data::tqh_require( null === $expires );
		}
		$target_keys = array();
		$owners      = array();
		$previous    = array();
		$ignore      = array();
		foreach ( $targets as $index => $target ) {
			TQH_Data::tqh_require( is_array( $target ) && 2 === count( $target ) && in_array( $target['type'] ?? '', array( 'booking', 'rental', 'cart_item' ), true ) && is_int( $target['id'] ?? null ) && 0 < $target['id'] );
			$target_key = $target['type'] . ':' . $target['id'];
			TQH_Data::tqh_require( ! isset( $target_keys[ $target_key ] ) );
			$target_keys[ $target_key ] = true;
			$owner                      = $unit->tqh_get_record( $target['type'], $target['id'] );
			TQH_Data::tqh_require( null !== $owner && 0 === $owner['archived'] && ! in_array( $owner['status'], array( 'canceled', 'completed', 'returned', 'expired' ), true ) );
			TQH_Data::tqh_require( null !== $compound || ! is_array( $owner['data']['compound'] ?? null ) );
			self::tqh_require_owner( $unit, $owner, $actor );
			$request = $requests[ $index ];
			TQH_Data::tqh_require( $owner['customer_id'] === $request['customer_id'] && $owner['vehicle_id'] === $request['vehicle_id'] && $owner['location_id'] === $request['location_id'] && ( $owner['data']['service_id'] ?? null ) === $request['service_id'] && ( 'cart_item' === $target['type'] || ( 'rental' === $target['type'] ) === ( 'rental' === $request['mode'] ) ) );
			$owners[] = $owner;
			if ( array() !== $replacements ) {
				$replacement = $replacements[ $index ];
				TQH_Data::tqh_require( is_array( $replacement ) && 2 === count( $replacement ) && is_int( $replacement['id'] ?? null ) && 0 < $replacement['id'] && is_int( $replacement['revision'] ?? null ) );
				$old = $unit->tqh_get_record( 'capacity_reservation', $replacement['id'] );
				TQH_Data::tqh_require( null !== $old && $old['revision'] === $replacement['revision'] && 0 === $old['archived'] && $old['parent_id'] === $owner['id'] && ( $old['data']['owner_type'] ?? '' ) === $target['type'] && in_array( $old['status'], array( 'held', 'confirmed' ), true ) && self::tqh_replacement_state( $unit, $owner, $old, $state ) );
				self::tqh_require_owner( $unit, $old, $actor );
				if ( 'held' === $old['status'] && ( $old['data']['expires_at'] ?? '' ) <= $now ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_reservation_expired', TQH_Guarded_Messages::tqh_get( 'This reservation hold expired. Choose available capacity again.', 'torqueharbor' ) );
				}
				TQH_Data::tqh_require( ! in_array( $old['id'], $ignore, true ) );
				$ignore[]           = $old['id'];
				$previous[ $index ] = $old;
			}
		}
		foreach ( $owners as $index => $owner ) {
			$offset = 0;
			do {
				$page = $unit->tqh_find_records(
					'capacity_reservation',
					array(
						'parent_id' => $owner['id'],
						'archived'  => 0,
						'status'    => array( 'held', 'confirmed', 'started' ),
					),
					500,
					$offset
				);
				foreach ( $page as $existing ) {
					if ( ( $existing['data']['owner_type'] ?? '' ) !== $targets[ $index ]['type'] || in_array( $existing['id'], $ignore, true ) ) {
						continue;
					}
					$elapsed = 'held' === $existing['status'] && is_string( $existing['data']['expires_at'] ?? null ) && '' !== $existing['data']['expires_at'] && $existing['data']['expires_at'] <= $now;
					if ( ! $elapsed ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_reservation_existing', TQH_Guarded_Messages::tqh_get( 'Replace the existing reservation instead of reserving this item twice.', 'torqueharbor' ) );
					}
				}
				$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
				$more   = 500 === count( $page );
			} while ( $more );
		}
		$plan = null === $compound ? TQH_Availability_Planner::tqh_plan( $unit, $requests, $now, $ignore ) : TQH_Availability_Planner::tqh_plan_compound( $unit, $compound, $now, $ignore );
		if ( 'available' !== $plan['state'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_reservation_capacity', $plan['reason'], array( 'status' => 409 ) );
		}
		$saved = array();
		foreach ( $requests as $index => $request ) {
			$owner       = $owners[ $index ];
			$assignments = array();
			foreach ( $plan['allocations'] as $planned ) {
				if ( $planned['request_index'] === $index ) {
					unset( $planned['request_index'] );
					$assignments[] = $planned;
				}
			}
			$values = array(
				'parent_id'   => $owner['id'],
				'owner_id'    => $owner['owner_id'],
				'customer_id' => $request['customer_id'],
				'vehicle_id'  => $request['vehicle_id'],
				'location_id' => $request['location_id'],
				'label'       => $owner['label'],
				'status'      => $state,
				'start_at'    => $request['start_at'],
				'end_at'      => $request['end_at'],
				'data'        => array(
					'owner_type'        => $targets[ $index ]['type'],
					'actor_digest'      => $actor->tqh_identity(),
					'service_id'        => $request['service_id'],
					'service_revision'  => $request['service_revision'],
					'mode'              => $request['mode'],
					'participant_count' => $request['participant_count'],
					'group_key'         => $group,
					'request'           => $request,
					'assignments'       => $assignments,
					'expires_at'        => $expires,
					'references'        => $plan['references'],
				),
			);
			if ( null !== $compound ) {
				$values['data']['compound']             = $compound;
				$values['data']['compound_allocations'] = $plan['compound_allocations'];
			}
			$revision = null;
			if ( isset( $previous[ $index ] ) ) {
				$values['id'] = $previous[ $index ]['id'];
				$revision     = $previous[ $index ]['revision'];
				self::tqh_allocation_state( $unit, $values['id'], 'released' );
			}
			$saved[] = $unit->tqh_save_record( 'capacity_reservation', $values, $revision );
		}
		$allocations = array();
		foreach ( $plan['allocations'] as $allocation ) {
			$index = $allocation['request_index'];
			unset( $allocation['request_index'] );
			$allocation['record_id']  = $saved[ $index ]['id'];
			$allocation['group_key']  = $group;
			$allocation['state']      = $state;
			$allocation['expires_at'] = $expires;
			$allocations[]            = $unit->tqh_save_allocation( $allocation );
		}
		foreach ( $saved as $reservation ) {
			$unit->tqh_enqueue(
				'reservation.changed',
				array(
					'id'       => $reservation['id'],
					'revision' => $reservation['revision'],
					'state'    => $state,
				),
				'reservation:' . $reservation['id'] . ':' . $reservation['revision']
			);
		}
		return array(
			'reservations' => $saved,
			'allocations'  => $allocations,
		);
	}

	/**
	 * Allows a repriced booking to derive occupancy from its actual new balance.
	 *
	 * Ordinary replacement calls retain the prior state. Only the active actual
	 * booking producer's same-unit repricing may change held/confirmed state.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing producer guard.
	 * @param array            $owner Actual saved replacement target.
	 * @param array            $old Current reciprocal capacity reservation.
	 * @param string           $state Requested new held/confirmed state.
	 * @return bool Whether the replacement state matches actual domain facts.
	 */
	private static function tqh_replacement_state( TQH_Unit_Of_Work $unit, array $owner, array $old, string $state ): bool {
		if ( $old['status'] === $state ) {
			return true;
		}
		if ( ! in_array( $owner['type'], array( 'booking', 'rental' ), true ) || true !== ( $owner['data']['rescheduling'] ?? false ) || ( $owner['data']['capacity_reservation_id'] ?? 0 ) !== $old['id'] || ! class_exists( 'TQH_Finance', false ) ) {
			return false;
		}
		$account = $unit->tqh_get_record( 'financial_account', $owner['data']['financial_account_id'] );
		if ( null === $account || $owner['type'] !== $account['data']['target_type'] || $account['parent_id'] !== $owner['id'] || $account['data']['quote_id'] !== $owner['data']['quote_id'] ) {
			return false;
		}
		$balance  = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
		$expected = 'approved' === $owner['data']['approval'] && 0 === $balance['prepayment_due_minor'] ? 'confirmed' : 'held';
		return $state === $expected;
	}

	/**
	 * Requires actual management, account ownership or verified guest identity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual current guarded unit.
	 * @param array            $record Actual current owner or capacity record.
	 * @param TQH_Actor        $actor Actual domain actor.
	 * @return void
	 */
	private static function tqh_require_owner( TQH_Unit_Of_Work $unit, array $record, TQH_Actor $actor ): void {
		$manager  = self::tqh_manager_owner( $record, $actor ) || self::tqh_staff_owner( $unit, $record, $actor );
		$customer = 0 < $record['customer_id'] ? $unit->tqh_get_record( 'customer', $record['customer_id'] ) : null;
		$account  = 0 < $record['customer_id'] ? ( null !== $customer && TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) : ( 0 < $actor->tqh_user_id() && $record['owner_id'] === $actor->tqh_user_id() );
		$guest    = 0 === $record['customer_id'] && 'public' === $actor->tqh_kind() && '' !== ( $actor->tqh_context()['fingerprint'] ?? '' ) && isset( $record['data']['actor_digest'] ) && is_string( $record['data']['actor_digest'] ) && hash_equals( $record['data']['actor_digest'], $actor->tqh_identity() );
		if ( ! $manager && ! $account && ! $guest ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_reservation_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change this reservation.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
	}

	/**
	 * Retains all old allocation rows while changing only their occupying state.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param int              $id Actual capacity owner.
	 * @param string           $state Fixed destination state.
	 * @return void
	 */
	private static function tqh_allocation_state( TQH_Unit_Of_Work $unit, int $id, string $state ): void {
		$offset = 0;
		do {
			$page = $unit->tqh_find_allocations( array( 'record_id' => $id ), 500, $offset );
			foreach ( $page as $allocation ) {
				if ( ! in_array( $allocation['state'], array( 'released', 'canceled', 'expired' ), true ) ) {
					$values               = array_intersect_key( $allocation, array_fill_keys( array( 'id', 'record_id', 'resource_type', 'resource_id', 'group_key', 'start_at', 'end_at', 'units', 'state', 'expires_at' ), true ) );
					$values['state']      = $state;
					$values['expires_at'] = null;
					$unit->tqh_save_allocation( $values, $allocation['revision'] );
				}
			}
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
			$more   = 500 === count( $page );
		} while ( $more );
	}

	/**
	 * Releases capacity or advances a live hold using actual owner authority.
	 *
	 * Domain callers perform their payment/booking state changes in this unit.
	 * An expired hold never becomes confirmed just because payment arrived late.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param int              $id Actual capacity reservation.
	 * @param int              $revision Exact current revision.
	 * @param string           $state Confirmed, started or released.
	 * @param TQH_Actor        $actor Actual domain actor.
	 * @return array Saved reservation.
	 */
	public static function tqh_transition_in_unit( TQH_Unit_Of_Work $unit, int $id, int $revision, string $state, TQH_Actor $actor ): array {
		$record = $unit->tqh_get_record( 'capacity_reservation', $id );
		TQH_Data::tqh_require( null !== $record && 0 === $record['archived'] && $revision === $record['revision'] );
		$financial_confirmation = 'confirmed' === $state && 'system' === $actor->tqh_kind() && ( ( 'bookings.finance' === ( $actor->tqh_context()['purpose'] ?? '' ) && 'booking' === ( $record['data']['owner_type'] ?? '' ) ) || ( 'rentals.finance' === ( $actor->tqh_context()['purpose'] ?? '' ) && 'rental' === ( $record['data']['owner_type'] ?? '' ) ) );
		$signed_cancellation    = 'released' === $state && class_exists( 'TQH_Booking_Action_Links', false ) && TQH_Booking_Action_Links::tqh_can_release( $unit, $record, $actor );
		if ( ! $financial_confirmation && ! $signed_cancellation ) {
			self::tqh_require_owner( $unit, $record, $actor );
		}
		TQH_Data::tqh_require( in_array( $state, array( 'confirmed', 'started', 'released' ), true ) );
		if ( 'confirmed' === $state ) {
			TQH_Data::tqh_require( 'held' === $record['status'] && is_string( $record['data']['expires_at'] ?? null ) && $record['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) );
		} elseif ( 'started' === $state ) {
			TQH_Data::tqh_require( 'confirmed' === $record['status'] && ( self::tqh_manager_owner( $record, $actor ) || self::tqh_staff_owner( $unit, $record, $actor ) ) );
		} else {
			TQH_Data::tqh_require( in_array( $record['status'], array( 'held', 'confirmed', 'started' ), true ) );
		}
		self::tqh_allocation_state( $unit, $id, $state );
		$data                      = $record['data'];
		$data['expires_at']        = null;
		$data['last_actor_digest'] = $actor->tqh_identity();
		$saved                     = $unit->tqh_save_record(
			'capacity_reservation',
			array(
				'id'     => $id,
				'status' => $state,
				'data'   => $data,
			),
			$revision
		);
		$unit->tqh_enqueue(
			'reservation.changed',
			array(
				'id'       => $saved['id'],
				'revision' => $saved['revision'],
				'state'    => $state,
			),
			'reservation:' . $saved['id'] . ':' . $saved['revision']
		);
		return $saved;
	}

	/**
	 * Expires a bounded current set under the same scheduler guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Empty command input.
	 * @param TQH_Actor        $actor Explicit internal or management actor.
	 * @return array Actual changed count and safe unresolved legacy count.
	 */
	public static function tqh_expire( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( self::tqh_authorize_expiry( $payload, $actor ) );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$rows   = $unit->tqh_find_allocations(
			array(
				'state'          => 'held',
				'expires_before' => $now,
			),
			500
		);
		$owners = array();
		foreach ( $rows as $row ) {
			$owners[ $row['record_id'] ] = true;
			$values                      = array_intersect_key( $row, array_fill_keys( array( 'id', 'record_id', 'resource_type', 'resource_id', 'group_key', 'start_at', 'end_at', 'units', 'state', 'expires_at' ), true ) );
			$values['state']             = 'expired';
			$unit->tqh_save_allocation( $values, $row['revision'] );
		}
		$changed    = 0;
		$unresolved = 0;
		foreach ( array_keys( $owners ) as $id ) {
			$record = $unit->tqh_get_record( 'capacity_reservation', $id );
			if ( null === $record || 'held' !== $record['status'] || ! is_string( $record['data']['expires_at'] ?? null ) || $record['data']['expires_at'] > $now ) {
				++$unresolved;
				continue;
			}
			$offset    = 0;
			$occupying = false;
			do {
				$page = $unit->tqh_find_allocations( array( 'record_id' => $id ), 500, $offset );
				foreach ( $page as $allocation ) {
					if ( ! in_array( $allocation['state'], array( 'released', 'canceled', 'expired' ), true ) ) {
						$occupying = true;
					}
				}
				$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
				$more   = 500 === count( $page );
			} while ( $more && ! $occupying );
			if ( $occupying ) {
				++$unresolved;
				continue;
			}
			$data               = $record['data'];
			$data['expired_at'] = $now;
			$saved              = $unit->tqh_save_record(
				'capacity_reservation',
				array(
					'id'     => $record['id'],
					'status' => 'expired',
					'data'   => $data,
				),
				$record['revision']
			);
			$unit->tqh_enqueue(
				'reservation.changed',
				array(
					'id'       => $saved['id'],
					'revision' => $saved['revision'],
					'state'    => 'expired',
				),
				'reservation:' . $saved['id'] . ':' . $saved['revision']
			);
			$consumer = self::$tqh_expiry_consumers[ $saved['data']['owner_type'] ?? '' ] ?? null;
			if ( null !== $consumer ) {
				$consumer( $unit, $saved, $actor );
			}
			++$changed;
		}
		return array(
			'changed'             => $changed,
			'expired_allocations' => count( $rows ),
			'unresolved'          => $unresolved,
		);
	}
}
