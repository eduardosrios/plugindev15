<?php
/**
 * Shared embed attributes and current entity validation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes the same bounded choices for every native host.
 *
 * @since 1.0.0
 */
final class TQH_Public_Attributes {
	/**
	 * Returns the complete public embed defaults.
	 *
	 * @since 1.0.0
	 * @return array Fixed public choices.
	 */
	public static function tqh_defaults(): array {
		return array(
			'view'                => 'booking',
			'service_id'          => 0,
			'category_id'         => 0,
			'location_id'         => 0,
			'vehicle_category_id' => 0,
			'staff_id'            => 0,
			'rental_vehicle_id'   => 0,
			'show_filters'        => true,
			'show_faq'            => true,
			'popup'               => false,
			'trigger_label'       => 'Book a service',
		);
	}

	/**
	 * Accepts only documented embed choices and strict native scalar values.
	 *
	 * @since 1.0.0
	 * @param array $attributes Host-provided embed values.
	 * @return array|WP_Error Complete normalized choices or a validation failure.
	 */
	public static function tqh_normalize( array $attributes ): array|WP_Error {
		$values = self::tqh_defaults();
		if ( array() !== array_diff( array_keys( $attributes ), array_keys( $values ) ) ) {
			return new WP_Error( 'tqh_embed_attribute', __( 'An unknown booking display option was supplied.', 'torqueharbor' ) );
		}
		foreach ( $attributes as $key => $value ) {
			if ( in_array( $key, array( 'service_id', 'category_id', 'location_id', 'vehicle_category_id', 'staff_id', 'rental_vehicle_id' ), true ) ) {
				if ( is_string( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) ) {
					$value = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
				}
				if ( ! is_int( $value ) || 0 > $value ) {
					return new WP_Error( 'tqh_embed_identifier', __( 'Choose a valid booking display selection.', 'torqueharbor' ) );
				}
			} elseif ( in_array( $key, array( 'show_filters', 'show_faq', 'popup' ), true ) ) {
				if ( in_array( $value, array( '1', 'true' ), true ) ) {
					$value = true;
				} elseif ( in_array( $value, array( '0', 'false' ), true ) ) {
					$value = false;
				}
				if ( ! is_bool( $value ) ) {
					return new WP_Error( 'tqh_embed_boolean', __( 'Choose a valid booking display switch.', 'torqueharbor' ) );
				}
			} elseif ( 'view' === $key ) {
				if ( ! in_array( $value, array( 'booking', 'catalog', 'portal' ), true ) ) {
					return new WP_Error( 'tqh_embed_view', __( 'Choose a booking, catalog, or portal view.', 'torqueharbor' ) );
				}
			} else {
				if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) || 100 < mb_strlen( $value, 'UTF-8' ) ) {
					return new WP_Error( 'tqh_embed_label', __( 'Use a booking button label of at most 100 characters.', 'torqueharbor' ) );
				}
				$value = sanitize_text_field( $value );
			}
			$values[ $key ] = $value;
		}
		if ( $values['popup'] && '' === trim( $values['trigger_label'] ) ) {
			return new WP_Error( 'tqh_embed_label', __( 'Enter a label for the booking button.', 'torqueharbor' ) );
		}
		return $values;
	}

	/**
	 * Revalidates actual active entities inside the current consistent read.
	 *
	 * Staff choices identify scheduling resources rather than WordPress users.
	 * No customer-owned rental vehicle or private label is exposed by presets.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current read unit.
	 * @param array            $attributes Complete normalized attributes.
	 * @param TQH_Actor        $actor Actual trusted reader.
	 * @return array Current selected records, internal to the renderer.
	 */
	public static function tqh_records( TQH_Unit_Of_Work $unit, array $attributes, TQH_Actor $actor ): array {
		$records   = array();
		$customers = TQH_Catalog::tqh_customer_ids( $unit, $actor );
		$manager   = $actor->tqh_can( 'tqh_manage_catalog' ) || $actor->tqh_can( 'tqh_manage_bookings' );
		foreach ( array(
			'service_id'          => 'service',
			'category_id'         => 'service_category',
			'location_id'         => 'location',
			'vehicle_category_id' => 'vehicle_category',
			'staff_id'            => 'resource',
			'rental_vehicle_id'   => 'vehicle',
		) as $key => $type ) {
			if ( 0 === $attributes[ $key ] ) {
				continue;
			}
			$record = $unit->tqh_get_record( $type, $attributes[ $key ] );
			if ( null === $record || 0 !== $record['archived'] || 'active' !== $record['status'] ) {
				self::tqh_unavailable();
			}
			if ( 'service' === $type ) {
				if ( ! TQH_Catalog::tqh_visible( $unit, $record, $actor, $customers ) ) {
					self::tqh_unavailable();
				}
			} elseif ( ! $manager && 'private' === ( $record['data']['visibility'] ?? 'public' ) ) {
				self::tqh_unavailable();
			}
			if ( 'staff_id' === $key && 'staff' !== $record['code'] ) {
				self::tqh_unavailable();
			}
			if ( 'rental_vehicle_id' === $key && ( 0 !== $record['customer_id'] || 'company' !== ( $record['data']['ownership'] ?? '' ) || true !== ( $record['data']['rentable'] ?? false ) ) ) {
				self::tqh_unavailable();
			}
			$records[ $key ] = $record;
		}
		if ( isset( $records['service_id'] ) ) {
			$service = $records['service_id'];
			if ( 0 < $attributes['category_id'] && $attributes['category_id'] !== $service['parent_id'] ) {
				self::tqh_unavailable();
			}
			foreach ( array(
				'location_id'         => 'location_ids',
				'vehicle_category_id' => 'vehicle_category_ids',
			) as $key => $field ) {
				if ( 0 < $attributes[ $key ] && array() !== $service['data'][ $field ] && ! in_array( $attributes[ $key ], $service['data'][ $field ], true ) ) {
					self::tqh_unavailable();
				}
			}
			if ( isset( $records['rental_vehicle_id'] ) && 'rental' !== $service['data']['mode'] ) {
				self::tqh_unavailable();
			}
		}
		if ( isset( $records['staff_id'] ) ) {
			$staff = $records['staff_id'];
			if ( ( 0 < $attributes['location_id'] && 0 < $staff['location_id'] && $attributes['location_id'] !== $staff['location_id'] ) || ( 0 < $attributes['service_id'] && array() !== $staff['data']['service_ids'] && ! in_array( $attributes['service_id'], $staff['data']['service_ids'], true ) ) ) {
				self::tqh_unavailable();
			}
		}
		return $records;
	}

	/**
	 * Refuses a stale, incompatible or undiscoverable preselection.
	 *
	 * @since 1.0.0
	 * @return never
	 */
	private static function tqh_unavailable(): never {
		TQH_Domain_Exception::tqh_raise( 'tqh_embed_selection', TQH_Guarded_Messages::tqh_get( 'A preselected booking choice is unavailable. Please contact the service provider.', 'torqueharbor' ) );
	}
}
