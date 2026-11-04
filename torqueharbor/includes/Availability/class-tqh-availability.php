<?php
/**
 * Quote availability integration and event-driven hold expiration.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connects the authoritative planner without transaction-time WordPress hooks.
 *
 * @since 1.0.0
 */
final class TQH_Availability {
	/**
	 * Registers the same-unit checker and outside-unit scheduler callbacks.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Current plugin services.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		TQH_Pricing::tqh_register_availability_checker( array( __CLASS__, 'tqh_check' ) );
		TQH_Availability_Planner::tqh_register_rental_gate( array( __CLASS__, 'tqh_rental_gate' ) );
		TQH_Reservations::tqh_register( $plugin->tqh_commands() );
		add_action( 'shutdown', array( __CLASS__, 'tqh_schedule' ) );
		add_action( 'tqh_expire_reservations', array( __CLASS__, 'tqh_expire' ) );
	}

	/**
	 * Returns a quote-compatible result using the caller's actual unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent read/write unit.
	 * @param array            $request Server-built canonical availability request.
	 * @param TQH_Actor        $actor Actual current quote actor.
	 * @param array            $compound_context Optional. Trusted actual compound replacement context. Default empty.
	 * @return array State, safe reason and current definition references.
	 */
	public static function tqh_check( TQH_Unit_Of_Work $unit, array $request, TQH_Actor $actor, array $compound_context = array() ): array {
		$service = TQH_Resources::tqh_active( $unit, 'service', $request['service_id'] );
		if ( ! TQH_Catalog::tqh_visible( $unit, $service, $actor, TQH_Catalog::tqh_customer_ids( $unit, $actor ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_service_unavailable', TQH_Guarded_Messages::tqh_get( 'This service is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		$ignore = array();
		if ( array() !== $compound_context ) {
			TQH_Data::tqh_require( is_array( $compound_context['booking'] ?? null ) && is_array( $compound_context['capacity'] ?? null ) && is_string( $compound_context['component_key'] ?? null ) );
			$context = TQH_Quotes::tqh_compound_context( $unit, $request, $actor, $compound_context['booking'], $compound_context['capacity'], $compound_context['component_key'] );
			$ignore  = array( $context['capacity']['id'] );
		}
		if ( 0 < ( $request['reschedule_booking_id'] ?? 0 ) ) {
			TQH_Data::tqh_require( class_exists( 'TQH_Booking_Reschedule', false ) );
			$context = TQH_Booking_Reschedule::tqh_context( $unit, $request, $service, $actor );
			$ignore  = array( $context['capacity']['id'] );
		}
		if ( 0 < ( $request['reschedule_rental_id'] ?? 0 ) ) {
			$context = TQH_Catalog_Selection::tqh_rental_reschedule_context( $unit, $request, $service, $actor );
			$ignore  = array( $context['capacity']['id'] );
		}
		$result = TQH_Availability_Planner::tqh_plan( $unit, array( $request ), gmdate( 'Y-m-d H:i:s' ), $ignore );
		unset( $result['allocations'] );
		return $result;
	}


	/**
	 * Reads actual rental physical facts through the fixed domain producer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param int              $vehicle_id Actual eligible company unit.
	 * @param string           $start_at Proposed UTC pickup.
	 * @param string           $end_at Proposed UTC return.
	 * @param string           $now Captured UTC evaluation instant.
	 * @return array Checked physical-state result; absent source fails closed.
	 */
	public static function tqh_rental_gate( TQH_Unit_Of_Work $unit, int $vehicle_id, string $start_at, string $end_at, string $now ): array {
		if ( ! class_exists( 'TQH_Rentals', false ) ) {
			return array(
				'blocked'    => true,
				'reasons'    => array( 'rental_status_unavailable' ),
				'references' => array(),
			);
		}
		return TQH_Rentals::tqh_vehicle_availability_in_unit( $unit, $vehicle_id, $start_at, $end_at, $now );
	}

	/**
	 * Schedules only the actual next persisted held-allocation deadline.
	 *
	 * This callback runs after domain units close. No background polling loop or
	 * fixed recurrence is created when no expiring hold exists.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_schedule(): void {
		$deadline = tqh_plugin()->tqh_records()->tqh_next_allocation_expiry();
		if ( $deadline instanceof WP_Error ) {
			return;
		}
		$current = wp_next_scheduled( 'tqh_expire_reservations' );
		if ( null === $deadline ) {
			if ( false !== $current ) {
				wp_clear_scheduled_hook( 'tqh_expire_reservations' );
			}
			return;
		}
		$next = max( time() + 5, TQH_Resource_Promises::tqh_time( $deadline ) );
		if ( false !== $current && $current <= $next ) {
			return;
		}
		if ( false !== $current ) {
			wp_clear_scheduled_hook( 'tqh_expire_reservations' );
		}
		wp_schedule_single_event( $next, 'tqh_expire_reservations' );
	}

	/**
	 * Runs one bounded expiration command; shutdown schedules remaining work.
	 *
	 * Logical expiry is also enforced by every planner read. Delayed WordPress
	 * cron therefore cannot keep an expired hold occupying availability.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_expire(): void {
		tqh_plugin()->tqh_commands()->tqh_execute( 'reservations.expire', array(), TQH_Actor::tqh_system( 'reservations.expire' ), 'reservation.expire.' . wp_generate_uuid4() );
	}

	/**
	 * Selects a real available primary staff member before authoritative pricing.
	 *
	 * Every candidate uses current server rules and its effective duration.
	 * Price strategy compares actual charged totals, not an invented resource
	 * cost. The selected resource becomes part of the immutable quote selection.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Existing consistent unit.
	 * @param array             $evaluation Authorized canonical Catalog result.
	 * @param DateTimeImmutable $now Captured pricing instant.
	 * @return array Authorized evaluation with a bound primary staff selection.
	 */
	public static function tqh_assign_staff( TQH_Unit_Of_Work $unit, array $evaluation, DateTimeImmutable $now ): array {
		$result = self::tqh_staff_candidate( $unit, $evaluation, $now );
		if ( null === $result ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_staff_unavailable', TQH_Guarded_Messages::tqh_get( 'No eligible staff member is available for the complete selection. Choose another time.', 'torqueharbor' ) );
		}
		return $result;
	}

	/**
	 * Evaluates available staff without turning an ordinary full slot into an error.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Current consistent unit.
	 * @param array             $evaluation Authorized Catalog evaluation.
	 * @param DateTimeImmutable $now Captured UTC pricing instant.
	 * @return array|null Bound evaluation or no eligible available primary staff.
	 */
	public static function tqh_staff_candidate( TQH_Unit_Of_Work $unit, array $evaluation, DateTimeImmutable $now ): ?array {
		if ( 'request' === $evaluation['service']['data']['mode'] || 0 < $evaluation['selection']['staff_id'] ) {
			return $evaluation;
		}
		$primary = null;
		foreach ( $evaluation['resource_requirements'] as $requirement ) {
			if ( 'staff' === $requirement['role'] ) {
				$primary = $requirement;
				break;
			}
		}
		if ( null === $primary ) {
			return $evaluation;
		}
		$ignore    = isset( $evaluation['reschedule']['capacity']['id'] ) ? array( $evaluation['reschedule']['capacity']['id'] ) : array();
		$selection = $evaluation['selection'];
		$strategy  = $evaluation['service']['data']['assignment_strategy'] ?? 'workload';
		$best      = null;
		$rank      = null;
		$offset    = 0;
		do {
			$page = $unit->tqh_find_records(
				'resource',
				array(
					'code'     => 'staff',
					'archived' => 0,
					'status'   => 'active',
				),
				500,
				$offset
			);
			foreach ( $page as $definition ) {
				if ( ! TQH_Resources::tqh_eligible( $definition, $evaluation['service']['id'], $selection['location_id'], 'staff' ) || ( array() !== $primary['resource_ids'] && ! in_array( $definition['id'], $primary['resource_ids'], true ) ) ) {
					continue;
				}
				$candidate                          = $evaluation;
				$candidate['selection']['staff_id'] = $definition['id'];
				$rules                              = TQH_Rule_Evaluation::tqh_read( $unit, $candidate );
				$built                              = TQH_Quote_Builder::tqh_build( $candidate, $rules['rules'], $now );
				$request                            = TQH_Quote_Availability::tqh_request( $built['evaluation'] );
				$plan                               = TQH_Availability_Planner::tqh_plan( $unit, array( $request ), $now->format( 'Y-m-d H:i:s' ), $ignore );
				if ( 'available' !== $plan['state'] ) {
					continue;
				}
				$workload = TQH_Availability_Planner::tqh_workload( $unit, $definition, TQH_Resource_Promises::tqh_time( $request['start_at'] ), TQH_Resource_Promises::tqh_time( $request['end_at'] ), $now->format( 'Y-m-d H:i:s' ), $ignore );
				$price    = $built['pricing']['known_charges']['gross_minor'];
				$current  = 'price' === $strategy ? array( $price, $workload, $definition['id'] ) : array( $workload, $price, $definition['id'] );
				if ( null === $rank || $current < $rank ) {
					$rank = $current;
					$best = $candidate;
				}
			}
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
			$more   = 500 === count( $page );
		} while ( $more );
		return $best;
	}
}
