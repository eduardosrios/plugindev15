<?php
/**
 * Actual approved-booking loyalty thresholds and customer-bound reward codes.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Issues each reached ordinal once through the existing coupon producer model.
 *
 * @since 1.0.0
 */
final class TQH_Loyalty {

	/**
	 * Registers the fixed policy mutation and trusted booking outcome consumer.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual guarded dispatcher.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'loyalty.policy.save', array( __CLASS__, 'tqh_save' ), array( 'TQH_Coupons', 'tqh_authorize' ) );
		TQH_Bookings::tqh_register_state_consumer( array( __CLASS__, 'tqh_booking_changed_in_unit' ) );
	}

	/**
	 * Returns meaningful controls; zero explicitly disables new rewards.
	 *
	 * @since 1.0.0
	 * @return array Native typed policy schema.
	 */
	public static function tqh_fields(): array {
		return array(
			'approved_count'   => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Approved bookings needed; zero disables loyalty', 'torqueharbor' ), 0, 1000000 ),
			'repeat'           => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Issue another reward for each full threshold', 'torqueharbor' ) ),
			'coupon_id'        => array_merge( TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Actual coupon to use as the reward template', 'torqueharbor' ), 0, PHP_INT_MAX ), array( 'record_type' => 'coupon' ) ),
			'validity_seconds' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Reward validity', 'torqueharbor' ), 2592000, 31536000, 60 ),
		);
	}

	/**
	 * Reads the single current policy inside the caller's unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @return array|null Actual single policy or absent default.
	 */
	public static function tqh_policy( TQH_Unit_Of_Work $unit ): ?array {
		$rows = $unit->tqh_find_records( 'loyalty_policy', array( 'archived' => 0 ), 2 );
		TQH_Data::tqh_require( 2 > count( $rows ) );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Saves an explicit revised threshold without rewriting existing rewards.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded writable unit.
	 * @param array            $payload Exact id/revision and typed policy fields.
	 * @param TQH_Actor        $actor Actual catalog manager.
	 * @return array Saved current policy.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Discount_Values::tqh_shape( $payload, array_merge( array( 'id', 'revision' ), array_keys( self::tqh_fields() ) ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_catalog' ) );
		$current = self::tqh_policy( $unit );
		TQH_Data::tqh_require( null === $current ? 0 === $payload['id'] && 0 === $payload['revision'] : $current['id'] === $payload['id'] && $current['revision'] === $payload['revision'] );
		$data = array_intersect_key( $payload, self::tqh_fields() );
		$data = TQH_Catalog_Values::tqh_validate( $data, self::tqh_fields() );
		if ( 0 < $data['approved_count'] ) {
			TQH_Discount_Values::tqh_ids( $unit, 'coupon', array( $data['coupon_id'] ) );
		}
		$values = array(
			'code'   => 'loyalty',
			'label'  => TQH_Guarded_Messages::tqh_get( 'Approved-booking loyalty', 'torqueharbor' ),
			'status' => 0 < $data['approved_count'] ? 'active' : 'inactive',
			'data'   => $data,
		);
		if ( null !== $current ) {
			$values['id'] = $current['id'];
		}
		return $unit->tqh_save_record( 'loyalty_policy', $values, null === $current ? null : $current['revision'] );
	}

	/**
	 * Counts actual current approved identities, never callbacks or quote previews.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param int              $customer_id Exact current customer.
	 * @return int Approved noncanceled scheduled/started/completed/no-show bookings.
	 */
	public static function tqh_count( TQH_Unit_Of_Work $unit, int $customer_id ): int {
		$count = 0;
		foreach ( TQH_Discount_Values::tqh_rows(
			$unit,
			'booking',
			array(
				'customer_id' => $customer_id,
				'archived'    => 0,
			)
		) as $booking ) {
			if ( 'approved' === ( $booking['data']['approval'] ?? null ) && in_array( $booking['status'], array( 'scheduled', 'started', 'completed', 'no_show' ), true ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Awards each real reached ordinal under the original booking transaction.
	 *
	 * This trusted producer has no public reward command or actor bypass flag.
	 * A disabled/archived/expired template stops new awards without altering the
	 * customer's existing coupons or preventing unrelated booking operations.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual same writable booking unit.
	 * @param array            $booking Actual newly persisted booking.
	 * @param string           $event Trusted booking state event.
	 * @param TQH_Actor        $actor Actual authorized originating actor.
	 */
	public static function tqh_booking_changed_in_unit( TQH_Unit_Of_Work $unit, array $booking, string $event, TQH_Actor $actor ): void {
		TQH_Data::tqh_require( 'booking' === ( $booking['type'] ?? null ) && TQH_Discount_Values::tqh_same( $booking, $unit->tqh_get_record( 'booking', $booking['id'] ) ) && '' !== $event && '' !== $actor->tqh_identity() );
		$policy = self::tqh_policy( $unit );
		if ( null === $policy || 0 === $policy['data']['approved_count'] ) {
			return;
		}
		$customer = $unit->tqh_get_record( 'customer', $booking['customer_id'] );
		$template = $unit->tqh_get_record( 'coupon', $policy['data']['coupon_id'] );
		$now      = gmdate( 'Y-m-d H:i:s' );
		if ( null === $customer || 0 !== $customer['archived'] || 'active' !== $customer['status'] || null === $template || 0 !== $template['archived'] || 'active' !== $template['status'] || ( null !== $template['end_at'] && $template['end_at'] <= $now ) ) {
			return;
		}
		foreach ( array(
			'service_ids' => 'service',
			'package_ids' => 'package_definition',
		) as $field => $type ) {
			foreach ( $template['data'][ $field ] as $id ) {
				$related = $unit->tqh_get_record( $type, $id );
				if ( null === $related || 0 !== $related['archived'] || 'active' !== $related['status'] ) {
					return;
				}
			}
		}
		$reached = intdiv( self::tqh_count( $unit, $customer['id'] ), $policy['data']['approved_count'] );
		$last    = $policy['data']['repeat'] ? $reached : min( 1, $reached );
		for ( $ordinal = 1; $ordinal <= $last; ++$ordinal ) {
			$key = 'reward:' . $ordinal;
			if ( 0 < $unit->tqh_count_records(
				'loyalty_reward',
				array(
					'parent_id'   => $policy['id'],
					'customer_id' => $customer['id'],
					'code'        => $key,
				)
			) ) {
				continue;
			}
			$data         = $template['data'];
			$data['code'] = 'LOYALTY_' . strtoupper( bin2hex( random_bytes( 16 ) ) );
			TQH_Data::tqh_require( 0 === $unit->tqh_count_records( 'coupon', array( 'code' => strtolower( $data['code'] ) ) ) );
			$data['label']              = TQH_Guarded_Messages::tqh_get( 'Loyalty reward', 'torqueharbor' );
			$data['visibility']         = 'private';
			$data['customer_ids']       = array( $customer['id'] );
			$data['global_limit']       = 1;
			$data['per_customer_limit'] = 1;
			$data['starts_at']          = null === $template['start_at'] ? $now : max( $now, $template['start_at'] );
			$data['expires_at']         = gmdate( 'Y-m-d H:i:s', time() + $policy['data']['validity_seconds'] );
			if ( null !== $template['end_at'] ) {
				$data['expires_at'] = min( $data['expires_at'], $template['end_at'] );
			}
			if ( $data['starts_at'] >= $data['expires_at'] ) {
				return;
			}
			$coupon = $unit->tqh_save_record(
				'coupon',
				array(
					'label'       => $data['label'],
					'code'        => strtolower( $data['code'] ),
					'customer_id' => $customer['id'],
					'currency'    => $template['currency'],
					'status'      => 'active',
					'start_at'    => $data['starts_at'],
					'end_at'      => $data['expires_at'],
					'data'        => $data,
				)
			);
			$reward = $unit->tqh_save_record(
				'loyalty_reward',
				array(
					'parent_id'   => $policy['id'],
					'customer_id' => $customer['id'],
					'code'        => $key,
					'label'       => $data['label'],
					'status'      => 'issued',
					'end_at'      => $data['expires_at'],
					'data'        => array(
						'ordinal'            => $ordinal,
						'policy_revision'    => $policy['revision'],
						'coupon_id'          => $coupon['id'],
						'trigger_booking_id' => $booking['id'],
						'issued_at'          => $now,
					),
				)
			);
			$unit->tqh_enqueue( 'loyalty.reward', array( 'reward_id' => $reward['id'] ), 'loyalty:' . $reward['id'] );
		}
	}

	/**
	 * Resolves an actual reward to its current verified contact after commit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Dispatcher current read unit.
	 * @param array            $payload Durable reward identity only.
	 * @return array Current delivery instruction or truthful suppression.
	 */
	public static function tqh_notice( TQH_Unit_Of_Work $unit, array $payload ): array {
		TQH_Discount_Values::tqh_shape( $payload, array( 'reward_id' ) );
		$reward   = $unit->tqh_get_record( 'loyalty_reward', TQH_Discount_Values::tqh_int( $payload['reward_id'], 1, PHP_INT_MAX ) );
		$customer = null === $reward ? null : $unit->tqh_get_record( 'customer', $reward['customer_id'] );
		$coupon   = null === $reward ? null : $unit->tqh_get_record( 'coupon', $reward['data']['coupon_id'] );
		if ( null === $reward || 0 !== $reward['archived'] || null === $customer || 0 !== $customer['archived'] || 'active' !== $customer['status'] || null === $coupon || 0 !== $coupon['archived'] || 'active' !== $coupon['status'] || $coupon['customer_id'] !== $customer['id'] || $coupon['end_at'] <= gmdate( 'Y-m-d H:i:s' ) || ! TQH_Account_Links::tqh_verified( $customer ) ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'reward_or_verified_contact_unavailable',
			);
		}
		return array(
			'outcome'         => 'ready',
			'current_version' => $reward['revision'] . ':' . $customer['revision'] . ':' . $coupon['revision'],
			'message'         => array(
				'to'          => $customer['data']['email'],
				'subject'     => TQH_Guarded_Messages::tqh_get( 'Your loyalty reward', 'torqueharbor' ),
				'text'        => TQH_Guarded_Messages::tqh_get( 'Your one-use loyalty code:', 'torqueharbor' ) . ' ' . $coupon['data']['code'] . "\n" . TQH_Guarded_Messages::tqh_get( 'Expires in UTC:', 'torqueharbor' ) . ' ' . $coupon['end_at'],
				'attachments' => array(),
			),
		);
	}
}
