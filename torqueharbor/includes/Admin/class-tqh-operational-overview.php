<?php
/**
 * Current operational counts and matching Overview records.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads manager-authorized operations without creating derived business facts.
 *
 * @since 1.0.0
 */
final class TQH_Operational_Overview {
	/**
	 * Attaches the operational summary before supporting domain panels.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register(): void {
		add_action( 'tqh_admin_render_overview', array( __CLASS__, 'tqh_render' ), 5 );
	}

	/**
	 * Returns the fixed groups, their real authority and customer-facing basis.
	 *
	 * @since 1.0.0
	 * @return array Fixed group definitions.
	 */
	private static function tqh_groups(): array {
		return array(
			'bookings'    => array(
				'capability' => 'tqh_manage_bookings',
				'label'      => __( 'Bookings', 'torqueharbor' ),
				'basis'      => __( 'Bookings overlapping the selected local day, including every operational status.', 'torqueharbor' ),
			),
			'jobs'        => array(
				'capability' => 'tqh_manage_work_orders',
				'label'      => __( 'Open jobs', 'torqueharbor' ),
				'basis'      => __( 'Current nonarchived jobs, excluding completed and canceled jobs; all dates.', 'torqueharbor' ),
			),
			'pickups'     => array(
				'capability' => 'tqh_manage_rentals',
				'label'      => __( 'Pickups', 'torqueharbor' ),
				'basis'      => __( 'Scheduled, unexpired rentals whose pickup falls on the selected local day; pickup location applies.', 'torqueharbor' ),
			),
			'returns'     => array(
				'capability' => 'tqh_manage_rentals',
				'label'      => __( 'Returns', 'torqueharbor' ),
				'basis'      => __( 'Scheduled or started rentals whose planned return falls on the selected local day; return location applies.', 'torqueharbor' ),
			),
			'maintenance' => array(
				'capability' => 'tqh_manage_vehicles',
				'label'      => __( 'Due maintenance', 'torqueharbor' ),
				'basis'      => __( 'Current due thresholds across all locations. Maintenance schedules have no saved location; unknown readings are not counted as due.', 'torqueharbor' ),
			),
		);
	}

	/**
	 * Reads exact totals and one bounded matching page in a consistent snapshot.
	 *
	 * Date controls affect booking overlaps and planned pickup/return dates.
	 * Open jobs and maintenance use the single current evaluation instant.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual domain services.
	 * @param TQH_Actor  $actor Captured current authority.
	 * @param array      $criteria Exact date, location_id, group and page controls.
	 * @return array|WP_Error Authorized counts and matching records, or safe failure.
	 */
	public static function tqh_read( TQH_Plugin $plugin, TQH_Actor $actor, array $criteria ): array|WP_Error {
		$allowed = array();
		foreach ( self::tqh_groups() as $key => $definition ) {
			if ( $actor->tqh_can( $definition['capability'] ) ) {
				$allowed[] = $key;
			}
		}
		if ( array() === $allowed ) {
			return array( 'groups' => array() );
		}
		$zone = wp_timezone()->getName();
		return $plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $criteria, $allowed, $zone ): array {
				TQH_Data::tqh_require( array_keys( $criteria ) === array( 'date', 'location_id', 'group', 'page' ) );
				TQH_Data::tqh_require( is_string( $criteria['date'] ) && is_int( $criteria['location_id'] ) && 0 <= $criteria['location_id'] && is_string( $criteria['group'] ) && is_int( $criteria['page'] ) && 1 <= $criteria['page'] && 1000000 >= $criteria['page'] );
				$locations = array();
				self::tqh_scan(
					$unit,
					'location',
					array(
						'archived' => 0,
						'status'   => 'active',
					),
					static function ( array $record ) use ( &$locations ): void {
						$locations[] = array(
							'id'    => $record['id'],
							'label' => $record['label'],
						);
					}
				);
				$location = null;
				if ( 0 < $criteria['location_id'] ) {
					$location = $unit->tqh_get_record( 'location', $criteria['location_id'] );
					TQH_Data::tqh_require( null !== $location && 0 === $location['archived'] && 'active' === $location['status'] );
					$zone = $location['data']['timezone'];
				}
				$at   = gmdate( 'Y-m-d H:i:s' );
				$now  = new DateTimeImmutable( $at, new DateTimeZone( 'UTC' ) );
				$date = '' === $criteria['date'] ? $now->setTimezone( new DateTimeZone( $zone ) )->format( 'Y-m-d' ) : $criteria['date'];
				$day  = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );
				TQH_Data::tqh_require( false !== $day && $day->format( 'Y-m-d' ) === $date );
				$clock = new DateTimeZone( $zone );
				if ( false === $clock->getTransitions() ) {
					// Fixed-offset WordPress zones have no clock transitions.
					$local_day = new DateTimeImmutable( $date . ' 00:00:00', $clock );
					$windows   = array( array( $local_day->getTimestamp(), $local_day->modify( '+1 day' )->getTimestamp() ) );
				} else {
					$windows = TQH_Availability_Calendar::tqh_wall_windows( $date, $zone, array( array( 0, 1440 ) ) );
				}
				$group = '' === $criteria['group'] ? $allowed[0] : $criteria['group'];
				TQH_Data::tqh_require( in_array( $group, $allowed, true ) );
				$result  = array(
					'groups'         => array_fill_keys( $allowed, 0 ),
					'items'          => array(),
					'locations'      => $locations,
					'date'           => $date,
					'timezone'       => $zone,
					'location_id'    => $criteria['location_id'],
					'location_label' => $location['label'] ?? '',
					'group'          => $group,
					'page'           => $criteria['page'],
					'evaluated_at'   => $at,
					'limit'          => 25,
				);
				$collect = static function ( string $key, array $row ) use ( &$result ): void {
					$index = $result['groups'][ $key ];
					++$result['groups'][ $key ];
					if ( $result['group'] === $key && $index >= ( $result['page'] - 1 ) * 25 && $index < $result['page'] * 25 ) {
						$result['items'][] = $row;
					}
				};
				$base    = array( 'archived' => 0 );
				if ( 0 < $criteria['location_id'] ) {
					$base['location_id'] = $criteria['location_id'];
				}
				if ( isset( $result['groups']['bookings'] ) && array() !== $windows ) {
					$filters = $base + array(
						'start_before' => gmdate( 'Y-m-d H:i:s', $windows[ count( $windows ) - 1 ][1] ),
						'end_after'    => gmdate( 'Y-m-d H:i:s', $windows[0][0] ),
					);
					self::tqh_scan(
						$unit,
						'booking',
						$filters,
						static function ( array $row ) use ( $unit, $at, $collect ): void {
							$capacity = $unit->tqh_get_record( 'capacity_reservation', $row['data']['capacity_reservation_id'] );
							$collect(
								'bookings',
								array(
									'id'         => $row['id'],
									'label'      => $row['label'],
									'status'     => TQH_Bookings::tqh_operational_status( $row, $capacity, $at ),
									'at'         => $row['start_at'],
									'vehicle_id' => $row['vehicle_id'],
								)
							);
						}
					);
				}
				if ( isset( $result['groups']['jobs'] ) ) {
					self::tqh_scan(
						$unit,
						'work_order',
						$base,
						static function ( array $row ) use ( $collect ): void {
							if ( ! in_array( $row['status'], array( 'completed', 'canceled' ), true ) ) {
								$collect(
									'jobs',
									array(
										'id'         => $row['id'],
										'label'      => $row['label'],
										'status'     => $row['status'],
										'at'         => null,
										'vehicle_id' => $row['vehicle_id'],
									)
								);
							}
						}
					);
				}
				if ( isset( $result['groups']['pickups'] ) || isset( $result['groups']['returns'] ) ) {
					self::tqh_scan(
						$unit,
						'rental',
						array( 'archived' => 0 ),
						static function ( array $row ) use ( $unit, $at, $windows, $criteria, $collect ): void {
							if ( ! in_array( $row['status'], array( 'scheduled', 'started' ), true ) ) {
								return;
							}
							$capacity = $unit->tqh_get_record( 'capacity_reservation', $row['data']['capacity_reservation_id'] );
							$expired  = null === $capacity || 'expired' === $capacity['status'] || ( 'held' === $capacity['status'] && ( $capacity['data']['expires_at'] ?? '' ) <= $at );
							if ( 'scheduled' === $row['status'] && $expired ) {
								return;
							}
							foreach ( array(
								'pickups' => 'start_at',
								'returns' => 'end_at',
							) as $key => $field ) {
								$location_id = 'pickups' === $key ? $row['location_id'] : $row['data']['return_location_id'];
								if ( ( 'pickups' === $key && 'scheduled' !== $row['status'] ) || ( 0 < $criteria['location_id'] && $location_id !== $criteria['location_id'] ) ) {
									continue;
								}
								$instant = ( new DateTimeImmutable( $row[ $field ], new DateTimeZone( 'UTC' ) ) )->getTimestamp();
								foreach ( $windows as $window ) {
									if ( $window[0] <= $instant && $instant < $window[1] ) {
										$collect(
											$key,
											array(
												'id'     => $row['id'],
												'label'  => $row['label'],
												'status' => $row['status'],
												'at'     => $row[ $field ],
												'vehicle_id' => $row['vehicle_id'],
											)
										);
										break;
									}
								}
							}
						}
					);
				}
				if ( isset( $result['groups']['maintenance'] ) ) {
					self::tqh_scan(
						$unit,
						'maintenance_schedule',
						array(
							'archived' => 0,
							'status'   => 'active',
						),
						static function ( array $row ) use ( $unit, $at, $collect ): void {
							$vehicle = $unit->tqh_get_record( 'vehicle', $row['vehicle_id'] );
							if ( null !== $vehicle && 0 === $vehicle['archived'] && 'active' === $vehicle['status'] ) {
								$state = TQH_Maintenance::tqh_status_in_unit( $unit, $row, $at );
								if ( $state['due'] ) {
									$collect(
										'maintenance',
										array(
											'id'         => $row['id'],
											'label'      => $row['label'],
											'status'     => 'due',
											'at'         => null,
											'vehicle_id' => $row['vehicle_id'],
										)
									);
								}
							}
						}
					);
				}
				return $result;
			}
		);
	}

	/**
	 * Visits every matching record in stable pages without truncating a count.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual read-only snapshot.
	 * @param string           $type Fixed domain type.
	 * @param array            $filters Actual allowlisted predicates.
	 * @param callable         $visit Trusted internal visitor.
	 */
	private static function tqh_scan( TQH_Unit_Of_Work $unit, string $type, array $filters, callable $visit ): void {
		$offset = 0;
		do {
			$rows = $unit->tqh_find_records(
				$type,
				$filters + array(
					'order_by' => 'id',
					'order'    => 'ASC',
				),
				500,
				$offset
			);
			foreach ( $rows as $row ) {
				$visit( $row );
			}
			$count   = count( $rows );
			$offset += $count;
		} while ( 500 === $count );
	}

	/**
	 * Builds only the fixed Overview drilldown, preserving its actual scope.
	 *
	 * @since 1.0.0
	 * @param array  $result Authorized summary.
	 * @param string $group Selected fixed group.
	 * @param int    $page One-based matching page.
	 * @return string Native Overview destination.
	 */
	private static function tqh_url( array $result, string $group, int $page = 1 ): string {
		return add_query_arg(
			array(
				'page'                  => 'torqueharbor',
				'tqh_overview_date'     => $result['date'],
				'tqh_overview_location' => $result['location_id'],
				'tqh_overview_group'    => $group,
				'tqh_overview_page'     => $page,
			),
			admin_url( 'admin.php' )
		) . '#tqh-overview-records';
	}

	/**
	 * Renders one authorized operational summary and matching native links.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual domain services.
	 */
	public static function tqh_render( TQH_Plugin $plugin ): void {
		$date     = filter_input( INPUT_GET, 'tqh_overview_date', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR );
		$location = filter_input( INPUT_GET, 'tqh_overview_location', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		$group    = filter_input( INPUT_GET, 'tqh_overview_group', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR );
		$page     = filter_input(
			INPUT_GET,
			'tqh_overview_page',
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 1000000,
				),
			)
		);
		$result   = self::tqh_read(
			$plugin,
			TQH_Actor::tqh_current_user(),
			array(
				'date'        => null === $date ? '' : $date,
				'location_id' => null === $location ? 0 : $location,
				'group'       => null === $group ? '' : $group,
				'page'        => null === $page ? 1 : $page,
			)
		);
		if ( is_wp_error( $result ) ) {
			echo '<section class="tqh-panel"><h2>' . esc_html__( 'Operational overview', 'torqueharbor' ) . '</h2><p role="alert">' . esc_html__( 'The operational overview could not be read. Choose a valid date, location and view, or review the database connection.', 'torqueharbor' ) . '</p></section>';
		} elseif ( $result['groups'] ) {
			self::tqh_summary( $result );
		}
		self::tqh_setup();
	}

	/**
	 * Outputs counts first, then one explicit matching record page.
	 *
	 * @since 1.0.0
	 * @param array $result Actual authorized consistent summary.
	 */
	private static function tqh_summary( array $result ): void {
		$definitions = self::tqh_groups();
		echo '<section class="tqh-panel tqh-operational-overview"><h2>' . esc_html__( 'Operational overview', 'torqueharbor' ) . '</h2><form method="get"><input type="hidden" name="page" value="torqueharbor"><p><label>' . esc_html__( 'Activity date', 'torqueharbor' ) . ' <input type="date" name="tqh_overview_date" value="' . esc_attr( $result['date'] ) . '"></label> <label>' . esc_html__( 'Location', 'torqueharbor' ) . ' <select name="tqh_overview_location"><option value="0">' . esc_html__( 'All locations', 'torqueharbor' ) . '</option>';
		foreach ( $result['locations'] as $location ) {
			echo '<option value="' . esc_attr( (string) $location['id'] ) . '"' . selected( $result['location_id'], $location['id'], false ) . '>' . esc_html( $location['label'] ) . '</option>';
		}
		echo '</select></label> <button type="submit" class="button">' . esc_html__( 'Apply scope', 'torqueharbor' ) . '</button></p></form><p>' . esc_html( $result['date'] . ' · ' . $result['timezone'] . ' · ' . ( '' !== $result['location_label'] ? $result['location_label'] : __( 'All locations', 'torqueharbor' ) ) ) . '</p>';
		/* translators: %s: Single UTC evaluation time. */
		echo '<p>' . esc_html( sprintf( __( 'Current jobs and maintenance evaluated at %s UTC. Activity dates use the time zone shown above.', 'torqueharbor' ), $result['evaluated_at'] ) ) . '</p><ul class="tqh-status-summary">';
		foreach ( $result['groups'] as $key => $total ) {
			echo '<li><a href="' . esc_url( self::tqh_url( $result, $key ) ) . '"><strong data-tqh-overview-count="' . esc_attr( $key ) . '">' . esc_html( (string) $total ) . '</strong> ' . esc_html( $definitions[ $key ]['label'] ) . '</a>' . ( 'maintenance' === $key ? '<span>' . esc_html__( 'All locations · current thresholds', 'torqueharbor' ) . '</span>' : '' ) . '</li>';
		}
		echo '</ul><div id="tqh-overview-records"><h3>' . esc_html( $definitions[ $result['group'] ]['label'] ) . '</h3><p>' . esc_html( $definitions[ $result['group'] ]['basis'] ) . '</p>';
		if ( 'maintenance' !== $result['group'] ) {
			echo '<p>' . esc_html( '' !== $result['location_label'] ? $result['location_label'] : __( 'All locations', 'torqueharbor' ) ) . '</p>';
		}
		/* translators: 1: Page number, 2: Exact matching count. */
		echo '<p>' . esc_html( sprintf( __( 'Page %1$d · %2$d matching records', 'torqueharbor' ), $result['page'], $result['groups'][ $result['group'] ] ) ) . '</p>';
		if ( ! $result['items'] ) {
			echo '<p>' . esc_html__( 'No matching records on this page.', 'torqueharbor' ) . '</p>';
		} else {
			echo '<ul>';
			foreach ( $result['items'] as $item ) {
				$args = match ( $result['group'] ) {
					'bookings' => array(
						'page'        => 'torqueharbor-calendar',
						'tqh_booking' => $item['id'],
						'tqh_filters' => array(
							'view'        => 'day',
							'date'        => $result['date'],
							'timezone'    => $result['timezone'],
							'location_id' => $result['location_id'],
							'resource_id' => 0,
							'staff_id'    => 0,
							'status'      => 'all',
							'search'      => '',
						),
					),
					'jobs' => array(
						'page'    => 'torqueharbor-work-orders',
						'tqh_job' => $item['id'],
					),
					'maintenance' => array(
						'page'     => 'torqueharbor-vehicles',
						'tqh_edit' => $item['vehicle_id'],
					),
					default => array(
						'page'          => 'torqueharbor-rentals',
						'tqh_rental_id' => $item['id'],
					),
				};
				if ( 'bookings' === $result['group'] && false === ( new DateTimeZone( $result['timezone'] ) )->getTransitions() ) {
					// The calendar accepts named zones; open the exact record without an unsupported day filter.
					unset( $args['tqh_filters'] );
				}
				$when = null === $item['at'] ? '' : ( new DateTimeImmutable( $item['at'], new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( $result['timezone'] ) )->format( 'Y-m-d H:i P' );
				echo '<li><a href="' . esc_url( add_query_arg( $args, admin_url( 'admin.php' ) ) ) . '">' . esc_html( $item['label'] . ' #' . $item['id'] ) . '</a> ' . esc_html( $when ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<nav aria-label="' . esc_attr__( 'Operational record pages', 'torqueharbor' ) . '"><p>';
		if ( 1 < $result['page'] ) {
			echo '<a class="button" href="' . esc_url( self::tqh_url( $result, $result['group'], $result['page'] - 1 ) ) . '">' . esc_html__( 'Previous page', 'torqueharbor' ) . '</a> ';
		}
		if ( $result['page'] * 25 < $result['groups'][ $result['group'] ] ) {
			echo '<a class="button" href="' . esc_url( self::tqh_url( $result, $result['group'], $result['page'] + 1 ) ) . '">' . esc_html__( 'Next page', 'torqueharbor' ) . '</a>';
		}
		echo '</p></nav></div></section>';
	}

	/**
	 * Shows one concise missing-setup summary with a real provider destination.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_setup(): void {
		if ( ! current_user_can( 'tqh_manage_settings' ) ) {
			return;
		}
		$missing = array_values( array_filter( tqh_admin_get_service_statuses(), static fn( array $status ): bool => 'unconfigured' === $status['state'] || array() !== $status['missing'] ) );
		if ( $missing ) {
			/* translators: %d: Connections missing required setup. */
			echo '<section class="tqh-panel tqh-overview-setup"><h2>' . esc_html__( 'Integration setup', 'torqueharbor' ) . '</h2><p>' . esc_html( sprintf( __( '%d optional connections need setup. Independent local workflows remain available; live connectivity is not verified.', 'torqueharbor' ), count( $missing ) ) ) . '</p><a href="' . esc_url( $missing[0]['settings_url'] ) . '">' . esc_html__( 'Review integration settings', 'torqueharbor' ) . '</a></section>';
		}
	}
}
