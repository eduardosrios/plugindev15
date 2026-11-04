<?php
/**
 * Fixed installation-owned automation facade.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shares current authority between REST and the local MCP process.
 *
 * @since 1.0.0
 */
final class TQH_Local_API {

	/**
	 * Executes only a literal selected domain command through its real guard.
	 *
	 * @since 1.0.0
	 * @param string    $operation Fixed selected command.
	 * @param array     $payload Actual domain input without client actor or prices.
	 * @param TQH_Actor $actor Authenticated scoped actor.
	 * @param string    $key Stable exact-intent idempotency key.
	 * @return array|WP_Error Actual command result or refusal.
	 */
	public static function tqh_write( string $operation, array $payload, TQH_Actor $actor, string $key ): array|WP_Error {
		if ( ! isset( TQH_API_Operations::tqh_writes()[ $operation ] ) || 'api' !== $actor->tqh_kind() ) {
			return new WP_Error( 'tqh_api_operation', __( 'This local operation is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		if ( 'quotes.prepare' === $operation ) {
			return self::tqh_prepare_quote( $payload, $actor );
		}
		if ( str_starts_with( $operation, 'finance.online.' ) || 'payments.run' === $operation ) {
			return TQH_API_Payments::tqh_write( $operation, $payload, $actor, $key );
		}
		$result = tqh_plugin()->tqh_commands()->tqh_execute( $operation, $payload, $actor, $key );
		if ( $result instanceof WP_Error || 'quotes.create' === $operation || str_starts_with( $operation, 'bookings.' ) || str_starts_with( $operation, 'rentals.' ) ) {
			return $result;
		}
		return array_intersect_key( $result, array_flip( array( 'id', 'revision', 'type', 'label', 'status', 'customer_id', 'vehicle_id', 'location_id', 'start_at', 'end_at', 'account_id', 'balance', 'entry_id', 'payment_id', 'refund_id', 'currency', 'amount_minor' ) ) );
	}

	/**
	 * Reads one fixed projection in a consistent current-authority snapshot.
	 *
	 * @since 1.0.0
	 * @param string    $operation Fixed selected read operation.
	 * @param array     $input Exact typed filters or selection.
	 * @param TQH_Actor $actor Authenticated scoped actor.
	 * @return array|WP_Error Coherent authorized projection or refusal.
	 */
	public static function tqh_read( string $operation, array $input, TQH_Actor $actor ): array|WP_Error {
		if ( ! isset( TQH_API_Operations::tqh_reads()[ $operation ] ) ) {
			return new WP_Error( 'tqh_api_operation', __( 'This local operation is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $operation, $input, $actor ): array {
				TQH_API_Credentials::tqh_guard( $unit, $actor, 'api.read.' . $operation );
				if ( str_starts_with( $operation, 'coupons.' ) ) {
					$detail = 'coupons.get' === $operation;
					TQH_API_Values::tqh_shape( $input, $detail ? array( 'id' ) : array(), $detail ? array() : array( 'status', 'search', 'limit', 'offset' ) );
					if ( ! class_exists( 'TQH_Coupons', false ) ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_api_module', TQH_Guarded_Messages::tqh_get( 'The selected local operation module is unavailable.', 'torqueharbor' ), array( 'status' => 503 ) );
					}
					$limit  = TQH_API_Values::tqh_integer( $input['limit'] ?? 20, 1, 100 );
					$offset = TQH_API_Values::tqh_integer( $input['offset'] ?? 0 );
					unset( $input['limit'], $input['offset'] );
					return TQH_Coupons::tqh_read_in_unit( $unit, $input, $actor, $limit, $offset );
				}
				if ( 'slots.find' === $operation ) {
					TQH_API_Values::tqh_shape( $input, array( 'selection', 'date' ), array( 'cursor', 'limit' ) );
					TQH_Data::tqh_require( is_array( $input['selection'] ) && is_string( $input['date'] ) && is_string( $input['cursor'] ?? '' ) );
					return TQH_Available_Slots::tqh_find_in_unit( $unit, $input['selection'], $input['date'], $actor, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), $input['cursor'] ?? '', TQH_API_Values::tqh_integer( $input['limit'] ?? 20, 1, 50 ) );
				}
				$detail = str_ends_with( $operation, '.get' );
				TQH_API_Values::tqh_shape( $input, $detail ? array( 'id' ) : array(), array_merge( array( 'type' ), $detail ? array() : array( 'limit', 'offset', 'customer_id', 'status' ) ) );
				$family = explode( '.', $operation )[0];
				$types  = array(
					'bookings' => array( 'booking', 'assessment_request' ),
					'rentals'  => array( 'rental' ),
					'payments' => array( 'financial_account' ),
					'entities' => array( 'customer', 'vehicle', 'service', 'service_extra', 'location', 'resource' ),
					'coupons'  => array( 'coupon' ),
				);
				$type   = $input['type'] ?? $types[ $family ][0];
				TQH_Data::tqh_require( is_string( $type ) && in_array( $type, $types[ $family ], true ) );
				if ( $detail ) {
					$row = $unit->tqh_get_record( $type, TQH_API_Values::tqh_integer( $input['id'], 1 ) );
					if ( null === $row || ! self::tqh_visible( $unit, $row, $actor ) ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_api_missing', TQH_Guarded_Messages::tqh_get( 'This record is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
					}
					return self::tqh_projection( $unit, $row, $actor );
				}
				$limit       = TQH_API_Values::tqh_integer( $input['limit'] ?? 20, 1, 100 );
				$offset      = TQH_API_Values::tqh_integer( $input['offset'] ?? 0 );
				$customer_id = TQH_API_Values::tqh_integer( $input['customer_id'] ?? 0 );
				$status      = TQH_API_Values::tqh_text( $input['status'] ?? '', 40, false );
				$rows        = array();
				foreach ( TQH_API_Values::tqh_rows( $unit, $type, array( 'archived' => 0 ) ) as $row ) {
					if ( ( 0 === $customer_id || $row['customer_id'] === $customer_id ) && ( '' === $status || $row['status'] === $status ) && self::tqh_visible( $unit, $row, $actor ) ) {
						$rows[] = $row;
					}
				}
				$items = array();
				foreach ( array_slice( $rows, $offset, $limit ) as $row ) {
					$items[] = self::tqh_projection( $unit, $row, $actor );
				}
				return array(
					'items'  => $items,
					'total'  => count( $rows ),
					'limit'  => $limit,
					'offset' => $offset,
				);
			}
		);
	}

	/**
	 * Applies actual row authority before filtering, counting or pagination.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $row Actual stored row.
	 * @param TQH_Actor        $actor Actual current scoped actor.
	 * @return bool Whether this exact row may be exposed.
	 */
	public static function tqh_visible( TQH_Unit_Of_Work $unit, array $row, TQH_Actor $actor ): bool {
		if ( 0 !== $row['archived'] ) {
			return false;
		}
		$type = $row['type'];
		if ( in_array( $type, array( 'booking', 'assessment_request' ), true ) ) {
			$customer = $unit->tqh_get_record( 'customer', $row['customer_id'] );
			return $actor->tqh_can( 'tqh_manage_bookings' ) || TQH_Access::tqh_staff_booking( $unit, $row, $actor ) || ( null !== $customer && 0 === $customer['archived'] && TQH_Catalog::tqh_owns_customer( $customer, $actor ) );
		}
		if ( in_array( $type, array( 'rental', 'financial_account', 'vehicle' ), true ) ) {
			$cap      = array(
				'rental'            => 'tqh_manage_rentals',
				'financial_account' => 'tqh_manage_payments',
				'vehicle'           => 'tqh_manage_vehicles',
			);
			$customer = 0 < $row['customer_id'] ? $unit->tqh_get_record( 'customer', $row['customer_id'] ) : null;
			return $actor->tqh_can( $cap[ $type ] ) || ( null !== $customer && 0 === $customer['archived'] && TQH_Catalog::tqh_owns_customer( $customer, $actor ) );
		}
		if ( 'customer' === $type ) {
			return $actor->tqh_can( 'tqh_manage_customers' ) || TQH_Catalog::tqh_owns_customer( $row, $actor ) || TQH_Access::tqh_staff_customer( $unit, $row['id'], $actor );
		}
		if ( 'service' === $type ) {
			return TQH_Catalog::tqh_visible( $unit, $row, $actor, TQH_Catalog::tqh_customer_ids( $unit, $actor ) );
		}
		return $actor->tqh_can( 'tqh_manage_catalog' );
	}

	/**
	 * Whitelists public operational facts without internal costs or private blobs.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $row Actual authorized record.
	 * @param TQH_Actor        $actor Actual current scoped actor.
	 * @return array Fixed safe DTO.
	 */
	public static function tqh_projection( TQH_Unit_Of_Work $unit, array $row, TQH_Actor $actor ): array {
		$result = array_intersect_key( $row, array_flip( array( 'id', 'revision', 'type', 'label', 'status', 'customer_id', 'vehicle_id', 'location_id', 'start_at', 'end_at' ) ) );
		if ( in_array( $row['type'], array( 'booking', 'assessment_request' ), true ) ) {
			return TQH_Bookings::tqh_projection( $unit, $row );
		}
		if ( 'financial_account' === $row['type'] ) {
			$result['currency']    = $row['currency'];
			$result['balance']     = TQH_Finance::tqh_balance_in_unit( $unit, $row['id'] );
			$result['target_type'] = $row['data']['target_type'];
			$result['target_id']   = $row['parent_id'];
			$result['facts']       = array();
			foreach ( TQH_Finance::tqh_entries( $unit, $row['id'] ) as $entry ) {
				$result['facts'][] = array_intersect_key( $entry, array_flip( array( 'id', 'kind', 'direction', 'amount_minor', 'currency', 'created_at' ) ) );
			}
		}
		if ( 'customer' === $row['type'] ) {
			$result['profile'] = array_intersect_key( $row['data'], array_flip( array( 'name', 'email', 'phone', 'company' ) ) );
		}
		if ( 'vehicle' === $row['type'] ) {
			$result['vehicle'] = array_intersect_key( $row['data'], array_flip( array( 'plate', 'make', 'model', 'year', 'color', 'odometer_unit', 'ownership', 'rentable' ) ) );
		}
		if ( 'service' === $row['type'] ) {
			$result = TQH_Catalog::tqh_projection( $unit, $row, $actor );
		}
		return $result;
	}
	/**
	 * Checks current credential authority before any address provider request.
	 *
	 * @since 1.0.0
	 * @param array     $payload Exact typed selection without provider prices.
	 * @param TQH_Actor $actor Actual current scoped API actor.
	 * @return array|WP_Error Prepared payload for a separate quotes.create command.
	 */
	private static function tqh_prepare_quote( array $payload, TQH_Actor $actor ): array|WP_Error {
		try {
			TQH_API_Values::tqh_shape( $payload, array( 'selection' ) );
			TQH_Data::tqh_require( is_array( $payload['selection'] ) );
			$authority = tqh_plugin()->tqh_records()->tqh_snapshot(
				static function ( TQH_Unit_Of_Work $unit ) use ( $actor ): array {
					TQH_API_Credentials::tqh_guard( $unit, $actor, 'quotes.prepare' );
					return array();
				}
			);
			if ( $authority instanceof WP_Error ) {
				return $authority;
			}
			$prepared = TQH_Quote_Maps::tqh_prepare_selection( $payload['selection'], $actor );
			return $prepared instanceof WP_Error ? $prepared : array(
				'payload' => array( 'selection' => $prepared['selection'] ),
				'state'   => $prepared['state'],
			);
		} catch ( TQH_Domain_Exception $failure ) {
			return $failure->tqh_error();
		}
	}
}
