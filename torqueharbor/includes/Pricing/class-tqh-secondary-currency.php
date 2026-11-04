<?php
/**
 * Optional manual currency presentation, separate from authoritative charges.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns real display settings and a pure prepared conversion path.
 *
 * @since 1.0.0
 */
final class TQH_Secondary_Currency {
	/**
	 * Validated request-local presentation config, read outside guarded units.
	 *
	 * @var array|null
	 */
	private static ?array $tqh_config = null;

	/**
	 * Registers actual settings handlers and prepares the outside-unit cache.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_bootstrap(): void {
		$config           = self::tqh_read();
		self::$tqh_config = $config instanceof WP_Error ? null : $config;
		add_action( 'init', array( __CLASS__, 'tqh_register_settings' ), 5 );
	}

	/**
	 * Exposes the selected manual display choice in shared real settings.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_register_settings(): void {
		tqh_admin_register_settings_group(
			'secondary_currency',
			array(
				'label'      => TQH_Guarded_Messages::tqh_get( 'Secondary currency display', 'torqueharbor' ),
				'category'   => TQH_Guarded_Messages::tqh_get( 'Pricing', 'torqueharbor' ),
				'page'       => 'settings',
				'capability' => 'tqh_manage_settings',
				'read'       => array( __CLASS__, 'tqh_read' ),
				'render'     => array( __CLASS__, 'tqh_render' ),
				'validate'   => array( __CLASS__, 'tqh_validate' ),
				'save'       => array( __CLASS__, 'tqh_save' ),
			)
		);
	}

	/**
	 * Reads and validates only the owned ordinary presentation option.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Typed config, or explicit malformed-storage state.
	 */
	public static function tqh_read(): array|WP_Error {
		$saved = get_option( 'tqh_secondary_currency', null );
		if ( null === $saved ) {
			return array(
				'enabled'          => false,
				'source_currency'  => 'USD',
				'currency'         => 'USD',
				'rate_numerator'   => 1000000,
				'rate_denominator' => 1000000,
				'rate'             => '1.000000',
				'revision'         => 0,
				'last_key'         => '',
				'last_digest'      => '',
			);
		}
		$keys = array( 'enabled', 'source_currency', 'currency', 'rate_numerator', 'rate_denominator', 'rate', 'revision', 'last_key', 'last_digest' );
		if ( ! is_array( $saved ) || count( $keys ) !== count( $saved ) || array_diff( array_keys( $saved ), $keys ) || ! is_bool( $saved['enabled'] ?? null ) || ! is_string( $saved['source_currency'] ?? null ) || null === TQH_Pricing::tqh_known_currency_exponent( $saved['source_currency'] ) || ! is_string( $saved['currency'] ?? null ) || null === TQH_Pricing::tqh_known_currency_exponent( $saved['currency'] ) || ! is_int( $saved['rate_numerator'] ?? null ) || 1 > $saved['rate_numerator'] || 1000000000000 < $saved['rate_numerator'] || 1000000 !== ( $saved['rate_denominator'] ?? null ) || ! is_string( $saved['rate'] ?? null ) || self::tqh_rate( $saved['rate'] ) !== $saved['rate_numerator'] || ! is_int( $saved['revision'] ?? null ) || 0 > $saved['revision'] || ! is_string( $saved['last_key'] ?? null ) || 128 < strlen( $saved['last_key'] ) || ! is_string( $saved['last_digest'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $saved['last_digest'] ) ) {
			return new WP_Error( 'tqh_secondary_currency_storage', TQH_Guarded_Messages::tqh_get( 'Secondary currency settings are invalid. Review and save valid display settings.', 'torqueharbor' ) );
		}
		return $saved;
	}

	/**
	 * Parses a positive manual rate with at most six decimal places, without floats.
	 *
	 * @since 1.0.0
	 * @param string $rate Manual decimal rate.
	 * @return int|null Exact numerator over one million, or invalid sentinel.
	 */
	private static function tqh_rate( string $rate ): ?int {
		if ( 1 !== preg_match( '/^(0|[1-9][0-9]{0,6})(?:\.([0-9]{1,6}))?$/D', $rate, $parts ) ) {
			return null;
		}
		$numerator = (int) $parts[1] * 1000000 + (int) str_pad( $parts[2] ?? '', 6, '0' );
		return 0 < $numerator && 1000000000000 >= $numerator ? $numerator : null;
	}

	/**
	 * Validates the complete browser form without accepting charged-currency changes.
	 *
	 * @since 1.0.0
	 * @param array $values Already unslashed browser scalar fields.
	 * @return array|WP_Error Exact typed presentation config or field rejection.
	 */
	public static function tqh_validate( array $values ): array|WP_Error {
		if ( 5 !== count( $values ) || array_diff( array_keys( $values ), array( 'enabled', 'source_currency', 'currency', 'rate', 'revision' ) ) || ! in_array( $values['enabled'] ?? null, array( '0', '1' ), true ) || ! is_string( $values['source_currency'] ?? null ) || null === TQH_Pricing::tqh_known_currency_exponent( $values['source_currency'] ) || ! is_string( $values['currency'] ?? null ) || null === TQH_Pricing::tqh_known_currency_exponent( $values['currency'] ) || ! is_string( $values['rate'] ?? null ) || null === self::tqh_rate( $values['rate'] ) || ! is_string( $values['revision'] ?? null ) || 1 !== preg_match( '/^(0|[1-9][0-9]{0,17})$/D', $values['revision'] ) ) {
			return new WP_Error( 'tqh_secondary_currency_input', TQH_Guarded_Messages::tqh_get( 'Choose a supported uppercase currency, a positive manual rate with up to six decimals, and current settings revision.', 'torqueharbor' ) );
		}
		return array(
			'enabled'          => '1' === $values['enabled'],
			'source_currency'  => $values['source_currency'],
			'currency'         => $values['currency'],
			'rate_numerator'   => self::tqh_rate( $values['rate'] ),
			'rate_denominator' => 1000000,
			'rate'             => $values['rate'],
			'revision'         => (int) $values['revision'],
		);
	}

	/**
	 * Saves ordinary display preferences with capability and stale/replay checks.
	 *
	 * @since 1.0.0
	 * @param array     $values Complete validated presentation config.
	 * @param TQH_Actor $actor Actual settings actor from the shared form controller.
	 * @param string    $key Stable current form operation UUID.
	 * @return array|WP_Error Explicit saved result or safe failure.
	 */
	public static function tqh_save( array $values, TQH_Actor $actor, string $key ): array|WP_Error {
		if ( ! $actor->tqh_can( 'tqh_manage_settings' ) || '' === $key || 128 < strlen( $key ) ) {
			return new WP_Error( 'tqh_secondary_currency_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change currency presentation.', 'torqueharbor' ) );
		}
		$current = self::tqh_read();
		if ( $current instanceof WP_Error ) {
			return $current;
		}
		$digest = hash( 'sha256', wp_json_encode( $values, JSON_THROW_ON_ERROR ) );
		if ( hash_equals( $current['last_key'], $key ) ) {
			return hash_equals( $current['last_digest'], $digest ) ? array( 'status' => 'complete' ) : new WP_Error( 'tqh_secondary_currency_key', TQH_Guarded_Messages::tqh_get( 'This save key belongs to different settings. Reload before saving.', 'torqueharbor' ) );
		}
		if ( $values['revision'] !== $current['revision'] || PHP_INT_MAX === $current['revision'] ) {
			return new WP_Error( 'tqh_secondary_currency_revision', TQH_Guarded_Messages::tqh_get( 'These settings changed. Reload before saving.', 'torqueharbor' ) );
		}
		++$values['revision'];
		$values['last_key']    = $key;
		$values['last_digest'] = $digest;
		if ( ! update_option( 'tqh_secondary_currency', $values, false ) ) {
			return new WP_Error( 'tqh_secondary_currency_save', TQH_Guarded_Messages::tqh_get( 'Currency presentation could not be saved.', 'torqueharbor' ) );
		}
		self::$tqh_config = $values;
		return array( 'status' => 'complete' );
	}

	/**
	 * Renders only the explicit optional display controls in the shared shell.
	 *
	 * @since 1.0.0
	 * @param array $saved Validated settings.
	 * @param array $submitted Request-local retained untrusted values after a failure.
	 * @return void
	 */
	public static function tqh_render( array $saved, array $submitted ): void {
		$values   = array() === $submitted ? array(
			'enabled'         => $saved['enabled'] ? '1' : '0',
			'source_currency' => $saved['source_currency'],
			'currency'        => $saved['currency'],
			'rate'            => $saved['rate'],
			'revision'        => (string) $saved['revision'],
		) : $submitted;
		$source   = is_string( $values['source_currency'] ?? null ) ? $values['source_currency'] : '';
		$currency = is_string( $values['currency'] ?? null ) ? $values['currency'] : '';
		$rate     = is_string( $values['rate'] ?? null ) ? $values['rate'] : '';
		$revision = is_string( $values['revision'] ?? null ) ? $values['revision'] : '';
		?>
		<p><?php esc_html_e( 'Show an approximate second-currency amount using your manual rate. Payment remains in the service currency and keeps its selected payment mode.', 'torqueharbor' ); ?></p>
		<input type="hidden" name="tqh_values[revision]" value="<?php echo esc_attr( $revision ); ?>">
		<input type="hidden" name="tqh_values[enabled]" value="0">
		<p><label><input type="checkbox" name="tqh_values[enabled]" value="1" <?php checked( '1', $values['enabled'] ?? '' ); ?>> <?php esc_html_e( 'Show secondary currency', 'torqueharbor' ); ?></label></p>
		<p><label for="tqh-secondary-source"><?php esc_html_e( 'Charged currency (ISO 4217)', 'torqueharbor' ); ?></label><br><input id="tqh-secondary-source" name="tqh_values[source_currency]" maxlength="3" value="<?php echo esc_attr( $source ); ?>" required></p>
		<p><label for="tqh-secondary-currency"><?php esc_html_e( 'Display currency (ISO 4217)', 'torqueharbor' ); ?></label><br><input id="tqh-secondary-currency" name="tqh_values[currency]" maxlength="3" value="<?php echo esc_attr( $currency ); ?>" required></p>
		<p><label for="tqh-secondary-rate"><?php esc_html_e( 'Display currency units per one charged currency unit', 'torqueharbor' ); ?></label><br><input id="tqh-secondary-rate" name="tqh_values[rate]" inputmode="decimal" value="<?php echo esc_attr( $rate ); ?>" required></p>
		<?php
	}

	/**
	 * Converts only presentation using prepared config and exact rational arithmetic.
	 *
	 * No option read, hook, core error or charge mutation occurs in this method.
	 * An excessive display amount returns unavailable without poisoning a valid
	 * charged quote. Security and known charges remain separately identified.
	 *
	 * @since 1.0.0
	 * @param array $pricing Current authoritative exact quote pricing.
	 * @return array Disabled, unavailable, or approximate display-only amounts.
	 */
	public static function tqh_display( array $pricing ): array {
		$config = self::$tqh_config;
		if ( null === $config ) {
			return array( 'state' => 'unavailable' );
		}
		if ( ! $config['enabled'] ) {
			return array( 'state' => 'disabled' );
		}
		if ( $pricing['currency'] !== $config['source_currency'] ) {
			return array( 'state' => 'unavailable' );
		}
		$target_exponent = TQH_Pricing::tqh_known_currency_exponent( $config['currency'] );
		$multiplier      = TQH_Money::tqh_multiply( $config['rate_numerator'], 10 ** $target_exponent, PHP_INT_MAX );
		$denominator     = TQH_Money::tqh_multiply( $config['rate_denominator'], 10 ** $pricing['exponent'], PHP_INT_MAX );
		$amounts         = array(
			'known_charges_minor' => $pricing['known_charges']['gross_minor'],
			'security_minor'      => $pricing['security_minor'],
			'collection_minor'    => $pricing['collection_minor'],
		);
		foreach ( $amounts as $key => $amount ) {
			if ( $multiplier > $denominator && $amount > TQH_Money::tqh_divide_product( TQH_Money::TQH_MAX_AMOUNT, $denominator, $multiplier )['quotient'] ) {
				return array( 'state' => 'unavailable' );
			}
			$amounts[ $key ] = TQH_Money::tqh_mul_div_half_up( $amount, $multiplier, $denominator );
		}
		return array_merge(
			array(
				'state'             => 'approximate',
				'currency'          => $config['currency'],
				'exponent'          => $target_exponent,
				'manual_rate'       => $config['rate'],
				'settings_revision' => $config['revision'],
			),
			$amounts
		);
	}
}
