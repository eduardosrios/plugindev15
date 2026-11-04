<?php
/**
 * Current-ownership portal projections and fixed producer adapters.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps private portal reads within a consistent authoritative snapshot.
 *
 * @since 1.0.0
 */
final class TQH_Portal_Model {

	/**
	 * Trusted selected producer readers, registered outside transactions.
	 *
	 * @var array<string,callable>
	 */
	private static array $tqh_readers = array();

	/**
	 * Returns fixed customer destinations and their ordinary labels.
	 *
	 * @since 1.0.0
	 * @return array<string,string> Selected portal sections.
	 */
	public static function tqh_sections(): array {
		return array(
			'overview'     => __( 'Overview', 'torqueharbor' ),
			'profile'      => __( 'My profile', 'torqueharbor' ),
			'vehicles'     => __( 'My vehicles', 'torqueharbor' ),
			'appointments' => __( 'Appointments', 'torqueharbor' ),
			'jobs'         => __( 'Work orders', 'torqueharbor' ),
			'maintenance'  => __( 'Maintenance', 'torqueharbor' ),
			'rentals'      => __( 'Rentals', 'torqueharbor' ),
			'entitlements' => __( 'Packages and memberships', 'torqueharbor' ),
			'documents'    => __( 'Invoices and documents', 'torqueharbor' ),
			'balances'     => __( 'Balances', 'torqueharbor' ),
			'staff'        => __( 'My staff workspace', 'torqueharbor' ),
		);
	}

	/**
	 * Registers only a real rental or entitlement producer during bootstrap.
	 *
	 * @since 1.0.0
	 * @param string   $section Fixed rentals or entitlements section.
	 * @param callable $reader Trusted (filters, actor, limit, offset) authoritative reader.
	 */
	public static function tqh_register_reader( string $section, callable $reader ): void {
		TQH_Data::tqh_require( in_array( $section, array( 'rentals', 'entitlements' ), true ) && ! isset( self::$tqh_readers[ $section ] ) );
		self::$tqh_readers[ $section ] = $reader;
	}

	/**
	 * Returns an honest missing-producer result rather than empty success.
	 *
	 * @since 1.0.0
	 * @param string $section Fixed selected destination.
	 * @param int    $limit Actual requested page length.
	 * @param int    $offset Actual requested page offset.
	 * @return array Unavailable destination with its remaining integration gate.
	 */
	public static function tqh_unavailable( string $section, int $limit, int $offset ): array {
		return array(
			'available' => false,
			'section'   => $section,
			'items'     => array(),
			'total'     => 0,
			'limit'     => $limit,
			'offset'    => $offset,
			'context'   => array(
				'reason'  => 'producer_unavailable',
				'message' => __( 'This section is awaiting its authoritative service connection. No records or balances have been inferred.', 'torqueharbor' ),
			),
		);
	}

	/**
	 * Resolves a bounded page with the same current authority for count and rows.
	 *
	 * @since 1.0.0
	 * @param string    $section Fixed selected portal destination.
	 * @param array     $filters Optional exact customer_id, id and status filters.
	 * @param TQH_Actor $actor Actual captured enclosing account or verified session.
	 * @param int       $limit Optional. Page length from one through fifty. Default twenty.
	 * @param int       $offset Optional. Nonnegative page offset. Default zero.
	 * @return array|WP_Error Coherent safe page or a non-disclosing authority failure.
	 */
	public static function tqh_read( string $section, array $filters, TQH_Actor $actor, int $limit = 20, int $offset = 0 ): array|WP_Error {
		if ( ! isset( self::tqh_sections()[ $section ] ) || 1 > $limit || 50 < $limit || 0 > $offset || 100000 < $offset || array_diff( array_keys( $filters ), array( 'customer_id', 'id', 'status' ) ) ) {
			return new WP_Error( 'tqh_portal_query', __( 'Choose a valid portal destination and page.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		foreach ( array( 'customer_id', 'id' ) as $key ) {
			if ( isset( $filters[ $key ] ) && ( ! is_int( $filters[ $key ] ) || 0 >= $filters[ $key ] ) ) {
				return new WP_Error( 'tqh_portal_query', __( 'Choose a valid current record.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
		}
		if ( isset( $filters['status'] ) && ( ! is_string( $filters['status'] ) || 1 !== preg_match( '/^[a-z_]{1,32}$/D', $filters['status'] ) ) ) {
			return new WP_Error( 'tqh_portal_query', __( 'Choose a valid status.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		if ( ! TQH_Portal_Settings::tqh_enabled( $section ) ) {
			return new WP_Error( 'tqh_portal_disabled', __( 'This portal section is disabled. Contact the service team.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		if ( in_array( $section, array( 'rentals', 'entitlements' ), true ) ) {
			if ( ! isset( self::$tqh_readers[ $section ] ) ) {
				return self::tqh_unavailable( $section, $limit, $offset );
			}
			$result = call_user_func( self::$tqh_readers[ $section ], $filters, $actor, $limit, $offset );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( ! is_array( $result ) || true !== ( $result['available'] ?? null ) || ( $result['section'] ?? null ) !== $section || ! is_array( $result['items'] ?? null ) || ! is_int( $result['total'] ?? null ) || 0 > $result['total'] || ( $result['limit'] ?? null ) !== $limit || ( $result['offset'] ?? null ) !== $offset || ! is_array( $result['context'] ?? null ) || count( $result['items'] ) > $limit ) {
				return new WP_Error( 'tqh_portal_producer', __( 'The service could not provide a consistent portal page.', 'torqueharbor' ) );
			}
			return self::tqh_present( $result, $actor );
		}
		$result = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $section, $filters, $actor, $limit, $offset ): array {
				return self::tqh_in_unit( $unit, $section, $filters, $actor, $limit, $offset );
			}
		);
		return is_wp_error( $result ) ? $result : self::tqh_present( $result, $actor );
	}

	/**
	 * Adds only the actual account presentation preference after business reads.
	 *
	 * @since 1.0.0
	 * @param array     $page Authority-checked coherent business page.
	 * @param TQH_Actor $actor Captured current account, never a requested owner ID.
	 * @return array|WP_Error Safe display preference or a truthful storage failure.
	 */
	private static function tqh_present( array $page, TQH_Actor $actor ): array|WP_Error {
		$page['context']['timezone'] = 'UTC';
		if ( ! $page['available'] || 0 >= $actor->tqh_user_id() || ! $actor->tqh_can( 'tqh_view_own' ) ) {
			return $page;
		}
		$profiles = tqh_plugin()->tqh_records()->tqh_find_records(
			'access_profile',
			array(
				'owner_id' => $actor->tqh_user_id(),
				'status'   => 'active',
				'archived' => 0,
			),
			2
		);
		if ( is_wp_error( $profiles ) ) {
			return $profiles;
		}
		if ( 1 < count( $profiles ) ) {
			return new WP_Error( 'tqh_portal_profile', __( 'The account display preference requires reconciliation.', 'torqueharbor' ) );
		}
		if ( $profiles ) {
			$page['context']['timezone']     = $profiles[0]['data']['timezone'];
			$page['context']['display_name'] = $profiles[0]['data']['display_name'];
		}
		return $page;
	}

	/**
	 * Reads indexed pages fully when current-link filtering must precede pagination.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same read-only snapshot.
	 * @param string           $type Trusted fixed domain type.
	 * @param array            $filters Indexed allowlisted fixed predicates.
	 * @return array All matching records from bounded SQL pages.
	 */
	private static function tqh_rows( TQH_Unit_Of_Work $unit, string $type, array $filters ): array {
		$result = array();
		$offset = 0;
		do {
			$rows   = $unit->tqh_find_records(
				$type,
				array_merge(
					$filters,
					array(
						'order_by' => 'id',
						'order'    => 'DESC',
					)
				),
				100,
				$offset
			);
			$result = array_merge( $result, $rows );
			$count  = count( $rows );
			$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
		} while ( 100 === $count );
		return $result;
	}

	/**
	 * Obtains only actual active owned customers; owner zero is never a list filter.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same consistent snapshot.
	 * @param array            $filters Exact optional customer identity.
	 * @param TQH_Actor        $actor Actual account or verified guest session.
	 * @return array Current authorized customer records.
	 */
	private static function tqh_customers( TQH_Unit_Of_Work $unit, array $filters, TQH_Actor $actor ): array {
		if ( isset( $filters['customer_id'] ) ) {
			return array( TQH_Access::tqh_customer( $unit, $filters['customer_id'], $actor ) );
		}
		if ( 0 >= $actor->tqh_user_id() || ! $actor->tqh_can( 'tqh_view_own' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_portal_sign_in', TQH_Guarded_Messages::tqh_get( 'Sign in to view your account, or open your verified profile session.', 'torqueharbor' ), array( 'status' => 401 ) );
		}
		return self::tqh_rows(
			$unit,
			'customer',
			array(
				'owner_id' => $actor->tqh_user_id(),
				'status'   => 'active',
				'archived' => 0,
			)
		);
	}

	/**
	 * Requires the present reciprocal customer vehicle link before exposing history.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same consistent snapshot.
	 * @param array            $row Candidate linked customer record.
	 * @return bool Whether its current personal vehicle remains linked and active.
	 */
	private static function tqh_vehicle_link( TQH_Unit_Of_Work $unit, array $row ): bool {
		$vehicle = $unit->tqh_get_record( 'vehicle', $row['vehicle_id'] );
		return null !== $vehicle && 0 === $vehicle['archived'] && 'active' === $vehicle['status'] && $vehicle['customer_id'] === $row['customer_id'] && 'customer' === ( $vehicle['data']['ownership'] ?? null );
	}

	/**
	 * Produces a minimal common row without arbitrary saved JSON or cached owners.
	 *
	 * @since 1.0.0
	 * @param array $row Authorized current record.
	 * @return array Fixed current identity and state.
	 */
	public static function tqh_summary( array $row ): array {
		return array_intersect_key( $row, array_flip( array( 'id', 'revision', 'type', 'label', 'status', 'customer_id', 'vehicle_id', 'location_id', 'start_at', 'end_at', 'currency' ) ) );
	}

	/**
	 * Builds an owner page entirely inside one read-only current-state snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same read-only snapshot.
	 * @param string           $section Fixed selected destination.
	 * @param array            $filters Validated fixed filters.
	 * @param TQH_Actor        $actor Actual captured enclosing identity.
	 * @param int              $limit Actual page length.
	 * @param int              $offset Actual page offset.
	 * @return array Safe coherent page and current owner context.
	 */
	public static function tqh_in_unit( TQH_Unit_Of_Work $unit, string $section, array $filters, TQH_Actor $actor, int $limit, int $offset ): array {
		if ( 'staff' === $section ) {
			TQH_Data::tqh_require( empty( $filters ) );
			return self::tqh_staff( $unit, $actor, $limit, $offset );
		}
		$customers = self::tqh_customers( $unit, $filters, $actor );
		$context   = array(
			'customers' => array(),
			'signed_in' => 0 < $actor->tqh_user_id(),
		);
		$items     = array();
		$now       = gmdate( 'Y-m-d H:i:s' );
		$types     = array(
			'vehicles'     => array( 'vehicle' ),
			'appointments' => array( 'booking', 'assessment_request' ),
			'jobs'         => array( 'work_order' ),
			'maintenance'  => array( 'maintenance_schedule', 'maintenance_due', 'service_history' ),
			'balances'     => array( 'financial_account' ),
			'documents'    => array( 'financial_account' ),
		);
		foreach ( $customers as $customer ) {
			$context['customers'][] = array(
				'id'    => $customer['id'],
				'label' => $customer['label'],
			);
			if ( in_array( $section, array( 'profile', 'overview' ), true ) ) {
				$item                   = self::tqh_summary( $customer );
				$item['contact']        = array_intersect_key( $customer['data'], array_flip( array( 'name', 'email', 'phone', 'company', 'billing_address', 'consent_marketing' ) ) );
				$item['email_verified'] = TQH_Account_Links::tqh_verified( $customer );
				if ( 'profile' === $section ) {
					$definitions           = TQH_Fields::tqh_definitions( $unit, 'profile' );
					$item['definitions']   = array_values( array_filter( $definitions, static fn( array $definition ): bool => ! $definition['internal'] && empty( $definition['service_ids'] ) ) );
					$item['custom_fields'] = array_intersect_key( $customer['data']['custom_fields'] ?? array(), array_flip( array_column( $item['definitions'], 'key' ) ) );
				}
				$items[] = $item;
				continue;
			}
			foreach ( $types[ $section ] ?? array() as $type ) {
				foreach ( self::tqh_rows(
					$unit,
					$type,
					array(
						'customer_id' => $customer['id'],
						'archived'    => 0,
					)
				) as $row ) {
					if ( in_array( $section, array( 'appointments', 'jobs', 'maintenance' ), true ) && ! self::tqh_vehicle_link( $unit, $row ) ) {
						continue;
					}
					if ( 'vehicle' === $type && ( 'customer' !== ( $row['data']['ownership'] ?? null ) || 'active' !== $row['status'] ) ) {
						continue;
					}
					$item = self::tqh_summary( $row );
					if ( 'appointments' === $section ) {
						$item                   = TQH_Bookings::tqh_projection( $unit, $row, $now );
						$item['service_id']     = $row['data']['service_id'];
						$item['staff_id']       = $row['staff_id'];
						$item['currency']       = $row['currency'];
						$item['can_cancel']     = in_array( $item['status'], array( 'requested', 'scheduled' ), true );
						$item['can_reschedule'] = 'booking' === $type && 'scheduled' === $item['status'];
					} elseif ( 'vehicle' === $type ) {
						$item['details'] = array_intersect_key( $row['data'], array_flip( array( 'plate', 'vin', 'make', 'model', 'year', 'color', 'odometer_unit' ) ) );
					} elseif ( 'work_order' === $type ) {
						$item['details'] = array_intersect_key( $row['data'], array_flip( array( 'customer_description', 'customer_notes', 'intake', 'authorized_estimate_revision_id' ) ) );
						unset( $item['details']['intake'] );
						$estimate_id = $row['data']['estimate_id'] ?? 0;
						$estimate    = 0 < $estimate_id ? $unit->tqh_get_record( 'estimate', $estimate_id ) : null;
						if ( null !== $estimate && 0 === $estimate['archived'] && $estimate['parent_id'] === $row['id'] && $estimate['customer_id'] === $row['customer_id'] && $estimate['vehicle_id'] === $row['vehicle_id'] ) {
							$revision = $unit->tqh_get_record( 'estimate_revision', $estimate['data']['current_revision_id'] );
							if ( null !== $revision && 0 === $revision['archived'] && $revision['parent_id'] === $estimate['id'] && $revision['customer_id'] === $row['customer_id'] && $revision['vehicle_id'] === $row['vehicle_id'] && $revision['data']['work_order_id'] === $row['id'] ) {
								$item['estimate_revision_id'] = $revision['id'];
							}
						}
					} elseif ( 'maintenance_schedule' === $type ) {
						$item['state']         = TQH_Maintenance::tqh_status_in_unit( $unit, $row, $now );
						$item['odometer_unit'] = $unit->tqh_get_record( 'vehicle', $row['vehicle_id'] )['data']['odometer_unit'];
					} elseif ( 'maintenance_due' === $type ) {
						$item['can_resolve'] = in_array( $row['status'], array( 'open', 'handled', 'dismissed' ), true );
					} elseif ( 'financial_account' === $type ) {
						TQH_Finance::tqh_access( $unit, $row['id'], $actor );
						$item['balance'] = TQH_Finance::tqh_balance_in_unit( $unit, $row['id'] );
						if ( 'documents' === $section ) {
							$document_offset = 0;
							do {
								$documents = $unit->tqh_find_documents( $row['id'], 100, $document_offset );
								foreach ( $documents as $document ) {
									$items[] = array(
										'id'          => $document['id'],
										'revision'    => $document['revision'],
										'type'        => 'document',
										'label'       => $document['number'],
										'status'      => $document['kind'],
										'customer_id' => $customer['id'],
										'financial_account_id' => $row['id'],
										'currency'    => $row['currency'],
									);
								}
								$document_count   = count( $documents );
								$document_offset += $document_count;
							} while ( 100 === $document_count );
							continue;
						}
					}
					$items[] = $item;
				}
			}
		}
		if ( 'profile' === $section && 0 < $actor->tqh_user_id() ) {
			$profiles = $unit->tqh_find_records(
				'access_profile',
				array(
					'owner_id' => $actor->tqh_user_id(),
					'status'   => 'active',
					'archived' => 0,
				),
				2
			);
			TQH_Data::tqh_require( 2 > count( $profiles ) );
			$profile                             = $profiles[0] ?? null;
			$context['account_profile']          = null === $profile ? array(
				'id'           => 0,
				'revision'     => 0,
				'display_name' => '',
				'timezone'     => 'UTC',
			) : array_merge(
				array(
					'id'       => $profile['id'],
					'revision' => $profile['revision'],
				),
				array_intersect_key( $profile['data'], array_flip( array( 'display_name', 'timezone' ) ) )
			);
			$context['can_edit_account_profile'] = empty( TQH_Access::tqh_staff_resources( $unit, $actor ) ) || $actor->tqh_can( 'tqh_edit_own_profile' ) || $actor->tqh_can( 'tqh_manage_staff' );
		}
		$items = array_values( array_filter( $items, static fn( array $item ): bool => ( ! isset( $filters['id'] ) || $item['id'] === $filters['id'] ) && ( ! isset( $filters['status'] ) || $item['status'] === $filters['status'] ) ) );
		if ( isset( $filters['id'] ) && empty( $items ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_portal_unavailable', TQH_Guarded_Messages::tqh_get( 'This record is unavailable in your current account.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		usort( $items, static fn( array $left, array $right ): int => $right['id'] <=> $left['id'] );
		return array(
			'available' => true,
			'section'   => $section,
			'items'     => array_slice( $items, $offset, $limit ),
			'total'     => count( $items ),
			'limit'     => $limit,
			'offset'    => $offset,
			'context'   => $context,
		);
	}

	/**
	 * Projects only current staff resources and actually assigned work.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same consistent snapshot.
	 * @param TQH_Actor        $actor Actual positive staff account.
	 * @param int              $limit Actual requested page length.
	 * @param int              $offset Actual requested page offset.
	 * @return array Current scoped workspace, never the global calendar.
	 */
	private static function tqh_staff( TQH_Unit_Of_Work $unit, TQH_Actor $actor, int $limit, int $offset ): array {
		$resources = TQH_Access::tqh_staff_resources( $unit, $actor );
		$items     = array();
		$context   = array(
			'appointments' => array(),
			'jobs'         => array(),
			'customers'    => array(),
		);
		foreach ( $resources as $resource ) {
			$item                = self::tqh_summary( $resource );
			$item['schedule']    = $resource['data']['schedule'];
			$item['service_ids'] = $resource['data']['service_ids'];
			$item['sections']    = array();
			foreach ( array( 'weekly', 'special_days', 'days_off' ) as $section ) {
				$authority = TQH_Access::tqh_schedule_section( $section );
				if ( $actor->tqh_can( $authority['capability'] ) || $actor->tqh_can( 'tqh_manage_staff' ) ) {
					$item['sections'][] = $section;
				}
			}
			$items[] = $item;
		}
		if ( $resources ) {
			foreach ( array( 'booking', 'work_order' ) as $type ) {
				foreach ( self::tqh_rows( $unit, $type, array( 'archived' => 0 ) ) as $record ) {
					if ( ! TQH_Access::tqh_staff_assigned( $unit, $record, $actor ) ) {
						continue;
					}
					$destination               = 'booking' === $type ? 'appointments' : 'jobs';
					$item                      = self::tqh_summary( $record );
					$item['can_manage']        = 'booking' === $type && $actor->tqh_can( 'tqh_manage_own_bookings' );
					$context[ $destination ][] = $item;
					if ( $actor->tqh_can( 'tqh_view_own_customers' ) ) {
						$customer                                = $unit->tqh_get_record( 'customer', $record['customer_id'] );
						$context['customers'][ $customer['id'] ] = array(
							'id'      => $customer['id'],
							'label'   => $customer['label'],
							'contact' => array_intersect_key( $customer['data'], array_flip( array( 'name', 'email', 'phone' ) ) ),
						);
					}
				}
			}
		}
		foreach ( array( 'appointments', 'jobs', 'customers' ) as $destination ) {
			$context[ $destination . '_total' ] = count( $context[ $destination ] );
			$context[ $destination ]            = array_slice( array_values( $context[ $destination ] ), $offset, $limit );
		}
		return array(
			'available' => true,
			'section'   => 'staff',
			'items'     => array_slice( $items, $offset, $limit ),
			'total'     => count( $items ),
			'limit'     => $limit,
			'offset'    => $offset,
			'context'   => $context,
		);
	}
}
