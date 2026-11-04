<?php
/**
 * Explicit rental approval, cancellation, pickup, return and contract actions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shares one actual lifecycle across manual and public consumers.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Lifecycle {

	/**
	 * Registers fixed actions only; every handler repeats its object authority.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Existing application command bus.
	 * @return void
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		foreach ( array(
			'approval'          => array( __CLASS__, 'tqh_approval' ),
			'cancel'            => array( __CLASS__, 'tqh_cancel' ),
			'no_show'           => array( __CLASS__, 'tqh_no_show' ),
			'pickup'            => array( 'TQH_Rental_Returns', 'tqh_pickup' ),
			'return'            => array( 'TQH_Rental_Returns', 'tqh_return' ),
			'charges.apply'     => array( 'TQH_Rental_Charges', 'tqh_apply' ),
			'maintenance.clear' => array( 'TQH_Rental_Returns', 'tqh_clear' ),
			'relocate'          => array( 'TQH_Rental_Returns', 'tqh_relocate' ),
			'contract.issue'    => array( __CLASS__, 'tqh_contract' ),
		) as $name => $handler ) {
			$bus->tqh_register( 'rentals.' . $name, $handler, 'cancel' === $name ? array( 'TQH_Rentals', 'tqh_authorize' ) : static fn( array $payload, TQH_Actor $actor ): bool => $actor->tqh_can( 'tqh_manage_rentals' ) );
		}
		$bus->tqh_register( 'rentals.reschedule', array( 'TQH_Rental_Reschedule', 'tqh_apply' ), array( 'TQH_Rentals', 'tqh_authorize' ) );
	}

	/**
	 * Gets one actual accessible current revision and its reciprocal capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Typed id and revision, plus action fields.
	 * @param TQH_Actor        $actor Actual owner or rental manager.
	 * @return array Actual rental and reciprocal capacity.
	 */
	public static function tqh_current( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$rental = TQH_Rentals::tqh_access( $unit, TQH_Rental_Values::tqh_integer( $payload['id'] ?? null, 1 ), $actor );
		TQH_Data::tqh_require( TQH_Rental_Values::tqh_integer( $payload['revision'] ?? null, 1 ) === $rental['revision'] );
		$capacity = TQH_Rental_Values::tqh_active( $unit, 'capacity_reservation', $rental['data']['capacity_reservation_id'] );
		TQH_Data::tqh_require( 'rental' === ( $capacity['data']['owner_type'] ?? '' ) && $capacity['parent_id'] === $rental['id'] && $capacity['customer_id'] === $rental['customer_id'] && $capacity['vehicle_id'] === $rental['vehicle_id'] );
		return array(
			'rental'   => $rental,
			'capacity' => $capacity,
		);
	}

	/**
	 * Approves only an actual current live reservation, independently of funds.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guard.
	 * @param array            $payload Exact id/revision/decision/reason.
	 * @param TQH_Actor        $actor Actual rental manager.
	 * @return array Actual current rental projection.
	 */
	public static function tqh_approval( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision', 'decision', 'reason' ) );
		$current  = self::tqh_current( $unit, $payload, $actor );
		$rental   = $current['rental'];
		$capacity = $current['capacity'];
		TQH_Data::tqh_require( 'scheduled' === $rental['status'] && 'pending' === $rental['data']['approval'] && in_array( $payload['decision'], array( 'approved', 'rejected' ), true ) && 'held' === $capacity['status'] && $capacity['data']['expires_at'] > gmdate( 'Y-m-d H:i:s' ) );
		$reason           = TQH_Rental_Values::tqh_text( $payload['reason'], 2000, 'rejected' === $payload['decision'] );
		$data             = $rental['data'];
		$data['approval'] = $payload['decision'];
		if ( 'rejected' === $payload['decision'] ) {
			TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'released', $actor );
			$data['occupancy'] = 'released';
		}
		$rental = $unit->tqh_save_record(
			'rental',
			array(
				'id'     => $rental['id'],
				'status' => 'rejected' === $payload['decision'] ? 'canceled' : 'scheduled',
				'data'   => $data,
			),
			$rental['revision']
		);
		if ( 'approved' === $payload['decision'] ) {
			$account = TQH_Rental_Values::tqh_active( $unit, 'financial_account', $data['financial_account_id'] );
			TQH_Rentals::tqh_finance_changed_in_unit( $unit, $account, $actor );
			$rental = TQH_Rental_Values::tqh_active( $unit, 'rental', $rental['id'] );
		}
		TQH_Rentals::tqh_event( $unit, $rental, 'approval_' . $payload['decision'], $actor, array( 'reason' => $reason ) );
		return TQH_Rentals::tqh_projection( $unit, $rental );
	}

	/**
	 * Cancels an unstarted owned rental without deleting financial facts.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guard.
	 * @param array            $payload Exact id/revision/reason.
	 * @param TQH_Actor        $actor Actual owner or rental manager.
	 * @return array Canceled actual rental projection.
	 */
	public static function tqh_cancel( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision', 'reason' ) );
		$current = self::tqh_current( $unit, $payload, $actor );
		$rental  = $current['rental'];
		TQH_Data::tqh_require( 'scheduled' === $rental['status'] );
		$now    = time();
		$cutoff = TQH_Catalog_Selection::tqh_instant( $rental['start_at'] )->getTimestamp() - $rental['data']['policy']['cancel_cutoff_seconds'];
		if ( ! $actor->tqh_can( 'tqh_manage_rentals' ) && $now >= $cutoff ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_cancel_cutoff', TQH_Guarded_Messages::tqh_get( 'The customer rental cancellation deadline has passed. Contact the business.', 'torqueharbor' ) );
		}
		return self::tqh_close( $unit, $rental, $current['capacity'], 'canceled', TQH_Rental_Values::tqh_text( $payload['reason'], 2000, true ), $actor );
	}

	/**
	 * Records an actual missed pickup after planned pickup, without fake custody.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guard.
	 * @param array            $payload Exact id/revision/reason.
	 * @param TQH_Actor        $actor Actual rental manager.
	 * @return array No-show actual rental projection.
	 */
	public static function tqh_no_show( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision', 'reason' ) );
		$current = self::tqh_current( $unit, $payload, $actor );
		$rental  = $current['rental'];
		TQH_Data::tqh_require( 'scheduled' === $rental['status'] && $rental['start_at'] <= gmdate( 'Y-m-d H:i:s' ) && null === $rental['data']['actual_pickup_at'] );
		return self::tqh_close( $unit, $rental, $current['capacity'], 'no_show', TQH_Rental_Values::tqh_text( $payload['reason'], 2000, true ), $actor );
	}

	/**
	 * Releases only actual own unused occupancy and preserves all paid facts.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guard.
	 * @param array            $rental Actual rental.
	 * @param array            $capacity Actual reciprocal capacity.
	 * @param string           $status Server-fixed canceled or no_show.
	 * @param string           $reason Actual validated reason.
	 * @param TQH_Actor        $actor Actual authorized actor.
	 * @return array Current actual projection.
	 */
	private static function tqh_close( TQH_Unit_Of_Work $unit, array $rental, array $capacity, string $status, string $reason, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) );
		TQH_Reservations::tqh_transition_in_unit( $unit, $capacity['id'], $capacity['revision'], 'released', $actor );
		$data                 = $rental['data'];
		$data['occupancy']    = 'released';
		$data['closed_at']    = gmdate( 'Y-m-d H:i:s' );
		$data['close_reason'] = $reason;
		$rental               = $unit->tqh_save_record(
			'rental',
			array(
				'id'     => $rental['id'],
				'status' => $status,
				'data'   => $data,
			),
			$rental['revision']
		);
		TQH_Rentals::tqh_event( $unit, $rental, $status, $actor, array( 'reason' => $reason ) );
		return TQH_Rentals::tqh_projection( $unit, $rental );
	}

	/**
	 * Issues a genuine shared immutable rental contract without rendering in-unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guard.
	 * @param array            $payload Exact actual rental identity/revision.
	 * @param TQH_Actor        $actor Actual rental and financial-document manager.
	 * @return array Actual document identity and reciprocal rental projection.
	 */
	public static function tqh_contract( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Rental_Values::tqh_manager( $actor );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_payments' ) );
		TQH_Rental_Values::tqh_shape( $payload, array( 'id', 'revision' ) );
		$current = self::tqh_current( $unit, $payload, $actor );
		$rental  = $current['rental'];
		$account = TQH_Rental_Values::tqh_active( $unit, 'financial_account', $rental['data']['financial_account_id'] );
		if ( 0 < $rental['data']['contract_document_id'] ) {
			$document = $unit->tqh_get_document( $rental['data']['contract_document_id'] );
			TQH_Data::tqh_require( null !== $document && $document['record_id'] === $account['id'] && 'contract' === $document['kind'] );
			return array(
				'document' => array_intersect_key( $document, array_flip( array( 'id', 'number', 'kind', 'revision' ) ) ),
				'rental'   => TQH_Rentals::tqh_projection( $unit, $rental ),
			);
		}
		$document                     = TQH_Documents::tqh_issue(
			$unit,
			array(
				'account_id' => $account['id'],
				'revision'   => $account['revision'],
				'kind'       => 'contract',
				'corrects'   => $rental['data']['contract_previous_document_id'] ?? 0,
				'note'       => $rental['data']['contract_amendment_reason'] ?? '',
			),
			$actor
		);
		$data                         = $rental['data'];
		$data['contract_document_id'] = $document['id'];
		$rental                       = $unit->tqh_save_record(
			'rental',
			array(
				'id'   => $rental['id'],
				'data' => $data,
			),
			$rental['revision']
		);
		TQH_Rentals::tqh_event( $unit, $rental, 'contract_issued', $actor, array( 'document_id' => $document['id'] ) );
		return array(
			'document' => $document,
			'rental'   => TQH_Rentals::tqh_projection( $unit, $rental ),
		);
	}
}
