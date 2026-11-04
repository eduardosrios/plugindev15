<?php
/**
 * Seller identity and document settings in the shared settings registry.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns typed document settings outside guarded units.
 *
 * @since 1.0.0
 * @return array|WP_Error Current safe local policy or explicit invalid-storage error.
 */
function tqh_finance_settings(): array|WP_Error {
	$values = get_option( 'tqh_finance_settings', null );
	if ( null === $values ) {
		return array(
			'seller_name'     => '',
			'seller_address'  => '',
			'seller_tax_id'   => '',
			'seller_email'    => '',
			'document_footer' => '',
			'_revision'       => 0,
		);
	}
	return is_array( $values ) ? tqh_finance_validate_settings( $values ) : new WP_Error( 'tqh_finance_settings', __( 'Financial settings are invalid. Save the settings again.', 'torqueharbor' ) );
}

/**
 * Validates complete ordinary settings, preserving partial seller setup safely.
 *
 * @since 1.0.0
 * @param array $values Typed settings values with exact current revision.
 * @return array|WP_Error Fully validated settings or explicit failure.
 */
function tqh_finance_validate_settings( array $values ): array|WP_Error {
	$fields = array(
		'seller_name'     => 200,
		'seller_address'  => 2000,
		'seller_tax_id'   => 100,
		'seller_email'    => 254,
		'document_footer' => 2000,
	);
	if ( 6 !== count( $values ) || array_diff( array_keys( $values ), array_merge( array_keys( $fields ), array( '_revision' ) ) ) || ! is_int( $values['_revision'] ?? null ) || 0 > $values['_revision'] || PHP_INT_MAX === $values['_revision'] ) {
		return new WP_Error( 'tqh_finance_settings', __( 'Submit complete billing settings and the current settings revision.', 'torqueharbor' ) );
	}
	foreach ( $fields as $field => $limit ) {
		if ( ! is_string( $values[ $field ] ?? null ) || 1 !== preg_match( '//u', $values[ $field ] ) || mb_strlen( $values[ $field ] ) > $limit || TQH_Guarded_Text::tqh_plain( $values[ $field ], true ) !== $values[ $field ] ) {
			return new WP_Error( 'tqh_finance_settings_text', __( 'Enter bounded plain seller and document text.', 'torqueharbor' ) );
		}
	}
	if ( '' !== $values['seller_email'] && ! TQH_Guarded_Text::tqh_email( $values['seller_email'] ) ) {
		return new WP_Error( 'tqh_finance_settings_email', __( 'Enter a valid seller email address.', 'torqueharbor' ) );
	}
	return $values;
}

/**
 * Parses real settings form types deliberately, without array/string coercion.
 *
 * @since 1.0.0
 * @param array $raw Actual unslashed registry form values.
 * @return array|WP_Error Typed complete settings values.
 */
function tqh_finance_validate_input( array $raw ): array|WP_Error {
	foreach ( array( '_revision' ) as $field ) {
		if ( ! is_string( $raw[ $field ] ?? null ) || 1 !== preg_match( '/^(0|[1-9][0-9]{0,8})$/D', $raw[ $field ] ) ) {
			return new WP_Error( 'tqh_finance_settings_number', __( 'Enter valid whole-number financial settings.', 'torqueharbor' ) );
		}
		$raw[ $field ] = (int) $raw[ $field ];
	}
	return tqh_finance_validate_settings( $raw );
}

/**
 * Saves a verified settings revision without provider traffic or financial facts.
 *
 * @since 1.0.0
 * @param array     $values Complete validated settings values.
 * @param TQH_Actor $actor Actual authorized settings manager.
 * @param string    $key Stable shared registry save identity.
 * @return array|WP_Error Actual persistence outcome.
 */
function tqh_finance_save_settings( array $values, TQH_Actor $actor, string $key ): array|WP_Error {
	$current   = tqh_finance_settings();
	$validated = tqh_finance_validate_settings( $values );
	if ( ! $actor->tqh_can( 'tqh_manage_settings' ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) || $current instanceof WP_Error || $validated instanceof WP_Error || $current['_revision'] !== $values['_revision'] ) {
		return new WP_Error( 'tqh_finance_settings_conflict', __( 'Reload financial settings before saving this revision.', 'torqueharbor' ) );
	}
	++$values['_revision'];
	if ( ! update_option( 'tqh_finance_settings', $values, false ) && get_option( 'tqh_finance_settings' ) !== $values ) {
		return new WP_Error( 'tqh_finance_settings_save', __( 'Financial settings could not be saved.', 'torqueharbor' ) );
	}
	return array( 'status' => 'complete' );
}

/**
 * Renders actual native seller and payment controls, preserving rejected values.
 *
 * @since 1.0.0
 * @param array $saved Current validated settings.
 * @param array $submitted Request-local rejected values.
 */
function tqh_finance_render_settings( array $saved, array $submitted ): void {
	foreach ( $submitted as $key => $value ) {
		if ( array_key_exists( $key, $saved ) && is_scalar( $value ) ) {
			$saved[ $key ] = $value;
		}
	}
	echo '<p>' . esc_html__( 'These details are copied into each newly issued financial document. Booking and rental payment policies remain with their own workflow settings.', 'torqueharbor' ) . '</p>';
	foreach ( array(
		'seller_name'     => __( 'Seller name', 'torqueharbor' ),
		'seller_address'  => __( 'Seller billing address', 'torqueharbor' ),
		'seller_tax_id'   => __( 'Seller tax identifier', 'torqueharbor' ),
		'seller_email'    => __( 'Seller billing email', 'torqueharbor' ),
		'document_footer' => __( 'Document footer', 'torqueharbor' ),
	) as $field => $label ) {
		echo '<p><label for="tqh-finance-' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label><br>';
		if ( in_array( $field, array( 'seller_address', 'document_footer' ), true ) ) {
			echo '<textarea class="large-text" rows="3" id="tqh-finance-' . esc_attr( $field ) . '" name="tqh_values[' . esc_attr( $field ) . ']">' . esc_textarea( $saved[ $field ] ) . '</textarea>';
		} else {
			echo '<input class="regular-text" type="' . ( 'seller_email' === $field ? 'email' : 'text' ) . '" id="tqh-finance-' . esc_attr( $field ) . '" name="tqh_values[' . esc_attr( $field ) . ']" value="' . esc_attr( $saved[ $field ] ) . '">';
		}
		echo '</p>';
	}
	echo '<p>' . esc_html__( 'Seller name and billing address are required before issuing a document. Existing issued documents retain their original seller snapshot.', 'torqueharbor' ) . '</p><input type="hidden" name="tqh_values[_revision]" value="' . esc_attr( $saved['_revision'] ) . '">';
}

/**
 * Registers financial settings after the shared registry exists and init begins.
 *
 * @since 1.0.0
 */
function tqh_finance_register_settings(): void {
	static $tqh_registered = false;
	if ( $tqh_registered ) {
		return;
	}
	tqh_admin_register_settings_group(
		'finance_policy',
		array(
			'label'      => __( 'Billing and documents', 'torqueharbor' ),
			'category'   => __( 'Finance', 'torqueharbor' ),
			'page'       => 'settings',
			'capability' => 'tqh_manage_settings',
			'read'       => 'tqh_finance_settings',
			'render'     => 'tqh_finance_render_settings',
			'validate'   => 'tqh_finance_validate_input',
			'save'       => 'tqh_finance_save_settings',
		)
	);
	$tqh_registered = true;
}
