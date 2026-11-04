<?php
/**
 * Typed native work-order form decoding outside guarded transactions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converts explicit native controls to fixed domain command DTOs.
 *
 * @since 1.0.0
 */
final class TQH_Work_Order_Forms {
	/**
	 * Parses a canonical nonnegative integer control.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual submitted scalar.
	 * @return int Strict parsed integer.
	 */
	public static function tqh_number( $value ): int {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^(0|[1-9][0-9]{0,17})$/D', $value ) && (string) (int) $value === $value );
		return (int) $value;
	}

	/**
	 * Reads a real identity/revision option without trusting display text.
	 *
	 * @since 1.0.0
	 * @param mixed $value Canonical id:revision option.
	 * @return array Actual identity and revision.
	 */
	public static function tqh_reference( $value ): array {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^([1-9][0-9]{0,17}):([1-9][0-9]{0,17})$/D', $value, $parts ) );
		return array(
			'id'       => self::tqh_number( $parts[1] ),
			'revision' => self::tqh_number( $parts[2] ),
		);
	}

	/**
	 * Converts a typed line table using actual currency minor-unit precision.
	 *
	 * @since 1.0.0
	 * @param mixed $rows Actual native line rows.
	 * @param int   $exponent Actual inherited currency exponent.
	 * @return array Exact normalized command line inputs.
	 */
	public static function tqh_lines( $rows, int $exponent ): array {
		TQH_Data::tqh_require( is_array( $rows ) && 100 >= count( $rows ) );
		$lines = array();
		foreach ( $rows as $row ) {
			TQH_Data::tqh_require( is_array( $row ) );
			if ( '1' !== ( $row['include'] ?? '' ) ) {
				continue;
			}
			$service = self::tqh_reference( $row['service'] ?? null );
			$taxes   = array();
			TQH_Data::tqh_require( is_array( $row['taxes'] ?? array() ) && 20 >= count( $row['taxes'] ?? array() ) );
			foreach ( $row['taxes'] ?? array() as $tax ) {
				TQH_Data::tqh_require( is_array( $tax ) );
				if ( '1' === ( $tax['include'] ?? '' ) ) {
					$taxes[] = array(
						'code'     => TQH_Work_Order_Values::tqh_text( $tax['code'] ?? '', 64, true ),
						'label'    => TQH_Work_Order_Values::tqh_text( $tax['label'] ?? '', 200, true ),
						'rate_bps' => TQH_Money::tqh_from_decimal( $tax['rate'] ?? '', 2, 1000000 ),
					);
				}
			}
			$lines[] = array(
				'id'                => $row['id'] ?? '',
				'kind'              => $row['kind'] ?? '',
				'label'             => $row['label'] ?? '',
				'service_id'        => $service['id'],
				'service_revision'  => $service['revision'],
				'quantity_milli'    => 'labor' === ( $row['kind'] ?? '' ) ? 1000 : TQH_Money::tqh_from_decimal( $row['quantity'] ?? '', 3 ),
				'seconds'           => 'labor' === ( $row['kind'] ?? '' ) ? TQH_Money::tqh_add( TQH_Money::tqh_multiply( self::tqh_number( $row['minutes'] ?? null ), 60 ), TQH_Work_Order_Values::tqh_integer( self::tqh_number( '' === ( $row['seconds_remainder'] ?? '' ) ? '0' : $row['seconds_remainder'] ), 0, 59 ) ) : 0,
				'charge_rate_minor' => TQH_Money::tqh_from_decimal( $row['charge_rate'] ?? '', $exponent ),
				'cost_rate_minor'   => TQH_Money::tqh_from_decimal( $row['cost_rate'] ?? '', $exponent ),
				'tax_mode'          => $row['tax_mode'] ?? '',
				'taxes'             => $taxes,
			);
		}
		return $lines;
	}

	/**
	 * Converts fixed native actions and executes the actual command bus.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual installation services.
	 * @param array      $raw Actual unslashed form values.
	 * @param TQH_Actor  $actor Actual captured staff identity.
	 * @return array|WP_Error Actual committed result or safe failure.
	 */
	public static function tqh_submit( TQH_Plugin $plugin, array $raw, TQH_Actor $actor ): array|WP_Error {
		try {
			TQH_Data::tqh_require( strlen( TQH_Data::tqh_json( $raw ) ) <= 250000 );
			$action = $raw['operation'] ?? '';
			$key    = $raw['key'] ?? '';
			TQH_Data::tqh_require( is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
			if ( 'create' === $action ) {
				$source = self::tqh_reference( $raw['source'] ?? null );
				return $plugin->tqh_commands()->tqh_execute(
					'workorders.create',
					array(
						'source_type'     => $raw['source_type'] ?? '',
						'source_id'       => $source['id'],
						'source_revision' => $source['revision'],
					),
					$actor,
					$key
				);
			}
			$id     = self::tqh_number( $raw['id'] ?? null );
			$detail = TQH_Work_Orders::tqh_get( $id, $actor );
			if ( $detail instanceof WP_Error ) {
				return $detail;
			}
			$job      = $detail['job'];
			$exponent = TQH_Pricing::tqh_currency_exponent( $job['currency'] );
			if ( $exponent instanceof WP_Error ) {
				return $exponent;
			}
			$payload  = array(
				'id'       => $id,
				'revision' => self::tqh_number( $raw['revision'] ?? null ),
			);
			$commands = array(
				'plan'       => 'workorders.plan.save',
				'progress'   => 'workorders.progress.save',
				'transition' => 'workorders.transition',
				'link'       => 'workorders.link_booking',
				'evidence'   => 'workorders.evidence.attach',
				'complete'   => 'workorders.complete',
				'issue'      => 'estimates.issue',
				'decide'     => 'estimates.decide',
			);
			TQH_Data::tqh_require( is_string( $action ) && isset( $commands[ $action ] ) );
			if ( in_array( $action, array( 'plan', 'progress' ), true ) ) {
				$payload['diagnosis'] = $raw['diagnosis'] ?? '';
				$payload['lines']     = self::tqh_lines( $raw['lines'] ?? array(), $exponent );
				$payload['checklist'] = array();
				foreach ( $raw['checklist'] ?? array() as $index => $item ) {
					TQH_Data::tqh_require( is_array( $item ) );
					if ( '' === ( $item['label'] ?? '' ) ) {
						continue;
					}
					$payload['checklist'][] = array(
						'id'       => $item['id'] ?? 'check-' . $index,
						'label'    => $item['label'],
						'required' => '1' === ( $item['required'] ?? '' ),
						'done'     => '1' === ( $item['done'] ?? '' ),
					);
				}
				if ( 'plan' === $action ) {
					$payload['services'] = array();
					foreach ( $raw['services'] ?? array() as $reference ) {
						$payload['services'][] = self::tqh_reference( $reference );
					}
					$payload['technician_resource_ids'] = array_map( array( __CLASS__, 'tqh_number' ), $raw['technicians'] ?? array() );
				} else {
					$payload['staff_notes']    = $raw['staff_notes'] ?? '';
					$payload['warranty_terms'] = $raw['warranty_terms'] ?? '';
					$payload['replaced_parts'] = array();
					foreach ( $raw['replaced_parts'] ?? array() as $part ) {
						TQH_Data::tqh_require( is_array( $part ) );
						if ( '' !== ( $part['installed'] ?? '' ) ) {
							$payload['replaced_parts'][] = array(
								'line_id'        => $part['line_id'] ?? '',
								'removed'        => $part['removed'] ?? '',
								'installed'      => $part['installed'],
								'serial'         => $part['serial'] ?? '',
								'warranty_terms' => $part['warranty_terms'] ?? '',
							);
						}
					}
				}
			} elseif ( 'transition' === $action ) {
				$payload += array(
					'status' => $raw['status'] ?? '',
					'reason' => $raw['reason'] ?? '',
				);
			} elseif ( 'link' === $action ) {
				$booking  = self::tqh_reference( $raw['booking'] ?? null );
				$payload += array(
					'booking_id'       => $booking['id'],
					'booking_revision' => $booking['revision'],
				);
			} elseif ( 'evidence' === $action ) {
				$file     = self::tqh_reference( $raw['file'] ?? null );
				$payload += array(
					'file_id'       => $file['id'],
					'file_revision' => $file['revision'],
					'stage'         => $raw['stage'] ?? '',
					'caption'       => $raw['caption'] ?? '',
				);
			} elseif ( 'issue' === $action ) {
				$payload += array(
					'agreement_revision' => self::tqh_number( $raw['agreement_revision'] ?? null ),
					'agreement_text'     => $raw['agreement_text'] ?? '',
					'evidence_ids'       => array_map( array( __CLASS__, 'tqh_number' ), $raw['evidence_ids'] ?? array() ),
				);
			} elseif ( 'decide' === $action ) {
				$payload = array(
					'revision_id'        => self::tqh_number( $raw['estimate_revision_id'] ?? null ),
					'revision'           => self::tqh_number( $raw['estimate_revision'] ?? null ),
					'decision'           => $raw['decision'] ?? '',
					'agreement_revision' => self::tqh_number( $raw['agreement_revision'] ?? null ),
					'accepted'           => '1' === ( $raw['accepted'] ?? '' ),
					'note'               => $raw['note'] ?? '',
				);
			} elseif ( 'complete' === $action ) {
				$payload += array(
					'performed_service_ids'   => array_map( array( __CLASS__, 'tqh_number' ), $raw['performed_service_ids'] ?? array() ),
					'odometer_reading_id'     => self::tqh_number( $raw['odometer_reading_id'] ?? '0' ),
					'engine_hours_reading_id' => self::tqh_number( $raw['engine_hours_reading_id'] ?? '0' ),
					'report'                  => $raw['report'] ?? '',
				);
			}
			return $plugin->tqh_commands()->tqh_execute( $commands[ $action ], $payload, $actor, $key );
		} catch ( TQH_Domain_Exception $error ) {
			return new WP_Error( 'tqh_work_order_form', $error->getMessage() );
		}
	}
}
