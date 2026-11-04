<?php
/**
 * Actual selected portal visibility settings.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exposes meaningful section visibility without changing domain authority.
 *
 * @since 1.0.0
 */
final class TQH_Portal_Settings {

	/**
	 * Reads the bounded native settings value with every selected section on.
	 *
	 * @since 1.0.0
	 * @return array Current booleans and optimistic settings revision.
	 */
	public static function tqh_read(): array {
		$defaults              = array_fill_keys( array( 'vehicles', 'appointments', 'jobs', 'maintenance', 'rentals', 'entitlements', 'documents', 'balances', 'staff' ), true );
		$defaults['_revision'] = 0;
		$saved                 = get_option( 'tqh_portal_sections', array() );
		if ( ! is_array( $saved ) ) {
			return $defaults;
		}
		foreach ( $defaults as $key => $default ) {
			if ( array_key_exists( $key, $saved ) && ( ( '_revision' === $key && is_int( $saved[ $key ] ) && 0 <= $saved[ $key ] ) || ( '_revision' !== $key && is_bool( $saved[ $key ] ) ) ) ) {
				$defaults[ $key ] = $saved[ $key ];
			}
		}
		return $defaults;
	}

	/**
	 * Checks the same real visibility decision at the read and rendering boundaries.
	 *
	 * @since 1.0.0
	 * @param string $section Fixed selected destination.
	 * @return bool Whether the section is enabled; identity controls stay available.
	 */
	public static function tqh_enabled( string $section ): bool {
		return in_array( $section, array( 'overview', 'profile' ), true ) || true === ( self::tqh_read()[ $section ] ?? false );
	}

	/**
	 * Registers the real native Advanced category after the shared registry is ready.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register(): void {
		if ( function_exists( 'tqh_admin_register_settings_group' ) ) {
			tqh_admin_register_settings_group(
				'portal_sections',
				array(
					'label'      => __( 'Customer and staff portal', 'torqueharbor' ),
					'category'   => __( 'Customer access', 'torqueharbor' ),
					'page'       => 'advanced',
					'capability' => 'tqh_manage_settings',
					'read'       => array( __CLASS__, 'tqh_read' ),
					'render'     => array( __CLASS__, 'tqh_render' ),
					'validate'   => array( __CLASS__, 'tqh_parse' ),
					'save'       => array( __CLASS__, 'tqh_save' ),
				)
			);
		}
	}

	/**
	 * Renders native section controls inside the shared nonce-protected form.
	 *
	 * @since 1.0.0
	 * @param array $saved Current persisted settings.
	 * @param array $submitted Preserved unsuccessful form values.
	 */
	public static function tqh_render( array $saved, array $submitted ): void {
		$values = $submitted ? $submitted : $saved;
		echo '<p>' . esc_html__( 'Choose which account sections customers and staff can open. Turning a section off does not change its records or grant access to another person. Sign-in and profile controls remain available.', 'torqueharbor' ) . '</p>';
		echo '<input type="hidden" name="tqh_values[_revision]" value="' . esc_attr( (string) $saved['_revision'] ) . '">';
		foreach ( TQH_Portal_Model::tqh_sections() as $section => $label ) {
			if ( in_array( $section, array( 'overview', 'profile' ), true ) ) {
				continue;
			}
			echo '<p><input type="hidden" name="tqh_values[' . esc_attr( $section ) . ']" value="0"><label><input type="checkbox" name="tqh_values[' . esc_attr( $section ) . ']" value="1" ' . checked( in_array( $values[ $section ] ?? false, array( true, '1' ), true ), true, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
	}

	/**
	 * Converts only the fixed native section fields into typed decisions.
	 *
	 * @since 1.0.0
	 * @param array $raw Unslashed native form values.
	 * @return array|WP_Error Typed settings or a useful validation error.
	 */
	public static function tqh_parse( array $raw ): array|WP_Error {
		$expected = array_keys( self::tqh_read() );
		if ( array_diff( array_keys( $raw ), $expected ) || array_diff( $expected, array_keys( $raw ) ) || ! is_string( $raw['_revision'] ) || 1 !== preg_match( '/^(0|[1-9][0-9]{0,9})$/D', $raw['_revision'] ) ) {
			return new WP_Error( 'tqh_portal_settings', __( 'Reload the portal settings and choose valid section options.', 'torqueharbor' ) );
		}
		$result = array( '_revision' => (int) $raw['_revision'] );
		foreach ( $raw as $key => $value ) {
			if ( '_revision' !== $key ) {
				if ( ! in_array( $value, array( '0', '1' ), true ) ) {
					return new WP_Error( 'tqh_portal_settings', __( 'Choose a valid portal visibility option.', 'torqueharbor' ) );
				}
				$result[ $key ] = '1' === $value;
			}
		}
		return $result;
	}

	/**
	 * Saves ordinary visibility options without changing capacity or role defaults.
	 *
	 * @since 1.0.0
	 * @param array     $values Validated typed native settings.
	 * @param TQH_Actor $actor Actual captured settings manager.
	 * @param string    $key Shared native form operation identity.
	 * @return array|WP_Error Actual saved settings or stale/permission failure.
	 */
	public static function tqh_save( array $values, TQH_Actor $actor, string $key ): array|WP_Error {
		if ( ! $actor->tqh_can( 'tqh_manage_settings' ) || ( $values['_revision'] ?? null ) !== self::tqh_read()['_revision'] || '' === $key ) {
			return new WP_Error( 'tqh_portal_settings_stale', __( 'Reload these settings before saving with your current permission.', 'torqueharbor' ) );
		}
		++$values['_revision'];
		if ( ! update_option( 'tqh_portal_sections', $values, false ) ) {
			return new WP_Error( 'tqh_portal_settings_write', __( 'The portal visibility settings could not be saved.', 'torqueharbor' ) );
		}
		return array(
			'status'   => 'complete',
			'settings' => $values,
		);
	}
}
