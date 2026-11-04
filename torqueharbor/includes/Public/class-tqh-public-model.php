<?php
/**
 * Customer-safe discovery for the shared public booking interface.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads real choices and configured intake definitions without reserving capacity.
 *
 * @since 1.0.0
 */
final class TQH_Public_Model {
	/**
	 * Builds current public choices from one coherent read snapshot.
	 *
	 * @since 1.0.0
	 * @param array     $attributes Complete normalized embed attributes.
	 * @param TQH_Actor $actor Actual trusted reader.
	 * @return array|WP_Error Customer-safe discovery model.
	 */
	public static function tqh_read( array $attributes, TQH_Actor $actor ): array|WP_Error {
		$maps = function_exists( 'tqh_maps_public_config' ) ? tqh_maps_public_config() : array( 'enabled' => false );
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $attributes, $actor, $maps ): array {
				TQH_Public_Attributes::tqh_records( $unit, $attributes, $actor );
				$customers = TQH_Catalog::tqh_customer_ids( $unit, $actor );
				$model     = array(
					'maps'               => $maps,
					'services'           => array(),
					'categories'         => array(),
					'locations'          => array(),
					'vehicle_categories' => array(),
					'staff'              => array(),
					'rental_vehicles'    => array(),
					'customers'          => array(),
					'vehicles'           => array(),
					'fields'             => array(),
				);
				$manager   = $actor->tqh_can( 'tqh_manage_catalog' ) || $actor->tqh_can( 'tqh_manage_bookings' );
				foreach ( self::tqh_all( $unit, 'service' ) as $service ) {
					if ( ( 0 < $attributes['service_id'] && $attributes['service_id'] !== $service['id'] ) || ( 0 < $attributes['category_id'] && $attributes['category_id'] !== $service['parent_id'] ) || ! TQH_Catalog::tqh_visible( $unit, $service, $actor, $customers ) ) {
						continue;
					}
					$eligible = true;
					foreach ( array(
						'location_id'         => 'location_ids',
						'vehicle_category_id' => 'vehicle_category_ids',
					) as $key => $field ) {
						if ( 0 < $attributes[ $key ] && array() !== $service['data'][ $field ] && ! in_array( $attributes[ $key ], $service['data'][ $field ], true ) ) {
							$eligible = false;
						}
					}
					if ( ! $eligible ) {
						continue;
					}
					$projected                      = TQH_Catalog::tqh_projection( $unit, $service, $actor );
					$projected['label']             = $service['label'];
					$projected['extras']            = self::tqh_extras( $unit, $service );
					$projected['currency_exponent'] = TQH_Pricing::tqh_known_currency_exponent( $service['data']['currency'] );
					$waitlist                       = $unit->tqh_find_records(
						'waitlist_policy',
						array(
							'parent_id' => $service['id'],
							'archived'  => 0,
						),
						2
					);
					$projected['waitlist_enabled']  = 1 === count( $waitlist ) && 'active' === $waitlist[0]['status'];
					$model['services'][]            = $projected;
				}
				foreach ( array(
					'service_category' => 'categories',
					'location'         => 'locations',
					'vehicle_category' => 'vehicle_categories',
				) as $type => $collection ) {
					foreach ( self::tqh_all( $unit, $type ) as $record ) {
						if ( ! $manager && 'private' === ( $record['data']['visibility'] ?? 'public' ) ) {
							continue;
						}
						$item = self::tqh_label( $record );
						if ( 'location' === $type ) {
							$item['timezone']            = $record['data']['timezone'];
							$item['shop_enabled']        = $record['data']['shop_enabled'];
							$item['mobile_enabled']      = $record['data']['mobile_enabled'];
							$item['return_location_ids'] = $record['data']['return_location_ids'];
						}
						$model[ $collection ][] = $item;
					}
				}
				foreach ( self::tqh_all( $unit, 'resource' ) as $record ) {
					if ( 'staff' === $record['code'] ) {
						$item                = self::tqh_label( $record );
						$item['location_id'] = $record['location_id'];
						$item['service_ids'] = $record['data']['service_ids'];
						$item['specialty']   = $record['data']['specialty_label'];
						$model['staff'][]    = $item;
					}
				}
				foreach ( $customers as $customer_id ) {
					$customer             = $unit->tqh_get_record( 'customer', $customer_id );
					$model['customers'][] = array(
						'id'       => $customer['id'],
						'revision' => $customer['revision'],
						'label'    => $customer['label'],
						'profile'  => array_intersect_key( $customer['data'], array_flip( array( 'name', 'email', 'phone', 'company', 'billing_address', 'custom_fields', 'consent_marketing' ) ) ),
					);
				}
				foreach ( self::tqh_all( $unit, 'vehicle' ) as $vehicle ) {
					$item                = self::tqh_label( $vehicle );
					$item['category_id'] = $vehicle['parent_id'];
					if ( 0 === $vehicle['customer_id'] && 'company' === $vehicle['data']['ownership'] && true === $vehicle['data']['rentable'] ) {
						$units = $unit->tqh_find_records(
							'rental_fleet_unit',
							array(
								'vehicle_id' => $vehicle['id'],
								'archived'   => 0,
							),
							2
						);
						if ( 1 !== count( $units ) || 'ready' !== $units[0]['status'] || ( $units[0]['data']['actual_location_id'] ?? 0 ) !== $units[0]['location_id'] ) {
							continue;
						}
						$group    = $unit->tqh_get_record( 'rental_model', $units[0]['parent_id'] );
						$resource = $unit->tqh_get_record( 'resource', $units[0]['data']['resource_id'] );
						if ( null === $group || 0 !== $group['archived'] || 'active' !== $group['status'] || null === $resource || 0 !== $resource['archived'] || 'active' !== $resource['status'] || $vehicle['id'] !== $resource['vehicle_id'] || ! TQH_Rental_Fleet::tqh_matches( $vehicle, $group['parent_id'], $group['data']['make'], $group['data']['model'] ) ) {
							continue;
						}
						$item['location_id'] = $units[0]['location_id'];
						$item['service_ids'] = array();
						foreach ( $model['services'] as $rental_service ) {
							if ( 'rental' === $rental_service['data']['mode'] && ( array() === $group['data']['service_ids'] || in_array( $rental_service['id'], $group['data']['service_ids'], true ) ) && TQH_Resources::tqh_eligible( $resource, $rental_service['id'], $item['location_id'], 'rental_unit' ) ) {
								$item['service_ids'][] = $rental_service['id'];
							}
						}
						if ( array() !== $item['service_ids'] ) {
							$model['rental_vehicles'][] = $item;
						}
					} elseif ( in_array( $vehicle['customer_id'], $customers, true ) && 'customer' === $vehicle['data']['ownership'] ) {
						$item['customer_id'] = $vehicle['customer_id'];
						$item['details']     = array_intersect_key( $vehicle['data'], array_flip( array( 'plate', 'vin', 'make', 'model', 'year', 'color', 'odometer_unit' ) ) );
						$model['vehicles'][] = $item;
					}
				}
				foreach ( array( 'profile', 'booking', 'driver' ) as $scope ) {
					$model['fields'][ $scope ] = array_values(
						array_filter(
							TQH_Fields::tqh_definitions( $unit, $scope ),
							static fn( array $field ): bool => ! $field['internal']
						)
					);
				}
				$profile_keys = array_column( $model['fields']['profile'], 'key' );
				foreach ( $model['customers'] as &$customer_item ) {
					$customer_item['profile']['custom_fields'] = array_intersect_key( $customer_item['profile']['custom_fields'] ?? array(), array_flip( $profile_keys ) );
				}
				unset( $customer_item );
				return $model;
			}
		);
	}

	/**
	 * Reads every active choice through bounded ordered batches.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent read unit.
	 * @param string           $type Server-selected record type.
	 * @return array Actual active records, internal to the model.
	 */
	private static function tqh_all( TQH_Unit_Of_Work $unit, string $type ): array {
		$items  = array();
		$offset = 0;
		do {
			$batch  = $unit->tqh_find_records(
				$type,
				array(
					'archived' => 0,
					'status'   => 'active',
					'order_by' => 'id',
					'order'    => 'ASC',
				),
				500,
				$offset
			);
			$items  = array_merge( $items, $batch );
			$count  = count( $batch );
			$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
		} while ( 500 === $count );
		return $items;
	}

	/**
	 * Produces a label without internal notes or account identifiers.
	 *
	 * @since 1.0.0
	 * @param array $record Current record.
	 * @return array Safe label and optimistic revision.
	 */
	private static function tqh_label( array $record ): array {
		return array(
			'id'       => $record['id'],
			'revision' => $record['revision'],
			'label'    => $record['label'],
		);
	}

	/**
	 * Resolves only the actual service's configured active extras.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current snapshot.
	 * @param array            $service Actual visible service.
	 * @return array Safe configured quantities, labels and displayed pricing.
	 */
	private static function tqh_extras( TQH_Unit_Of_Work $unit, array $service ): array {
		$items = array();
		foreach ( $service['data']['extra_rules'] as $rule ) {
			$extra = $unit->tqh_get_record( 'service_extra', $rule['extra_id'] );
			if ( null === $extra || 0 !== $extra['archived'] || 'active' !== $extra['status'] ) {
				continue;
			}
			$item         = self::tqh_label( $extra );
			$item['rule'] = $rule;
			$item['data'] = array_intersect_key( $extra['data'], array_flip( array( 'description', 'currency', 'price_minor', 'price_unit', 'minimum', 'maximum', 'free_quantity', 'charge_cap_minor', 'vehicle_category_ids', 'location_ids', 'duration_seconds_per_unit' ) ) );
			$items[]      = $item;
		}
		return $items;
	}
}
