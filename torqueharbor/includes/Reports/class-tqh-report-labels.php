<?php
/**
 * Fixed native report labels generated at explicit build time.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps safe report column labels translatable outside snapshots.
 *
 * @since 1.0.0
 */
final class TQH_Report_Labels {
	/**
	 * Returns fixed labels without inspecting source files at runtime.
	 *
	 * @since 1.0.0
	 * @return array Column key to translated customer label.
	 */
	public static function tqh_columns(): array {
		return array(
			'account_id'                                => __( 'Account id', 'torqueharbor' ),
			'active_customers'                          => __( 'Qualifying customers in period', 'torqueharbor' ),
			'actual_charge_minor'                       => __( 'Actual work charge', 'torqueharbor' ),
			'actual_labor_minor'                        => __( 'Actual labor cost', 'torqueharbor' ),
			'actual_labor_seconds'                      => __( 'Actual labor (hours:minutes:seconds)', 'torqueharbor' ),
			'actual_parts_minor'                        => __( 'Actual parts cost', 'torqueharbor' ),
			'all_occurrences'                           => __( 'All occurrences', 'torqueharbor' ),
			'as_of'                                     => __( 'Captured as of (UTC)', 'torqueharbor' ),
			'available_unit_seconds'                    => __( 'Available capacity (hours:minutes:seconds)', 'torqueharbor' ),
			'available_vehicle_seconds'                 => __( 'Available vehicle time (hours:minutes:seconds)', 'torqueharbor' ),
			'basis'                                     => __( 'Date basis', 'torqueharbor' ),
			'cash_at_utc'                               => __( 'Cash at utc', 'torqueharbor' ),
			'cash_movement_minor'                       => __( 'Cash movement', 'torqueharbor' ),
			'completed_at_utc'                          => __( 'Completed at utc', 'torqueharbor' ),
			'completed_jobs'                            => __( 'Completed jobs', 'torqueharbor' ),
			'cost_variance_minor'                       => __( 'Total cost variance', 'torqueharbor' ),
			'created_at_utc'                            => __( 'Created at utc', 'torqueharbor' ),
			'currency'                                  => __( 'Currency', 'torqueharbor' ),
			'current_account_charge_minor'              => __( 'Current account charge', 'torqueharbor' ),
			'current_pricing_mode'                      => __( 'Current primary service pricing mode', 'torqueharbor' ),
			'current_state'                             => __( 'Current state', 'torqueharbor' ),
			'customer_id'                               => __( 'Customer id', 'torqueharbor' ),
			'discount_minor'                            => __( 'Discount', 'torqueharbor' ),
			'downtime_overlap_seconds'                  => __( 'Downtime overlap (hours:minutes:seconds)', 'torqueharbor' ),
			'end'                                       => __( 'Period end, exclusive (UTC)', 'torqueharbor' ),
			'entitlement_coverage_minor'                => __( 'Package coverage', 'torqueharbor' ),
			'fleet_unit_id'                             => __( 'Fleet unit id', 'torqueharbor' ),
			'from'                                      => __( 'From date', 'torqueharbor' ),
			'gross_billed_movement_minor'               => __( 'Gross billed movement', 'torqueharbor' ),
			'gross_minor'                               => __( 'Total', 'torqueharbor' ),
			'hired_in_available_seconds'                => __( 'Hire within availability (hours:minutes:seconds)', 'torqueharbor' ),
			'hired_outside_available_seconds'           => __( 'Hire outside current availability (hours:minutes:seconds)', 'torqueharbor' ),
			'id'                                        => __( 'Id', 'torqueharbor' ),
			'kind'                                      => __( 'Kind', 'torqueharbor' ),
			'labor_variance_minor'                      => __( 'Labor cost variance', 'torqueharbor' ),
			'ledger_events'                             => __( 'Recorded payment and refund events', 'torqueharbor' ),
			'ledger_id'                                 => __( 'Ledger id', 'torqueharbor' ),
			'line'                                      => __( 'Rate line', 'torqueharbor' ),
			'line_id'                                   => __( 'Rate line ID', 'torqueharbor' ),
			'location_id'                               => __( 'Location ID', 'torqueharbor' ),
			'method'                                    => __( 'Method', 'torqueharbor' ),
			'net_cash_minor'                            => __( 'Net cash receipts', 'torqueharbor' ),
			'net_minor'                                 => __( 'Net', 'torqueharbor' ),
			'noncash_minor'                             => __( 'Net noncash settlement', 'torqueharbor' ),
			'noncash_movement_minor'                    => __( 'Noncash movement', 'torqueharbor' ),
			'noncash_settlement_minor'                  => __( 'Noncash settlement', 'torqueharbor' ),
			'occurrences'                               => __( 'Occurrences', 'torqueharbor' ),
			'open_time_lost_seconds'                    => __( 'Open time lost (hours:minutes:seconds)', 'torqueharbor' ),
			'outside_open_unit_seconds'                 => __( 'Reserved outside availability (hours:minutes:seconds)', 'torqueharbor' ),
			'overlap'                                   => __( 'Scheduled interval match', 'torqueharbor' ),
			'overlap_conflicts'                         => __( 'Overlap conflicts', 'torqueharbor' ),
			'parts_variance_minor'                      => __( 'Parts cost variance', 'torqueharbor' ),
			'payment_mode'                              => __( 'Payment mode', 'torqueharbor' ),
			'performed_at_utc'                          => __( 'Performed at utc', 'torqueharbor' ),
			'period_seconds'                            => __( 'Period elapsed time (hours:minutes:seconds)', 'torqueharbor' ),
			'physical_capacity'                         => __( 'Physical capacity', 'torqueharbor' ),
			'physical_hired_seconds'                    => __( 'Actual hire time (hours:minutes:seconds)', 'torqueharbor' ),
			'physical_utilization_bps'                  => __( 'Physical vehicle utilization', 'torqueharbor' ),
			'planned_charge_minor'                      => __( 'Estimated work charge', 'torqueharbor' ),
			'planned_labor_minor'                       => __( 'Estimated labor cost', 'torqueharbor' ),
			'planned_labor_seconds'                     => __( 'Estimated labor (hours:minutes:seconds)', 'torqueharbor' ),
			'planned_parts_minor'                       => __( 'Estimated parts cost', 'torqueharbor' ),
			'price_rule_id'                             => __( 'Referenced price rule ID', 'torqueharbor' ),
			'pricing_mode'                              => __( 'Current pricing mode', 'torqueharbor' ),
			'provider'                                  => __( 'Provider', 'torqueharbor' ),
			'qualifying_transactions_before_period_end' => __( 'Qualifying transactions before period end', 'torqueharbor' ),
			'quote_gross_minor'                         => __( 'Saved quote charge', 'torqueharbor' ),
			'quote_id'                                  => __( 'Quote id', 'torqueharbor' ),
			'quote_state'                               => __( 'Quote state', 'torqueharbor' ),
			'receipts_minor'                            => __( 'Cash receipts', 'torqueharbor' ),
			'referenced_rule_revisions'                 => __( 'Referenced price rules (ID:revision)', 'torqueharbor' ),
			'refunds_minor'                             => __( 'Cash refunds', 'torqueharbor' ),
			'rental_overlap'                            => __( 'Rental overlap filter', 'torqueharbor' ),
			'rental_rate_unit'                          => __( 'Rental rate unit', 'torqueharbor' ),
			'repeat'                                    => __( 'Repeat', 'torqueharbor' ),
			'repeat_customers'                          => __( 'Repeat customers', 'torqueharbor' ),
			'repeat_share_bps'                          => __( 'Repeat customer share', 'torqueharbor' ),
			'report_id'                                 => __( 'Report id', 'torqueharbor' ),
			'reserved_share_bps'                        => __( 'Reserved share', 'torqueharbor' ),
			'reserved_unit_seconds'                     => __( 'Reserved capacity (hours:minutes:seconds)', 'torqueharbor' ),
			'resource'                                  => __( 'Resource', 'torqueharbor' ),
			'resource_id'                               => __( 'Staff or resource ID', 'torqueharbor' ),
			'role'                                      => __( 'Role', 'torqueharbor' ),
			'scheduled_end_utc'                         => __( 'Scheduled end utc', 'torqueharbor' ),
			'scheduled_seconds'                         => __( 'Scheduled hire time (hours:minutes:seconds)', 'torqueharbor' ),
			'scheduled_start_utc'                       => __( 'Scheduled start utc', 'torqueharbor' ),
			'selected_rentals'                          => __( 'Selected rentals', 'torqueharbor' ),
			'service'                                   => __( 'Service', 'torqueharbor' ),
			'service_id'                                => __( 'Service ID', 'torqueharbor' ),
			'service_occurrences'                       => __( 'Service occurrences', 'torqueharbor' ),
			'share_bps'                                 => __( 'Share of service occurrences', 'torqueharbor' ),
			'start'                                     => __( 'Period start (UTC)', 'torqueharbor' ),
			'state_history'                             => __( 'Recorded fleet state history', 'torqueharbor' ),
			'status'                                    => __( 'Status', 'torqueharbor' ),
			'subtotal_minor'                            => __( 'Before discount', 'torqueharbor' ),
			'target_id'                                 => __( 'Target id', 'torqueharbor' ),
			'target_type'                               => __( 'Target type', 'torqueharbor' ),
			'tax_minor'                                 => __( 'Tax', 'torqueharbor' ),
			'tax_mode'                                  => __( 'Tax calculation', 'torqueharbor' ),
			'timezone'                                  => __( 'Time zone', 'torqueharbor' ),
			'tip_charges_minor'                         => __( 'Tip charges', 'torqueharbor' ),
			'to'                                        => __( 'Through date', 'torqueharbor' ),
			'type'                                      => __( 'Type', 'torqueharbor' ),
			'unrecorded_state_seconds'                  => __( 'Unrecorded fleet state (hours:minutes:seconds)', 'torqueharbor' ),
			'vehicle'                                   => __( 'Vehicle', 'torqueharbor' ),
			'vehicle_id'                                => __( 'Vehicle id', 'torqueharbor' ),
			'visits'                                    => __( 'Physical bookings and rentals', 'torqueharbor' ),
			'work_order_id'                             => __( 'Work order id', 'torqueharbor' ),
		);
	}
}
