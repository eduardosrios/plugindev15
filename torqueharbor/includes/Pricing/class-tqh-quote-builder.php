<?php
/**
 * Server-owned service, rental, extra and rule pricing.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds exact financial lines from already authorized current definitions.
 *
 * This internal API never accepts browser prices or asserts availability.
 *
 * @since 1.0.0
 */
final class TQH_Quote_Builder {
	/**
	 * Applies current prices and terms without persistence or external requests.
	 *
	 * Base session pricing is per participant. Assessment fees are per booking;
	 * extras preserve their explicit quantities and charge frequency. Rental
	 * periods are elapsed seconds, including across timezone transitions.
	 *
	 * @since 1.0.0
	 * @param array             $evaluation Trusted current Catalog evaluation.
	 * @param array             $rules Relevant active rules from the same consistent unit.
	 * @param DateTimeImmutable $now Server UTC calculation instant.
	 * @return array Internal evaluation, exact financial DTO and applied references.
	 * @throws TQH_Domain_Exception When a rule or amount is inconsistent.
	 */
	public static function tqh_build( array $evaluation, array $rules, DateTimeImmutable $now ): array {
		$data      = $evaluation['service']['data'];
		$selection = $evaluation['selection'];
		$exponent  = TQH_Pricing::tqh_known_currency_exponent( $data['currency'] );
		if ( null === $exponent ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_quote_currency', TQH_Guarded_Messages::tqh_get( 'The configured currency is unsupported.', 'torqueharbor' ) );
		}
		$instant    = '' !== $selection['start_at'] ? TQH_Catalog_Selection::tqh_instant( $selection['start_at'] ) : ( '' !== $selection['preferred_at'] ? TQH_Catalog_Selection::tqh_instant( $selection['preferred_at'] ) : $now );
		$effects    = TQH_Rule_Evaluation::tqh_effects( $rules, $evaluation, $instant, $now );
		$references = $effects['references'];
		$override   = $effects['override'];
		if ( null !== $override && 0 < $override['data']['duration_seconds'] ) {
			if ( in_array( $data['mode'], array( 'rental', 'request' ), true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_quote_duration_rule', TQH_Guarded_Messages::tqh_get( 'A rental or diagnostic rule cannot replace the selected interval.', 'torqueharbor' ) );
			}
			$evaluation['duration_seconds'] = TQH_Money::tqh_add( $override['data']['duration_seconds'], $evaluation['extra_duration_seconds'], 31536000 );
		}
		$evaluation['end_at'] = 'request' === $data['mode'] ? null : $instant->modify( '+' . $evaluation['duration_seconds'] . ' seconds' )->format( 'Y-m-d H:i:s' );
		$lines                = array();
		$terms                = array();
		if ( 'rental' === $data['mode'] ) {
			self::tqh_rental( $lines, $references, $terms, $evaluation, $rules, $instant, $now );
		} else {
			$assessment = 'request' === $data['mode'];
			$amount     = $assessment ? $data['assessment_minor'] : $data['base_minor'];
			if ( null !== $override && $override['data']['override_price'] ) {
				$amount = $override['data']['amount_minor'];
			}
			$quantity = 'session' === $data['mode'] ? $selection['participant_count'] : 1;
			if ( 'duration' === $data['pricing_mode'] ) {
				$base_duration = null !== $override && 0 < $override['data']['duration_seconds'] ? $override['data']['duration_seconds'] : $selection['duration_seconds'];
				$quantity      = TQH_Money::tqh_multiply( $quantity, self::tqh_ceil( $base_duration, $data['pricing_period_seconds'] ), PHP_INT_MAX );
			}
			self::tqh_line( $lines, $assessment ? 'service:assessment' : 'service:base', $evaluation['service']['label'], $amount, $quantity, self::tqh_tax( $data, $override ) );
		}
		foreach ( $evaluation['extras'] as $extra ) {
			$record     = $extra['record'];
			$extra_data = $record['data'];
			$quantity   = $extra['quantity'] - $extra['included_quantity'];
			$days       = 'day' === $extra_data['price_unit'] ? max( 1, self::tqh_ceil( $evaluation['duration_seconds'], 86400 ) ) : 1;
			$quantity   = TQH_Money::tqh_multiply( $quantity, $days, PHP_INT_MAX );
			$amount     = self::tqh_capped_product( $extra_data['price_minor'], $quantity, $extra_data['charge_cap_minor'] );
			self::tqh_line( $lines, 'extra:' . $record['id'], $record['label'], $amount, 1, $extra_data );
		}
		if ( isset( $evaluation['maps']['line'] ) ) {
			self::tqh_line( $lines, 'mobile_travel', TQH_Guarded_Messages::tqh_get( 'Mobile service travel', 'torqueharbor' ), $evaluation['maps']['line']['amount_minor'], 1, self::tqh_tax( $data, $override ) );
		}
		$discount  = self::tqh_adjustments( $lines, $references, $evaluation, $rules, $instant, $now );
		$available = 0;
		foreach ( $lines as $line ) {
			$available = TQH_Money::tqh_add( $available, $line['amount_minor'] - $line['discount_minor'] );
		}
		$totals     = TQH_Quote_Math::tqh_totals( array_values( $lines ), min( $discount, $available ), $data['total_limit_minor'] );
		$security   = 'rental' === $data['mode'] ? $data['rental']['security_minor'] : 0;
		$collection = TQH_Money::tqh_add( $totals['gross_minor'], $security, $data['total_limit_minor'] );
		ksort( $references, SORT_NUMERIC );
		$result                                 = array(
			'evaluation' => $evaluation,
			'references' => array_values( $references ),
			'pricing'    => array(
				'state'              => 'request' === $data['mode'] ? 'estimate_required' : 'priced',
				'currency'           => $data['currency'],
				'exponent'           => $exponent,
				'known_charges'      => $totals,
				'repair_total_minor' => 'request' === $data['mode'] ? null : $totals['gross_minor'],
				'security_minor'     => $security,
				'collection_minor'   => $collection,
				'rental_terms'       => $terms,
			),
		);
		$result['pricing']['secondary_display'] = TQH_Secondary_Currency::tqh_display( $result['pricing'] );
		return $result;
	}

	/**
	 * Selects effective non-compound tax treatment for one service rate.
	 *
	 * @since 1.0.0
	 * @param array      $data Service or extra data.
	 * @param array|null $override Winning override record, when present.
	 * @return array Effective tax treatment.
	 */
	private static function tqh_tax( array $data, ?array $override ): array {
		return null !== $override && $override['data']['override_taxes'] ? $override['data'] : $data;
	}

	/**
	 * Adds a stable line, combining only identical rates and tax treatment.
	 *
	 * @since 1.0.0
	 * @param array  $lines Financial lines indexed by stable ID.
	 * @param string $id Stable internal financial line ID.
	 * @param string $label Customer-facing stored label.
	 * @param int    $rate Server-selected minor units.
	 * @param int    $quantity Explicit billable quantity.
	 * @param array  $tax Effective tax treatment and rows.
	 * @return void
	 */
	private static function tqh_line( array &$lines, string $id, string $label, int $rate, int $quantity, array $tax ): void {
		$amount = TQH_Money::tqh_multiply( $rate, $quantity );
		if ( isset( $lines[ $id ] ) ) {
			$lines[ $id ]['amount_minor'] = TQH_Money::tqh_add( $lines[ $id ]['amount_minor'], $amount );
			return;
		}
		$lines[ $id ] = array(
			'id'                => $id,
			'label'             => $label,
			'amount_minor'      => $amount,
			'discount_minor'    => 0,
			'discount_eligible' => true,
			'tax_mode'          => $tax['tax_mode'],
			'taxes'             => $tax['taxes'],
		);
	}

	/**
	 * Applies an explicit configured cap without forming an overflowing product.
	 *
	 * @since 1.0.0
	 * @param int $rate Nonnegative configured rate.
	 * @param int $quantity Nonnegative quantity.
	 * @param int $cap Configured amount cap; zero means no cap.
	 * @return int Exact amount or explicit cap.
	 */
	private static function tqh_capped_product( int $rate, int $quantity, int $cap ): int {
		TQH_Money::tqh_integer( $rate );
		TQH_Money::tqh_integer( $quantity, PHP_INT_MAX );
		TQH_Money::tqh_integer( $cap );
		return 0 < $cap && 0 < $quantity && $rate > intdiv( $cap, $quantity ) ? $cap : TQH_Money::tqh_multiply( $rate, $quantity );
	}

	/**
	 * Computes a ceiling of nonnegative elapsed seconds divided by a period.
	 *
	 * @since 1.0.0
	 * @param int $seconds Nonnegative seconds.
	 * @param int $period Positive period.
	 * @return int Exact number of started periods.
	 */
	private static function tqh_ceil( int $seconds, int $period ): int {
		return intdiv( $seconds, $period ) + ( 0 !== $seconds % $period ? 1 : 0 );
	}

	/**
	 * Prices rental periods, explicit fees and separate security liability.
	 *
	 * @since 1.0.0
	 * @param array             $lines Financial lines.
	 * @param array             $references Applied rule revision references.
	 * @param array             $terms Resulting customer rental terms.
	 * @param array             $evaluation Current evaluated selection.
	 * @param array             $rules Active candidate rules.
	 * @param DateTimeImmutable $start Actual UTC pickup.
	 * @param DateTimeImmutable $now Server calculation instant.
	 * @return void
	 * @throws TQH_Domain_Exception When pickup/return opening policy is unknown or refused.
	 */
	private static function tqh_rental( array &$lines, array &$references, array &$terms, array $evaluation, array $rules, DateTimeImmutable $start, DateTimeImmutable $now ): void {
		$data     = $evaluation['service']['data'];
		$rental   = $data['rental'];
		$period   = array(
			'hour'   => 3600,
			'day'    => 86400,
			'week'   => 604800,
			'custom' => $rental['custom_period_seconds'],
		)[ $rental['rate_unit'] ];
		$duration = $evaluation['duration_seconds'];
		$runs     = TQH_Price_Periods::tqh_runs( $start, $duration, $period, new DateTimeZone( $evaluation['location']['data']['timezone'] ), $rules );
		foreach ( $runs as $run ) {
			$effects     = TQH_Rule_Evaluation::tqh_effects( $rules, $evaluation, $run['start_at'], $now );
			$references += $effects['references'];
			$override    = $effects['override'];
			if ( null !== $override && 0 < $override['data']['duration_seconds'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_quote_duration_rule', TQH_Guarded_Messages::tqh_get( 'A rental rule cannot replace its pickup and return interval.', 'torqueharbor' ) );
			}
			if ( $run['partial'] && $duration >= $period && $run['seconds'] <= $rental['grace_seconds'] ) {
				continue;
			}
			$half = $run['partial'] && 0 < $rental['half_day_seconds'] && $run['seconds'] <= $rental['half_day_seconds'];
			$rate = $half ? $rental['half_day_minor'] : $data['base_minor'];
			if ( null !== $override ) {
				if ( $half && ( $override['data']['override_half_day'] ?? false ) ) {
					$rate = $override['data']['half_day_minor'];
				} elseif ( ! $half && $override['data']['override_price'] ) {
					$rate = $override['data']['amount_minor'];
				}
			}
			$id = 'rental:base:' . ( null === $override ? 0 : $override['id'] ) . ( $half ? ':half' : ':full' );
			self::tqh_line( $lines, $id, $evaluation['service']['label'], $rate, $run['count'], self::tqh_tax( $data, $override ) );
		}
		self::tqh_cap_base( $lines, $rental['charge_cap_minor'] );
		$end         = TQH_Catalog_Selection::tqh_instant( $evaluation['selection']['end_at'] );
		$pickup_open = TQH_Locations::tqh_is_open( $evaluation['location'], $start );
		$return_open = TQH_Locations::tqh_is_open( $evaluation['return_location'], $end, true );
		if ( null === $pickup_open || null === $return_open ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_hours_missing', TQH_Guarded_Messages::tqh_get( 'Configure pickup and return opening hours before pricing this rental.', 'torqueharbor' ) );
		}
		if ( ( ! $pickup_open || ! $return_open ) && ! $rental['after_hours_allowed'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_hours', TQH_Guarded_Messages::tqh_get( 'Pickup and return must be within the configured opening hours.', 'torqueharbor' ) );
		}
		if ( ! $pickup_open || ! $return_open ) {
			self::tqh_line( $lines, 'rental:after-hours', TQH_Guarded_Messages::tqh_get( 'After-hours pickup or return', 'torqueharbor' ), $rental['after_hours_minor'], ( $pickup_open ? 0 : 1 ) + ( $return_open ? 0 : 1 ), $data );
		}
		if ( $evaluation['location']['id'] !== $evaluation['return_location']['id'] ) {
			self::tqh_line( $lines, 'rental:one-way', TQH_Guarded_Messages::tqh_get( 'One-way rental', 'torqueharbor' ), $rental['one_way_minor'], 1, $data );
		}
		$days = self::tqh_ceil( $duration, 86400 );
		if ( $evaluation['selection']['insurance'] ) {
			self::tqh_line( $lines, 'rental:insurance', TQH_Guarded_Messages::tqh_get( 'Rental insurance', 'torqueharbor' ), $rental['insurance_minor_per_day'], $days, $data );
		}
		$terms = array(
			'rate_unit'             => $rental['rate_unit'],
			'period_seconds'        => $period,
			'grace_seconds'         => $rental['grace_seconds'],
			'included_distance'     => TQH_Money::tqh_multiply( $rental['mileage_included_per_day'], $days, PHP_INT_MAX ),
			'distance_unit'         => $rental['mileage_unit'],
			'excess_distance_minor' => $rental['excess_mileage_minor'],
			'distance_charge_state' => 'measured_on_return',
			'insurance'             => $evaluation['selection']['insurance'],
			'pickup_after_hours'    => ! $pickup_open,
			'return_after_hours'    => ! $return_open,
		);
	}

	/**
	 * Allocates a rental base cap as exact reductions before any tax is computed.
	 *
	 * @since 1.0.0
	 * @param array $lines Existing base rental lines only.
	 * @param int   $cap Optional configured base cap; zero means no cap.
	 * @return void
	 */
	private static function tqh_cap_base( array &$lines, int $cap ): void {
		$weights = array_column( $lines, 'amount_minor', 'id' );
		$total   = 0;
		foreach ( $weights as $amount ) {
			$total = TQH_Money::tqh_add( $total, $amount );
		}
		if ( 0 < $cap && $total > $cap ) {
			$reductions = TQH_Money::tqh_apportion( $total - $cap, $weights );
			foreach ( $reductions as $id => $amount ) {
				$lines[ $id ]['discount_minor'] = $amount;
			}
		}
	}

	/**
	 * Prices each adjustment at its explicit booking/day/hour frequency.
	 *
	 * @since 1.0.0
	 * @param array             $lines Current financial lines.
	 * @param array             $references Applied rule revisions.
	 * @param array             $evaluation Current catalog evaluation.
	 * @param array             $rules Relevant active server-owned rules.
	 * @param DateTimeImmutable $start Actual booking/contact instant.
	 * @param DateTimeImmutable $now Current server instant.
	 * @return int Eligible configured discount before tax, capped later to eligible charges.
	 */
	private static function tqh_adjustments( array &$lines, array &$references, array $evaluation, array $rules, DateTimeImmutable $start, DateTimeImmutable $now ): int {
		$discount = 0;
		foreach ( $rules as $rule ) {
			$data = $rule['data'];
			if ( ! in_array( $data['kind'], array( 'surcharge', 'discount' ), true ) ) {
				continue;
			}
			$count = 0;
			if ( 'booking' === $data['charge_unit'] ) {
				$count = TQH_Rule_Evaluation::tqh_matches( $rule, $evaluation, $start, $now ) ? 1 : 0;
			} elseif ( 0 < $evaluation['duration_seconds'] ) {
				$period = 'day' === $data['charge_unit'] ? 86400 : 3600;
				$runs   = TQH_Price_Periods::tqh_runs( $start, $evaluation['duration_seconds'], $period, new DateTimeZone( $evaluation['location']['data']['timezone'] ), array( $rule ) );
				foreach ( $runs as $run ) {
					if ( TQH_Rule_Evaluation::tqh_matches( $rule, $evaluation, $run['start_at'], $now ) ) {
						$count = TQH_Money::tqh_add( $count, $run['count'], PHP_INT_MAX );
					}
				}
			}
			if ( 0 === $count ) {
				continue;
			}
			$references[ $rule['id'] ] = array(
				'type'     => 'price_rule',
				'id'       => $rule['id'],
				'revision' => $rule['revision'],
			);
			$amount                    = self::tqh_capped_product( $data['amount_minor'], $count, $data['cap_minor'] );
			if ( 'discount' === $data['kind'] ) {
				$discount = TQH_Money::tqh_add( $discount, $amount );
			} else {
				self::tqh_line( $lines, 'rule:' . $rule['id'], $rule['label'], $amount, 1, self::tqh_tax( $evaluation['service']['data'], $rule ) );
			}
		}
		return $discount;
	}
}
