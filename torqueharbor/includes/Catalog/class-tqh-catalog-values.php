<?php
/**
 * Fixed catalog field validation shared by definitions and their forms.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rejects malformed shapes before a definition reaches persistence.
 *
 * @since 1.0.0
 */
final class TQH_Catalog_Values {
	/**
	 * Applies a fixed server-owned field map and rejects unknown keys.
	 *
	 * @since 1.0.0
	 * @param array $input Typed command values.
	 * @param array $fields Fixed field definitions.
	 * @param array $existing Optional. Previously validated values. Default empty.
	 * @return array Validated complete values.
	 * @throws TQH_Domain_Exception When fields or values are invalid.
	 */
	public static function tqh_validate( array $input, array $fields, array $existing = array() ): array {
		foreach ( array_keys( $input ) as $key ) {
			if ( ! is_string( $key ) || ! isset( $fields[ $key ] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_catalog_field', TQH_Guarded_Messages::tqh_get( 'The catalog form contains an unsupported field.', 'torqueharbor' ) );
			}
		}
		$result = array();
		foreach ( $fields as $key => $field ) {
			$value          = array_key_exists( $key, $input ) ? $input[ $key ] : ( array_key_exists( $key, $existing ) ? $existing[ $key ] : $field['default'] );
			$result[ $key ] = self::tqh_value( $value, $field );
		}
		return $result;
	}

	/**
	 * Validates one explicitly configured field without coercing API inputs.
	 *
	 * @since 1.0.0
	 * @param mixed $value Typed candidate.
	 * @param array $field Fixed field definition.
	 * @return mixed Sanitized value of the declared type.
	 * @throws TQH_Domain_Exception When shape, limits or relationships are invalid.
	 */
	public static function tqh_value( $value, array $field ) {
		$type  = $field['type'];
		$valid = false;
		if ( 'int' === $type ) {
			$valid = is_int( $value ) && $field['min'] <= $value && $field['max'] >= $value;
		} elseif ( 'bool' === $type ) {
			$valid = is_bool( $value );
		} elseif ( 'text' === $type || 'textarea' === $type ) {
			$valid = is_string( $value ) && mb_check_encoding( $value, 'UTF-8' ) && $field['max'] >= mb_strlen( $value, 'UTF-8' );
			if ( $valid ) {
				$value = TQH_Guarded_Text::tqh_plain( $value, 'textarea' === $type );
				$valid = empty( $field['required'] ) || '' !== $value;
			}
		} elseif ( 'enum' === $type ) {
			$valid = is_string( $value ) && in_array( $value, $field['choices'], true );
		} elseif ( 'ids' === $type || 'ints' === $type || 'choices' === $type ) {
			$valid = is_array( $value ) && array_is_list( $value ) && 500 >= count( $value );
			if ( $valid ) {
				foreach ( $value as $item ) {
					if ( 'choices' === $type ? ! is_string( $item ) || ! in_array( $item, $field['choices'], true ) : ! is_int( $item ) || ( 'ids' === $type ? 1 > $item : $field['min'] > $item || $field['max'] < $item ) ) {
						$valid = false;
						break;
					}
				}
				if ( $valid && count( array_unique( $value, SORT_REGULAR ) ) !== count( $value ) ) {
					$valid = false;
				}
			}
		} elseif ( 'object' === $type ) {
			$valid = is_array( $value );
			if ( $valid ) {
				$value = self::tqh_validate( $value, $field['fields'] );
			}
		} elseif ( 'rows' === $type ) {
			$valid = is_array( $value ) && array_is_list( $value ) && $field['max'] >= count( $value );
			if ( $valid ) {
				$rows = array();
				foreach ( $value as $row ) {
					if ( ! is_array( $row ) ) {
						$valid = false;
						break;
					}
					$rows[] = self::tqh_validate( $row, $field['fields'] );
				}
				$value = $rows;
			}
		}
		if ( ! $valid ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_value', TQH_Guarded_Messages::tqh_get( 'Enter a valid value for this catalog field.', 'torqueharbor' ), array( 'field' => $field['label'] ) );
		}
		return $value;
	}

	/**
	 * Defines a bounded whole-number control.
	 *
	 * @since 1.0.0
	 * @param string $label Customer label.
	 * @param int    $initial Default value.
	 * @param int    $max Upper bound.
	 * @param int    $min Optional. Lower bound. Default zero.
	 * @return array Fixed integer field.
	 */
	public static function tqh_int( string $label, int $initial, int $max, int $min = 0 ): array {
		return array(
			'type'    => 'int',
			'label'   => $label,
			'default' => $initial,
			'min'     => $min,
			'max'     => $max,
		);
	}

	/**
	 * Defines a plain-text field with a meaningful length bound.
	 *
	 * @since 1.0.0
	 * @param string $label Customer label.
	 * @param int    $max Character limit.
	 * @param bool   $multiline Optional. Retain line breaks. Default false.
	 * @param bool   $required Optional. Require nonempty text. Default false.
	 * @return array Fixed text field.
	 */
	public static function tqh_text( string $label, int $max, bool $multiline = false, bool $required = false ): array {
		return array(
			'type'     => $multiline ? 'textarea' : 'text',
			'label'    => $label,
			'default'  => '',
			'max'      => $max,
			'required' => $required,
		);
	}

	/**
	 * Defines a finite choice with an explicit safe default.
	 *
	 * @since 1.0.0
	 * @param string $label Customer label.
	 * @param array  $choices Allowed literal values.
	 * @param string $initial Default literal.
	 * @return array Fixed choice field.
	 */
	public static function tqh_enum( string $label, array $choices, string $initial ): array {
		return array(
			'type'    => 'enum',
			'label'   => $label,
			'default' => $initial,
			'choices' => $choices,
		);
	}

	/**
	 * Defines a typed switch.
	 *
	 * @since 1.0.0
	 * @param string $label Customer label.
	 * @param bool   $initial Optional. Initial state. Default false.
	 * @return array Fixed boolean field.
	 */
	public static function tqh_bool( string $label, bool $initial = false ): array {
		return array(
			'type'    => 'bool',
			'label'   => $label,
			'default' => $initial,
		);
	}

	/**
	 * Defines an explicit related-record selection.
	 *
	 * @since 1.0.0
	 * @param string $label Customer label.
	 * @param string $record_type Fixed related type.
	 * @return array Fixed identifier-list field.
	 */
	public static function tqh_ids( string $label, string $record_type ): array {
		return array(
			'type'        => 'ids',
			'label'       => $label,
			'default'     => array(),
			'record_type' => $record_type,
		);
	}

	/**
	 * Defines a bounded collection of explicit structured rows.
	 *
	 * @since 1.0.0
	 * @param string $label Customer label.
	 * @param array  $fields Fixed row fields.
	 * @param int    $max Optional. Maximum rows. Default fifty.
	 * @return array Fixed row collection field.
	 */
	public static function tqh_rows( string $label, array $fields, int $max = 50 ): array {
		return array(
			'type'    => 'rows',
			'label'   => $label,
			'fields'  => $fields,
			'default' => array(),
			'max'     => $max,
		);
	}
}
