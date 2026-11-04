<?php
/**
 * Explicit HTML parsing and accessible controls for fixed catalog fields.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converts human units to strict domain values without JSON or float prices.
 *
 * @since 1.0.0
 */
final class TQH_Catalog_Form {
	/**
	 * Actual supported human duration units and their exact second factors.
	 *
	 * @var array<string,int>
	 */
	private const TQH_UNITS = array(
		'seconds' => 1,
		'minutes' => 60,
		'hours'   => 3600,
		'days'    => 86400,
		'weeks'   => 604800,
	);

	/**
	 * Parses only fixed form fields; typed API requests use domain validation.
	 *
	 * @since 1.0.0
	 * @param array  $raw Original bounded form tree.
	 * @param array  $fields Fixed field definitions.
	 * @param string $currency Optional. Inherited currency for nested amount fields. Default USD.
	 * @return array Strictly typed command payload.
	 * @throws TQH_Domain_Exception When shapes or numeric representations are invalid.
	 */
	public static function tqh_parse( array $raw, array $fields, string $currency = 'USD' ): array {
		if ( array_diff_key( $raw, $fields ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_form_field', TQH_Guarded_Messages::tqh_get( 'The form contains an unsupported field.', 'torqueharbor' ) );
		}
		if ( isset( $fields['currency'] ) ) {
			$currency = isset( $raw['currency'] ) && is_string( $raw['currency'] ) ? $raw['currency'] : '';
		}
		$result = array();
		foreach ( $fields as $key => $field ) {
			$type  = $field['type'];
			$value = array_key_exists( $key, $raw ) ? $raw[ $key ] : ( in_array( $type, array( 'rows', 'ids', 'ints', 'choices', 'object' ), true ) ? array() : ( 'bool' === $type ? '0' : (string) $field['default'] ) );
			if ( 'bool' === $type ) {
				if ( ! is_string( $value ) || ! in_array( $value, array( '0', '1' ), true ) ) {
					self::tqh_invalid();
				}
				$value = '1' === $value;
			} elseif ( 'int' === $type ) {
				if ( ! empty( $field['money'] ) ) {
					$exponent = TQH_Pricing::tqh_currency_exponent( $currency );
					if ( is_wp_error( $exponent ) || ! is_string( $value ) ) {
						self::tqh_invalid();
					}
					$value = TQH_Money::tqh_from_decimal( $value, $exponent, $field['max'] );
				} elseif ( 'rate_bps' === $key ) {
					if ( ! is_string( $value ) ) {
						self::tqh_invalid();
					}
					$value = TQH_Money::tqh_from_decimal( $value, 2, $field['max'] );
				} elseif ( str_ends_with( $key, '_seconds' ) ) {
					$value = self::tqh_duration( $value, $field['max'] );
				} elseif ( in_array( $key, array( 'start_minute', 'end_minute' ), true ) ) {
					if ( ! is_string( $value ) || 1 !== preg_match( '/^([01][0-9]|2[0-3]):([0-5][0-9])$/D', $value, $parts ) ) {
						if ( 'end_minute' !== $key || '24:00' !== $value ) {
							self::tqh_invalid();
						}
						$value = 1440;
					} else {
						$value = (int) $parts[1] * 60 + (int) $parts[2];
					}
				} else {
					$value = self::tqh_integer( $value );
				}
			} elseif ( in_array( $type, array( 'ids', 'choices' ), true ) ) {
				if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
					self::tqh_invalid();
				}
				if ( 'ids' === $type ) {
					$value = array_map( array( __CLASS__, 'tqh_integer' ), $value );
				}
			} elseif ( 'ints' === $type ) {
				if ( 'weekdays' === $key ) {
					if ( ! is_array( $value ) ) {
						self::tqh_invalid();
					}
					$value = array_map( array( __CLASS__, 'tqh_integer' ), array_values( $value ) );
				} else {
					if ( ! is_array( $value ) || ! isset( $value['value'], $value['unit'] ) || ! is_string( $value['value'] ) || ! is_string( $value['unit'] ) || ! isset( self::TQH_UNITS[ $value['unit'] ] ) || array_diff_key(
						$value,
						array(
							'value' => true,
							'unit'  => true,
						)
					) ) {
						self::tqh_invalid();
					}
					$factor = self::TQH_UNITS[ $value['unit'] ];
					$parts  = '' === trim( $value['value'] ) ? array() : explode( ',', $value['value'] );
					$value  = array();
					foreach ( $parts as $part ) {
						$value[] = TQH_Money::tqh_multiply( self::tqh_integer( trim( $part ) ), $factor, $field['max'] );
					}
				}
			} elseif ( 'object' === $type ) {
				if ( ! is_array( $value ) ) {
					self::tqh_invalid();
				}
				$value = self::tqh_parse( $value, $field['fields'], $currency );
			} elseif ( 'rows' === $type ) {
				if ( ! is_array( $value ) || $field['max'] < count( $value ) ) {
					self::tqh_invalid();
				}
				$rows = array();
				foreach ( $value as $row ) {
					if ( ! is_array( $row ) ) {
						self::tqh_invalid();
					}
					$rows[] = self::tqh_parse( $row, $field['fields'], $currency );
				}
				$value = $rows;
			} elseif ( ! is_string( $value ) ) {
				self::tqh_invalid();
			}
			$result[ $key ] = TQH_Catalog_Values::tqh_value( $value, $field );
		}
		return $result;
	}

	/**
	 * Parses canonical unsigned integer strings without losing precision.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original form scalar.
	 * @return int Exact integer.
	 * @throws TQH_Domain_Exception When malformed, negative or too large.
	 */
	public static function tqh_integer( $value ): int {
		$integer = is_string( $value ) ? filter_var(
			$value,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 0,
					'max_range' => PHP_INT_MAX,
				),
			)
		) : false;
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(0|[1-9][0-9]{0,18})$/D', $value ) || false === $integer ) {
			self::tqh_invalid();
		}
		return $integer;
	}

	/**
	 * Parses a visible duration number/unit pair with checked multiplication.
	 *
	 * @since 1.0.0
	 * @param mixed $value Exact value and selected unit.
	 * @param int   $limit Maximum seconds.
	 * @return int Exact seconds.
	 * @throws TQH_Domain_Exception When the pair is malformed.
	 */
	private static function tqh_duration( $value, int $limit ): int {
		if ( ! is_array( $value ) || ! isset( $value['value'], $value['unit'] ) || ! is_string( $value['unit'] ) || ! isset( self::TQH_UNITS[ $value['unit'] ] ) || array_diff_key(
			$value,
			array(
				'value' => true,
				'unit'  => true,
			)
		) ) {
			self::tqh_invalid();
		}
		return TQH_Money::tqh_multiply( self::tqh_integer( $value['value'] ), self::TQH_UNITS[ $value['unit'] ], $limit );
	}

	/**
	 * Renders each fixed field with escaped values and associated labels.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Active read services.
	 * @param array      $fields Fixed field definitions.
	 * @param array      $values Existing or original submitted values.
	 * @param string     $prefix Optional. Form tree prefix. Default tqh_values.
	 * @param string     $currency Optional. Inherited canonical currency. Default USD.
	 * @return void
	 */
	public static function tqh_render( TQH_Plugin $plugin, array $fields, array $values, string $prefix = 'tqh_values', string $currency = 'USD' ): void {
		if ( isset( $fields['currency'] ) ) {
			$currency = isset( $values['currency'] ) && is_string( $values['currency'] ) ? $values['currency'] : $fields['currency']['default'];
		}
		foreach ( $fields as $key => $field ) {
			$value = array_key_exists( $key, $values ) ? $values[ $key ] : $field['default'];
			$name  = $prefix . '[' . $key . ']';
			$id    = str_replace( array( '[', ']' ), array( '-', '' ), $name );
			$type  = $field['type'];
			$label = str_replace( array( ' in seconds', ' in basis points', ' at minute after midnight', ' minute after midnight' ), array( '', ' (%)', '', ' time' ), $field['label'] );
			if ( in_array( $type, array( 'object', 'rows' ), true ) ) {
				echo '<fieldset class="tqh-catalog-group"><legend>' . esc_html( $label ) . '</legend>';
				if ( 'object' === $type ) {
					self::tqh_render( $plugin, $field['fields'], is_array( $value ) ? $value : array(), $name, $currency );
				} else {
					echo '<div class="tqh-catalog-rows" data-tqh-row-limit="' . esc_attr( (string) $field['max'] ) . '"><div class="tqh-catalog-row-list">';
					$rows = is_array( $value ) ? array_values( $value ) : array();
					foreach ( $rows as $index => $row ) {
						self::tqh_row( $plugin, $field['fields'], is_array( $row ) ? $row : array(), $name . '[' . $index . ']', $currency );
					}
					echo '</div><template class="tqh-catalog-row-template">';
					self::tqh_row( $plugin, $field['fields'], array(), $name . '[__TQH_ROW__]', $currency );
					echo '</template><button class="button tqh-catalog-add-row" type="button">' . esc_html__( 'Add row', 'torqueharbor' ) . '</button></div>';
				}
				echo '</fieldset>';
				continue;
			}
			$is_group = 'choices' === $type || ( 'ints' === $type && 'weekdays' === $key );
			echo '<div class="tqh-catalog-field">';
			if ( $is_group ) {
				echo '<span class="tqh-catalog-label" id="' . esc_attr( $id . '-label' ) . '">' . esc_html( $label ) . '</span><div role="group" aria-labelledby="' . esc_attr( $id . '-label' ) . '">';
			} else {
				echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><div>';
			}
			if ( 'ids' === $type || ( 'int' === $type && ( isset( $field['record_type'] ) || in_array( $key, array( 'category_id', 'extra_id' ), true ) ) ) ) {
				$record_type = $field['record_type'] ?? ( 'category_id' === $key ? 'service_category' : 'service_extra' );
				$ids         = 'ids' === $type ? ( is_array( $value ) ? $value : array() ) : array( $value );
				self::tqh_picker( $plugin, $record_type, $ids, $name, $id, 'ids' === $type, $field['lookup_scope'] ?? 'catalog' );
			} elseif ( 'int' === $type && 'weekday' === $key ) {
				$weekdays = array( TQH_Guarded_Messages::tqh_get( 'Sunday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Monday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Tuesday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Wednesday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Thursday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Friday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Saturday', 'torqueharbor' ) );
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( $weekdays as $weekday => $day_label ) {
					echo '<option value="' . esc_attr( (string) $weekday ) . '" ' . selected( (string) $value, (string) $weekday, false ) . '>' . esc_html( $day_label ) . '</option>';
				}
				echo '</select>';
			} elseif ( 'bool' === $type ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0"><input id="' . esc_attr( $id ) . '" type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( true === $value || '1' === $value, true, false ) . '>';
			} elseif ( 'enum' === $type ) {
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( $field['choices'] as $choice ) {
					echo '<option value="' . esc_attr( $choice ) . '" ' . selected( $value, $choice, false ) . '>' . esc_html( self::tqh_choice_label( $choice ) ) . '</option>';
				}
				echo '</select>';
			} elseif ( 'choices' === $type || ( 'ints' === $type && 'weekdays' === $key ) ) {
				$choices  = 'choices' === $type ? $field['choices'] : array( 0, 1, 2, 3, 4, 5, 6 );
				$weekdays = array( TQH_Guarded_Messages::tqh_get( 'Sunday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Monday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Tuesday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Wednesday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Thursday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Friday', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Saturday', 'torqueharbor' ) );
				foreach ( $choices as $choice ) {
					$is_checked = is_array( $value ) && ( in_array( $choice, $value, true ) || in_array( (string) $choice, $value, true ) );
					echo '<label class="tqh-catalog-choice"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $choice ) . '" ' . checked( $is_checked, true, false ) . '> ' . esc_html( 'weekdays' === $key ? $weekdays[ $choice ] : self::tqh_choice_label( $choice ) ) . '</label>';
				}
			} elseif ( ( 'int' === $type && str_ends_with( $key, '_seconds' ) ) || 'ints' === $type ) {
				self::tqh_duration_control( $name, $id, $value, 'ints' === $type );
			} elseif ( 'textarea' === $type ) {
				echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="4" maxlength="' . esc_attr( (string) $field['max'] ) . '">' . esc_textarea( is_string( $value ) ? $value : '' ) . '</textarea>';
			} else {
				if ( 'int' === $type && ! empty( $field['money'] ) && is_int( $value ) ) {
					$exponent = TQH_Pricing::tqh_currency_exponent( $currency );
					$value    = is_wp_error( $exponent ) ? '' : TQH_Money::tqh_to_decimal( $value, $exponent );
				} elseif ( 'rate_bps' === $key && is_int( $value ) ) {
					$value = TQH_Money::tqh_to_decimal( $value, 2 );
				} elseif ( in_array( $key, array( 'start_minute', 'end_minute' ), true ) && is_int( $value ) ) {
					$value = sprintf( '%02d:%02d', intdiv( $value, 60 ), $value % 60 );
				}
				echo '<input id="' . esc_attr( $id ) . '" type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '">';
				if ( ! empty( $field['money'] ) ) {
					echo '<span class="description"> ' . esc_html( $currency ) . '</span>';
				}
			}
			echo '</div></div>';
		}
	}

	/**
	 * Renders an actual related-record picker with paginated search controls.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Current read services.
	 * @param string     $type Fixed related record type.
	 * @param array      $ids Current selected ids.
	 * @param string     $name Form name.
	 * @param string     $id Label target.
	 * @param bool       $multiple Whether multiple records may be selected.
	 * @param string     $scope Optional. Fixed authorized context. Default catalog.
	 * @return void
	 */
	private static function tqh_picker( TQH_Plugin $plugin, string $type, array $ids, string $name, string $id, bool $multiple, string $scope = 'catalog' ): void {
		echo '<div class="tqh-catalog-picker" data-tqh-record-type="' . esc_attr( $type ) . '" data-tqh-scope="' . esc_attr( $scope ) . '"><select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . ( $multiple ? '[]' : '' ) ) . '" ' . ( $multiple ? 'multiple size="3"' : '' ) . '>';
		if ( ! $multiple ) {
			echo '<option value="0">' . esc_html__( 'None', 'torqueharbor' ) . '</option>';
		}
		foreach ( $ids as $record_id ) {
			$integer = is_int( $record_id ) ? $record_id : ( is_string( $record_id ) ? filter_var( $record_id, FILTER_VALIDATE_INT ) : false );
			if ( false === $integer || 1 > $integer ) {
				continue;
			}
			$record = 'wp_user' === $type ? get_userdata( $integer ) : $plugin->tqh_records()->tqh_get_record( $type, $integer );
			$label  = $record instanceof WP_User ? TQH_Catalog_Admin::tqh_user_label( $record ) : ( is_array( $record ) ? $record['label'] : TQH_Guarded_Messages::tqh_get( 'Unavailable record', 'torqueharbor' ) );
			echo '<option selected value="' . esc_attr( (string) $integer ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select><div class="tqh-catalog-lookup-controls"><input class="tqh-catalog-search" type="search" aria-label="' . esc_attr__( 'Search related records', 'torqueharbor' ) . '"><button class="button tqh-catalog-find" type="button">' . esc_html__( 'Search', 'torqueharbor' ) . '</button></div><div class="tqh-catalog-lookup-results" aria-live="polite"></div><div><button class="button tqh-catalog-previous" type="button" disabled>' . esc_html__( 'Previous', 'torqueharbor' ) . '</button> <button class="button tqh-catalog-next" type="button" disabled>' . esc_html__( 'Next', 'torqueharbor' ) . '</button></div></div>';
	}

	/**
	 * Renders one removable structured row with ordinary nested controls.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Current services.
	 * @param array      $fields Fixed row fields.
	 * @param array      $values Original or current row values.
	 * @param string     $name Row name.
	 * @param string     $currency Inherited currency.
	 * @return void
	 */
	private static function tqh_row( TQH_Plugin $plugin, array $fields, array $values, string $name, string $currency ): void {
		echo '<div class="tqh-catalog-row">';
		self::tqh_render( $plugin, $fields, $values, $name, $currency );
		echo '<button class="button tqh-catalog-remove-row" type="button">' . esc_html__( 'Remove row', 'torqueharbor' ) . '</button></div>';
	}

	/**
	 * Presents duration choices using exact familiar units and retained input.
	 *
	 * @since 1.0.0
	 * @param string $name Form field name.
	 * @param string $id Label target.
	 * @param mixed  $value Domain seconds or original value/unit pair.
	 * @param bool   $multiple Whether a comma-separated list is meaningful.
	 * @return void
	 */
	private static function tqh_duration_control( string $name, string $id, $value, bool $multiple ): void {
		$unit    = 'seconds';
		$display = '';
		if ( is_array( $value ) && isset( $value['value'], $value['unit'] ) && is_string( $value['value'] ) && is_string( $value['unit'] ) ) {
			$display = $value['value'];
			$unit    = $value['unit'];
		} else {
			$values = $multiple ? ( is_array( $value ) ? $value : array() ) : array( is_int( $value ) ? $value : 0 );
			foreach ( array_reverse( self::TQH_UNITS, true ) as $candidate => $factor ) {
				$divisible = array() !== $values;
				foreach ( $values as $seconds ) {
					if ( ! is_int( $seconds ) || 0 !== $seconds % $factor ) {
						$divisible = false;
					}
				}
				if ( $divisible ) {
					$unit = $candidate;
					break;
				}
			}
			$parts = array();
			foreach ( $values as $seconds ) {
				if ( is_int( $seconds ) ) {
					$parts[] = (string) intdiv( $seconds, self::TQH_UNITS[ $unit ] );
				}
			}
			$display = implode( ', ', $parts );
		}
		echo '<input id="' . esc_attr( $id ) . '" type="text" name="' . esc_attr( $name ) . '[value]" value="' . esc_attr( $display ) . '"> <select aria-label="' . esc_attr__( 'Duration unit', 'torqueharbor' ) . '" name="' . esc_attr( $name ) . '[unit]">';
		foreach ( array_keys( self::TQH_UNITS ) as $choice ) {
			echo '<option value="' . esc_attr( $choice ) . '" ' . selected( $unit, $choice, false ) . '>' . esc_html( self::tqh_choice_label( $choice ) ) . '</option>';
		}
		echo '</select>';
		if ( $multiple ) {
			echo '<p class="description">' . esc_html__( 'Separate selectable durations with commas. Leave empty to use the service duration.', 'torqueharbor' ) . '</p>';
		}
	}

	/**
	 * Supplies translatable names for fixed choices without exposing identifiers.
	 *
	 * @since 1.0.0
	 * @param string $choice Fixed server-owned choice.
	 * @return string Familiar label.
	 */
	public static function tqh_choice_label( string $choice ): string {
		$labels = array(
			'appointment' => TQH_Guarded_Messages::tqh_get( 'Appointment', 'torqueharbor' ),
			'session'     => TQH_Guarded_Messages::tqh_get( 'Session', 'torqueharbor' ),
			'request'     => TQH_Guarded_Messages::tqh_get( 'Diagnostic request', 'torqueharbor' ),
			'rental'      => TQH_Guarded_Messages::tqh_get( 'Rental', 'torqueharbor' ),
			'public'      => TQH_Guarded_Messages::tqh_get( 'Public', 'torqueharbor' ),
			'private'     => TQH_Guarded_Messages::tqh_get( 'Private', 'torqueharbor' ),
			'shop'        => TQH_Guarded_Messages::tqh_get( 'At the shop', 'torqueharbor' ),
			'mobile'      => TQH_Guarded_Messages::tqh_get( 'Mobile service', 'torqueharbor' ),
			'fixed'       => TQH_Guarded_Messages::tqh_get( 'Fixed', 'torqueharbor' ),
			'duration'    => TQH_Guarded_Messages::tqh_get( 'By duration', 'torqueharbor' ),
			'calendar'    => TQH_Guarded_Messages::tqh_get( 'By date and time', 'torqueharbor' ),
			'staff'       => TQH_Guarded_Messages::tqh_get( 'Staff', 'torqueharbor' ),
			'estimate'    => TQH_Guarded_Messages::tqh_get( 'Estimate required', 'torqueharbor' ),
			'inclusive'   => TQH_Guarded_Messages::tqh_get( 'Included in price', 'torqueharbor' ),
			'exclusive'   => TQH_Guarded_Messages::tqh_get( 'Added to price', 'torqueharbor' ),
			'booking'     => TQH_Guarded_Messages::tqh_get( 'Per booking', 'torqueharbor' ),
			'day'         => TQH_Guarded_Messages::tqh_get( 'Per day', 'torqueharbor' ),
			'hour'        => TQH_Guarded_Messages::tqh_get( 'Per hour', 'torqueharbor' ),
			'week'        => TQH_Guarded_Messages::tqh_get( 'Per week', 'torqueharbor' ),
			'custom'      => TQH_Guarded_Messages::tqh_get( 'Custom period', 'torqueharbor' ),
			'unmanaged'   => TQH_Guarded_Messages::tqh_get( 'Unmanaged', 'torqueharbor' ),
			'managed'     => TQH_Guarded_Messages::tqh_get( 'Managed', 'torqueharbor' ),
			'override'    => TQH_Guarded_Messages::tqh_get( 'Override', 'torqueharbor' ),
			'surcharge'   => TQH_Guarded_Messages::tqh_get( 'Surcharge', 'torqueharbor' ),
			'discount'    => TQH_Guarded_Messages::tqh_get( 'Discount', 'torqueharbor' ),
			'constraint'  => TQH_Guarded_Messages::tqh_get( 'Constraint', 'torqueharbor' ),
			'seconds'     => TQH_Guarded_Messages::tqh_get( 'Seconds', 'torqueharbor' ),
			'minutes'     => TQH_Guarded_Messages::tqh_get( 'Minutes', 'torqueharbor' ),
			'hours'       => TQH_Guarded_Messages::tqh_get( 'Hours', 'torqueharbor' ),
			'days'        => TQH_Guarded_Messages::tqh_get( 'Days', 'torqueharbor' ),
			'weeks'       => TQH_Guarded_Messages::tqh_get( 'Weeks', 'torqueharbor' ),
			'bay'         => TQH_Guarded_Messages::tqh_get( 'Bay', 'torqueharbor' ),
			'lift'        => TQH_Guarded_Messages::tqh_get( 'Lift', 'torqueharbor' ),
			'station'     => TQH_Guarded_Messages::tqh_get( 'Station', 'torqueharbor' ),
			'rental_unit' => TQH_Guarded_Messages::tqh_get( 'Individual rental vehicle', 'torqueharbor' ),
			'km'          => TQH_Guarded_Messages::tqh_get( 'Kilometres', 'torqueharbor' ),
			'mi'          => TQH_Guarded_Messages::tqh_get( 'Miles', 'torqueharbor' ),
		);
		return $labels[ $choice ] ?? $choice;
	}

	/**
	 * Raises a typed form error without flattening malformed submitted arrays.
	 *
	 * @since 1.0.0
	 * @return never Always rejects the malformed field.
	 * @throws TQH_Domain_Exception Always.
	 */
	private static function tqh_invalid(): never {
		TQH_Domain_Exception::tqh_raise( 'tqh_catalog_form', TQH_Guarded_Messages::tqh_get( 'A field has an invalid shape, number or unit. Check the entered values.', 'torqueharbor' ) );
	}
}
