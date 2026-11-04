<?php
/**
 * Explicit booking approval, cancellation and operational transitions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies actual authority, cutoffs and reservation transitions in one guard.
 *
 * @since 1.0.0
 */
final class TQH_Booking_Lifecycle {
	/**
	 * Registers the fixed supported operational commands.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared guarded dispatcher.
	 * @return void
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$manager = static fn( array $payload, TQH_Actor $actor ): bool => $actor->tqh_can( 'tqh_manage_bookings' ) || $actor->tqh_can( 'tqh_manage_own_bookings' );
		$bus->tqh_register( 'bookings.decision', array( __CLASS__, 'tqh_decision' ), $manager );
		$bus->tqh_register( 'bookings.cancel', array( __CLASS__, 'tqh_cancel' ), array( 'TQH_Bookings', 'tqh_authorize' ) );
		foreach ( array( 'start', 'no_show', 'complete' ) as $action ) {
			$bus->tqh_register( 'bookings.' . $action, static fn( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array => self::tqh_operate( $unit, $payload, $actor, $action ), $manager );
		}
	}

	/**
	 * Records an actual staff approval or rejection, separate from funds.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Exact type/id/revision, decision and reason.
	 * @param TQH_Actor        $actor Actual permitted staff identity.
	 * @return array Current authorized projection.
	 */
	public static function tqh_decision( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'type', 'id', 'revision', 'decision', 'reason' ) );
		TQH_Data::tqh_require( in_array( $payload['decision'], array( 'approved', 'rejected' ), true ) );
		$record = self::tqh_current( $unit, $payload, $actor );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_bookings' ) || TQH_Access::tqh_staff_booking( $unit, $record, $actor ) );
		TQH_Data::tqh_require( in_array( $record['status'], array( 'requested', 'scheduled' ), true ) && 'pending' === $record['data']['approval'] );
		$reason = self::tqh_reason( $payload['reason'] );
		if ( 'booking' === $record['type'] ) {
			$capacity = self::tqh_capacity( $unit, $record );
			TQH_Data::tqh_require( in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) && ( 'held' !== $capacity['status'] || $capacity['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) ) );
			if ( 'rejected' === $payload['decision'] ) {
				TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'released', $actor );
			}
		}
		$data             = $record['data'];
		$data['approval'] = $payload['decision'];
		if ( 'rejected' === $payload['decision'] ) {
			$data['occupancy'] = 'booking' === $record['type'] ? 'released' : 'none';
		}
		$record = $unit->tqh_save_record(
			$record['type'],
			array(
				'id'     => $record['id'],
				'status' => 'rejected' === $payload['decision'] ? 'rejected' : $record['status'],
				'data'   => $data,
			),
			$record['revision']
		);
		TQH_Bookings::tqh_event( $unit, $record['type'], $record, $payload['decision'], $actor, array( 'reason' => $reason ) );
		if ( 'approved' === $payload['decision'] && 'booking' === $record['type'] ) {
			$account = $unit->tqh_get_record( 'financial_account', $record['data']['financial_account_id'] );
			TQH_Data::tqh_require( null !== $account && 'booking' === $account['data']['target_type'] && $account['parent_id'] === $record['id'] );
			TQH_Bookings::tqh_finance_changed_in_unit( $unit, $account, $actor );
			$record = $unit->tqh_get_record( 'booking', $record['id'] );
		}
		return TQH_Bookings::tqh_projection( $unit, $record );
	}

	/**
	 * Cancels only a current owned request or booking within its actual cutoff.
	 *
	 * Charges, collected funds and security remain true financial facts. Refunds
	 * require their separately authorized commands; cancellation invents none.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Exact type/id/revision and reason.
	 * @param TQH_Actor        $actor Actual customer or permitted staff identity.
	 * @return array Current canceled projection.
	 */
	public static function tqh_cancel( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'type', 'id', 'revision', 'reason' ) );
		$record = self::tqh_current( $unit, $payload, $actor );
		return self::tqh_cancel_record( $unit, $record, $payload['reason'], $actor );
	}

	/**
	 * Cancels only the exact current target validated by its signed bearer handler.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded writable unit.
	 * @param array            $payload Exact signed link id, token and operation.
	 * @param TQH_Actor        $actor Current account or unprivileged browser identity.
	 * @return array Current canceled projection.
	 */
	public static function tqh_cancel_from_link( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$current = TQH_Booking_Action_Links::tqh_cancel_context( $unit, $payload, $actor );
		return self::tqh_cancel_record( $unit, $current['record'], TQH_Guarded_Messages::tqh_get( 'Confirmed through the signed booking action link.', 'torqueharbor' ), $current['actor'] );
	}

	/**
	 * Applies unchanged cancellation rules after exact entry-point authorization.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded writable unit.
	 * @param array            $record Actual current authorized target.
	 * @param mixed            $reason_value Bounded cancellation reason.
	 * @param TQH_Actor        $actor Actual authorized customer or staff actor.
	 * @return array Current canceled projection.
	 */
	private static function tqh_cancel_record( TQH_Unit_Of_Work $unit, array $record, mixed $reason_value, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( in_array( $record['status'], array( 'requested', 'scheduled' ), true ) );
		if ( ! TQH_Access::tqh_staff_booking( $unit, $record, $actor ) ) {
			self::tqh_cutoff( $record, $actor, 'cancel_cutoff_seconds' );
		}
		$reason = self::tqh_reason( $reason_value );
		$data   = $record['data'];
		if ( 'booking' === $record['type'] ) {
			$capacity = self::tqh_capacity( $unit, $record );
			TQH_Data::tqh_require( in_array( $capacity['status'], array( 'held', 'confirmed', 'expired' ), true ) );
			if ( 'expired' !== $capacity['status'] ) {
				TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'released', $actor );
			}
			$data['occupancy'] = 'expired' === $capacity['status'] ? 'expired' : 'released';
		}
		$data['canceled_at'] = gmdate( 'Y-m-d H:i:s' );
		$record              = $unit->tqh_save_record(
			$record['type'],
			array(
				'id'     => $record['id'],
				'status' => 'canceled',
				'data'   => $data,
			),
			$record['revision']
		);
		TQH_Bookings::tqh_event( $unit, $record['type'], $record, 'canceled', $actor, array( 'reason' => $reason ) );
		return TQH_Bookings::tqh_projection( $unit, $record );
	}

	/**
	 * Starts, records a no-show or completes an actual operational booking.
	 *
	 * Appointment completion does not fabricate performed work, a repair report,
	 * warranty or a maintenance service-history fact. D07 owns those outcomes.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Exact id/revision and reason.
	 * @param TQH_Actor        $actor Actual booking manager.
	 * @param string           $action Fixed registered operation.
	 * @return array Current operational projection.
	 */
	public static function tqh_operate( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor, string $action ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'reason' ) );
		TQH_Data::tqh_require( in_array( $action, array( 'start', 'no_show', 'complete' ), true ) );
		$record = self::tqh_current( $unit, array_merge( $payload, array( 'type' => 'booking' ) ), $actor );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_bookings' ) || TQH_Access::tqh_staff_booking( $unit, $record, $actor ) );
		$reason   = self::tqh_reason( $payload['reason'] );
		$capacity = self::tqh_capacity( $unit, $record );
		$data     = $record['data'];
		if ( 'start' === $action ) {
			TQH_Data::tqh_require( 'scheduled' === $record['status'] && 'approved' === $data['approval'] && 'confirmed' === $capacity['status'] );
			$balance = TQH_Finance::tqh_balance_in_unit( $unit, $data['financial_account_id'] );
			TQH_Data::tqh_require( 0 === $balance['prepayment_due_minor'] );
			TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'started', $actor );
			$status             = 'in_progress';
			$data['occupancy']  = 'started';
			$data['started_at'] = gmdate( 'Y-m-d H:i:s' );
		} elseif ( 'no_show' === $action ) {
			TQH_Data::tqh_require( 'scheduled' === $record['status'] && $record['start_at'] <= gmdate( 'Y-m-d H:i:s' ) && in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) );
			TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'released', $actor );
			$status             = 'no_show';
			$data['occupancy']  = 'released';
			$data['no_show_at'] = gmdate( 'Y-m-d H:i:s' );
		} else {
			TQH_Data::tqh_require( 'in_progress' === $record['status'] && 'started' === $capacity['status'] );
			TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'released', $actor );
			$status               = 'completed';
			$data['occupancy']    = 'released';
			$data['completed_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		$record = $unit->tqh_save_record(
			'booking',
			array(
				'id'     => $record['id'],
				'status' => $status,
				'data'   => $data,
			),
			$record['revision']
		);
		TQH_Bookings::tqh_event( $unit, 'booking', $record, $action, $actor, array( 'reason' => $reason ) );
		return TQH_Bookings::tqh_projection( $unit, $record );
	}

	/**
	 * Resolves actual current revision and the current customer's ownership.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $payload Typed record type/id/revision.
	 * @param TQH_Actor        $actor Trusted current actor.
	 * @return array Authorized exact current record.
	 */
	private static function tqh_current( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( is_string( $payload['type'] ) );
		$record = TQH_Bookings::tqh_access( $unit, $payload['type'], TQH_Bookings::tqh_id( $payload['id'] ), $actor );
		TQH_Data::tqh_require( TQH_Bookings::tqh_id( $payload['revision'] ) === $record['revision'] );
		return $record;
	}

	/**
	 * Requires the actual reciprocal capacity owner and vehicle/customer binding.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $record Actual current booking.
	 * @return array Actual matching current capacity record.
	 */
	public static function tqh_capacity( TQH_Unit_Of_Work $unit, array $record ): array {
		$capacity = $unit->tqh_get_record( 'capacity_reservation', TQH_Bookings::tqh_id( $record['data']['capacity_reservation_id'] ) );
		TQH_Data::tqh_require( null !== $capacity && $capacity['parent_id'] === $record['id'] && 'booking' === $capacity['data']['owner_type'] && $capacity['customer_id'] === $record['customer_id'] && $capacity['vehicle_id'] === $record['vehicle_id'] );
		return $capacity;
	}

	/**
	 * Applies the saved customer cutoff while permitting an audited staff action.
	 *
	 * @since 1.0.0
	 * @param array     $record Actual current booking or unscheduled request.
	 * @param TQH_Actor $actor Trusted actor.
	 * @param string    $key Fixed cutoff policy key.
	 * @return void
	 */
	public static function tqh_cutoff( array $record, TQH_Actor $actor, string $key ): void {
		TQH_Data::tqh_require( in_array( $key, array( 'cancel_cutoff_seconds', 'reschedule_cutoff_seconds' ), true ) );
		if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) && null !== $record['start_at'] ) {
			$deadline = TQH_Resource_Promises::tqh_time( $record['start_at'] ) - $record['data']['policy'][ $key ];
			if ( time() >= $deadline ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_booking_cutoff', TQH_Guarded_Messages::tqh_get( 'The customer change cutoff has passed. Contact the business for assistance.', 'torqueharbor' ), array( 'status' => 409 ) );
			}
		}
	}

	/**
	 * Validates and cleans a bounded plain operational reason without callbacks.
	 *
	 * @since 1.0.0
	 * @param mixed $value Typed user-supplied reason.
	 * @return string Safe retained plain text.
	 */
	public static function tqh_reason( mixed $value ): string {
		TQH_Data::tqh_require( is_string( $value ) && 2000 >= strlen( $value ) );
		return TQH_Guarded_Text::tqh_plain( $value, true );
	}
}
