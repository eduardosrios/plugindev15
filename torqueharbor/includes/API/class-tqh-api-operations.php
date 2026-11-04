<?php
/**
 * Fixed local automation operations and their additional credential scopes.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Makes transport choices explicit without allowing arbitrary command dispatch.
 *
 * @since 1.0.0
 */
final class TQH_API_Operations {

	/**
	 * Lists supported application scopes and their bounded capability ceilings.
	 *
	 * @since 1.0.0
	 * @return array Scope to real capability allowlist.
	 */
	public static function tqh_scopes(): array {
		$own      = array( 'tqh_view_own' );
		$bookings = array_merge( $own, array( 'tqh_manage_bookings', 'tqh_manage_own_bookings' ) );
		$rentals  = array_merge( $own, array( 'tqh_manage_rentals' ) );
		$entities = array_merge( $own, array( 'tqh_manage_customers', 'tqh_manage_vehicles', 'tqh_manage_catalog', 'tqh_manage_staff', 'tqh_view_own_customers' ) );
		return array(
			'bookings.read'  => $bookings,
			'bookings.write' => $bookings,
			'rentals.read'   => $rentals,
			'rentals.write'  => $rentals,
			'entities.read'  => $entities,
			'entities.write' => $entities,
			'slots.read'     => array_merge( $bookings, $rentals ),
			'payments.read'  => array_merge( $own, array( 'tqh_manage_payments' ) ),
			'payments.write' => array_merge( $own, array( 'tqh_manage_payments' ) ),
			'coupons.read'   => array( 'tqh_manage_catalog' ),
			'coupons.write'  => array( 'tqh_manage_catalog' ),
			'mcp'            => $own,
		);
	}

	/**
	 * Resolves only selected real write commands.
	 *
	 * @since 1.0.0
	 * @return array Literal command to required application scope alternatives.
	 */
	public static function tqh_writes(): array {
		return array(
			'quotes.prepare'                => array( 'bookings.write', 'rentals.write' ),
			'quotes.create'                 => array( 'bookings.write', 'rentals.write' ),
			'bookings.create'               => array( 'bookings.write' ),
			'bookings.cancel'               => array( 'bookings.write' ),
			'bookings.reschedule'           => array( 'bookings.write' ),
			'bookings.decision'             => array( 'bookings.write' ),
			'bookings.schedule_request'     => array( 'bookings.write' ),
			'rentals.create'                => array( 'rentals.write' ),
			'rentals.cancel'                => array( 'rentals.write' ),
			'rentals.reschedule'            => array( 'rentals.write' ),
			'customers.save'                => array( 'entities.write' ),
			'customers.archive'             => array( 'entities.write' ),
			'vehicles.save'                 => array( 'entities.write' ),
			'vehicles.archive'              => array( 'entities.write' ),
			'catalog.service.save'          => array( 'entities.write' ),
			'catalog.extra.save'            => array( 'entities.write' ),
			'finance.offline.record'        => array( 'payments.write' ),
			'finance.offline.refund'        => array( 'payments.write' ),
			'finance.online.prepare'        => array( 'payments.write' ),
			'finance.online.prepare_action' => array( 'payments.write' ),
			'payments.run'                  => array( 'payments.write' ),
			'coupons.save'                  => array( 'coupons.write' ),
			'coupons.archive'               => array( 'coupons.write' ),
		);
	}

	/**
	 * Resolves exact read operation names to synthetic guarded read purposes.
	 *
	 * @since 1.0.0
	 * @return array Literal read operation to application scope.
	 */
	public static function tqh_reads(): array {
		return array(
			'bookings.list' => 'bookings.read',
			'bookings.get'  => 'bookings.read',
			'rentals.list'  => 'rentals.read',
			'rentals.get'   => 'rentals.read',
			'entities.list' => 'entities.read',
			'entities.get'  => 'entities.read',
			'slots.find'    => 'slots.read',
			'payments.list' => 'payments.read',
			'payments.get'  => 'payments.read',
			'coupons.list'  => 'coupons.read',
			'coupons.get'   => 'coupons.read',
		);
	}

	/**
	 * Resolves additional scope for a fixed real command or read purpose.
	 *
	 * @since 1.0.0
	 * @param string $command Actual bus command or synthetic api.read operation.
	 * @return array Alternatives; empty means forbidden.
	 */
	public static function tqh_required( string $command ): array {
		if ( 'finance.online.dispatch' === $command ) {
			return array( 'payments.write' );
		}
		$writes = self::tqh_writes();
		if ( isset( $writes[ $command ] ) ) {
			return $writes[ $command ];
		}
		$reads = self::tqh_reads();
		$read  = str_starts_with( $command, 'api.read.' ) ? substr( $command, 9 ) : '';
		if ( isset( $reads[ $read ] ) ) {
			return array( $reads[ $read ] );
		}
		return 'mcp.tools' === $command ? array( 'mcp' ) : array();
	}
}
