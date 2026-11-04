<?php
/**
 * Same-unit durable financial reservations shared by offline and online paths.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prevents concurrent offline collection or refunds from spending pending funds.
 *
 * @since 1.0.0
 */
final class TQH_Financial_Reservations {

	/**
	 * Reads all actual payment operations in bounded pages on the caller's unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent guarded/read-only unit.
	 * @param int              $account_id Actual financial account identifier.
	 * @return array Complete stable operation records for this account only.
	 */
	public static function tqh_operations( TQH_Unit_Of_Work $unit, int $account_id ): array {
		$operations = array();
		$offset     = 0;
		do {
			$rows = $unit->tqh_find_records( 'payment_operation', array( 'parent_id' => $account_id ), 500, $offset );
			array_push( $operations, ...$rows );
			$count  = count( $rows );
			$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
		} while ( 500 === $count );
		return $operations;
	}

	/**
	 * Computes pending incoming/outgoing limits without provider or option access.
	 *
	 * Dispatched uncertainty remains reserved. Confirmed capture/authorization
	 * already occupies its real ledger bucket and is not counted a second time.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param int              $account_id Actual financial account identifier.
	 * @param string           $purpose payment or security bucket.
	 * @param string           $direction incoming or outgoing reservation.
	 * @param int              $source_id Optional. Exact source operation restriction. Default zero.
	 * @return int Checked remaining reserved minor-unit amount.
	 */
	public static function tqh_reserved( TQH_Unit_Of_Work $unit, int $account_id, string $purpose, string $direction, int $source_id = 0 ): int {
		$total = 0;
		foreach ( self::tqh_operations( $unit, $account_id ) as $operation ) {
			$data = $operation['data'];
			if ( ( $data['purpose'] ?? null ) !== $purpose || ! in_array( $operation['status'], array( 'prepared', 'dispatched', 'pending', 'review' ), true ) || ( 0 < $source_id && ( $data['source_id'] ?? 0 ) !== $source_id ) ) {
				continue;
			}
			if ( ( 'incoming' === $direction && 'checkout' === ( $data['action'] ?? null ) ) || ( 'outgoing' === $direction && 'refund' === ( $data['action'] ?? null ) ) ) {
				$amount     = TQH_Money::tqh_integer( $operation['amount_minor'] );
				$captured   = TQH_Money::tqh_integer( $data['captured_minor'] ?? 0 );
				$authorized = TQH_Money::tqh_integer( $data['authorized_minor'] ?? 0 );
				$remaining  = 'incoming' === $direction ? max( 0, $amount - max( $captured, $authorized ) ) : $amount;
				$total      = TQH_Money::tqh_add( $total, $remaining );
			}
		}
		return $total;
	}
}
