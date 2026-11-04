<?php
/**
 * Bounded temporary reservation reconciliation for the native Tools page.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the existing guarded operation after the admin registry is loaded.
 *
 * @since 1.0.0
 */
function tqh_availability_register_tools(): void {
	tqh_admin_register_tool(
		'expired_holds',
		array(
			'label'       => __( 'Reconcile expired temporary holds', 'torqueharbor' ),
			'description' => __( 'Review the temporary-hold preview below before confirming. Reconcile at most 500 expired capacity allocations using their current state. This can expire the linked booking or rental hold; it does not collect, refund or release money. Unknown or still-occupied reservations remain unresolved for review.', 'torqueharbor' ),
			'capability'  => 'tqh_manage_bookings',
			'execute'     => 'tqh_availability_reconcile_expiry',
		)
	);
}

/**
 * Retains only this request's actual successful command result for presentation.
 *
 * @since 1.0.0
 * @param array|null $result Optional. Actual successful command result. Default null reads it.
 * @return array|null Actual result, including an idempotently replayed result, or null.
 */
function tqh_availability_expiry_result( ?array $result = null ): ?array {
	static $tqh_result = null;
	if ( null !== $result ) {
		$tqh_result = $result;
	}
	return $tqh_result;
}

/**
 * Reconciles current holds through the unchanged scheduler-guarded command.
 *
 * @since 1.0.0
 * @param TQH_Actor $actor Actual authorized native operator.
 * @param string    $key Stable native operation identity retained on an uncertain result.
 * @return array|WP_Error Exact changed/allocation/unresolved counts or the safe command error.
 */
function tqh_availability_reconcile_expiry( TQH_Actor $actor, string $key ): array|WP_Error {
	$result = tqh_plugin()->tqh_commands()->tqh_execute( 'reservations.expire', array(), $actor, $key );
	if ( ! is_wp_error( $result ) ) {
		tqh_availability_expiry_result( $result );
	}
	return $result;
}

/**
 * Reads the same bounded due-allocation scope without changing any reservation.
 *
 * @since 1.0.0
 * @param TQH_Actor $actor Actual operator whose management capability is checked.
 * @return array|WP_Error Preview clock, bounded allocation count and distinct candidate owners.
 */
function tqh_availability_expiry_preview( TQH_Actor $actor ): array|WP_Error {
	if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) ) {
		return new WP_Error( 'tqh_forbidden', __( 'You cannot reconcile temporary reservation holds.', 'torqueharbor' ) );
	}
	return tqh_plugin()->tqh_records()->tqh_snapshot(
		static function ( TQH_Unit_Of_Work $unit ): array {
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
			}
			return array(
				'checked_at'  => $now,
				'allocations' => count( $rows ),
				'candidates'  => count( $owners ),
			);
		}
	);
}

/**
 * Renders the current read-only preview and any actual result on Tools.
 *
 * @since 1.0.0
 */
function tqh_availability_render_expiry(): void {
	$actor = TQH_Actor::tqh_current_user();
	if ( ! $actor->tqh_can( 'tqh_manage_bookings' ) ) {
		return;
	}
	$preview = tqh_availability_expiry_preview( $actor );
	echo '<section class="tqh-panel tqh-expiry-preview"><h2>' . esc_html__( 'Temporary reservation hold preview', 'torqueharbor' ) . '</h2>';
	if ( is_wp_error( $preview ) ) {
		echo '<p role="alert">' . esc_html__( 'The current temporary holds could not be read. Reopen Tools before attempting reconciliation.', 'torqueharbor' ) . '</p>';
	} else {
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: UTC preview time, 2: allocation count, 3: distinct candidate reservation count. */
				__( 'Checked at %1$s UTC: %2$d expired capacity allocations across %3$d candidate reservations, within the first 500 due allocations.', 'torqueharbor' ),
				$preview['checked_at'],
				$preview['allocations'],
				$preview['candidates']
			)
		) . '</p><p>' . esc_html__( 'This preview changes nothing. Confirmation rechecks the current holds; candidate reservations are not a guaranteed changed count. Confirmed bookings, active rentals, future holds and financial history are preserved. Run again only after reviewing the actual result if more due allocations remain.', 'torqueharbor' ) . '</p>';
	}
	$result = tqh_availability_expiry_result();
	if ( null !== $result ) {
		echo '<p role="status">' . esc_html(
			sprintf(
				/* translators: 1: changed reservation count, 2: expired allocation count, 3: unresolved reservation count. */
				__( 'Reconciliation result: %1$d reservations changed; %2$d capacity allocations expired; %3$d reservations unresolved and retained for review.', 'torqueharbor' ),
				$result['changed'],
				$result['expired_allocations'],
				$result['unresolved']
			)
		) . '</p>';
	}
	echo '</section>';
}
