<?php
/**
 * Real simultaneous and sequential service components within one visit.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Compiles current component facts for the shared guarded capacity producer.
 *
 * @since 1.0.0
 */
final class TQH_Compound_Visits {
	/**
	 * Actual parent-owned same-unit allocator/producer, installed outside units.
	 *
	 * @var array|null
	 */
	private static ?array $tqh_allocator = null;

	/**
	 * Registers the fixed real compound capacity and booking adapter once.
	 *
	 * @since 1.0.0
	 * @param callable $plan Actual read-only D04 compound planning.
	 * @param callable $commit Actual same-unit compound booking producer.
	 * @return void
	 * @throws LogicException For duplicate adapter registration.
	 */
	public static function tqh_register_allocator( callable $plan, callable $commit ): void {
		if ( null !== self::$tqh_allocator ) {
			throw new LogicException( 'Register the actual compound allocator once.' );
		}
		self::$tqh_allocator = array(
			'plan'   => $plan,
			'commit' => $commit,
		);
	}

	/**
	 * Registers fixed definitions and actual compound commit.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared dispatcher.
	 * @return void
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'compound.definition.save', array( __CLASS__, 'tqh_save_definition' ), static fn( array $payload, TQH_Actor $actor ): bool => $actor->tqh_can( 'tqh_manage_catalog' ) );
		$bus->tqh_register( 'compound.commit', array( __CLASS__, 'tqh_commit' ), array( 'TQH_Visit_Values', 'tqh_authorize' ) );
	}

	/**
	 * Saves an acyclic ordered component graph and explicit processing holds.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact versioned definition.
	 * @param TQH_Actor        $actor Actual catalog manager.
	 * @return array Actual saved definition.
	 */
	public static function tqh_save_definition( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'label', 'active', 'components' ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_catalog' ) && is_bool( $payload['active'] ) && is_array( $payload['components'] ) && array_is_list( $payload['components'] ) && 0 < count( $payload['components'] ) && 30 >= count( $payload['components'] ) );
		$id       = TQH_Visit_Values::tqh_int( $payload['id'], 0 );
		$revision = TQH_Visit_Values::tqh_int( $payload['revision'], 0 );
		$old      = 0 < $id ? $unit->tqh_get_record( 'compound_definition', $id ) : null;
		TQH_Data::tqh_require( 0 === $id ? 0 === $revision : null !== $old && $old['revision'] === $revision && 0 === $old['archived'] );
		$seen       = array();
		$components = array();
		foreach ( $payload['components'] as $index => $component ) {
			TQH_Data::tqh_require( is_array( $component ) );
			TQH_Bookings::tqh_keys( $component, array( 'key', 'service_id', 'service_revision', 'mode', 'after_key', 'gap_seconds', 'hold_resource_ids' ) );
			TQH_Data::tqh_require( is_string( $component['key'] ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,39}$/D', $component['key'] ) && ! isset( $seen[ $component['key'] ] ) && in_array( $component['mode'], array( 'sequential', 'simultaneous' ), true ) && is_string( $component['after_key'] ) && ( 0 === $index ? '' === $component['after_key'] : isset( $seen[ $component['after_key'] ] ) ) );
			$service = TQH_Visit_Values::tqh_active( $unit, 'service', TQH_Visit_Values::tqh_int( $component['service_id'] ) );
			TQH_Data::tqh_require( TQH_Visit_Values::tqh_int( $component['service_revision'] ) === $service['revision'] && in_array( $service['data']['mode'], array( 'appointment', 'session' ), true ) );
			TQH_Visit_Values::tqh_int( $component['gap_seconds'], 0, 604800 );
			TQH_Data::tqh_require( ( 0 !== $index && 'sequential' === $component['mode'] ) || 0 === $component['gap_seconds'] );
			TQH_Data::tqh_require( is_array( $component['hold_resource_ids'] ) && array_is_list( $component['hold_resource_ids'] ) && 30 >= count( $component['hold_resource_ids'] ) && count( array_unique( $component['hold_resource_ids'], SORT_REGULAR ) ) === count( $component['hold_resource_ids'] ) );
			foreach ( $component['hold_resource_ids'] as $resource_id ) {
				TQH_Visit_Values::tqh_active( $unit, 'resource', TQH_Visit_Values::tqh_int( $resource_id ) );
			}
			TQH_Data::tqh_require( 0 < $component['gap_seconds'] || array() === $component['hold_resource_ids'] );
			$seen[ $component['key'] ] = true;
			$components[]              = $component;
		}
		$values = array(
			'label'  => TQH_Visit_Values::tqh_text( $payload['label'], 190, true ),
			'status' => $payload['active'] ? 'active' : 'inactive',
			'data'   => array( 'components' => $components ),
		);
		if ( 0 < $id ) {
			$values['id'] = $id;
		}
		return $unit->tqh_save_record( 'compound_definition', $values, 0 < $id ? $revision : null );
	}

	/**
	 * Compiles only actual current services into one visit with exact offsets.
	 *
	 * Each component retains its original quote/request. The parent adapter must
	 * check those exact component service/resource rules while allocating one
	 * vehicle envelope and explicit processing holds. It cannot treat all
	 * resources as eligible for only the first component's service.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param int              $definition_id Actual definition.
	 * @param int              $definition_revision Exact current definition revision.
	 * @param array            $choices Ordered component-key and selection choices.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @param array|null       $booking Trusted actual full-reschedule root, otherwise null.
	 * @param array|null       $capacity Its exact current reciprocal capacity, otherwise null.
	 * @return array Canonical compiled facts, digest and truthful availability.
	 */
	public static function tqh_plan_in_unit( TQH_Unit_Of_Work $unit, int $definition_id, int $definition_revision, array $choices, TQH_Actor $actor, ?array $booking = null, ?array $capacity = null ): array {
		$definition = TQH_Visit_Values::tqh_active( $unit, 'compound_definition', $definition_id );
		TQH_Data::tqh_require( $definition['revision'] === $definition_revision && array_is_list( $choices ) && count( $choices ) === count( $definition['data']['components'] ) );
		$compiled = array(
			'definition_id'       => $definition_id,
			'definition_revision' => $definition_revision,
			'customer_id'         => 0,
			'vehicle_id'          => 0,
			'location_id'         => 0,
			'start_at'            => '',
			'end_at'              => '',
			'components'          => array(),
			'processing'          => array(),
			'pricing'             => array(),
		);
		$timing   = array();
		$lines    = array();
		$currency = null;
		$base     = null;
		$last     = 0;
		foreach ( $definition['data']['components'] as $index => $component ) {
			$choice = $choices[ $index ];
			TQH_Data::tqh_require( is_array( $choice ) );
			TQH_Bookings::tqh_keys( $choice, array( 'key', 'selection' ) );
			TQH_Data::tqh_require( $choice['key'] === $component['key'] && is_array( $choice['selection'] ) && $choice['selection']['service_id'] === $component['service_id'] );
			$selection = $choice['selection'];
			if ( 0 === $index ) {
				TQH_Data::tqh_date( $selection['start_at'] );
				$base  = TQH_Resource_Promises::tqh_time( $selection['start_at'] );
				$start = $base;
			} else {
				$previous = $timing[ $component['after_key'] ];
				$start    = 'simultaneous' === $component['mode'] ? $previous['start'] : $previous['end'] + $component['gap_seconds'];
				TQH_Data::tqh_require( '' === ( $selection['start_at'] ?? '' ) || gmdate( 'Y-m-d H:i:s', $start ) === $selection['start_at'] );
				$selection['start_at'] = gmdate( 'Y-m-d H:i:s', $start );
			}
			$selection['end_at'] = '';
			$current             = null === $booking ? TQH_Pricing::tqh_quote_in_unit( $unit, $selection, $actor, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ) : TQH_Quotes::tqh_evaluate_compound_component_in_unit( $unit, $selection, $actor, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), $booking, $capacity, $component['key'] );
			$snapshot            = $current['snapshot'];
			TQH_Data::tqh_require( $current['evaluation']['service']['revision'] === $component['service_revision'] && in_array( $current['evaluation']['service']['data']['mode'], array( 'appointment', 'session' ), true ) );
			$end = TQH_Resource_Promises::tqh_time( $snapshot['effective_end_at'] );
			if ( 0 === $index ) {
				foreach ( array( 'customer_id', 'vehicle_id', 'location_id' ) as $key ) {
					$compiled[ $key ] = $snapshot['selection'][ $key ];
				}
				TQH_Visit_Values::tqh_customer( $unit, $compiled['customer_id'], $actor );
				TQH_Data::tqh_require( 0 < $compiled['vehicle_id'] );
			}
			foreach ( array( 'customer_id', 'vehicle_id', 'location_id' ) as $key ) {
				TQH_Data::tqh_require( $compiled[ $key ] === $snapshot['selection'][ $key ] );
			}
			$currency ??= $snapshot['pricing']['currency'];
			TQH_Data::tqh_require( $currency === $snapshot['pricing']['currency'] );
			$timing[ $component['key'] ] = array(
				'start' => $start,
				'end'   => $end,
			);
			$last                        = max( $last, $end );
			$compiled['components'][]    = array(
				'key'            => $component['key'],
				'offset_seconds' => $start - $base,
				'selection'      => $snapshot['selection'],
				'snapshot'       => $snapshot,
				'request'        => TQH_Quote_Availability::tqh_request( $current['evaluation'] ),
			);
			if ( 0 < $component['gap_seconds'] ) {
				foreach ( $component['hold_resource_ids'] as $resource_id ) {
					$resource = TQH_Visit_Values::tqh_active( $unit, 'resource', $resource_id );
					TQH_Data::tqh_require( TQH_Resources::tqh_eligible( $resource, $component['service_id'], $compiled['location_id'], $resource['data']['role'] ) );
				}
				$compiled['processing'][] = array(
					'component_key'     => $component['key'],
					'after_key'         => $component['after_key'],
					'seconds'           => $component['gap_seconds'],
					'hold_resource_ids' => $component['hold_resource_ids'],
				);
			}
			foreach ( $snapshot['pricing']['known_charges']['lines'] as $line ) {
				$line['id']           = 'component_' . $index . ':' . $line['id'];
				$line['amount_minor'] = $line['subtotal_minor'];
				unset( $line['subtotal_minor'], $line['net_minor'], $line['tax_minor'], $line['gross_minor'] );
				foreach ( $line['taxes'] as &$tax ) {
					unset( $tax['amount_minor'] );
				}
				unset( $tax );
				$lines[] = $line;
			}
		}
		TQH_Data::tqh_require( 31536000 >= $last - $base );
		$compiled['start_at'] = gmdate( 'Y-m-d H:i:s', $base );
		$compiled['end_at']   = gmdate( 'Y-m-d H:i:s', $last );
		$compiled['pricing']  = array(
			'currency'      => $currency,
			'known_charges' => TQH_Quote_Math::tqh_totals( $lines ),
		);
		$compiled['digest']   = TQH_Visit_Values::tqh_digest( $compiled );
		$availability         = null === self::$tqh_allocator ? array(
			'state'  => 'configuration_required',
			'reason' => TQH_Guarded_Messages::tqh_get( 'Compound visit allocation is unavailable. No capacity has been reserved.', 'torqueharbor' ),
		) : ( self::$tqh_allocator['plan'] )( $unit, $compiled, $actor );
		TQH_Data::tqh_require( is_array( $availability ) && in_array( $availability['state'] ?? '', array( 'available', 'unavailable', 'configuration_required' ), true ) && is_string( $availability['reason'] ?? null ) );
		return array(
			'compiled'     => $compiled,
			'availability' => $availability,
		);
	}

	/**
	 * Recompiles exact current facts before invoking the real guarded producer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact definition/choices/digest and per-component intake.
	 * @param TQH_Actor        $actor Actual current owner/manager.
	 * @return array Actual parent-owned compound booking result.
	 */
	public static function tqh_commit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'definition_id', 'definition_revision', 'choices', 'review_digest', 'items' ) );
		TQH_Data::tqh_require( is_array( $payload['choices'] ) && is_array( $payload['items'] ) && array_is_list( $payload['items'] ) && count( $payload['items'] ) === count( $payload['choices'] ) );
		$current = self::tqh_plan_in_unit( $unit, TQH_Visit_Values::tqh_int( $payload['definition_id'] ), TQH_Visit_Values::tqh_int( $payload['definition_revision'] ), $payload['choices'], $actor );
		TQH_Data::tqh_require( is_string( $payload['review_digest'] ) && hash_equals( $current['compiled']['digest'], $payload['review_digest'] ) );
		if ( null === self::$tqh_allocator || 'available' !== $current['availability']['state'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_compound_capacity', $current['availability']['reason'] );
		}
		foreach ( $payload['items'] as $item ) {
			TQH_Data::tqh_require( is_array( $item ) );
			TQH_Bookings::tqh_keys( $item, array( 'booking_answers', 'symptoms' ) );
			TQH_Data::tqh_require( is_array( $item['booking_answers'] ) );
			TQH_Visit_Values::tqh_text( $item['symptoms'] );
		}
		$result = ( self::$tqh_allocator['commit'] )( $unit, $current['compiled'], $payload['items'], $actor );
		TQH_Data::tqh_require( is_array( $result ) );
		return $result;
	}
	/**
	 * Derives current component timing and staff before address preparation.
	 *
	 * This is a seed compiler only. Full pricing and allocation remain mandatory
	 * in the ordinary reviewed compiler and guarded producer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent read unit.
	 * @param int              $definition_id Actual current definition.
	 * @param int              $definition_revision Exact displayed definition revision.
	 * @param array            $choices Ordered original component selections.
	 * @param TQH_Actor        $actor Actual owner or manager.
	 * @param array|null       $booking Actual current full-reschedule root, otherwise null.
	 * @param array|null       $capacity Its exact reciprocal capacity, otherwise null.
	 * @return array Current timed component selections and trusted replacement context.
	 */
	public static function tqh_maps_seeds_in_unit( TQH_Unit_Of_Work $unit, int $definition_id, int $definition_revision, array $choices, TQH_Actor $actor, ?array $booking = null, ?array $capacity = null ): array {
		$definition = TQH_Visit_Values::tqh_active( $unit, 'compound_definition', $definition_id );
		TQH_Data::tqh_require( $definition['revision'] === $definition_revision && array_is_list( $choices ) && count( $choices ) === count( $definition['data']['components'] ) );
		if ( null !== $booking ) {
			$old = $booking['data']['compound']['compiled'];
			TQH_Data::tqh_require( $definition_id === $old['definition_id'] && array_column( $definition['data']['components'], 'key' ) === array_column( $old['components'], 'key' ) && array_column( $definition['data']['components'], 'service_id' ) === array_column( array_column( $old['components'], 'selection' ), 'service_id' ) );
		}
		$result   = array();
		$timing   = array();
		$identity = null;
		$now      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		foreach ( $definition['data']['components'] as $index => $component ) {
			$choice = $choices[ $index ];
			TQH_Data::tqh_require( is_array( $choice ) );
			TQH_Bookings::tqh_keys( $choice, array( 'key', 'selection' ) );
			TQH_Data::tqh_require( $choice['key'] === $component['key'] && is_array( $choice['selection'] ) && ( $choice['selection']['service_id'] ?? null ) === $component['service_id'] );
			$selection = $choice['selection'];
			if ( 0 === $index ) {
				TQH_Data::tqh_date( $selection['start_at'] );
				$start = TQH_Resource_Promises::tqh_time( $selection['start_at'] );
			} else {
				$previous = $timing[ $component['after_key'] ];
				$start    = 'simultaneous' === $component['mode'] ? $previous['start'] : $previous['end'] + $component['gap_seconds'];
				TQH_Data::tqh_require( '' === ( $selection['start_at'] ?? '' ) || gmdate( 'Y-m-d H:i:s', $start ) === $selection['start_at'] );
				$selection['start_at'] = gmdate( 'Y-m-d H:i:s', $start );
			}
			$selection['end_at'] = '';
			$evaluation          = TQH_Quotes::tqh_maps_seed_in_unit( $unit, $selection, $actor, $now, $booking, $capacity, $component['key'] );
			TQH_Data::tqh_require( $evaluation['service']['revision'] === $component['service_revision'] && in_array( $evaluation['service']['data']['mode'], array( 'appointment', 'session' ), true ) );
			$current_identity = array_intersect_key( $evaluation['selection'], array_flip( array( 'customer_id', 'vehicle_id', 'location_id' ) ) );
			$identity       ??= $current_identity;
			TQH_Data::tqh_require( $identity === $current_identity && 0 < $identity['vehicle_id'] );
			TQH_Visit_Values::tqh_customer( $unit, $identity['customer_id'], $actor );
			$timing[ $component['key'] ] = array(
				'start' => $start,
				'end'   => TQH_Resource_Promises::tqh_time( $evaluation['end_at'] ),
			);
			$result[]                    = array(
				'key'       => $component['key'],
				'selection' => $evaluation['selection'],
				'booking'   => $booking,
				'capacity'  => $capacity,
			);
		}
		return $result;
	}
}
