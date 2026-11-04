<?php
/**
 * Shop and mobile fulfillment definitions with explicit local opening hours.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maintains locations without requiring an external map service.
 *
 * @since 1.0.0
 */
final class TQH_Locations {
	/**
	 * Registers guarded location changes outside any transaction.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Active command bus.
	 * @return void
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'locations.save', array( __CLASS__, 'tqh_save' ), array( 'TQH_Catalog', 'tqh_authorize_manage' ) );
	}

	/**
	 * Returns the fixed fields used by location commands and the Catalog form.
	 *
	 * Empty return-location restrictions allow any active eligible location.
	 * Opening hours use local wall-clock minutes; overnight windows are split
	 * across weekdays. They are policy inputs, not capacity assertions.
	 *
	 * @since 1.0.0
	 * @return array Fixed typed location fields.
	 */
	public static function tqh_fields(): array {
		$timezone            = TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Time zone', 'torqueharbor' ), 100, false, true );
		$timezone['default'] = 'UTC';
		return array(
			'label'               => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Location name', 'torqueharbor' ), 200, false, true ),
			'description'         => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Description', 'torqueharbor' ), 10000, true ),
			'archived'            => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Archived', 'torqueharbor' ) ),
			'visibility'          => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Visibility', 'torqueharbor' ), array( 'public', 'private' ), 'public' ),
			'timezone'            => $timezone,
			'address'             => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Shop address', 'torqueharbor' ), 2000, true ),
			'phone'               => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Telephone', 'torqueharbor' ), 64 ),
			'email'               => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Email', 'torqueharbor' ), 254 ),
			'shop_enabled'        => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Customers can visit this shop', 'torqueharbor' ), true ),
			'mobile_enabled'      => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Mobile service available', 'torqueharbor' ) ),
			'mobile_instructions' => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Mobile service instructions', 'torqueharbor' ), 5000, true ),
			'return_location_ids' => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Permitted return locations', 'torqueharbor' ), 'location' ),
			'opening_hours'       => TQH_Catalog_Values::tqh_rows(
				TQH_Guarded_Messages::tqh_get( 'Opening hours', 'torqueharbor' ),
				array(
					'weekday'      => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Weekday', 'torqueharbor' ), 1, 6 ),
					'start_minute' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Opening minute after midnight', 'torqueharbor' ), 540, 1439 ),
					'end_minute'   => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Closing minute after midnight', 'torqueharbor' ), 1020, 1440, 1 ),
				),
				28
			),
		);
	}

	/**
	 * Saves actual location policy with revision and relationship checks.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Typed location fields and optional id/revision.
	 * @param TQH_Actor        $actor Authorized catalog manager.
	 * @return array Saved location.
	 * @throws TQH_Domain_Exception When input or location policy is invalid.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		if ( ! $actor->tqh_can( 'tqh_manage_catalog' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change locations.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		$id       = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$existing = 0 < $id ? $unit->tqh_get_record( 'location', $id ) : null;
		if ( 0 < $id && null === $existing ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_location_missing', TQH_Guarded_Messages::tqh_get( 'The location is unavailable.', 'torqueharbor' ) );
		}
		$revision = TQH_Customers::tqh_revision( $payload, $existing );
		unset( $payload['id'], $payload['revision'] );
		$data = TQH_Catalog_Values::tqh_validate( $payload, self::tqh_fields(), null === $existing ? array() : $existing['data'] );
		if ( ! in_array( $data['timezone'], DateTimeZone::listIdentifiers(), true ) && 'UTC' !== $data['timezone'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_location_timezone', TQH_Guarded_Messages::tqh_get( 'Choose a valid IANA time zone.', 'torqueharbor' ) );
		}
		if ( ( ! $data['shop_enabled'] && ! $data['mobile_enabled'] ) || ( $data['shop_enabled'] && '' === $data['address'] ) || ( '' !== $data['email'] && ! TQH_Guarded_Text::tqh_email( $data['email'] ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_location_fulfillment', TQH_Guarded_Messages::tqh_get( 'Enable shop or mobile fulfillment and complete the corresponding contact details.', 'torqueharbor' ) );
		}
		TQH_Catalog_Definitions::tqh_check_links( $unit, self::tqh_fields(), $data );
		foreach ( $data['opening_hours'] as $index => $window ) {
			if ( $window['start_minute'] >= $window['end_minute'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_location_hours', TQH_Guarded_Messages::tqh_get( 'Opening time must precede closing time. Split overnight opening hours across days.', 'torqueharbor' ) );
			}
			foreach ( array_slice( $data['opening_hours'], 0, $index ) as $previous ) {
				if ( $window['weekday'] === $previous['weekday'] && $window['start_minute'] < $previous['end_minute'] && $previous['start_minute'] < $window['end_minute'] ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_location_hours', TQH_Guarded_Messages::tqh_get( 'Opening-hour windows must not overlap.', 'torqueharbor' ) );
				}
			}
		}
		$record = array(
			'label'    => $data['label'],
			'archived' => $data['archived'] ? 1 : 0,
			'status'   => $data['archived'] ? 'archived' : 'active',
			'data'     => $data,
		);
		if ( null !== $existing ) {
			$record['id'] = $id;
			TQH_Resource_Promises::tqh_subject( $unit, 'location', $record, TQH_Resource_Promises::tqh_location_policy( $record ), gmdate( 'Y-m-d H:i:s' ), true );
		}
		$saved = $unit->tqh_save_record( 'location', $record, $revision );
		$unit->tqh_enqueue(
			'location.changed',
			array(
				'location_id' => $saved['id'],
				'revision'    => $saved['revision'],
			),
			'location:' . $saved['id'] . ':' . $saved['revision']
		);
		return $saved;
	}

	/**
	 * Evaluates an actual UTC instant against local opening-hour policy.
	 *
	 * An empty schedule is explicitly unknown, not automatically open or closed.
	 * The end boundary is exclusive for pickup and inclusive for a return.
	 *
	 * @since 1.0.0
	 * @param array             $location Validated active location record.
	 * @param DateTimeImmutable $instant UTC instant.
	 * @param bool              $is_return Optional. Allow the closing boundary. Default false.
	 * @return bool|null Open, closed, or unconfigured schedule.
	 */
	public static function tqh_is_open( array $location, DateTimeImmutable $instant, bool $is_return = false ): ?bool {
		if ( array() === $location['data']['opening_hours'] ) {
			return null;
		}
		$local       = $instant->setTimezone( new DateTimeZone( $location['data']['timezone'] ) );
		$weekday     = (int) $local->format( 'w' );
		$second      = (int) $local->format( 'G' ) * 3600 + (int) $local->format( 'i' ) * 60 + (int) $local->format( 's' );
		$closing_day = null;
		if ( $is_return && 0 === $second ) {
			$previous = $instant->sub( new DateInterval( 'PT1S' ) )->setTimezone( $local->getTimezone() );
			if ( '23:59:59' === $previous->format( 'H:i:s' ) ) {
				$closing_day = (int) $previous->format( 'w' );
			}
		}
		foreach ( $location['data']['opening_hours'] as $window ) {
			if ( null !== $closing_day && $closing_day === $window['weekday'] && 1440 === $window['end_minute'] ) {
				return true;
			}
			$end = $window['end_minute'] * 60;
			if ( $weekday === $window['weekday'] && $second >= $window['start_minute'] * 60 && ( $second < $end || ( $is_return && $second === $end ) ) ) {
				return true;
			}
		}
		return false;
	}
}
