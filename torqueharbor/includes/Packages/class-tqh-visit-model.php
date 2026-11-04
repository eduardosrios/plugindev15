<?php
/**
 * Safe current-owner read models for purchased and grouped service visits.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Projects actual records without exposing actor fingerprints or raw snapshots.
 *
 * @since 1.0.0
 */
final class TQH_Visit_Model {
	/**
	 * Fixed readable record families.
	 *
	 * @var array<string,string>
	 */
	private const TQH_TYPES = array(
		'packages'    => 'package_purchase',
		'carts'       => 'visit_cart',
		'series'      => 'recurrence_series',
		'waitlist'    => 'waitlist_entry',
		'offers'      => 'waitlist_offer',
		'definitions' => 'package_definition',
		'compound'    => 'compound_definition',
	);

	/**
	 * Reads a coherent authorized page and count within one snapshot.
	 *
	 * @since 1.0.0
	 * @param string    $section Fixed family.
	 * @param array     $filters Fixed customer_id/id/status filters.
	 * @param TQH_Actor $actor Captured real identity.
	 * @param int       $limit Page size.
	 * @param int       $offset Authorized result offset.
	 * @return array|WP_Error Safe page or private unavailable response.
	 */
	public static function tqh_read( string $section, array $filters, TQH_Actor $actor, int $limit = 25, int $offset = 0 ): array|WP_Error {
		if ( ! isset( self::TQH_TYPES[ $section ] ) ) {
			return new WP_Error( 'tqh_visit_section', __( 'This visit section is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		return tqh_plugin()->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_page( $unit, $section, $filters, $actor, $limit, $offset ) );
	}

	/**
	 * Resolves exact current ownership before pagination or detail disclosure.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Consistent read unit.
	 * @param string           $section Fixed family.
	 * @param array            $filters Typed fixed filters.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @param int              $limit Page size.
	 * @param int              $offset Authorized result offset.
	 * @return array Safe coherent page.
	 */
	public static function tqh_page( TQH_Unit_Of_Work $unit, string $section, array $filters, TQH_Actor $actor, int $limit, int $offset ): array {
		TQH_Data::tqh_require( isset( self::TQH_TYPES[ $section ] ) );
		TQH_Bookings::tqh_keys( $filters, array(), array( 'customer_id', 'id', 'status' ) );
		TQH_Visit_Values::tqh_int( $limit, 1, 100 );
		TQH_Visit_Values::tqh_int( $offset, 0, 100000 );
		$query = array(
			'archived' => 0,
			'order_by' => 'id',
			'order'    => 'DESC',
		);
		foreach ( array( 'customer_id', 'id' ) as $key ) {
			if ( isset( $filters[ $key ] ) ) {
				$query[ $key ] = TQH_Visit_Values::tqh_int( $filters[ $key ] );
			}
		}
		if ( isset( $filters['customer_id'] ) ) {
			TQH_Visit_Values::tqh_customer( $unit, $filters['customer_id'], $actor );
		}
		if ( isset( $filters['status'] ) ) {
			$query['status'] = TQH_Visit_Values::tqh_text( $filters['status'], 40, true );
		}
		$definition = in_array( $section, array( 'definitions', 'compound' ), true );
		if ( $definition && ! $actor->tqh_can( 'tqh_manage_catalog' ) ) {
			$query['status'] = 'active';
		}
		$items  = array();
		$total  = 0;
		$cursor = 0;
		do {
			$rows = $unit->tqh_find_records( self::TQH_TYPES[ $section ], $query, 500, $cursor );
			foreach ( $rows as $row ) {
				if ( ! $definition ) {
					$customer = $unit->tqh_get_record( 'customer', $row['customer_id'] );
					if ( null === $customer || 0 !== $customer['archived'] || 'active' !== $customer['status'] || ( ! $actor->tqh_can( 'tqh_manage_bookings' ) && ! TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) ) {
						continue;
					}
				}
				if ( $total >= $offset && count( $items ) < $limit ) {
					$items[] = self::tqh_project( $unit, $row, $actor );
				}
				++$total;
			}
			$cursor += 500;
			$more    = 500 === count( $rows );
		} while ( $more );
		if ( isset( $filters['id'] ) && 0 === $total ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_visit_not_found', TQH_Guarded_Messages::tqh_get( 'The requested visit record is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		return array(
			'available' => true,
			'section'   => $section,
			'items'     => $items,
			'total'     => $total,
			'limit'     => $limit,
			'offset'    => $offset,
			'context'   => array( 'timezone' => 'UTC' ),
		);
	}

	/**
	 * Returns explicit customer-safe facts from an already authorized record.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing snapshot.
	 * @param array            $row Actual authorized row.
	 * @param TQH_Actor        $actor Captured identity.
	 * @return array Safe DTO.
	 */
	public static function tqh_project( TQH_Unit_Of_Work $unit, array $row, TQH_Actor $actor ): array {
		$result = array_intersect_key( $row, array_flip( array( 'id', 'type', 'revision', 'label', 'status', 'customer_id', 'vehicle_id', 'location_id', 'currency', 'amount_minor', 'quantity', 'start_at', 'end_at' ) ) );
		$data   = $row['data'];
		if ( 'package_purchase' === $row['type'] ) {
			$result['remaining'] = TQH_Packages::tqh_remaining( $unit, $row );
			$result['pools']     = $data['pools'];
			foreach ( array( 'definition_id', 'definition_revision', 'financial_account_id', 'activated_at', 'expires_at' ) as $key ) {
				$result[ $key ] = $data[ $key ];
			}
			$result['usable_now'] = 'active' === $row['status'] && $data['expires_at'] > gmdate( 'Y-m-d H:i:s' ) && 0 === TQH_Finance::tqh_balance_in_unit( $unit, $data['financial_account_id'] )['due_minor'];
		} elseif ( 'visit_cart' === $row['type'] ) {
			$result['items'] = array();
			foreach ( $data['item_ids'] as $id ) {
				$item = $unit->tqh_get_record( 'cart_item', $id );
				TQH_Data::tqh_require( null !== $item && $item['parent_id'] === $row['id'] && $item['customer_id'] === $row['customer_id'] );
				$result['items'][] = self::tqh_project( $unit, $item, $actor );
			}
		} elseif ( 'cart_item' === $row['type'] ) {
			foreach ( array( 'booking', 'selection', 'service_id', 'pricing', 'checkout', 'agreement', 'booking_id' ) as $key ) {
				$result[ $key ] = $data[ $key ];
			}
		} elseif ( 'recurrence_series' === $row['type'] ) {
			foreach ( array( 'review', 'items', 'payment_scope', 'collection_account_ids' ) as $key ) {
				$result[ $key ] = $data[ $key ] ?? array();
			}
			$result['cancellations'] = array_map( static fn( array $event ): array => array_intersect_key( $event, array_flip( array( 'ordinal', 'scope', 'booking_ids', 'at' ) ) ), $data['cancellations'] );
		} elseif ( 'waitlist_entry' === $row['type'] ) {
			$result['selection']  = $data['selection'];
			$result['offer_id']   = $data['offer_id'];
			$result['booking_id'] = $data['booking_id'];
		} elseif ( 'waitlist_offer' === $row['type'] ) {
			$result['review_digest'] = $data['digest'];
			$result['selection']     = $data['snapshot']['selection'];
			$result['pricing']       = $data['snapshot']['pricing'];
			$result['agreement']     = $data['snapshot']['agreement'];
			$result['booking_id']    = $data['booking_id'];
		} elseif ( 'package_definition' === $row['type'] ) {
			$result['terms'] = $data;
		} elseif ( 'compound_definition' === $row['type'] ) {
			$result['components'] = $data['components'];
		}
		return $result;
	}

	/**
	 * Supplies the actual D12 fixed entitlements section.
	 *
	 * @since 1.0.0
	 * @param array     $filters Fixed portal filters.
	 * @param TQH_Actor $actor Actual current portal identity.
	 * @param int       $limit Page size.
	 * @param int       $offset Page offset.
	 * @return array|WP_Error Safe actual entitlements.
	 */
	public static function tqh_entitlements( array $filters, TQH_Actor $actor, int $limit, int $offset ): array|WP_Error {
		$result = self::tqh_read( 'packages', $filters, $actor, $limit, $offset );
		if ( is_array( $result ) ) {
			$result['section'] = 'entitlements';
		}
		return $result;
	}
}
