<?php
/**
 * Current ownership, assignment and granular portal control boundaries.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rechecks actual identities without invoking WordPress inside guarded units.
 *
 * @since 1.0.0
 */
final class TQH_Access {

	/**
	 * Registers the two bounded plugin profile and schedule mutations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual initialized command bus.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'access.profile.save', array( __CLASS__, 'tqh_save_profile' ), array( __CLASS__, 'tqh_authorize' ) );
		$bus->tqh_register( 'access.staff_schedule.save', array( __CLASS__, 'tqh_save_schedule' ), array( __CLASS__, 'tqh_authorize' ) );
	}

	/**
	 * Requires an actual positive account before current guarded object checks.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed fixed command input.
	 * @param TQH_Actor $actor Server-captured account, never a submitted identity.
	 * @return true|WP_Error Initial account authorization.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): true|WP_Error {
		return 0 < $actor->tqh_user_id() && $actor->tqh_can( 'tqh_view_own' ) ? true : new WP_Error( 'tqh_access_account', TQH_Guarded_Messages::tqh_get( 'Sign in to your authorized account before continuing.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Rejects missing or additional fixed command fields without coercion.
	 *
	 * @since 1.0.0
	 * @param array $payload Submitted typed object.
	 * @param array $required Exact required names.
	 * @param array $optional Optional. Additional permitted names. Default empty.
	 */
	public static function tqh_shape( array $payload, array $required, array $optional = array() ): void {
		TQH_Data::tqh_require( array() === array_diff( $required, array_keys( $payload ) ) && array() === array_diff( array_keys( $payload ), array_merge( $required, $optional ) ) );
	}

	/**
	 * Reads one active customer only through current account or guest provenance.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param int              $id Actual positive customer identity.
	 * @param TQH_Actor        $actor Trusted real account or verified public session.
	 * @return array Current customer; no email matching or copied-owner shortcut.
	 */
	public static function tqh_customer( TQH_Unit_Of_Work $unit, int $id, TQH_Actor $actor ): array {
		$customer = 0 < $id ? $unit->tqh_get_record( 'customer', $id ) : null;
		$context  = $actor->tqh_context();
		$account  = null !== $customer && 0 < $actor->tqh_user_id() && $actor->tqh_user_id() === $customer['owner_id'];
		$form     = null !== $customer && 0 === $customer['owner_id'] && 'public' === $actor->tqh_kind() && is_string( $context['fingerprint'] ?? null ) && '' !== $context['fingerprint'] && is_string( $customer['data']['intake_fingerprint'] ?? null ) && hash_equals( $customer['data']['intake_fingerprint'], $context['fingerprint'] );
		if ( null === $customer || 0 !== $customer['archived'] || 'active' !== $customer['status'] || ( ! $account && ! $form ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_access_missing', TQH_Guarded_Messages::tqh_get( 'This account record is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		return $customer;
	}

	/**
	 * Resolves every current active staff resource for exactly this account.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Caller-owned current unit.
	 * @param TQH_Actor        $actor Actual positive account with own-view authority.
	 * @return array Actual staff resources, never client-supplied assignments.
	 */
	public static function tqh_staff_resources( TQH_Unit_Of_Work $unit, TQH_Actor $actor ): array {
		if ( 0 >= $actor->tqh_user_id() || ! $actor->tqh_can( 'tqh_view_own' ) ) {
			return array();
		}
		$items  = array();
		$offset = 0;
		do {
			$rows = $unit->tqh_find_records(
				'resource',
				array(
					'staff_id' => $actor->tqh_user_id(),
					'code'     => 'staff',
					'archived' => 0,
					'status'   => 'active',
				),
				100,
				$offset
			);
			foreach ( $rows as $row ) {
				if ( 'staff' === ( $row['data']['role'] ?? null ) ) {
					$items[] = $row;
				}
			}
			$count  = count( $rows );
			$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
		} while ( 100 === $count );
		return $items;
	}

	/**
	 * Verifies current linked customer/vehicle identity before any staff exposure.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $record Current actual booking or job.
	 * @return bool Whether the current customer and vehicle still match.
	 */
	private static function tqh_current_links( TQH_Unit_Of_Work $unit, array $record ): bool {
		$customer = $unit->tqh_get_record( 'customer', $record['customer_id'] );
		$vehicle  = $unit->tqh_get_record( 'vehicle', $record['vehicle_id'] );
		return null !== $customer && null !== $vehicle && 0 === $customer['archived'] && 'active' === $customer['status'] && 0 === $vehicle['archived'] && 'active' === $vehicle['status'] && $vehicle['customer_id'] === $customer['id'] && 'customer' === ( $vehicle['data']['ownership'] ?? null );
	}

	/**
	 * Resolves current booking allocation or actual job technician assignment.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $record Actual booking/work_order with its current revision.
	 * @param TQH_Actor        $actor Trusted actual staff account.
	 * @return bool Current staff assignment, without global manager escalation.
	 */
	public static function tqh_staff_assigned( TQH_Unit_Of_Work $unit, array $record, TQH_Actor $actor ): bool {
		if ( ! in_array( $record['type'] ?? '', array( 'booking', 'work_order' ), true ) || ! is_int( $record['id'] ?? null ) ) {
			return false;
		}
		$current = $unit->tqh_get_record( $record['type'], $record['id'] );
		if ( null === $current || 0 !== $current['archived'] || $current['revision'] !== $record['revision'] || ! self::tqh_current_links( $unit, $current ) ) {
			return false;
		}
		$resources = self::tqh_staff_resources( $unit, $actor );
		if ( 'work_order' === $current['type'] ) {
			return array() !== array_intersect( array_column( $resources, 'id' ), $current['data']['technician_resource_ids'] ?? array() );
		}
		$id = $current['data']['capacity_reservation_id'] ?? 0;
		if ( ! is_int( $id ) || 0 >= $id ) {
			return false;
		}
		$reservation = $unit->tqh_get_record( 'capacity_reservation', $id );
		if ( null === $reservation || 0 !== $reservation['archived'] || $reservation['parent_id'] !== $current['id'] || 'booking' !== ( $reservation['data']['owner_type'] ?? null ) || $reservation['customer_id'] !== $current['customer_id'] || $reservation['vehicle_id'] !== $current['vehicle_id'] ) {
			return false;
		}
		foreach ( $resources as $resource ) {
			$rows = $unit->tqh_find_allocations(
				array(
					'record_id'     => $id,
					'resource_type' => 'resource',
					'resource_id'   => $resource['id'],
				),
				1
			);
			if ( array() !== $rows ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Requires the explicit own-booking grant and current assignment together.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded command unit.
	 * @param array            $record Actual current booking.
	 * @param TQH_Actor        $actor Actual current staff identity.
	 * @return bool Narrow authority for the parent's permitted operational actions.
	 */
	public static function tqh_staff_booking( TQH_Unit_Of_Work $unit, array $record, TQH_Actor $actor ): bool {
		return 'booking' === ( $record['type'] ?? '' ) && $actor->tqh_can( 'tqh_manage_own_bookings' ) && self::tqh_staff_assigned( $unit, $record, $actor );
	}

	/**
	 * Allows contact viewing only for a currently assigned actual customer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param int              $customer_id Explicit actual customer identity.
	 * @param TQH_Actor        $actor Actual staff account with contact-view grant.
	 * @return bool Actual assigned booking/job relationship; no profile-edit authority.
	 */
	public static function tqh_staff_customer( TQH_Unit_Of_Work $unit, int $customer_id, TQH_Actor $actor ): bool {
		if ( ! $actor->tqh_can( 'tqh_view_own_customers' ) || 0 >= $customer_id ) {
			return false;
		}
		foreach ( array( 'booking', 'work_order' ) as $type ) {
			$offset = 0;
			do {
				$rows = $unit->tqh_find_records(
					$type,
					array(
						'customer_id' => $customer_id,
						'archived'    => 0,
					),
					100,
					$offset
				);
				foreach ( $rows as $row ) {
					if ( self::tqh_staff_assigned( $unit, $row, $actor ) ) {
						return true;
					}
				}
				$count  = count( $rows );
				$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
			} while ( 100 === $count );
		}
		return false;
	}

	/**
	 * Returns fixed plugin profile fields for exact native controls and validation.
	 *
	 * @since 1.0.0
	 * @return array Portal display-name and IANA-timezone definitions.
	 */
	public static function tqh_profile_fields(): array {
		return array(
			'display_name' => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Portal display name', 'torqueharbor' ), 200, false, true ),
			'timezone'     => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Portal time zone', 'torqueharbor' ), DateTimeZone::listIdentifiers(), 'UTC' ),
		);
	}

	/**
	 * Saves only this account's plugin profile, without changing WordPress identity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Exact id/revision/display_name/timezone.
	 * @param TQH_Actor        $actor Actual owning positive account.
	 * @return array Saved plugin profile record.
	 */
	public static function tqh_save_profile( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_shape( $payload, array( 'id', 'revision', 'display_name', 'timezone' ) );
		TQH_Data::tqh_require( 0 < $actor->tqh_user_id() && $actor->tqh_can( 'tqh_view_own' ) );
		if ( array() !== self::tqh_staff_resources( $unit, $actor ) && ! $actor->tqh_can( 'tqh_edit_own_profile' ) && ! $actor->tqh_can( 'tqh_manage_staff' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_access_profile', TQH_Guarded_Messages::tqh_get( 'Your staff profile permission is disabled.', 'torqueharbor' ) );
		}
		TQH_Data::tqh_require( is_int( $payload['id'] ) && 0 <= $payload['id'] && is_int( $payload['revision'] ) && 0 <= $payload['revision'] );
		$id       = $payload['id'];
		$existing = 0 < $id ? $unit->tqh_get_record( 'access_profile', $id ) : null;
		TQH_Data::tqh_require( 0 === $id || ( null !== $existing && 0 === $existing['archived'] && $actor->tqh_user_id() === $existing['owner_id'] ) );
		TQH_Data::tqh_require( null === $existing ? 0 === $payload['revision'] : $payload['revision'] === $existing['revision'] );
		$revision = null === $existing ? null : $existing['revision'];
		$rows     = $unit->tqh_find_records(
			'access_profile',
			array(
				'owner_id' => $actor->tqh_user_id(),
				'archived' => 0,
			),
			2
		);
		TQH_Data::tqh_require( count( $rows ) < 2 && ( array() === $rows || $id === $rows[0]['id'] ) );
		unset( $payload['id'], $payload['revision'] );
		$data   = TQH_Catalog_Values::tqh_validate( $payload, self::tqh_profile_fields() );
		$record = array(
			'owner_id' => $actor->tqh_user_id(),
			'code'     => 'account',
			'label'    => $data['display_name'],
			'status'   => 'active',
			'archived' => 0,
			'data'     => $data,
		);
		if ( 0 < $id ) {
			$record['id'] = $id;
		}
		return $unit->tqh_save_record( 'access_profile', $record, $revision );
	}

	/**
	 * Returns the one capability and exact fields belonging to a schedule section.
	 *
	 * @since 1.0.0
	 * @param string $section Fixed weekly, special_days or days_off section.
	 * @return array Capability and allowed policy keys.
	 */
	public static function tqh_schedule_section( string $section ): array {
		$sections = array(
			'weekly'       => array(
				'capability' => 'tqh_edit_own_schedule',
				'fields'     => array( 'timezone', 'weekly', 'breaks' ),
			),
			'special_days' => array(
				'capability' => 'tqh_edit_own_special_days',
				'fields'     => array( 'special_dates', 'special_breaks' ),
			),
			'days_off'     => array(
				'capability' => 'tqh_edit_own_days_off',
				'fields'     => array( 'annual_closed', 'closed_dates' ),
			),
		);
		TQH_Data::tqh_require( isset( $sections[ $section ] ) );
		return $sections[ $section ];
	}

	/**
	 * Changes only one permitted own schedule section, preserving actual promises.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit under scheduler lock.
	 * @param array            $payload Exact resource_id/revision/section/typed values.
	 * @param TQH_Actor        $actor Actual staff account or staff manager.
	 * @return array Actual saved scheduling resource.
	 */
	public static function tqh_save_schedule( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_shape( $payload, array( 'resource_id', 'revision', 'section', 'values' ) );
		TQH_Data::tqh_require( is_int( $payload['resource_id'] ) && 0 < $payload['resource_id'] && is_int( $payload['revision'] ) && is_string( $payload['section'] ) && is_array( $payload['values'] ) );
		$section  = self::tqh_schedule_section( $payload['section'] );
		$resource = $unit->tqh_get_record( 'resource', $payload['resource_id'] );
		$manager  = $actor->tqh_can( 'tqh_manage_staff' );
		TQH_Data::tqh_require( null !== $resource && 0 === $resource['archived'] && 'active' === $resource['status'] && 'staff' === $resource['code'] && 'staff' === ( $resource['data']['role'] ?? null ) && $payload['revision'] === $resource['revision'] );
		if ( ! $manager && ( 0 >= $actor->tqh_user_id() || $actor->tqh_user_id() !== $resource['staff_id'] || ! $actor->tqh_can( 'tqh_view_own' ) || ! $actor->tqh_can( $section['capability'] ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_access_schedule', TQH_Guarded_Messages::tqh_get( 'You cannot change this staff schedule section.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		self::tqh_shape( $payload['values'], $section['fields'] );
		$policy                   = array_replace( $resource['data']['schedule'], $payload['values'] );
		$policy                   = TQH_Resource_Policy::tqh_validate( $policy, $resource['quantity'] );
		$next                     = $resource;
		$next['data']['schedule'] = $policy;
		TQH_Resource_Promises::tqh_resource( $unit, $resource, $next, gmdate( 'Y-m-d H:i:s' ) );
		return $unit->tqh_save_record(
			'resource',
			array(
				'id'   => $resource['id'],
				'data' => $next['data'],
			),
			$resource['revision']
		);
	}
}
