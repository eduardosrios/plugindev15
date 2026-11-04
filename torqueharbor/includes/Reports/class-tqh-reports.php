<?php
/**
 * Authorized coherent report snapshot entrypoint.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads fixed persisted sources without making a domain mutation.
 *
 * @since 1.0.0
 */
final class TQH_Reports {
	/**
	 * Actual initialized plugin, retained outside read-only snapshots.
	 *
	 * @var TQH_Plugin|null
	 */
	private static ?TQH_Plugin $tqh_plugin = null;

	/**
	 * Retains the actual shared read facade outside guarded operations.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized plugin.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
	}

	/**
	 * Returns the same safe model used by native, CSV and print consumers.
	 *
	 * @since 1.0.0
	 * @param array $input Scalar report filters.
	 * @return array|WP_Error Safe report result or actual read failure.
	 */
	public static function tqh_read( array $input ) {
		if ( ! current_user_can( 'tqh_view_reports' ) ) {
			return new WP_Error( 'tqh_report_forbidden', __( 'You cannot view these reports.', 'torqueharbor' ) );
		}
		try {
			$filters = TQH_Report_Values::tqh_filters( $input, time() );
		} catch ( Throwable $error ) {
			return new WP_Error( 'tqh_report_filters', __( 'Choose valid dates within 366 days, a time zone and valid filters.', 'torqueharbor' ) );
		}
		if ( null === self::$tqh_plugin ) {
			return new WP_Error( 'tqh_reports_unavailable', __( 'The report reader is not initialized.', 'torqueharbor' ) );
		}
		return self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $filters ): array {
				return self::tqh_snapshot( $unit, $filters );
			}
		);
	}

	/**
	 * Loads a bounded complete fixed source set and returns only safe aggregates.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual read-only snapshot.
	 * @param array            $filters Validated criteria.
	 * @return array Safe reproducible report DTO.
	 */
	public static function tqh_snapshot( TQH_Unit_Of_Work $unit, array $filters ): array {
		$data  = array();
		$types = array( 'booking', 'assessment_request', 'rental', 'package_purchase', 'financial_account', 'quote', 'financial_revision', 'service', 'location', 'resource', 'schedule', 'resource_downtime', 'capacity_reservation', 'work_order', 'work_order_report', 'service_history', 'rental_fleet_unit', 'rental_fleet_event', 'rental_block' );
		foreach ( $types as $type ) {
			$data[ $type ] = array();
			$offset        = 0;
			do {
				$page = $unit->tqh_find_records( $type, array(), 500, $offset );
				foreach ( $page as $row ) {
					$data[ $type ][ $row['id'] ] = $row;
				}
				$size    = count( $page );
				$offset += $size;
				self::tqh_bound( $offset, 20000 );
			} while ( 500 === $size );
		}
		$data['allocations'] = array();
		$offset              = 0;
		do {
			$page = $unit->tqh_find_allocations( array(), 500, $offset );
			foreach ( $page as $row ) {
				$data['allocations'][ $row['id'] ] = $row;
			}
			$size    = count( $page );
			$offset += $size;
			self::tqh_bound( $offset, 100000 );
		} while ( 500 === $size );
		$data['ledger'] = array();
		$count          = 0;
		foreach ( $data['financial_account'] as $account ) {
			$offset = 0;
			do {
				$page = $unit->tqh_find_ledger( $account['id'], 500, $offset );
				foreach ( $page as $row ) {
					$data['ledger'][ $row['id'] ] = $row;
				}
				$size    = count( $page );
				$offset += $size;
				$count  += $size;
				self::tqh_bound( $count, 100000 );
			} while ( 500 === $size );
		}
		return TQH_Report_Model::tqh_build( $data, $filters );
	}

	/**
	 * Rejects truncated data instead of presenting partial totals as complete.
	 *
	 * @since 1.0.0
	 * @param int $count Actual loaded rows.
	 * @param int $maximum Fixed resource bound.
	 * @return void
	 */
	private static function tqh_bound( int $count, int $maximum ): void {
		if ( $count > $maximum ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_report_limit', TQH_Guarded_Messages::tqh_get( 'The retained report dataset exceeds the supported row limit. A complete report cannot be produced within this bound.', 'torqueharbor' ) );
		}
	}
}
