<?php
/**
 * Typed, non-executable custom field definitions and answer validation.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates field data without database, network, filesystem or hook access.
 *
 * @since 1.0.0
 */
final class TQH_Field_Values {
	/**
	 * Returns the supported input types.
	 *
	 * @since 1.0.0
	 * @return array Stable type identifiers.
	 */
	public static function tqh_types() {
		return array( 'text', 'textarea', 'content', 'select', 'checkboxes', 'radio', 'date', 'time', 'number', 'address', 'file' );
	}

	/**
	 * Requires valid field data with a safe customer explanation.
	 *
	 * @since 1.0.0
	 * @param bool $valid Whether the condition holds.
	 */
	private static function tqh_require( $valid ) {
		if ( ! $valid ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_custom_field', TQH_Guarded_Messages::tqh_get( 'Review the custom field settings or answer format.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
	}

	/**
	 * Checks a bounded plain-text value without changing its identity.
	 *
	 * @since 1.0.0
	 * @param mixed $value Submitted text.
	 * @param int   $limit Maximum Unicode characters.
	 * @return string Checked text.
	 */
	private static function tqh_text( $value, $limit ) {
		self::tqh_require( is_string( $value ) && mb_check_encoding( $value, 'UTF-8' ) && mb_strlen( $value ) <= $limit && ! preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) );
		return $value;
	}

	/**
	 * Validates a field or option key.
	 *
	 * @since 1.0.0
	 * @param mixed $value Key to check.
	 * @return string Checked key.
	 */
	private static function tqh_key( $value ) {
		self::tqh_require( is_string( $value ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $value ) );
		return $value;
	}

	/**
	 * Normalizes one definition while rejecting unsupported settings.
	 *
	 * @since 1.0.0
	 * @param array $input Definition settings, including immutable key and scope.
	 * @return array Complete validated definition.
	 */
	public static function tqh_definition( array $input ) {
		$defaults = array(
			'description' => '',
			'link_url'    => '',
			'required'    => false,
			'internal'    => false,
			'ask_once'    => false,
			'service_ids' => array(),
			'options'     => array(),
			'conditions'  => array(),
			'minimum'     => null,
			'maximum'     => null,
			'sort_order'  => 0,
		);
		self::tqh_require( ! array_diff( array_keys( $input ), array_merge( array_keys( $defaults ), array( 'key', 'label', 'scope', 'type' ) ) ) && isset( $input['key'], $input['label'], $input['scope'], $input['type'] ) );
		$field = array_merge( $defaults, $input );
		self::tqh_key( $field['key'] );
		self::tqh_text( $field['label'], 200 );
		self::tqh_text( $field['description'], 2000 );
		self::tqh_require( '' !== trim( $field['label'] ) && in_array( $field['scope'], array( 'profile', 'booking', 'driver' ), true ) && in_array( $field['type'], self::tqh_types(), true ) );
		foreach ( array( 'required', 'internal', 'ask_once' ) as $flag ) {
			self::tqh_require( is_bool( $field[ $flag ] ) );
		}
		self::tqh_require( ! $field['ask_once'] || 'profile' === $field['scope'] );
		self::tqh_require( is_int( $field['sort_order'] ) && 0 <= $field['sort_order'] && 10000 >= $field['sort_order'] );
		self::tqh_require( is_array( $field['service_ids'] ) && 100 >= count( $field['service_ids'] ) );
		foreach ( $field['service_ids'] as $id ) {
			self::tqh_require( is_int( $id ) && 0 < $id );
		}
		$field['service_ids'] = array_values( array_unique( $field['service_ids'] ) );
		self::tqh_require( is_array( $field['options'] ) && 50 >= count( $field['options'] ) );
		$choice = in_array( $field['type'], array( 'select', 'radio', 'checkboxes' ), true );
		self::tqh_require( $choice ? 0 < count( $field['options'] ) : array() === $field['options'] );
		foreach ( $field['options'] as $key => $label ) {
			self::tqh_key( $key );
			self::tqh_text( $label, 200 );
			self::tqh_require( '' !== trim( $label ) );
		}
		self::tqh_require( is_string( $field['link_url'] ) && ( '' === $field['link_url'] || ( 'content' === $field['type'] && false !== filter_var( $field['link_url'], FILTER_VALIDATE_URL ) && 1 === preg_match( '~^https?://~i', $field['link_url'] ) && 2000 >= strlen( $field['link_url'] ) ) ) );
		self::tqh_require( 'content' !== $field['type'] || ! $field['required'] );
		self::tqh_require( is_array( $field['conditions'] ) && 8 >= count( $field['conditions'] ) );
		foreach ( $field['conditions'] as $rule ) {
			self::tqh_require( is_array( $rule ) && 3 === count( $rule ) && isset( $rule['field'], $rule['operator'], $rule['values'] ) );
			self::tqh_key( $rule['field'] );
			self::tqh_require( in_array( $rule['operator'], array( 'in', 'not_in' ), true ) && is_array( $rule['values'] ) && 0 < count( $rule['values'] ) && 50 >= count( $rule['values'] ) );
			foreach ( $rule['values'] as $value ) {
				self::tqh_key( $value );
			}
		}
		foreach ( array( 'minimum', 'maximum' ) as $bound ) {
			if ( null !== $field[ $bound ] ) {
				self::tqh_require( '' !== $field[ $bound ] && in_array( $field['type'], array( 'number', 'date', 'time' ), true ) );
				self::tqh_scalar( $field, $field[ $bound ], false );
			}
		}
		if ( null !== $field['minimum'] && null !== $field['maximum'] ) {
			self::tqh_require( self::tqh_comparable( $field, $field['minimum'] ) <= self::tqh_comparable( $field, $field['maximum'] ) );
		}
		return $field;
	}

	/**
	 * Validates references and determines a cycle-free evaluation order.
	 *
	 * @since 1.0.0
	 * @param array $definitions Complete active definitions for one scope.
	 * @return array Definitions keyed in dependency order.
	 */
	public static function tqh_order( array $definitions ) {
		self::tqh_require( 100 >= count( $definitions ) );
		$pending = array();
		foreach ( $definitions as $definition ) {
			$field = self::tqh_definition( $definition );
			self::tqh_require( ! isset( $pending[ $field['key'] ] ) );
			$pending[ $field['key'] ] = $field;
		}
		foreach ( $pending as $field ) {
			foreach ( $field['conditions'] as $rule ) {
				$source = $pending[ $rule['field'] ] ?? null;
				self::tqh_require( null !== $source && $source['scope'] === $field['scope'] && in_array( $source['type'], array( 'select', 'radio', 'checkboxes' ), true ) && ! array_diff( $rule['values'], array_keys( $source['options'] ) ) );
			}
		}
		$ordered = array();
		while ( $pending ) {
			$progress = false;
			foreach ( $pending as $key => $field ) {
				if ( array_diff( array_column( $field['conditions'], 'field' ), array_keys( $ordered ) ) ) {
					continue;
				}
				$ordered[ $key ] = $field;
				unset( $pending[ $key ] );
				$progress = true;
			}
			if ( ! $progress ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_field_cycle', TQH_Guarded_Messages::tqh_get( 'These field conditions form a cycle. Remove a condition that refers back to an earlier dependent field.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
		}
		return $ordered;
	}

	/**
	 * Determines visibility using only typed option membership rules.
	 *
	 * @since 1.0.0
	 * @param array  $definitions Complete definitions for the selected scope.
	 * @param string $scope Profile, booking or driver.
	 * @param array  $service_ids Actual selected service identifiers.
	 * @param array  $values Current candidate answers.
	 * @param bool   $internal Optional. Trusted internal access. Default false.
	 * @param bool   $reuse_profile Optional. Hide previously answered ask-once profile fields during booking. Default false.
	 * @param array  $existing Optional. Saved answers used by ask-once visibility. Default empty.
	 * @return array Visible definitions keyed by immutable key.
	 */
	public static function tqh_visible( array $definitions, $scope, array $service_ids, array $values, $internal = false, $reuse_profile = false, array $existing = array() ) {
		self::tqh_require( in_array( $scope, array( 'profile', 'booking', 'driver' ), true ) && is_bool( $internal ) && is_bool( $reuse_profile ) );
		foreach ( $service_ids as $id ) {
			self::tqh_require( is_int( $id ) && 0 < $id );
		}
		$visible    = array();
		$applicable = array();
		foreach ( self::tqh_order( $definitions ) as $key => $field ) {
			if ( $field['scope'] !== $scope || ( $field['internal'] && ! $internal ) || ( $field['service_ids'] && ! array_intersect( $field['service_ids'], $service_ids ) ) ) {
				continue;
			}
			$show = true;
			foreach ( $field['conditions'] as $rule ) {
				if ( ! isset( $applicable[ $rule['field'] ] ) ) {
					$show = false;
					break;
				}
				$value   = $values[ $rule['field'] ] ?? '';
				$choices = array_values( array_filter( is_array( $value ) ? $value : array( $value ), 'is_string' ) );
				$matches = (bool) array_intersect( $rule['values'], $choices );
				if ( ( 'in' === $rule['operator'] && ! $matches ) || ( 'not_in' === $rule['operator'] && $matches ) ) {
					$show = false;
					break;
				}
			}
			if ( $show ) {
				$applicable[ $key ] = true;
				if ( ! $reuse_profile || ! $field['ask_once'] || ! self::tqh_has_value( $existing[ $key ] ?? null ) ) {
					$visible[ $key ] = $field;
				}
			}
		}
		return $visible;
	}

	/**
	 * Checks whether an answer meets the required-field presence rule.
	 *
	 * @since 1.0.0
	 * @param mixed $value Saved or submitted typed value.
	 * @return bool Whether the value is present.
	 */
	private static function tqh_has_value( $value ) {
		return null !== $value && '' !== $value && array() !== $value;
	}

	/**
	 * Converts a numeric decimal to bounded integer millionths for comparison.
	 *
	 * @since 1.0.0
	 * @param array  $field Definition identifying the value type.
	 * @param string $value Validated scalar.
	 * @return int|string Comparable value without floating-point conversion.
	 */
	private static function tqh_comparable( array $field, $value ) {
		if ( 'number' !== $field['type'] ) {
			return $value;
		}
		$negative = '-' === substr( $value, 0, 1 );
		$parts    = explode( '.', ltrim( $value, '-' ), 2 );
		$scaled   = (int) $parts[0] * 1000000 + (int) str_pad( $parts[1] ?? '', 6, '0' );
		return $negative ? -$scaled : $scaled;
	}

	/**
	 * Validates one scalar or file identifier and its optional bounds.
	 *
	 * @since 1.0.0
	 * @param array $field Validated definition.
	 * @param mixed $value Submitted value.
	 * @param bool  $bounds Optional. Apply configured bounds. Default true.
	 * @return mixed Checked typed value.
	 */
	private static function tqh_scalar( array $field, $value, $bounds = true ) {
		if ( 'file' === $field['type'] ) {
			self::tqh_require( null === $value || ( is_int( $value ) && 0 < $value ) );
			return $value;
		}
		self::tqh_text( $value, in_array( $field['type'], array( 'textarea', 'address' ), true ) ? 4000 : 500 );
		if ( '' === $value ) {
			return $value;
		}
		if ( in_array( $field['type'], array( 'select', 'radio' ), true ) ) {
			self::tqh_require( isset( $field['options'][ $value ] ) );
		} elseif ( 'date' === $field['type'] ) {
			self::tqh_require( 1 === preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts ) && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) );
		} elseif ( 'time' === $field['type'] ) {
			self::tqh_require( 1 === preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value ) );
		} elseif ( 'number' === $field['type'] ) {
			self::tqh_require( 1 === preg_match( '/^-?(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,6})?$/D', $value ) );
		}
		if ( $bounds && in_array( $field['type'], array( 'number', 'date', 'time' ), true ) ) {
			$compared = self::tqh_comparable( $field, $value );
			self::tqh_require( ( null === $field['minimum'] || $compared >= self::tqh_comparable( $field, $field['minimum'] ) ) && ( null === $field['maximum'] || $compared <= self::tqh_comparable( $field, $field['maximum'] ) ) );
		}
		return $value;
	}

	/**
	 * Validates answers while preserving saved historical and hidden values.
	 *
	 * @since 1.0.0
	 * @param array  $definitions Active definitions for the selected scope.
	 * @param string $scope Profile, booking or driver.
	 * @param array  $service_ids Actual selected service identifiers.
	 * @param array  $submitted Newly submitted immutable keys and typed values.
	 * @param array  $existing Optional. Saved values, including retired keys. Default empty.
	 * @param bool   $internal Optional. Trusted internal access. Default false.
	 * @param bool   $reuse_profile Optional. Apply booking ask-once behavior. Default false.
	 * @return array Merged values and visible immutable keys.
	 */
	public static function tqh_validate( array $definitions, $scope, array $service_ids, array $submitted, array $existing = array(), $internal = false, $reuse_profile = false ) {
		$ordered = self::tqh_order( $definitions );
		self::tqh_require( ! array_diff( array_keys( $submitted ), array_keys( $ordered ) ) );
		$values = $existing;
		foreach ( $submitted as $key => $value ) {
			$field = $ordered[ $key ];
			self::tqh_require( 'content' !== $field['type'] );
			if ( 'checkboxes' === $field['type'] ) {
				self::tqh_require( is_array( $value ) && array_is_list( $value ) && 50 >= count( $value ) );
				foreach ( $value as $choice ) {
					self::tqh_require( is_string( $choice ) && isset( $field['options'][ $choice ] ) );
				}
				$value = array_values( array_unique( $value ) );
			} else {
				$value = self::tqh_scalar( $field, $value );
			}
			$values[ $key ] = $value;
		}
		$visible = self::tqh_visible( $definitions, $scope, $service_ids, $values, $internal, $reuse_profile, $existing );
		self::tqh_require( ! array_diff( array_keys( $submitted ), array_keys( $visible ) ) );
		foreach ( $visible as $key => $field ) {
			if ( $field['required'] && ! self::tqh_has_value( $values[ $key ] ?? null ) ) {
				TQH_Domain_Exception::tqh_raise(
					'tqh_field_required',
					TQH_Guarded_Messages::tqh_get( 'Complete the required custom field.', 'torqueharbor' ),
					array(
						'status' => 400,
						'field'  => $key,
						'label'  => $field['label'],
					)
				);
			}
		}
		return array(
			'values'  => $values,
			'visible' => array_keys( $visible ),
		);
	}
}
