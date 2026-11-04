<?php
/**
 * Strict shared values for packages and grouped visit commands.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses only supplied units and captured actors for current domain facts.
 *
 * @since 1.0.0
 */
final class TQH_Visit_Values {
	/**
	 * Requires a bounded typed integer.
	 *
	 * @since 1.0.0
	 * @param mixed $value Untrusted typed value.
	 * @param int   $minimum Inclusive lower bound.
	 * @param int   $maximum Inclusive upper bound.
	 * @return int Validated integer.
	 */
	public static function tqh_int( mixed $value, int $minimum = 1, int $maximum = PHP_INT_MAX ): int {
		TQH_Data::tqh_require( is_int( $value ) && $minimum <= $value && $maximum >= $value );
		return $value;
	}

	/**
	 * Validates a bounded UTF-8 plain string without callbacks.
	 *
	 * @since 1.0.0
	 * @param mixed $value Typed input.
	 * @param int   $maximum Maximum bytes.
	 * @param bool  $required Whether nonempty text is mandatory.
	 * @return string Plain retained value.
	 */
	public static function tqh_text( mixed $value, int $maximum = 2000, bool $required = false ): string {
		TQH_Data::tqh_require( is_string( $value ) && $maximum >= strlen( $value ) && 1 === preg_match( '//u', $value ) );
		$value = TQH_Guarded_Text::tqh_plain( $value, true );
		TQH_Data::tqh_require( ! $required || '' !== $value );
		return $value;
	}

	/**
	 * Reads an actual current active record under the supplied guard/snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param string           $type Fixed internal type.
	 * @param int              $id Actual identifier.
	 * @return array Current eligible record.
	 */
	public static function tqh_active( TQH_Unit_Of_Work $unit, string $type, int $id ): array {
		$record = $unit->tqh_get_record( $type, $id );
		TQH_Data::tqh_require( null !== $record && 0 === $record['archived'] && 'active' === $record['status'] );
		return $record;
	}

	/**
	 * Checks current customer authority rather than copied owner identifiers.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param int              $id Actual customer.
	 * @param TQH_Actor        $actor Captured current identity.
	 * @return array Authorized active customer.
	 */
	public static function tqh_customer( TQH_Unit_Of_Work $unit, int $id, TQH_Actor $actor ): array {
		$customer = self::tqh_active( $unit, 'customer', $id );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_bookings' ) || TQH_Catalog::tqh_owns_customer( $customer, $actor ) );
		return $customer;
	}

	/**
	 * Reads an owned exact current record, including terminal historical states.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param string           $type Fixed internal type.
	 * @param int              $id Actual identifier.
	 * @param TQH_Actor        $actor Captured identity.
	 * @param int|null         $revision Optional exact current revision.
	 * @return array Current owned row.
	 */
	public static function tqh_owned( TQH_Unit_Of_Work $unit, string $type, int $id, TQH_Actor $actor, ?int $revision = null ): array {
		$record = $unit->tqh_get_record( $type, $id );
		TQH_Data::tqh_require( null !== $record && 0 === $record['archived'] && ( null === $revision || $revision === $record['revision'] ) );
		self::tqh_customer( $unit, $record['customer_id'], $actor );
		return $record;
	}

	/**
	 * Validates unique actual active definition identities.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param string           $type Fixed service or resource type.
	 * @param mixed            $values Typed list.
	 * @return array Unique current identifiers.
	 */
	public static function tqh_ids( TQH_Unit_Of_Work $unit, string $type, mixed $values ): array {
		TQH_Data::tqh_require( is_array( $values ) && array_is_list( $values ) && 100 >= count( $values ) );
		$seen = array();
		foreach ( $values as $value ) {
			$id = self::tqh_int( $value );
			TQH_Data::tqh_require( ! isset( $seen[ $id ] ) );
			$record = self::tqh_active( $unit, $type, $id );
			TQH_Data::tqh_require( 'resource' !== $type || 'staff' === ( $record['data']['role'] ?? '' ) );
			TQH_Data::tqh_require( 'service' !== $type || in_array( $record['data']['mode'], array( 'appointment', 'session' ), true ) );
			$seen[ $id ] = true;
		}
		return $values;
	}

	/**
	 * Appends an immutable local audit row without invoking observers.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded unit.
	 * @param array            $record Actual saved record.
	 * @param string           $event Fixed operation outcome.
	 * @param TQH_Actor        $actor Captured identity.
	 * @param array            $details Safe typed operation details.
	 * @return void
	 */
	public static function tqh_event( TQH_Unit_Of_Work $unit, array $record, string $event, TQH_Actor $actor, array $details = array() ): void {
		$unit->tqh_save_record(
			'visit_event',
			array(
				'parent_id'   => $record['id'],
				'customer_id' => $record['customer_id'],
				'vehicle_id'  => $record['vehicle_id'],
				'owner_id'    => $actor->tqh_user_id(),
				'code'        => $event,
				'label'       => $record['label'],
				'start_at'    => gmdate( 'Y-m-d H:i:s' ),
				'data'        => array(
					'target_type'     => $record['type'],
					'target_revision' => $record['revision'],
					'actor_digest'    => $actor->tqh_identity(),
					'details'         => $details,
				),
			)
		);
	}

	/**
	 * Hashes deterministic reviewed data with strict successful serialization.
	 *
	 * @since 1.0.0
	 * @param array $value Server-ordered typed DTO.
	 * @return string SHA256 digest.
	 */
	public static function tqh_digest( array $value ): string {
		return hash( 'sha256', wp_json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Authorizes ordinary captured identities before domain ownership checks.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed command input.
	 * @param TQH_Actor $actor Captured actor.
	 * @return bool Whether the command may enter its guard.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): bool {
		return TQH_Bookings::tqh_authorize( $payload, $actor );
	}
}
