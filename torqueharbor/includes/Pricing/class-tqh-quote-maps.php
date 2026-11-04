<?php
/**
 * Current-address Maps preparation and immutable authoritative quote binding.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps provider work outside units and required travel charges inside pricing.
 *
 * @since 1.0.0
 */
final class TQH_Quote_Maps {
	/**
	 * Resolves current customer choices before any provider request.
	 *
	 * @since 1.0.0
	 * @param array     $selection Typed actual customer choices.
	 * @param TQH_Actor $actor Actual established selecting actor.
	 * @return array|WP_Error Actual normalized selection with proof or manual state.
	 */
	public static function tqh_prepare_selection( array $selection, TQH_Actor $actor ): array|WP_Error {
		if ( ! class_exists( 'TQH_Maps', false ) ) {
			return array(
				'selection' => $selection,
				'state'     => 'manual',
			);
		}
		TQH_Maps::tqh_refresh_configuration();
		$now      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$prepared = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $selection, $actor, $now ): array {
				$evaluation = TQH_Catalog::tqh_evaluate_in_unit( $unit, $selection, $actor );
				if ( class_exists( 'TQH_Availability', false ) ) {
					$evaluation = TQH_Availability::tqh_assign_staff( $unit, $evaluation, $now );
				}
				$policy = 'mobile' === $evaluation['selection']['fulfillment'] ? self::tqh_policy( $unit, $evaluation['location']['id'] ) : null;
				return array(
					'selection' => $evaluation['selection'],
					'context'   => self::tqh_context( $unit, $evaluation, $actor ),
					'location'  => $evaluation['location'],
					'policy'    => $policy,
				);
			}
		);
		if ( $prepared instanceof WP_Error ) {
			return $prepared;
		}
		$prepared['selection']['maps_proof'] = '';
		if ( 'mobile' !== $prepared['selection']['fulfillment'] ) {
			return array(
				'selection' => $prepared['selection'],
				'state'     => 'not_applicable',
			);
		}
		$provider = TQH_Maps::tqh_prepare( $prepared['context'], $prepared['location'], $prepared['policy'], time() );
		if ( $provider instanceof WP_Error ) {
			return $provider;
		}
		if ( 'ready' === $provider['state'] ) {
			$prepared['selection']['maps_proof'] = TQH_Data::tqh_json( $provider['proof'] );
		}
		return array(
			'selection' => $prepared['selection'],
			'state'     => $provider['state'],
		);
	}

	/**
	 * Reads only the actual current location's unique active policy.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param int              $location_id Actual authorized selected location.
	 * @return array|null Current owned policy or no configured policy.
	 */
	private static function tqh_policy( TQH_Unit_Of_Work $unit, int $location_id ): ?array {
		$policies = $unit->tqh_find_records(
			'maps_policy',
			array(
				'code'     => 'maps-location-' . $location_id,
				'archived' => 0,
			),
			2
		);
		TQH_Data::tqh_require( 1 >= count( $policies ) );
		$policy = $policies[0] ?? null;
		TQH_Data::tqh_require( null === $policy || ( $policy['location_id'] === $location_id && 'active' === $policy['status'] ) );
		return $policy;
	}

	/**
	 * Binds complete normalized choices and exact current eligibility revisions.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $evaluation Actual current authorized Catalog evaluation.
	 * @param TQH_Actor        $actor Actual established actor, never client identity.
	 * @return array Exact Maps protocol context, without browser coordinates.
	 */
	private static function tqh_context( TQH_Unit_Of_Work $unit, array $evaluation, TQH_Actor $actor ): array {
		$selection               = $evaluation['selection'];
		$selection['maps_proof'] = '';
		$references              = array();
		foreach ( array( 'service', 'location', 'return_location', 'customer', 'vehicle', 'vehicle_category' ) as $key ) {
			$record = $evaluation[ $key ];
			if ( null !== $record ) {
				$references[ $record['type'] . ':' . $record['id'] ] = $record['revision'];
			}
		}
		foreach ( $evaluation['extras'] as $extra ) {
			$references[ 'service_extra:' . $extra['record']['id'] ] = $extra['record']['revision'];
		}
		if ( 0 < $selection['staff_id'] ) {
			$staff                                    = TQH_Catalog_Definitions::tqh_active( $unit, 'resource', $selection['staff_id'] );
			$references[ 'resource:' . $staff['id'] ] = $staff['revision'];
		}
		return array(
			'selection'      => hash(
				'sha256',
				TQH_Data::tqh_json(
					array(
						'selection'  => $selection,
						'references' => $references,
					)
				)
			),
			'actor'          => $actor->tqh_identity(),
			'manual_address' => $selection['manual_address'],
			'currency'       => $evaluation['service']['data']['currency'],
		);
	}

	/**
	 * Identifies actual configured travel whose slot price requires address review.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent discovery unit.
	 * @param array            $evaluation Actual authorized Catalog evaluation.
	 * @return bool Whether a final travel price remains uncalculated.
	 */
	public static function tqh_pending_in_unit( TQH_Unit_Of_Work $unit, array $evaluation ): bool {
		if ( 'mobile' !== $evaluation['selection']['fulfillment'] || ! class_exists( 'TQH_Maps', false ) ) {
			return false;
		}
		$config = TQH_Maps::tqh_configuration_in_unit();
		$policy = self::tqh_policy( $unit, $evaluation['location']['id'] );
		return 'ready' === $config['state'] && null !== $policy && ! empty( $policy['data']['enabled'] );
	}
	/**
	 * Enforces required current proofs on every authoritative mobile evaluation.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Existing quote or final producer unit.
	 * @param array             $evaluation Current normalized authorized Catalog evaluation.
	 * @param TQH_Actor         $actor Actual current selecting or consuming actor.
	 * @param DateTimeImmutable $now Actual current server instant.
	 * @return array Evaluation with factual Maps state and optional financial line.
	 */
	public static function tqh_apply_in_unit( TQH_Unit_Of_Work $unit, array $evaluation, TQH_Actor $actor, DateTimeImmutable $now ): array {
		$selection = $evaluation['selection'];
		if ( 'mobile' !== $selection['fulfillment'] ) {
			TQH_Data::tqh_require( '' === ( $selection['maps_proof'] ?? '' ) );
			return $evaluation;
		}
		if ( ! class_exists( 'TQH_Maps', false ) ) {
			$evaluation['maps'] = array(
				'state'           => 'manual',
				'config_revision' => 0,
				'policy_id'       => 0,
				'policy_revision' => 0,
			);
			return $evaluation;
		}
		$config             = TQH_Maps::tqh_configuration_in_unit();
		$policy             = self::tqh_policy( $unit, $evaluation['location']['id'] );
		$evaluation['maps'] = array(
			'state'           => 'manual',
			'config_revision' => $config['revision'],
			'policy_id'       => $policy['id'] ?? 0,
			'policy_revision' => $policy['revision'] ?? 0,
		);
		if ( 'ready' !== $config['state'] || null === $policy || empty( $policy['data']['enabled'] ) ) {
			return $evaluation;
		}
		$encoded = $selection['maps_proof'] ?? '';
		if ( ! is_string( $encoded ) || '' === $encoded || 8192 < strlen( $encoded ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_maps_proof_required', TQH_Guarded_Messages::tqh_get( 'Review the current mobile address and travel charge before saving this quote.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$proof = json_decode( $encoded, true, 8 );
		TQH_Data::tqh_require( JSON_ERROR_NONE === json_last_error() && is_array( $proof ) );
		$line = TQH_Maps::tqh_quote_in_unit( $unit, $proof, self::tqh_context( $unit, $evaluation, $actor ), $now->getTimestamp() );
		TQH_Data::tqh_require( $line['maps_policy_id'] === $policy['id'] && $line['maps_policy_revision'] === $policy['revision'] );
		$evaluation['maps']['state']      = 'ready';
		$evaluation['maps']['line']       = $line;
		$evaluation['maps']['expires_at'] = $proof['expires_at'];
		return $evaluation;
	}
	/**
	 * Prepares an actual whole-replacement component outside every unit.
	 *
	 * @since 1.0.0
	 * @param array     $selection Actual timed component choices.
	 * @param TQH_Actor $actor Actual owner or manager.
	 * @param array     $booking Actual current compound booking.
	 * @param array     $capacity Its exact reciprocal live capacity.
	 * @param string    $component_key Original component identity.
	 * @return array|WP_Error Actual proof-bearing choices or current refusal.
	 */
	public static function tqh_prepare_compound_selection( array $selection, TQH_Actor $actor, array $booking, array $capacity, string $component_key ): array|WP_Error {
		TQH_Maps::tqh_refresh_configuration();
		$now      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$prepared = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $selection, $actor, $now, $booking, $capacity, $component_key ): array {
				$evaluation = TQH_Quotes::tqh_maps_seed_in_unit( $unit, $selection, $actor, $now, $booking, $capacity, $component_key );
				return array(
					'selection' => $evaluation['selection'],
					'context'   => self::tqh_context( $unit, $evaluation, $actor ),
					'location'  => $evaluation['location'],
					'policy'    => 'mobile' === $evaluation['selection']['fulfillment'] ? self::tqh_policy( $unit, $evaluation['location']['id'] ) : null,
				);
			}
		);
		if ( $prepared instanceof WP_Error ) {
			return $prepared;
		}
		$prepared['selection']['maps_proof'] = '';
		if ( 'mobile' !== $prepared['selection']['fulfillment'] ) {
			return array(
				'selection' => $prepared['selection'],
				'state'     => 'not_applicable',
			);
		}
		$provider = TQH_Maps::tqh_prepare( $prepared['context'], $prepared['location'], $prepared['policy'], time() );
		if ( $provider instanceof WP_Error ) {
			return $provider;
		}
		if ( 'ready' === $provider['state'] ) {
			$prepared['selection']['maps_proof'] = TQH_Data::tqh_json( $provider['proof'] );
		}
		return array(
			'selection' => $prepared['selection'],
			'state'     => $provider['state'],
		);
	}
}
