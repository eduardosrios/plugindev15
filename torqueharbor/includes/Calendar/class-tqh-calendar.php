<?php
/**
 * Actual authorized booking and rental calendar projections.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps calendar information minimal and tied to current domain authority.
 *
 * @since 1.0.0
 */
final class TQH_Calendar {

	/**
	 * Installation namespace prepared outside guarded units.
	 *
	 * @var string
	 */
	private static string $tqh_installation = '';

	/**
	 * Binds stable event identities to this actual installation.
	 *
	 * @since 1.0.0
	 * @param string $installation SHA256 of the actual installation home URL.
	 * @return void
	 */
	public static function tqh_configure( string $installation ): void {
		TQH_Data::tqh_require( 1 === preg_match( '/^[a-f0-9]{64}$/D', $installation ) && '' === self::$tqh_installation );
		self::$tqh_installation = $installation;
	}

	/**
	 * Returns exact authorized individual ICS bytes without a fabricated slot.
	 *
	 * @since 1.0.0
	 * @param string    $type Actual booking, assessment_request or rental.
	 * @param int       $id Actual target identifier.
	 * @param TQH_Actor $actor Actual current owner or domain staff.
	 * @return string|WP_Error Calendar bytes or refusal.
	 */
	public static function tqh_download( string $type, int $id, TQH_Actor $actor ): string|WP_Error {
		$result = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $type, $id, $actor ): array {
				TQH_Data::tqh_require( TQH_Protocol_Policy::tqh_current( $unit )['data']['calendar_enabled'] && in_array( $type, array( 'booking', 'assessment_request', 'rental' ), true ) );
				$row = 'rental' === $type ? TQH_Rentals::tqh_access( $unit, $id, $actor ) : TQH_Bookings::tqh_access( $unit, $type, $id, $actor );
				TQH_Data::tqh_require( is_string( $row['start_at'] ) && is_string( $row['end_at'] ) && $row['start_at'] < $row['end_at'] );
				return array( 'event' => self::tqh_event( $unit, $row ) );
			}
		);
		return $result instanceof WP_Error ? $result : TQH_ICalendar::tqh_write( array( $result['event'] ) );
	}

	/**
	 * Reads current authorized event rows in a bounded requested UTC window.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual consistent unit.
	 * @param TQH_Actor        $actor Actual captured owner/staff authority.
	 * @param string           $scope Fixed all, asset or staff scope.
	 * @param int              $subject_id Actual asset or staff resource, zero for all.
	 * @param string           $from Inclusive UTC window start.
	 * @param string           $until Exclusive UTC window end.
	 * @return array Minimal actual event DTOs.
	 */
	public static function tqh_events_in_unit( TQH_Unit_Of_Work $unit, TQH_Actor $actor, string $scope, int $subject_id, string $from, string $until ): array {
		TQH_Data::tqh_require( TQH_Protocol_Policy::tqh_current( $unit )['data']['calendar_enabled'] && in_array( $scope, array( 'all', 'asset', 'staff' ), true ) && TQH_API_Values::tqh_instant( $from ) < TQH_API_Values::tqh_instant( $until ) );
		if ( 'asset' === $scope ) {
			$vehicle = TQH_API_Values::tqh_record( $unit, 'vehicle', $subject_id );
			TQH_Data::tqh_require( TQH_Local_API::tqh_visible( $unit, $vehicle, $actor ) );
		} elseif ( 'staff' === $scope ) {
			$resource = TQH_API_Values::tqh_record( $unit, 'resource', $subject_id );
			TQH_Data::tqh_require( 'staff' === ( $resource['data']['role'] ?? '' ) && 'active' === $resource['status'] && ( $actor->tqh_can( 'tqh_manage_staff' ) || in_array( $subject_id, array_column( TQH_Access::tqh_staff_resources( $unit, $actor ), 'id' ), true ) ) );
		} else {
			TQH_Data::tqh_require( 0 === $subject_id );
		}
		$events = array();
		foreach ( array( 'booking', 'assessment_request', 'rental' ) as $type ) {
			foreach ( TQH_API_Values::tqh_rows( $unit, $type, array( 'archived' => 0 ) ) as $row ) {
				if ( ! is_string( $row['start_at'] ) || ! is_string( $row['end_at'] ) || $row['start_at'] >= $until || $row['end_at'] <= $from || ( 'asset' === $scope && $row['vehicle_id'] !== $subject_id ) ) {
					continue;
				}
				$visible = TQH_Local_API::tqh_visible( $unit, $row, $actor );
				if ( 'staff' === $scope ) {
					$assigned = self::tqh_assigned( $unit, $row, $subject_id );
					$visible  = $assigned && ( $visible || $actor->tqh_can( 'tqh_manage_staff' ) || 'booking' === $type );
				}
				if ( $visible ) {
					$events[] = self::tqh_event( $unit, $row );
					TQH_Data::tqh_require( 5000 >= count( $events ) );
				}
			}
		}
		usort( $events, static fn( array $a, array $b ): int => array( $a['start_at'], $a['uid'] ) <=> array( $b['start_at'], $b['uid'] ) );
		return $events;
	}

	/**
	 * Builds a minimal event independently of private billing or provider data.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $row Actual authorized scheduled domain target.
	 * @return array Exact safe event DTO.
	 */
	public static function tqh_event( TQH_Unit_Of_Work $unit, array $row ): array {
		TQH_Data::tqh_require( '' !== self::$tqh_installation );
		$capacity_id = $row['data']['capacity_reservation_id'] ?? 0;
		$capacity    = 0 < $capacity_id ? $unit->tqh_get_record( 'capacity_reservation', $capacity_id ) : null;
		if ( null !== $capacity ) {
			TQH_Data::tqh_require( $capacity['parent_id'] === $row['id'] && ( $capacity['data']['owner_type'] ?? '' ) === $row['type'] && $capacity['customer_id'] === $row['customer_id'] && $capacity['vehicle_id'] === $row['vehicle_id'] );
		}
		$occupancy = null === $capacity ? 'none' : $capacity['status'];
		$expired   = 'expired' === $occupancy || ( 'held' === $occupancy && ( $capacity['data']['expires_at'] ?? '' ) <= gmdate( 'Y-m-d H:i:s' ) );
		$cancelled = in_array( $row['status'], array( 'canceled', 'cancelled', 'rejected', 'expired', 'no_show' ), true ) || ( 'scheduled' === $row['status'] && $expired );
		$confirmed = in_array( $row['status'], array( 'in_progress', 'started', 'returned', 'completed' ), true ) || ( 'confirmed' === $occupancy && 'approved' === ( $row['data']['approval'] ?? '' ) );
		$location  = 0 < $row['location_id'] ? $unit->tqh_get_record( 'location', $row['location_id'] ) : null;
		$summary   = 'rental' === $row['type'] ? TQH_Guarded_Messages::tqh_get( 'Vehicle rental', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Vehicle service appointment', 'torqueharbor' );
		return array(
			'uid'         => 'tqh-' . substr( self::$tqh_installation, 0, 24 ) . '-' . $row['type'] . '-' . $row['id'] . '@local.torqueharbor',
			'revision'    => $row['revision'],
			'updated_at'  => $row['updated_at'],
			'start_at'    => $row['start_at'],
			'end_at'      => $row['end_at'],
			'status'      => $cancelled ? 'CANCELLED' : ( $confirmed ? 'CONFIRMED' : 'TENTATIVE' ),
			'summary'     => $summary,
			/* translators: %s: Public record type and identifier. */
			'description' => sprintf( TQH_Guarded_Messages::tqh_get( 'Reference %s. Check TorqueHarbor for current approval and availability.', 'torqueharbor' ), $row['type'] . '-' . $row['id'] ),
			'location'    => null === $location || 0 !== $location['archived'] ? '' : mb_strcut( $location['label'], 0, 200, 'UTF-8' ),
		);
	}

	/**
	 * Generates an attachment only for a verified current actual recipient.
	 *
	 * @since 1.0.0
	 * @param array $binding Trusted fixed target/audience/customer/staff/recipient binding.
	 * @return array|WP_Error Safe actual attachment bytes or refusal.
	 */
	public static function tqh_attachment_for_notification( array $binding ): array|WP_Error {
		$user   = 'staff' === ( $binding['audience'] ?? '' ) ? get_userdata( $binding['staff_user_id'] ?? 0 ) : false;
		$staff  = false === $user ? null : array(
			'id'    => (int) $user->ID,
			'email' => (string) $user->user_email,
		);
		$result = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $binding, $staff ): array {
				TQH_API_Values::tqh_shape( $binding, array( 'target_type', 'target_id', 'audience', 'customer_id', 'staff_user_id', 'resource_id', 'recipient' ) );
				$policy = TQH_Protocol_Policy::tqh_current( $unit )['data'];
				TQH_Data::tqh_require( $policy['calendar_enabled'] && $policy['attachments_enabled'] && in_array( $binding['target_type'], array( 'booking', 'assessment_request', 'rental' ), true ) && is_string( $binding['recipient'] ) );
				$row = TQH_API_Values::tqh_record( $unit, $binding['target_type'], TQH_API_Values::tqh_integer( $binding['target_id'], 1 ) );
				TQH_Data::tqh_require( is_string( $row['start_at'] ) && is_string( $row['end_at'] ) && $row['start_at'] < $row['end_at'] && $row['customer_id'] === $binding['customer_id'] );
				$customer = TQH_API_Values::tqh_record( $unit, 'customer', $row['customer_id'] );
				if ( 'customer' === $binding['audience'] ) {
					TQH_Data::tqh_require( 0 === $binding['staff_user_id'] && 0 === $binding['resource_id'] && strtolower( $customer['data']['email'] ?? '' ) === strtolower( $binding['recipient'] ) && TQH_Guarded_Text::tqh_email( $binding['recipient'] ) );
				} else {
					$resource = TQH_API_Values::tqh_record( $unit, 'resource', TQH_API_Values::tqh_integer( $binding['resource_id'], 1 ) );
					TQH_Data::tqh_require(
						'staff' === $binding['audience'] && null !== $staff && $staff['id'] === $binding['staff_user_id'] && strtolower( $staff['email'] ) === strtolower( $binding['recipient'] ) && 'staff' === ( $resource['data']['role'] ?? '' ) && 'active' === $resource['status'] && $resource['staff_id'] === $binding['staff_user_id'] && self::tqh_assigned( $unit, $row, $resource['id'] )
					);
				}
				$event                 = self::tqh_event( $unit, $row );
				$event['description'] .= ' ' . ( 'staff' === $binding['audience'] ? TQH_Guarded_Messages::tqh_get( 'Staff assignment.', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Your appointment.', 'torqueharbor' ) );
				return array( 'event' => $event );
			}
		);
		return $result instanceof WP_Error ? $result : array(
			'name'    => 'torqueharbor-appointment.ics',
			'type'    => 'text/calendar',
			'content' => TQH_ICalendar::tqh_write( array( $result['event'] ) ),
		);
	}

	/**
	 * Requires actual reciprocal capacity/target links before exposing assignment.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $row Actual scheduled booking, request or rental.
	 * @param int              $resource_id Actual current staff resource.
	 * @return bool Whether this exact target has the actual resource allocation.
	 */
	private static function tqh_assigned( TQH_Unit_Of_Work $unit, array $row, int $resource_id ): bool {
		$id       = $row['data']['capacity_reservation_id'] ?? 0;
		$capacity = is_int( $id ) && 0 < $id ? $unit->tqh_get_record( 'capacity_reservation', $id ) : null;
		return null !== $capacity && 0 === $capacity['archived'] && $capacity['parent_id'] === $row['id'] && ( $capacity['data']['owner_type'] ?? null ) === $row['type'] && $capacity['customer_id'] === $row['customer_id'] && $capacity['vehicle_id'] === $row['vehicle_id'] && array() !== $unit->tqh_find_allocations(
			array(
				'record_id'     => $id,
				'resource_type' => 'resource',
				'resource_id'   => $resource_id,
			),
			1
		);
	}
}
