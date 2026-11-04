<?php
/**
 * Typed booking approval, payment, cutoff and customer-limit defaults.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores one explicit server-owned booking policy and immutable booking copies.
 *
 * @since 1.0.0
 */
final class TQH_Booking_Policy {
	/**
	 * Returns real customer-facing choices for the native policy form.
	 *
	 * @since 1.0.0
	 * @return array Fixed policy fields.
	 */
	public static function tqh_fields(): array {
		return array(
			'email_verification'        => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Verify customer contact details', 'torqueharbor' ), array( 'always', 'changed' ), 'changed' ),
			'default_approval'          => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Default booking approval', 'torqueharbor' ), array( 'approved', 'pending' ), 'approved' ),
			'hold_seconds'              => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Temporary reservation hold in seconds', 'torqueharbor' ), 900, 1800, 60 ),
			'cancel_cutoff_seconds'     => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Customer cancellation cutoff before the appointment in seconds', 'torqueharbor' ), 0, 31536000 ),
			'reschedule_cutoff_seconds' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Customer rescheduling cutoff before the appointment in seconds', 'torqueharbor' ), 0, 31536000 ),
			'customer_limit_count'      => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Maximum bookings per customer; zero is unlimited', 'torqueharbor' ), 0, 10000 ),
			'customer_limit_period'     => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Customer booking limit period', 'torqueharbor' ), array( 'day', 'week', 'month' ), 'day' ),
			'customer_limit_basis'      => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Count bookings by', 'torqueharbor' ), array( 'creation', 'appointment' ), 'appointment' ),
			'payment_mode'              => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Booking payment method', 'torqueharbor' ), array( 'offline', 'online' ), 'offline' ),
			'prepayment_kind'           => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Required prepayment', 'torqueharbor' ), array( 'none', 'fixed', 'percent' ), 'none' ),
			'prepayment_currency'       => TQH_Catalog_Definitions::tqh_currency_field(),
			'prepayment_value'          => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Required prepayment value; minor units or basis points', 'torqueharbor' ), 0, TQH_Money::TQH_MAX_AMOUNT ),
			'allow_tips'                => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Allow an optional customer tip', 'torqueharbor' ) ),
		);
	}

	/**
	 * Reads the current persisted default or the same safe offline defaults.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Caller-owned current unit.
	 * @return array Record identity and complete validated policy data.
	 */
	public static function tqh_current( TQH_Unit_Of_Work $unit ): array {
		$rows = $unit->tqh_find_records(
			'booking_policy',
			array(
				'code'     => 'default',
				'archived' => 0,
			),
			2
		);
		TQH_Data::tqh_require( 2 > count( $rows ) );
		return array() === $rows ? array(
			'id'       => 0,
			'revision' => 0,
			'data'     => TQH_Catalog_Values::tqh_validate( array(), self::tqh_fields() ),
		) : array_merge( $rows[0], array( 'data' => TQH_Catalog_Values::tqh_validate( $rows[0]['data'], self::tqh_fields() ) ) );
	}

	/**
	 * Projects the actual saved checkout policy using shared exact money rules.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $pricing Authoritative current quote pricing.
	 * @param array|null       $booking Optional. Actual rescheduled booking with its saved policy.
	 * @param array            $discount_binding Optional. Current customer-specific terms. Default empty.
	 * @return array Actual immutable review policy and required prepayment.
	 */
	public static function tqh_checkout( TQH_Unit_Of_Work $unit, array $pricing, ?array $booking = null, array $discount_binding = array() ): array {
		$record = null === $booking ? self::tqh_current( $unit ) : array(
			'id'       => $booking['data']['policy_id'],
			'revision' => $booking['data']['policy_revision'],
			'data'     => TQH_Catalog_Values::tqh_validate( $booking['data']['policy'], self::tqh_fields() ),
		);
		$policy = null === $booking ? TQH_Quote_Discounts::tqh_policy( $record['data'], $discount_binding ) : $record['data'];
		if ( 'fixed' === $policy['prepayment_kind'] && $policy['prepayment_currency'] !== $pricing['currency'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_booking_prepayment_currency', TQH_Guarded_Messages::tqh_get( 'The configured fixed prepayment uses another currency. Please contact the business before booking this service.', 'torqueharbor' ) );
		}
		$money = TQH_Financial_State::tqh_policy(
			array(
				'payment_mode'     => $policy['payment_mode'],
				'prepayment_kind'  => $policy['prepayment_kind'],
				'prepayment_value' => $policy['prepayment_value'],
				'tip_minor'        => 0,
			),
			$pricing['known_charges']['gross_minor']
		);
		return array(
			'policy_id'        => $record['id'],
			'policy_revision'  => $record['revision'],
			'payment_mode'     => $policy['payment_mode'],
			'invoice_days'     => $discount_binding['fleet']['invoice_days'] ?? 0,
			'default_approval' => $policy['default_approval'],
			'prepayment_minor' => $money['prepayment_minor'],
			'allow_tips'       => $policy['allow_tips'],
			'hold_seconds'     => $policy['hold_seconds'],
		);
	}

	/**
	 * Binds one proof to an ordered server-reviewed group and actual actor.
	 *
	 * @since 1.0.0
	 * @param array     $selections Ordered canonical current quote selections.
	 * @param TQH_Actor $actor Actual selecting identity.
	 * @return string Exact bounded group verification scope.
	 */
	public static function tqh_group_verification_scope( array $selections, TQH_Actor $actor ): string {
		TQH_Data::tqh_require( array_is_list( $selections ) && 0 < count( $selections ) && 100 >= count( $selections ) );
		$customer_id = null;
		foreach ( $selections as $selection ) {
			TQH_Data::tqh_require( is_array( $selection ) && is_int( $selection['customer_id'] ?? null ) && 0 < $selection['customer_id'] && ( null === $customer_id || $customer_id === $selection['customer_id'] ) );
			$customer_id = $selection['customer_id'];
		}
		return 'tqh_booking_group_' . hash( 'sha256', $actor->tqh_identity() . ':' . TQH_Data::tqh_json( $selections ) );
	}

	/**
	 * Binds one-use contact proof to the real actor and selected entities.
	 *
	 * Verification precedes quote issuance because verifying a customer changes
	 * that customer's revision. No client supplies an arbitrary proof scope.
	 *
	 * @since 1.0.0
	 * @param array     $selection Canonical actual customer, vehicle and service choices.
	 * @param TQH_Actor $actor Actual trusted selecting identity.
	 * @return string Stable bounded scope for this actual booking context.
	 */
	public static function tqh_verification_scope( array $selection, TQH_Actor $actor ): string {
		return 'tqh_booking_' . hash( 'sha256', $actor->tqh_identity() . ':' . $selection['customer_id'] . ':' . $selection['vehicle_id'] . ':' . $selection['service_id'] );
	}

	/**
	 * Saves an auditable default without retroactively rewriting saved bookings.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Typed fields and exact current id/revision on update.
	 * @param TQH_Actor        $actor Actual settings manager.
	 * @return array Persisted current policy.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_settings' ) );
		$current  = self::tqh_current( $unit );
		$existing = 0 < $current['id'] ? $current : null;
		$id       = TQH_Customers::tqh_optional_id( $payload, 'id' );
		TQH_Data::tqh_require( $id === $current['id'] );
		$revision = TQH_Customers::tqh_revision( $payload, $existing );
		unset( $payload['id'], $payload['revision'] );
		$data = TQH_Catalog_Values::tqh_validate( $payload, self::tqh_fields(), $current['data'] );
		TQH_Data::tqh_require( null !== TQH_Pricing::tqh_known_currency_exponent( $data['prepayment_currency'] ) );
		TQH_Data::tqh_require( ( 'none' !== $data['prepayment_kind'] || 0 === $data['prepayment_value'] ) && ( 'percent' !== $data['prepayment_kind'] || 10000 >= $data['prepayment_value'] ) );
		$values = array(
			'code'   => 'default',
			'label'  => 'Booking policy',
			'status' => 'active',
			'data'   => $data,
		);
		if ( 0 < $id ) {
			$values['id'] = $id;
		}
		$saved = $unit->tqh_save_record( 'booking_policy', $values, $revision );
		$unit->tqh_save_record(
			'booking_policy_event',
			array(
				'parent_id' => $saved['id'],
				'owner_id'  => $actor->tqh_user_id(),
				'label'     => 'Booking policy updated',
				'start_at'  => gmdate( 'Y-m-d H:i:s' ),
				'data'      => array(
					'policy_revision' => $saved['revision'],
					'actor_digest'    => $actor->tqh_identity(),
					'policy'          => $data,
				),
			)
		);
		return $saved;
	}

	/**
	 * Applies the configured customer-period limit to current persisted facts.
	 *
	 * Unscheduled requests use creation time because no appointment exists.
	 * Canceled, rejected and expired records do not consume the configured limit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $policy Complete actual current policy.
	 * @param array            $evaluation Authorized current quote evaluation.
	 * @param string           $now Captured UTC creation instant.
	 * @param int              $ignore Optional. Actual booking being replaced. Default zero.
	 * @return void
	 */
	public static function tqh_limit( TQH_Unit_Of_Work $unit, array $policy, array $evaluation, string $now, int $ignore = 0 ): void {
		if ( 0 === $policy['customer_limit_count'] ) {
			return;
		}
		$type     = 'request' === $evaluation['service']['data']['mode'] ? 'assessment_request' : 'booking';
		$creation = 'creation' === $policy['customer_limit_basis'] || 'assessment_request' === $type;
		$zone     = new DateTimeZone( $evaluation['location']['data']['timezone'] );
		$anchor   = TQH_Catalog_Selection::tqh_instant( $creation ? $now : $evaluation['selection']['start_at'] )->setTimezone( $zone );
		$start    = $anchor->setTime( 0, 0 );
		if ( 'week' === $policy['customer_limit_period'] ) {
			$start = $start->modify( 'monday this week' );
			$end   = $start->modify( '+1 week' );
		} elseif ( 'month' === $policy['customer_limit_period'] ) {
			$start = $start->modify( 'first day of this month' );
			$end   = $start->modify( '+1 month' );
		} else {
			$end = $start->modify( '+1 day' );
		}
		$count  = 0;
		$offset = 0;
		do {
			$page = $unit->tqh_find_records(
				$type,
				array(
					'customer_id' => $evaluation['selection']['customer_id'],
					'archived'    => 0,
				),
				500,
				$offset
			);
			foreach ( $page as $record ) {
				if ( $record['id'] === $ignore || in_array( $record['status'], array( 'canceled', 'rejected', 'expired' ), true ) ) {
					continue;
				}
				$capacity = 'booking' === $type && 0 < ( $record['data']['capacity_reservation_id'] ?? 0 ) ? $unit->tqh_get_record( 'capacity_reservation', $record['data']['capacity_reservation_id'] ) : null;
				if ( 'expired' === TQH_Bookings::tqh_operational_status( $record, $capacity ) ) {
					continue;
				}
				$at = $creation ? $record['created_at'] : $record['start_at'];
				if ( null !== $at ) {
					$instant = TQH_Catalog_Selection::tqh_instant( $at );
					if ( $instant >= $start && $instant < $end ) {
						++$count;
					}
				}
			}
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
			$more   = 500 === count( $page );
		} while ( $more );
		if ( $count >= $policy['customer_limit_count'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_booking_limit', TQH_Guarded_Messages::tqh_get( 'This customer has reached the booking limit for the selected period.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
	}
}
