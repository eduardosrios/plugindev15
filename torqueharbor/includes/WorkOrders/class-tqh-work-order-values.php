<?php
/**
 * Pure typed work-order input and shared financial calculations.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates repair scope without callbacks, external I/O or parallel pricing.
 *
 * @since 1.0.0
 */
final class TQH_Work_Order_Values {
	/**
	 * Requires an exact associative command shape.
	 *
	 * @since 1.0.0
	 * @param array $value Candidate object.
	 * @param array $keys Required keys.
	 */
	public static function tqh_shape( array $value, array $keys ): void {
		TQH_Data::tqh_require( count( $value ) === count( $keys ) && ! array_diff( $keys, array_keys( $value ) ) );
	}

	/**
	 * Validates an integer without coercing numeric strings.
	 *
	 * @since 1.0.0
	 * @param mixed $value Candidate integer.
	 * @param int   $minimum Minimum accepted value.
	 * @param int   $maximum Maximum accepted value.
	 * @return int Validated integer.
	 */
	public static function tqh_integer( $value, int $minimum = 0, int $maximum = 9000000000000 ): int {
		TQH_Data::tqh_require( is_int( $value ) && $minimum <= $value && $maximum >= $value );
		return $value;
	}

	/**
	 * Retains bounded UTF-8 plain text while rejecting invalid required fields.
	 *
	 * @since 1.0.0
	 * @param mixed $value Candidate string.
	 * @param int   $maximum Character bound.
	 * @param bool  $required Whether empty text is prohibited.
	 * @return string Safe stored plain text, still escaped at output.
	 */
	public static function tqh_text( $value, int $maximum = 2000, bool $required = false ): string {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '//u', $value ) && strlen( $value ) <= 4 * $maximum && mb_strlen( $value, 'UTF-8' ) <= $maximum );
		$text = TQH_Guarded_Text::tqh_plain( $value, true );
		TQH_Data::tqh_require( ! $required || '' !== trim( $text ) );
		return $text;
	}

	/**
	 * Normalizes actual labor and parts with checked shared integer arithmetic.
	 *
	 * Labor uses seconds and hourly rates; parts use integer thousandth units.
	 * Extra customer charges cannot be hidden in client-supplied aggregate totals.
	 *
	 * @since 1.0.0
	 * @param array $lines Exact line objects.
	 * @return array Normalized lines, shared pricing and internal cost totals.
	 */
	public static function tqh_lines( array $lines ): array {
		TQH_Data::tqh_require( array_is_list( $lines ) && 100 >= count( $lines ) );
		$normalized = array();
		$inputs     = array();
		$ids        = array();
		$cost       = 0;
		foreach ( $lines as $line ) {
			TQH_Data::tqh_require( is_array( $line ) );
			self::tqh_shape( $line, array( 'id', 'kind', 'label', 'service_id', 'service_revision', 'quantity_milli', 'seconds', 'charge_rate_minor', 'cost_rate_minor', 'tax_mode', 'taxes' ) );
			TQH_Data::tqh_require( is_string( $line['id'] ) && 1 === preg_match( '/^[A-Za-z][A-Za-z0-9:_-]{0,127}$/D', $line['id'] ) && ! isset( $ids[ $line['id'] ] ) && in_array( $line['kind'], array( 'labor', 'part' ), true ) && is_array( $line['taxes'] ) );
			$ids[ $line['id'] ] = true;
			$line['label']      = self::tqh_text( $line['label'], 200, true );
			foreach ( array( 'service_id', 'service_revision', 'quantity_milli', 'seconds', 'charge_rate_minor', 'cost_rate_minor' ) as $field ) {
				self::tqh_integer( $line[ $field ], in_array( $field, array( 'service_id', 'service_revision', 'quantity_milli' ), true ) ? 1 : 0 );
			}
			$labor = 'labor' === $line['kind'];
			TQH_Data::tqh_require( $labor ? 1000 === $line['quantity_milli'] && 0 < $line['seconds'] && 31536000 >= $line['seconds'] : 0 === $line['seconds'] );
			$units        = $labor ? $line['seconds'] : $line['quantity_milli'];
			$scale        = $labor ? 3600 : 1000;
			$charge       = TQH_Money::tqh_mul_div_half_up( $line['charge_rate_minor'], $units, $scale );
			$actual       = TQH_Money::tqh_mul_div_half_up( $line['cost_rate_minor'], $units, $scale );
			$cost         = TQH_Money::tqh_add( $cost, $actual );
			$inputs[]     = array(
				'id'                => $line['id'],
				'label'             => $line['label'],
				'kind'              => $line['kind'],
				'service_id'        => $line['service_id'],
				'service_revision'  => $line['service_revision'],
				'amount_minor'      => $charge,
				'discount_minor'    => 0,
				'discount_eligible' => false,
				'tax_mode'          => $line['tax_mode'],
				'taxes'             => $line['taxes'],
			);
			$normalized[] = $line;
		}
		return array(
			'lines'      => $normalized,
			'pricing'    => TQH_Quote_Math::tqh_totals( $inputs ),
			'cost_minor' => $cost,
		);
	}

	/**
	 * Checks actual billable work against the exact authorized repair scope.
	 *
	 * Internal cost may change, but time, quantity, charges and tax definition may
	 * not exceed or change the actual approved customer scope.
	 *
	 * @since 1.0.0
	 * @param array $planned Authorized normalized plan.
	 * @param array $actual Actual normalized work.
	 */
	public static function tqh_within( array $planned, array $actual ): void {
		$allowed = array_column( $planned, null, 'id' );
		foreach ( $actual as $line ) {
			TQH_Data::tqh_require( isset( $allowed[ $line['id'] ] ) );
			$source = $allowed[ $line['id'] ];
			foreach ( array( 'kind', 'service_id', 'service_revision', 'tax_mode', 'taxes' ) as $field ) {
				TQH_Data::tqh_require( $source[ $field ] === $line[ $field ] );
			}
			TQH_Data::tqh_require( $source['quantity_milli'] >= $line['quantity_milli'] && $source['seconds'] >= $line['seconds'] && $source['charge_rate_minor'] >= $line['charge_rate_minor'] );
		}
	}

	/**
	 * Normalizes finite checklist definitions and real completion flags.
	 *
	 * @since 1.0.0
	 * @param array $items Exact checklist list.
	 * @return array Validated checklist.
	 */
	public static function tqh_checklist( array $items ): array {
		TQH_Data::tqh_require( array_is_list( $items ) && 100 >= count( $items ) );
		$ids = array();
		foreach ( $items as &$item ) {
			TQH_Data::tqh_require( is_array( $item ) );
			self::tqh_shape( $item, array( 'id', 'label', 'required', 'done' ) );
			$item['id']    = TQH_Data::tqh_key( $item['id'] );
			$item['label'] = self::tqh_text( $item['label'], 200, true );
			TQH_Data::tqh_require( is_bool( $item['required'] ) && is_bool( $item['done'] ) && ! isset( $ids[ $item['id'] ] ) );
			$ids[ $item['id'] ] = true;
		}
		unset( $item );
		return $items;
	}

	/**
	 * Produces a stable authorization digest excluding internal cost estimates.
	 *
	 * @since 1.0.0
	 * @param array $data Actual job data.
	 * @return string SHA256 authorization scope.
	 */
	public static function tqh_digest( array $data ): string {
		$lines = $data['planned']['lines'];
		foreach ( $lines as &$line ) {
			unset( $line['cost_rate_minor'] );
		}
		unset( $line );
		$checklist = $data['checklist'];
		foreach ( $checklist as &$item ) {
			unset( $item['done'] );
		}
		unset( $item );
		return hash(
			'sha256',
			TQH_Data::tqh_json(
				array(
					'services'  => $data['services'],
					'lines'     => $lines,
					'checklist' => $checklist,
				)
			)
		);
	}

	/**
	 * Redacts internal cost rates and aggregate costs for customer projections.
	 *
	 * @since 1.0.0
	 * @param array $values Calculated plan or actual work.
	 * @return array Customer-safe scope.
	 */
	public static function tqh_public_lines( array $values ): array {
		unset( $values['cost_minor'] );
		foreach ( $values['lines'] as &$line ) {
			unset( $line['cost_rate_minor'] );
		}
		unset( $line );
		return $values;
	}
}
