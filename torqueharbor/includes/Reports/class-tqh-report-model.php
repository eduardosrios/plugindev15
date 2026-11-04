<?php
/**
 * Reproducible business and cash report calculations.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Projects retained facts without exposing private source payloads.
 *
 * @since 1.0.0
 */
final class TQH_Report_Model {

	/**
	 * Computes all selected report families from one coherent source set.
	 *
	 * @since 1.0.0
	 * @param array $data Complete fixed source maps.
	 * @param array $filters Canonical criteria.
	 * @return array Safe report model.
	 */
	public static function tqh_build( array $data, array $filters ): array {
		$tables                  = array(
			'visits'     => array(),
			'cash'       => array(),
			'income'     => array(),
			'costs'      => array(),
			'popularity' => array(),
			'repeat'     => array(),
			'pricing'    => array(),
		);
		$totals                  = array();
		$counts                  = array();
		$active                  = array();
		$prior                   = array();
		$ledger                  = array();
		$tables['pricing_lines'] = array();
		foreach ( $data['ledger'] as $entry ) {
			$ledger[ $entry['record_id'] ][ $entry['id'] ] = $entry;
		}
		foreach ( array( 'booking', 'rental' ) as $type ) {
			foreach ( $data[ $type ] as $row ) {
				if ( in_array( $row['status'], array( 'scheduled', 'started', 'completed', 'returned' ), true ) && 0 < $row['customer_id'] && ( TQH_Report_Values::tqh_time( $row['created_at'] ) ?? PHP_INT_MAX ) < $filters['end'] ) {
					$prior[ $row['customer_id'] ][ $type . ':' . $row['id'] ] = true;
				}
			}
		}
		foreach ( array( 'booking', 'assessment_request', 'rental' ) as $type ) {
			foreach ( $data[ $type ] as $row ) {
				if ( ! self::tqh_matches( $row, $data, $filters ) || ! self::tqh_selected( $row, $data, $filters ) ) {
					continue;
				}
				$tables['visits'][] = array(
					'type'                => $type,
					'id'                  => $row['id'],
					'customer_id'         => $row['customer_id'],
					'vehicle_id'          => $row['vehicle_id'],
					'location_id'         => $row['location_id'],
					'status'              => $row['status'],
					'created_at_utc'      => $row['created_at'],
					'scheduled_start_utc' => $row['start_at'],
					'scheduled_end_utc'   => $row['end_at'],
					'performed_at_utc'    => self::tqh_performed( $row, $data ),
					'basis'               => $filters['basis'],
				);
				if ( 'assessment_request' !== $type && isset( $prior[ $row['customer_id'] ][ $type . ':' . $row['id'] ] ) ) {
					$active[ $row['customer_id'] ] = true;
				}
				if ( 'performed' !== $filters['basis'] ) {
					foreach ( self::tqh_services( $row ) as $service_id ) {
						if ( 0 === $filters['service_id'] || $filters['service_id'] === $service_id ) {
							$counts[ $service_id ] = ( $counts[ $service_id ] ?? 0 ) + 1;
						}
					}
				}
			}
		}
		foreach ( $data['work_order_report'] as $report ) {
			$job    = $data['work_order'][ $report['parent_id'] ] ?? null;
			$source = null !== $job ? ( $data[ $job['data']['source_type'] ][ $job['parent_id'] ] ?? null ) : null;
			if ( null === $job || null === $source || 'completed' !== $job['status'] || $job['data']['report_id'] !== $report['id'] || $job['revision'] !== $report['data']['work_order_revision'] || $job['customer_id'] !== $report['customer_id'] || $job['vehicle_id'] !== $report['vehicle_id'] || ! self::tqh_matches( $source, $data, $filters ) || ! TQH_Report_Values::tqh_period( $report['data']['completed_at'], null, $filters ) ) {
				continue;
			}
			$planned = self::tqh_costs( $report['data']['planned']['lines'] );
			$actual  = self::tqh_costs( $report['data']['actual']['lines'] );
			TQH_Data::tqh_require( $planned['total'] === $report['data']['planned']['cost_minor'] && $actual['total'] === $report['cost_minor'] );
			$tables['costs'][] = array(
				'work_order_id'         => $job['id'],
				'report_id'             => $report['id'],
				'completed_at_utc'      => $report['data']['completed_at'],
				'currency'              => $report['currency'],
				'planned_labor_minor'   => $planned['labor'],
				'actual_labor_minor'    => $actual['labor'],
				'labor_variance_minor'  => $actual['labor'] - $planned['labor'],
				'planned_parts_minor'   => $planned['part'],
				'actual_parts_minor'    => $actual['part'],
				'parts_variance_minor'  => $actual['part'] - $planned['part'],
				'planned_labor_seconds' => $planned['seconds'],
				'actual_labor_seconds'  => $actual['seconds'],
				'planned_charge_minor'  => $report['data']['planned']['pricing']['gross_minor'],
				'actual_charge_minor'   => $report['amount_minor'],
				'cost_variance_minor'   => $actual['total'] - $planned['total'],
			);
			if ( 'performed' === $filters['basis'] ) {
				foreach ( $job['data']['completed_services'] as $reference ) {
					$history = $data['service_history'][ $reference['history_id'] ] ?? null;
					if ( null !== $history && $history['parent_id'] === $job['id'] && $history['revision'] === $reference['history_revision'] && $history['data']['work_order_revision'] === $job['revision'] && $history['data']['service_id'] === $reference['service_id'] && $history['data']['completed_at'] === $reference['completed_at'] && $history['customer_id'] === $job['customer_id'] && $history['vehicle_id'] === $job['vehicle_id'] && 'completed' === $history['status'] && ( 0 === $filters['service_id'] || $filters['service_id'] === $reference['service_id'] ) ) {
						$counts[ $reference['service_id'] ] = ( $counts[ $reference['service_id'] ] ?? 0 ) + 1;
					}
				}
			}
		}
		foreach ( $data['financial_account'] as $account ) {
			$type   = $account['data']['target_type'];
			$target = $data[ $type ][ $account['parent_id'] ] ?? null;
			if ( null === $target || ! self::tqh_matches( $target, $data, $filters ) || ( '' !== $filters['currency'] && $filters['currency'] !== $account['currency'] ) ) {
				continue;
			}
			$entries = $ledger[ $account['id'] ] ?? array();
			foreach ( $entries as $entry ) {
				if ( ! TQH_Report_Values::tqh_period( $entry['created_at'], null, $filters ) ) {
					continue;
				}
				TQH_Data::tqh_require( $entry['currency'] === $account['currency'] );
				$kind   = $entry['kind'];
				$amount = $entry['amount_minor'];
				$bucket = null;
				$method = $entry['data']['method'] ?? ( '' !== $entry['provider'] ? 'online' : 'unknown' );
				if ( 'refund' === $kind && isset( $entries[ $entry['data']['payment_entry_id'] ?? 0 ] ) ) {
					$original = $entries[ $entry['data']['payment_entry_id'] ];
					$method   = $original['data']['method'] ?? ( '' !== $original['provider'] ? 'online' : 'unknown' );
				}
				if ( in_array( $kind, array( 'payment', 'refund' ), true ) ) {
					$noncash          = in_array( $method, array( 'voucher', 'security_transfer' ), true );
					$bucket           = $noncash ? 'noncash_settlement_minor' : 'net_cash_minor';
					$amount           = 'refund' === $kind ? -$amount : $amount;
					$tables['cash'][] = array(
						'ledger_id'              => $entry['id'],
						'account_id'             => $account['id'],
						'target_type'            => $type,
						'target_id'              => $target['id'],
						'cash_at_utc'            => $entry['created_at'],
						'currency'               => $entry['currency'],
						'kind'                   => $kind,
						'method'                 => $method,
						'provider'               => $entry['provider'],
						'cash_movement_minor'    => $noncash ? 0 : $amount,
						'noncash_movement_minor' => $noncash ? $amount : 0,
					);
				} elseif ( in_array( $kind, array( 'charge', 'adjustment' ), true ) ) {
					$bucket = 'gross_billed_movement_minor';
					$amount = 'credit' === $entry['direction'] ? -$amount : $amount;
				} elseif ( 'tip' === $kind ) {
					$bucket = 'tip_charges_minor';
				} elseif ( in_array( $kind, array( 'entitlement', 'entitlement_restore' ), true ) ) {
					$bucket = 'entitlement_coverage_minor';
					$amount = 'entitlement_restore' === $kind ? -$amount : $amount;
				}
				if ( null !== $bucket ) {
					$key                       = $entry['currency'];
					$totals[ $key ][ $bucket ] = TQH_Report_Values::tqh_sum( $totals[ $key ][ $bucket ] ?? 0, $amount );
				}
			}
			if ( self::tqh_selected( $target, $data, $filters ) ) {
				$quote = $data['quote'][ $account['data']['quote_id'] ?? 0 ] ?? null;
				$rules = array();
				foreach ( self::tqh_references( $target, $data ) as $reference ) {
					if ( 'price_rule' === $reference['type'] ) {
						$rules[] = $reference['id'] . ':' . $reference['revision'];
					}
				}
				$service             = $data['service'][ $target['data']['service_id'] ?? 0 ] ?? null;
				$tables['pricing'][] = array(
					'account_id'                   => $account['id'],
					'target_type'                  => $type,
					'target_id'                    => $target['id'],
					'quote_id'                     => $quote['id'] ?? 0,
					'currency'                     => $account['currency'],
					'current_pricing_mode'         => $service['data']['pricing_mode'] ?? 'unavailable',
					'quote_state'                  => $quote['data']['pricing']['state'] ?? 'unavailable',
					'quote_gross_minor'            => $quote['amount_minor'] ?? null,
					'current_account_charge_minor' => $account['amount_minor'],
					'payment_mode'                 => $account['data']['policy']['payment_mode'] ?? 'unavailable',
					'rental_rate_unit'             => $quote['data']['pricing']['rental_terms']['rate_unit'] ?? '',
					'referenced_rule_revisions'    => implode( ', ', $rules ),
				);
				foreach ( $quote['data']['pricing']['known_charges']['lines'] ?? array() as $line ) {
					$tables['pricing_lines'][] = array(
						'account_id'     => $account['id'],
						'quote_id'       => $quote['id'],
						'currency'       => $account['currency'],
						'line_id'        => $line['id'],
						'line'           => $line['label'] ?? $line['id'],
						'subtotal_minor' => $line['subtotal_minor'],
						'discount_minor' => $line['discount_minor'],
						'net_minor'      => $line['net_minor'],
						'tax_minor'      => $line['tax_minor'],
						'gross_minor'    => $line['gross_minor'],
						'tax_mode'       => $line['tax_mode'],
					);
				}
			}
		}
		foreach ( $totals as $currency => $buckets ) {
			$tables['income'][] = array(
				'currency'                    => $currency,
				'net_cash_minor'              => $buckets['net_cash_minor'] ?? 0,
				'gross_billed_movement_minor' => $buckets['gross_billed_movement_minor'] ?? 0,
				'tip_charges_minor'           => $buckets['tip_charges_minor'] ?? 0,
				'noncash_settlement_minor'    => $buckets['noncash_settlement_minor'] ?? 0,
				'entitlement_coverage_minor'  => $buckets['entitlement_coverage_minor'] ?? 0,
				'basis'                       => 'ledger_created_at',
			);
		}
		$methods = array();
		foreach ( $tables['cash'] as $cash ) {
			$key = $cash['currency'] . ':' . $cash['method'] . ':' . $cash['provider'];
			if ( ! isset( $methods[ $key ] ) ) {
				$methods[ $key ] = array(
					'currency'       => $cash['currency'],
					'method'         => $cash['method'],
					'provider'       => $cash['provider'],
					'receipts_minor' => 0,
					'refunds_minor'  => 0,
					'net_cash_minor' => 0,
					'noncash_minor'  => 0,
					'ledger_events'  => 0,
				);
			}
			$methods[ $key ]['net_cash_minor'] = TQH_Report_Values::tqh_sum( $methods[ $key ]['net_cash_minor'], $cash['cash_movement_minor'] );
			$methods[ $key ]['noncash_minor']  = TQH_Report_Values::tqh_sum( $methods[ $key ]['noncash_minor'], $cash['noncash_movement_minor'] );
			$bucket                            = 'refund' === $cash['kind'] ? 'refunds_minor' : 'receipts_minor';
			$methods[ $key ][ $bucket ]        = TQH_Money::tqh_add( $methods[ $key ][ $bucket ], abs( $cash['cash_movement_minor'] ) );
			++$methods[ $key ]['ledger_events'];
		}
		$tables['payment_methods'] = array_values( $methods );
		$total_services            = array_sum( $counts );
		arsort( $counts, SORT_NUMERIC );
		foreach ( $counts as $id => $count ) {
			$tables['popularity'][] = array(
				'service_id'      => $id,
				'service'         => $data['service'][ $id ]['label'] ?? '',
				'occurrences'     => $count,
				'all_occurrences' => $total_services,
				'share_bps'       => TQH_Report_Values::tqh_ratio( $count, $total_services ),
				'basis'           => $filters['basis'],
			);
		}
		$repeat = 0;
		foreach ( array_keys( $active ) as $id ) {
			$count              = count( $prior[ $id ] );
			$repeat            += 2 <= $count ? 1 : 0;
			$tables['repeat'][] = array(
				'customer_id' => $id,
				'qualifying_transactions_before_period_end' => $count,
				'repeat'      => 2 <= $count ? 'yes' : 'no',
			);
		}
		$tables += TQH_Report_Utilization::tqh_build( $data, $filters );
		$rows    = 0;
		foreach ( $tables as $table ) {
			$rows += count( $table );
		}
		TQH_Data::tqh_require( 20000 >= $rows );
		return array(
			'filters' => $filters,
			'summary' => array(
				'visits'              => count( $tables['visits'] ),
				'service_occurrences' => $total_services,
				'completed_jobs'      => count( $tables['costs'] ),
				'active_customers'    => count( $active ),
				'repeat_customers'    => $repeat,
				'repeat_share_bps'    => TQH_Report_Values::tqh_ratio( $repeat, count( $active ) ),
			),
			'tables'  => $tables,
		);
	}

	/**
	 * Resolves actual current physical service occurrences, including compounds.
	 *
	 * @since 1.0.0
	 * @param array $row Actual persisted target.
	 * @return array Service IDs; duplicate components remain distinct occurrences.
	 */
	public static function tqh_services( array $row ): array {
		$components = $row['data']['compound']['compiled']['components'] ?? array();
		if ( $components ) {
			return array_map(
				static function ( array $component ): int {
					return $component['selection']['service_id'];
				},
				$components
			);
		}
		return 0 < ( $row['data']['service_id'] ?? 0 ) ? array( $row['data']['service_id'] ) : array();
	}

	/**
	 * Applies only target filters; it deliberately does not apply booking dates to cash.
	 *
	 * @since 1.0.0
	 * @param array $row Actual target.
	 * @param array $data Coherent source maps.
	 * @param array $filters Canonical filters.
	 * @return bool Current target satisfies the selected operational scope.
	 */
	public static function tqh_matches( array $row, array $data, array $filters ): bool {
		if ( ( 0 < $filters['location_id'] && $row['location_id'] !== $filters['location_id'] ) || ( '' !== $filters['status'] && $row['status'] !== $filters['status'] ) || ( '' !== $filters['currency'] && $row['currency'] !== $filters['currency'] ) || ( 0 < $filters['service_id'] && ! in_array( $filters['service_id'], self::tqh_services( $row ), true ) ) ) {
			return false;
		}
		if ( 0 < $filters['resource_id'] ) {
			$found = false;
			foreach ( $data['allocations'] as $allocation ) {
				if ( 'resource' === $allocation['resource_type'] && $allocation['resource_id'] === $filters['resource_id'] && ( $row['data']['capacity_reservation_id'] ?? 0 ) === $allocation['record_id'] ) {
					$found = true;
					break;
				}
			}
			if ( ! $found ) {
				return false;
			}
		}
		if ( '' !== $filters['pricing_mode'] ) {
			$found = false;
			foreach ( self::tqh_services( $row ) as $id ) {
				$service = $data['service'][ $id ] ?? null;
				$found   = $found || ( null !== $service && $filters['pricing_mode'] === $service['data']['pricing_mode'] );
			}
			if ( ! $found ) {
				return false;
			}
		}
		if ( 0 < $filters['price_rule_id'] ) {
			$quote = $data['quote'][ $row['data']['quote_id'] ?? 0 ] ?? null;
			$found = false;
			foreach ( self::tqh_references( $row, $data ) as $reference ) {
				if ( 'price_rule' === $reference['type'] && $reference['id'] === $filters['price_rule_id'] ) {
					$found = true;
				}
			}
			if ( ! $found ) {
				return false;
			}
		}
		return 'conflict' !== $filters['rental_overlap'] || ( 'rental' === $row['type'] && TQH_Report_Utilization::tqh_conflict( $row, $data, $filters ) );
	}

	/**
	 * Collects actual root and compound-component snapshot references once.
	 *
	 * @since 1.0.0
	 * @param array $row Actual target.
	 * @param array $data Source maps.
	 * @return array Deduplicated immutable reference rows.
	 */
	public static function tqh_references( array $row, array $data ): array {
		$quote = $data['quote'][ $row['data']['quote_id'] ?? 0 ] ?? null;
		$sets  = array( $quote['data']['references'] ?? array() );
		foreach ( $row['data']['compound']['compiled']['components'] ?? array() as $component ) {
			$sets[] = $component['snapshot']['references'] ?? array();
		}
		$references = array();
		foreach ( $sets as $set ) {
			foreach ( $set as $reference ) {
				$references[ $reference['type'] . ':' . $reference['id'] . ':' . $reference['revision'] ] = $reference;
			}
		}
		ksort( $references, SORT_STRING );
		return array_values( $references );
	}

	/**
	 * Applies the selected operational date basis without changing cash dates.
	 *
	 * @since 1.0.0
	 * @param array $row Actual target.
	 * @param array $data Coherent source maps.
	 * @param array $filters Canonical criteria.
	 * @return bool Actual date matches the chosen basis.
	 */
	public static function tqh_selected( array $row, array $data, array $filters ): bool {
		if ( 'performed' === $filters['basis'] ) {
			return TQH_Report_Values::tqh_period( self::tqh_performed( $row, $data ), null, $filters );
		}
		return TQH_Report_Values::tqh_period( 'created' === $filters['basis'] ? $row['created_at'] : $row['start_at'], $row['end_at'], $filters, 'scheduled' === $filters['basis'] );
	}

	/**
	 * Resolves actual completed-work or returned-rental timestamp only.
	 *
	 * @since 1.0.0
	 * @param array $row Actual source target.
	 * @param array $data Source maps.
	 * @return string|null Performed UTC timestamp or absent evidence.
	 */
	public static function tqh_performed( array $row, array $data ): ?string {
		if ( 'rental' === $row['type'] ) {
			return 'returned' === $row['status'] ? ( $row['data']['actual_return_at'] ?? null ) : null;
		}
		foreach ( $data['work_order'] as $job ) {
			if ( $job['data']['source_type'] === $row['type'] && $job['parent_id'] === $row['id'] && 'completed' === $job['status'] ) {
				$report = $data['work_order_report'][ $job['data']['report_id'] ?? 0 ] ?? null;
				if ( null !== $report && $report['parent_id'] === $job['id'] && $report['data']['work_order_revision'] === $job['revision'] ) {
					return $report['data']['completed_at'];
				}
			}
		}
		return null;
	}

	/**
	 * Recomputes actual immutable labor/part costs with shared Money rounding.
	 *
	 * @since 1.0.0
	 * @param array $lines Normalized job lines.
	 * @return array Separate cost and elapsed labor totals.
	 */
	public static function tqh_costs( array $lines ): array {
		$result = array(
			'labor'   => 0,
			'part'    => 0,
			'seconds' => 0,
			'total'   => 0,
		);
		foreach ( $lines as $line ) {
			$labor              = 'labor' === $line['kind'];
			$amount             = TQH_Money::tqh_mul_div_half_up( $line['cost_rate_minor'], $labor ? $line['seconds'] : $line['quantity_milli'], $labor ? 3600 : 1000 );
			$key                = $labor ? 'labor' : 'part';
			$result[ $key ]     = TQH_Money::tqh_add( $result[ $key ], $amount );
			$result['total']    = TQH_Money::tqh_add( $result['total'], $amount );
			$result['seconds'] += $labor ? $line['seconds'] : 0;
		}
		return $result;
	}
}
