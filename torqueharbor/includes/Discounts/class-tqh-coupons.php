<?php
/**
 * Current coupon definitions and coherent manager reads.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores configured coupons without consuming usage during previews.
 *
 * @since 1.0.0
 */
final class TQH_Coupons {
	/**
	 * Registers only fixed definition mutations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual guarded dispatcher.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'coupons.save', array( __CLASS__, 'tqh_save' ), array( __CLASS__, 'tqh_authorize' ) );
		$bus->tqh_register( 'coupons.archive', array( __CLASS__, 'tqh_archive' ), array( __CLASS__, 'tqh_authorize' ) );
	}

	/**
	 * Checks the captured manager before the command enters a transaction.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed command values.
	 * @param TQH_Actor $actor Actual captured account.
	 * @return bool Current catalog authority.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): bool {
		return $actor->tqh_can( 'tqh_manage_catalog' ) && ! empty( $payload );
	}

	/**
	 * Returns the exact typed coupon editor schema.
	 *
	 * @since 1.0.0
	 * @return array Server-owned field definitions.
	 */
	public static function tqh_fields(): array {
		return array(
			'label'              => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Coupon name', 'torqueharbor' ), 190, false, true ),
			'code'               => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Code: letters, digits, underscore or hyphen', 'torqueharbor' ), 64, false, true ),
			'active'             => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Active', 'torqueharbor' ) ),
			'case_sensitive'     => TQH_Catalog_Values::tqh_bool( TQH_Guarded_Messages::tqh_get( 'Code is case sensitive', 'torqueharbor' ) ),
			'visibility'         => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Visibility', 'torqueharbor' ), array( 'public', 'private' ), 'private' ),
			'currency'           => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'ISO currency', 'torqueharbor' ), 3, false, true ),
			'kind'               => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Discount kind', 'torqueharbor' ), array( 'fixed', 'percent' ), 'fixed' ),
			'value'              => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Discount value', 'torqueharbor' ), 0, TQH_Money::TQH_MAX_AMOUNT ),
			'starts_at'          => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Starts in UTC: YYYY-MM-DD HH:MM:SS; blank has no lower bound', 'torqueharbor' ), 19 ),
			'expires_at'         => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Expires in UTC: YYYY-MM-DD HH:MM:SS; blank has no expiry', 'torqueharbor' ), 19 ),
			'global_limit'       => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Total uses; zero is unlimited', 'torqueharbor' ), 0, 1000000000 ),
			'per_customer_limit' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Uses per customer; zero is unlimited', 'torqueharbor' ), 0, 1000000000 ),
			'scope'              => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Eligible definitions', 'torqueharbor' ), array( 'all', 'selected' ), 'all' ),
			'service_ids'        => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Selected services', 'torqueharbor' ), 'service' ),
			'package_ids'        => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Selected packages', 'torqueharbor' ), 'package_definition' ),
			'customer_ids'       => TQH_Catalog_Values::tqh_ids( TQH_Guarded_Messages::tqh_get( 'Permitted customers; required for active private coupons', 'torqueharbor' ), 'customer' ),
			'min_total_minor'    => array_merge( TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Minimum eligible amount before this discount', 'torqueharbor' ), 0, TQH_Money::TQH_MAX_AMOUNT ), array( 'money' => true ) ),
		);
	}

	/**
	 * Saves a strictly revised definition and its current eligible relationships.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded writable unit.
	 * @param array            $payload Exact definition values and id/revision.
	 * @param TQH_Actor        $actor Actual catalog manager.
	 * @return array Saved current definition projection.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Discount_Values::tqh_shape( $payload, array_merge( array( 'id', 'revision' ), array_keys( self::tqh_fields() ) ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_catalog' ) );
		$id       = TQH_Discount_Values::tqh_int( $payload['id'], 0, PHP_INT_MAX );
		$revision = TQH_Discount_Values::tqh_int( $payload['revision'], 0, PHP_INT_MAX );
		$old      = 0 < $id ? $unit->tqh_get_record( 'coupon', $id ) : null;
		TQH_Data::tqh_require( 0 === $id ? 0 === $revision : null !== $old && 0 === $old['archived'] && $revision === $old['revision'] );
		$data = $payload;
		unset( $data['id'], $data['revision'] );
		$dates              = array(
			'starts_at'  => TQH_Discount_Values::tqh_date( $data['starts_at'] ),
			'expires_at' => TQH_Discount_Values::tqh_date( $data['expires_at'] ),
		);
		$data['starts_at']  = $data['starts_at'] ?? '';
		$data['expires_at'] = $data['expires_at'] ?? '';
		$data               = TQH_Catalog_Values::tqh_validate( $data, self::tqh_fields() );
		$data               = array_merge( $data, $dates );
		TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $data['code'] ) && null !== TQH_Pricing::tqh_known_currency_exponent( $data['currency'] ) && 0 < $data['value'] && ( 'percent' !== $data['kind'] || 10000 >= $data['value'] ) && ( null === $data['starts_at'] || null === $data['expires_at'] || $data['starts_at'] < $data['expires_at'] ) );
		foreach ( array(
			'service_ids'  => 'service',
			'package_ids'  => 'package_definition',
			'customer_ids' => 'customer',
		) as $field => $type ) {
			$data[ $field ] = TQH_Discount_Values::tqh_ids( $unit, $type, $data[ $field ] );
		}
		TQH_Data::tqh_require( ! $data['active'] || ( ( 'all' === $data['scope'] || $data['service_ids'] || $data['package_ids'] ) && ( 'public' === $data['visibility'] || $data['customer_ids'] ) ) );
		$folded = strtolower( $data['code'] );
		foreach ( TQH_Discount_Values::tqh_rows(
			$unit,
			'coupon',
			array(
				'code'     => $folded,
				'archived' => 0,
			)
		) as $other ) {
			TQH_Data::tqh_require( $other['id'] === $id || ( $data['case_sensitive'] && $other['data']['case_sensitive'] && $data['code'] !== $other['data']['code'] ) );
		}
		$values = array(
			'label'    => $data['label'],
			'code'     => $folded,
			'status'   => $data['active'] ? 'active' : 'inactive',
			'currency' => $data['currency'],
			'start_at' => $data['starts_at'],
			'end_at'   => $data['expires_at'],
			'data'     => $data,
		);
		if ( 0 < $id ) {
			$values['id'] = $id;
		}
		return self::tqh_projection( $unit->tqh_save_record( 'coupon', $values, 0 < $id ? $revision : null ) );
	}

	/**
	 * Archives a current coupon while retaining every historical redemption.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Exact current id/revision.
	 * @param TQH_Actor        $actor Actual catalog manager.
	 * @return array Current archived projection.
	 */
	public static function tqh_archive( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Discount_Values::tqh_shape( $payload, array( 'id', 'revision' ) );
		$row = $unit->tqh_get_record( 'coupon', TQH_Discount_Values::tqh_int( $payload['id'], 1, PHP_INT_MAX ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_catalog' ) && null !== $row && 0 === $row['archived'] && $row['revision'] === $payload['revision'] );
		return self::tqh_projection(
			$unit->tqh_save_record(
				'coupon',
				array(
					'id'       => $row['id'],
					'status'   => 'archived',
					'archived' => 1,
				),
				$row['revision']
			)
		);
	}

	/**
	 * Projects only the actual configurable coupon fields and revision.
	 *
	 * @since 1.0.0
	 * @param array $row Actual authorized coupon.
	 * @return array Safe manager definition.
	 */
	public static function tqh_projection( array $row ): array {
		return array_merge( array_intersect_key( $row, array_flip( array( 'id', 'revision', 'status', 'archived' ) ) ), array_intersect_key( $row['data'], self::tqh_fields() ) );
	}

	/**
	 * Reads one coherent manager page in the caller's existing credential snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual same read-only unit.
	 * @param array            $filters Optional id/status/search only.
	 * @param TQH_Actor        $actor Actual catalog manager.
	 * @param int              $limit Optional. Page size1..100. Default20.
	 * @param int              $offset Optional. Nonnegative offset. Default0.
	 * @return array Actual current definitions, total and paging.
	 */
	public static function tqh_read_in_unit( TQH_Unit_Of_Work $unit, array $filters, TQH_Actor $actor, int $limit = 20, int $offset = 0 ): array {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_catalog' ) && ! array_diff( array_keys( $filters ), array( 'id', 'status', 'search' ) ) );
		TQH_Discount_Values::tqh_int( $limit, 1, 100 );
		TQH_Discount_Values::tqh_int( $offset, 0, 100000 );
		if ( isset( $filters['id'] ) ) {
			TQH_Discount_Values::tqh_int( $filters['id'], 1, PHP_INT_MAX );
		}
		TQH_Data::tqh_require( ! isset( $filters['status'] ) || in_array( $filters['status'], array( 'active', 'inactive', 'archived' ), true ) );
		$search = isset( $filters['search'] ) ? TQH_Discount_Values::tqh_text( $filters['search'], 190, false ) : '';
		$rows   = array();
		foreach ( TQH_Discount_Values::tqh_rows(
			$unit,
			'coupon',
			array_intersect_key(
				$filters,
				array(
					'id'     => true,
					'status' => true,
				)
			)
		) as $row ) {
			if ( '' === $search || false !== mb_stripos( $row['label'] . ' ' . $row['data']['code'], $search, 0, 'UTF-8' ) ) {
				$item                = self::tqh_projection( $row );
				$item['usage_count'] = $unit->tqh_count_records(
					'coupon_redemption',
					array(
						'parent_id' => $row['id'],
						'status'    => 'applied',
					)
				);
				$rows[]              = $item;
			}
		}
		if ( isset( $filters['id'] ) && ! $rows ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_coupon_missing', TQH_Guarded_Messages::tqh_get( 'This coupon is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		usort( $rows, static fn( array $left, array $right ): int => $right['id'] <=> $left['id'] );
		return array(
			'items'  => array_slice( $rows, $offset, $limit ),
			'total'  => count( $rows ),
			'limit'  => $limit,
			'offset' => $offset,
		);
	}

	/**
	 * Opens one strict read snapshot for native manager consumers.
	 *
	 * @since 1.0.0
	 * @param array     $filters Fixed optional filters.
	 * @param TQH_Actor $actor Actual catalog manager.
	 * @param int       $limit Optional. Page size. Default20.
	 * @param int       $offset Optional. Page offset. Default0.
	 * @return array|WP_Error Actual page or safe failure.
	 */
	public static function tqh_read( array $filters, TQH_Actor $actor, int $limit = 20, int $offset = 0 ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_read_in_unit( $unit, $filters, $actor, $limit, $offset ) );
	}
}
