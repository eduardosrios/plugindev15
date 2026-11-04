<?php
/**
 * Deterministic trusted pricing predicates and revision fingerprints.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads every rule revision while retaining only relevant pricing candidates.
 *
 * @since 1.0.0
 */
final class TQH_Rule_Evaluation {
	/**
	 * Reads a complete active-rule digest in the caller's consistent unit.
	 *
	 * New matching rules must invalidate saved quotes, even when they were absent
	 * from the original applied-rule list. No truncated scan or global cache is
	 * used. The retained candidate list excludes unrelated modes and memberships.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current read/write unit.
	 * @param array            $evaluation Trusted catalog selection and definitions.
	 * @return array{rules:array,digest:string} Relevant candidates and complete digest.
	 */
	public static function tqh_read( TQH_Unit_Of_Work $unit, array $evaluation ): array {
		$hash   = hash_init( 'sha256' );
		$rules  = array();
		$offset = 0;
		do {
			$batch = $unit->tqh_find_records(
				'price_rule',
				array(
					'archived' => 0,
					'status'   => 'active',
					'order_by' => 'id',
					'order'    => 'ASC',
				),
				500,
				$offset
			);
			foreach ( $batch as $rule ) {
				hash_update( $hash, $rule['id'] . ':' . $rule['revision'] . "\n" );
				if ( self::tqh_candidate( $rule, $evaluation ) ) {
					$rules[] = $rule;
				}
			}
			$count  = count( $batch );
			$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
		} while ( 500 === $count );
		return array(
			'rules'  => $rules,
			'digest' => hash_final( $hash ),
		);
	}

	/**
	 * Applies fixed mode, currency and membership predicates without I/O.
	 *
	 * @since 1.0.0
	 * @param array $rule Trusted active price rule.
	 * @param array $evaluation Current catalog selection and definitions.
	 * @return bool Whether date/time predicates need evaluation.
	 */
	public static function tqh_candidate( array $rule, array $evaluation ): bool {
		$data      = $rule['data'];
		$service   = $evaluation['service'];
		$selection = $evaluation['selection'];
		if ( $data['pricing_mode'] !== $service['data']['pricing_mode'] || $data['currency'] !== $service['data']['currency'] ) {
			return false;
		}
		foreach ( array(
			'service_ids'          => $service['id'],
			'vehicle_category_ids' => $selection['vehicle_category_id'],
			'location_ids'         => $selection['location_id'],
			'staff_ids'            => $selection['staff_id'],
		) as $key => $id ) {
			if ( array() !== $data[ $key ] && ! in_array( $id, $data[ $key ], true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Matches local season/weekday/time with global booking lead and length.
	 *
	 * Rental callers evaluate each billable period at its actual UTC start. The
	 * lead calculation always uses original pickup/start, never period offset.
	 * Half-open local time windows and inclusive dates/minimum/maximum values
	 * avoid double charging at adjacent configured boundaries.
	 *
	 * @since 1.0.0
	 * @param array             $rule Relevant trusted rule.
	 * @param array             $evaluation Canonical catalog evaluation.
	 * @param DateTimeImmutable $instant Actual price period/contact instant.
	 * @param DateTimeImmutable $now Current server UTC instant.
	 * @return bool Whether every fixed predicate matches.
	 */
	public static function tqh_matches( array $rule, array $evaluation, DateTimeImmutable $instant, DateTimeImmutable $now ): bool {
		$data      = $rule['data'];
		$selection = $evaluation['selection'];
		$local     = $instant->setTimezone( new DateTimeZone( $evaluation['location']['data']['timezone'] ) );
		$date      = $local->format( 'Y-m-d' );
		$minute    = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		$duration  = $selection['duration_seconds'];
		$start     = '' === $selection['start_at'] ? $now : TQH_Catalog_Selection::tqh_instant( $selection['start_at'] );
		$lead      = max( 0, $start->getTimestamp() - $now->getTimestamp() );
		return ( array() === $data['weekdays'] || in_array( (int) $local->format( 'w' ), $data['weekdays'], true ) )
			&& ( '' === $data['date_from'] || $date >= $data['date_from'] )
			&& ( '' === $data['date_to'] || $date <= $data['date_to'] )
			&& $minute >= $data['start_minute'] && $minute < $data['end_minute']
			&& $lead >= $data['lead_min_seconds'] && ( 0 === $data['lead_max_seconds'] || $lead <= $data['lead_max_seconds'] )
			&& $duration >= $data['duration_min_seconds'] && ( 0 === $data['duration_max_seconds'] || $duration <= $data['duration_max_seconds'] );
	}

	/**
	 * Selects one override and constraint; adjustments remain explicit effects.
	 *
	 * A higher-priority allowed constraint can override a broader denied rule.
	 * Equal winning priorities are configuration errors rather than arbitrary
	 * first-row choices. All matched rule revisions remain part of the binding.
	 *
	 * @since 1.0.0
	 * @param array             $rules Fixed candidate records.
	 * @param array             $evaluation Current canonical catalog evaluation.
	 * @param DateTimeImmutable $instant Actual price-period instant.
	 * @param DateTimeImmutable $now Current server instant.
	 * @return array Matching override, adjustments, discounts and revision references.
	 * @throws TQH_Domain_Exception When constraints reject or priorities are ambiguous.
	 */
	public static function tqh_effects( array $rules, array $evaluation, DateTimeImmutable $instant, DateTimeImmutable $now ): array {
		$effects = array(
			'override'   => null,
			'constraint' => null,
			'surcharges' => array(),
			'discounts'  => array(),
			'references' => array(),
		);
		$ties    = array(
			'override'   => false,
			'constraint' => false,
		);
		foreach ( $rules as $rule ) {
			if ( ! self::tqh_matches( $rule, $evaluation, $instant, $now ) ) {
				continue;
			}
			$kind                                 = $rule['data']['kind'];
			$effects['references'][ $rule['id'] ] = array(
				'type'     => 'price_rule',
				'id'       => $rule['id'],
				'revision' => $rule['revision'],
			);
			if ( in_array( $kind, array( 'override', 'constraint' ), true ) ) {
				$existing = $effects[ $kind ];
				if ( null !== $existing && $existing['data']['priority'] === $rule['data']['priority'] ) {
					$ties[ $kind ] = true;
				}
				if ( null === $existing || $existing['data']['priority'] < $rule['data']['priority'] ) {
					$effects[ $kind ] = $rule;
					$ties[ $kind ]    = false;
				}
			} else {
				$effects[ 'surcharge' === $kind ? 'surcharges' : 'discounts' ][] = $rule;
			}
		}
		if ( $ties['override'] || $ties['constraint'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_price_rule_ambiguous', TQH_Guarded_Messages::tqh_get( 'Matching pricing rules have the same priority. Set a unique winning priority.', 'torqueharbor' ) );
		}
		if ( null !== $effects['constraint'] && ! $effects['constraint']['data']['allowed'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_price_rule_constraint', TQH_Guarded_Messages::tqh_get( 'The selected date, time, location or rental length does not meet this service policy.', 'torqueharbor' ), array( 'rule' => $effects['constraint']['label'] ) );
		}
		return $effects;
	}
}
