<?php
/**
 * Guarded catalog commands and coherent public discovery.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps customer-visible filtering inside one strict read snapshot.
 *
 * @since 1.0.0
 */
final class TQH_Catalog {
	/**
	 * Initialized plugin services.
	 *
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;

	/**
	 * Registers module callbacks without performing domain writes.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized plugin.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_commands' ) );
		add_action( 'tqh_admin_render_catalog', array( 'TQH_Catalog_Admin', 'tqh_render' ), 10, 2 );
	}

	/**
	 * Registers only fixed catalog mutations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared guarded command bus.
	 * @return void
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ): void {
		foreach ( array(
			'catalog.service.save'  => 'service',
			'catalog.category.save' => 'service_category',
			'catalog.tag.save'      => 'service_tag',
			'catalog.extra.save'    => 'service_extra',
		) as $command => $type ) {
			$bus->tqh_register(
				$command,
				static function ( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) use ( $type ): array {
					return TQH_Catalog_Definitions::tqh_save( $unit, $payload, $actor, $type );
				},
				array( __CLASS__, 'tqh_authorize_manage' )
			);
		}
	}

	/**
	 * Requires actual catalog-management capability before a guarded mutation.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed command values, validated by the handler.
	 * @param TQH_Actor $actor Trusted current actor.
	 * @return true|WP_Error Permission result.
	 */
	public static function tqh_authorize_manage( array $payload, TQH_Actor $actor ): true|WP_Error {
		return $actor->tqh_can( 'tqh_manage_catalog' ) ? true : new WP_Error( 'tqh_catalog_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot manage the catalog.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Reads public discovery results with honest filtered totals and pagination.
	 *
	 * Fixed scalar filters are the only accepted input. No client may supply a
	 * callback, record type, path, order expression or SQL. All 500-row batches,
	 * related visibility checks, counts and page collection share one snapshot.
	 *
	 * @since 1.0.0
	 * @param array     $filters Search, category_id, tag_id, vehicle_category_id, location_id, mode.
	 * @param mixed     $limit Page size from one to one hundred.
	 * @param mixed     $offset Nonnegative filtered-result offset.
	 * @param TQH_Actor $actor Trusted reader.
	 * @return array|WP_Error Safe items, exact total, limit, offset and retained filters.
	 */
	public static function tqh_query( array $filters, $limit, $offset, TQH_Actor $actor ): array|WP_Error {
		try {
			TQH_Money::tqh_integer( $limit, 100 );
			TQH_Money::tqh_integer( $offset, PHP_INT_MAX );
			if ( 1 > $limit ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_catalog_page', TQH_Guarded_Messages::tqh_get( 'Choose a valid catalog page size.', 'torqueharbor' ) );
			}
			$filters = TQH_Catalog_Values::tqh_validate(
				$filters,
				array(
					'search'              => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Search', 'torqueharbor' ), 200 ),
					'category_id'         => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Category', 'torqueharbor' ), 0, PHP_INT_MAX ),
					'tag_id'              => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Tag', 'torqueharbor' ), 0, PHP_INT_MAX ),
					'vehicle_category_id' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Vehicle category', 'torqueharbor' ), 0, PHP_INT_MAX ),
					'location_id'         => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Location', 'torqueharbor' ), 0, PHP_INT_MAX ),
					'mode'                => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Service mode', 'torqueharbor' ), array( '', 'appointment', 'session', 'request', 'rental' ), '' ),
				)
			);
		} catch ( TQH_Domain_Exception $failure ) {
			return $failure->tqh_error();
		}
		return self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $filters, $limit, $offset, $actor ): array {
				foreach ( array(
					'tag_id'              => 'service_tag',
					'location_id'         => 'location',
					'vehicle_category_id' => 'vehicle_category',
				) as $filter => $type ) {
					if ( 0 < $filters[ $filter ] ) {
						$related = $unit->tqh_get_record( $type, $filters[ $filter ] );
						if ( null === $related || 0 !== $related['archived'] || 'active' !== $related['status'] || ( 'private' === ( $related['data']['visibility'] ?? 'public' ) && ! $actor->tqh_can( 'tqh_manage_catalog' ) && ! $actor->tqh_can( 'tqh_manage_bookings' ) ) ) {
							return array(
								'items'   => array(),
								'total'   => 0,
								'limit'   => $limit,
								'offset'  => $offset,
								'filters' => $filters,
							);
						}
					}
				}
				$customers    = self::tqh_customer_ids( $unit, $actor );
				$items        = array();
				$total        = 0;
				$batch_offset = 0;
				$base         = array(
					'archived' => 0,
					'status'   => 'active',
					'order_by' => 'id',
					'order'    => 'ASC',
				);
				if ( '' !== $filters['search'] ) {
					$base['search'] = $filters['search'];
				}
				if ( 0 < $filters['category_id'] ) {
					$base['parent_id'] = $filters['category_id'];
				}
				do {
					$batch = $unit->tqh_find_records( 'service', $base, 500, $batch_offset );
					foreach ( $batch as $service ) {
						if ( ! self::tqh_visible( $unit, $service, $actor, $customers ) || ! self::tqh_matches( $service, $filters ) ) {
							continue;
						}
						if ( $total >= $offset && count( $items ) < $limit ) {
							$items[] = self::tqh_projection( $unit, $service, $actor );
						}
						$total = TQH_Money::tqh_add( $total, 1, PHP_INT_MAX );
					}
					$batch_count  = count( $batch );
					$batch_offset = TQH_Money::tqh_add( $batch_offset, $batch_count, PHP_INT_MAX );
				} while ( 500 === $batch_count );
				return array(
					'items'   => $items,
					'total'   => $total,
					'limit'   => $limit,
					'offset'  => $offset,
					'filters' => $filters,
				);
			}
		);
	}

	/**
	 * Finds only explicitly linked current customer identities for this actor.
	 *
	 * Zero account IDs never establish ownership. Trusted public form actors
	 * require a nonempty matching intake fingerprint. Email matching cannot
	 * create ownership. Staff access is handled by capabilities instead.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param TQH_Actor        $actor Trusted requesting actor.
	 * @return array Positive current customer identifiers.
	 */
	public static function tqh_customer_ids( TQH_Unit_Of_Work $unit, TQH_Actor $actor ): array {
		$context = $actor->tqh_context();
		if ( 0 >= $actor->tqh_user_id() && ( 'public' !== $actor->tqh_kind() || ! isset( $context['fingerprint'] ) || ! is_string( $context['fingerprint'] ) || '' === $context['fingerprint'] ) ) {
			return array();
		}
		$ids    = array();
		$offset = 0;
		do {
			$batch = $unit->tqh_find_records(
				'customer',
				array(
					'owner_id' => $actor->tqh_user_id(),
					'archived' => 0,
					'status'   => 'active',
				),
				500,
				$offset
			);
			foreach ( $batch as $record ) {
				if ( self::tqh_owns_customer( $record, $actor ) ) {
					$ids[] = $record['id'];
				}
			}
			$batch_count = count( $batch );
			$offset      = TQH_Money::tqh_add( $offset, $batch_count, PHP_INT_MAX );
		} while ( 500 === $batch_count );
		return $ids;
	}

	/**
	 * Matches the current account or D02's trusted public intake identity.
	 *
	 * This predicate receives a server-created actor and a current customer
	 * record. Fingerprints never come from catalog selection payloads, and
	 * unassigned profiles are never owned merely because both account IDs are zero.
	 *
	 * @since 1.0.0
	 * @param array     $customer Current active customer record.
	 * @param TQH_Actor $actor Actual trusted requesting actor.
	 * @return bool Whether the actor owns this current customer identity.
	 */
	public static function tqh_owns_customer( array $customer, TQH_Actor $actor ): bool {
		if ( 0 < $actor->tqh_user_id() && $actor->tqh_user_id() === $customer['owner_id'] ) {
			return true;
		}
		$context = $actor->tqh_context();
		return 'public' === $actor->tqh_kind() && 0 === $customer['owner_id'] && isset( $context['fingerprint'], $customer['data']['intake_fingerprint'] ) && is_string( $context['fingerprint'] ) && '' !== $context['fingerprint'] && is_string( $customer['data']['intake_fingerprint'] ) && hash_equals( $customer['data']['intake_fingerprint'], $context['fingerprint'] );
	}

	/**
	 * Enforces service and category visibility inside the same read unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param array            $service Candidate service record.
	 * @param TQH_Actor        $actor Trusted reader.
	 * @param array            $customer_ids Actual linked current customer identities.
	 * @return bool Whether the service may be discovered or selected.
	 */
	public static function tqh_visible( TQH_Unit_Of_Work $unit, array $service, TQH_Actor $actor, array $customer_ids ): bool {
		if ( 0 !== $service['archived'] || 'active' !== $service['status'] ) {
			return false;
		}
		$staff           = $actor->tqh_can( 'tqh_manage_catalog' ) || $actor->tqh_can( 'tqh_manage_bookings' ) || ( 'rental' === $service['data']['mode'] && $actor->tqh_can( 'tqh_manage_rentals' ) );
		$private_allowed = $staff || array() !== array_intersect( $service['data']['customer_ids'], $customer_ids );
		if ( 'private' === $service['data']['visibility'] && ! $private_allowed ) {
			return false;
		}
		if ( 0 < $service['parent_id'] ) {
			$category = $unit->tqh_get_record( 'service_category', $service['parent_id'] );
			if ( null === $category || 0 !== $category['archived'] || 'active' !== $category['status'] || ( 'private' === $category['data']['visibility'] && ! $private_allowed ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Applies only fixed catalog membership predicates.
	 *
	 * @since 1.0.0
	 * @param array $service Active visible service.
	 * @param array $filters Validated fixed filters.
	 * @return bool Whether every selected predicate matches.
	 */
	private static function tqh_matches( array $service, array $filters ): bool {
		$data = $service['data'];
		if ( '' !== $filters['mode'] && $filters['mode'] !== $data['mode'] ) {
			return false;
		}
		if ( 0 < $filters['tag_id'] && ! in_array( $filters['tag_id'], $data['tag_ids'], true ) ) {
			return false;
		}
		foreach ( array(
			'vehicle_category_id' => 'vehicle_category_ids',
			'location_id'         => 'location_ids',
		) as $filter => $key ) {
			if ( 0 < $filters[ $filter ] && array() !== $data[ $key ] && ! in_array( $filters[ $filter ], $data[ $key ], true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Projects only customer catalog fields; no internal customer or resource ids.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $service Authorized active service.
	 * @param TQH_Actor        $actor Trusted reader.
	 * @return array Customer-safe service projection.
	 */
	public static function tqh_projection( TQH_Unit_Of_Work $unit, array $service, TQH_Actor $actor ): array {
		$data = $service['data'];
		unset( $data['customer_ids'], $data['resource_requirements'], $data['total_limit_minor'], $data['archived'] );
		$data['location_restricted'] = array() !== $data['location_ids'];
		$locations                   = array();
		foreach ( $data['location_ids'] as $location_id ) {
			$location = $unit->tqh_get_record( 'location', $location_id );
			if ( null !== $location && 0 === $location['archived'] && 'active' === $location['status'] && ( 'public' === $location['data']['visibility'] || $actor->tqh_can( 'tqh_manage_catalog' ) || $actor->tqh_can( 'tqh_manage_bookings' ) || ( 'rental' === $service['data']['mode'] && $actor->tqh_can( 'tqh_manage_rentals' ) ) ) ) {
				$locations[] = $location_id;
			}
		}
		$data['location_ids'] = $locations;
		$tags                 = array();
		foreach ( $data['tag_ids'] as $id ) {
			$tag = $unit->tqh_get_record( 'service_tag', $id );
			if ( null !== $tag && 0 === $tag['archived'] && 'active' === $tag['status'] && ( 'public' === $tag['data']['visibility'] || $actor->tqh_can( 'tqh_manage_catalog' ) ) ) {
				$tags[] = array(
					'id'    => $id,
					'label' => $tag['label'],
					'color' => $tag['data']['color'],
				);
			}
		}
		unset( $data['tag_ids'] );
		return array(
			'id'          => $service['id'],
			'revision'    => $service['revision'],
			'category_id' => $service['parent_id'],
			'data'        => $data,
			'tags'        => $tags,
		);
	}

	/**
	 * Resolves safe eligibility information for a trusted caller.
	 *
	 * @since 1.0.0
	 * @param array     $selection Typed service, vehicle, location and extra choices.
	 * @param TQH_Actor $actor Trusted selecting actor.
	 * @return array|WP_Error Customer-safe eligibility and duration result.
	 */
	public static function tqh_evaluate( array $selection, TQH_Actor $actor ): array|WP_Error {
		return self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $selection, $actor ): array {
				$result = self::tqh_evaluate_in_unit( $unit, $selection, $actor );
				return array(
					'selection'          => $result['selection'],
					'service_id'         => $result['service']['id'],
					'service_revision'   => $result['service']['revision'],
					'mode'               => $result['service']['data']['mode'],
					'duration_seconds'   => $result['duration_seconds'],
					'requirements'       => $result['public_requirements'],
					'availability_state' => 'unchecked',
					'pricing_state'      => 'request' === $result['service']['data']['mode'] ? 'estimate_required' : 'quote_required',
				);
			}
		);
	}

	/**
	 * Resolves definitions on an existing guarded or read-only unit.
	 *
	 * This internal result contains trusted domain records and must never be
	 * serialized as an HTTP response. Public projections and quote DTOs are
	 * constructed explicitly at their boundaries.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param array            $selection Typed selection.
	 * @param TQH_Actor        $actor Trusted actor.
	 * @return array Internal definition, eligibility and requirement result.
	 */
	public static function tqh_evaluate_in_unit( TQH_Unit_Of_Work $unit, array $selection, TQH_Actor $actor ): array {
		return TQH_Catalog_Selection::tqh_evaluate( $unit, $selection, $actor );
	}
}
