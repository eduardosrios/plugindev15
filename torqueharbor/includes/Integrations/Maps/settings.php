<?php
/**
 * Real installation-owned Maps setup, manual-address surface and policy controls.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Describes the independently restricted Google account fields.
 *
 * @since 1.0.0
 * @return array Exact D20 service definition.
 */
function tqh_maps_definition(): array {
	$fields = array();
	foreach ( array(
		'browser_key' => TQH_Guarded_Messages::tqh_get( 'Restricted browser API key', 'torqueharbor' ),
		'server_key'  => TQH_Guarded_Messages::tqh_get( 'Restricted server API key', 'torqueharbor' ),
		'map_id'      => TQH_Guarded_Messages::tqh_get( 'Production map ID', 'torqueharbor' ),
		'terms_url'   => TQH_Guarded_Messages::tqh_get( 'Public Terms of Use URL', 'torqueharbor' ),
		'privacy_url' => TQH_Guarded_Messages::tqh_get( 'Public Privacy Policy URL', 'torqueharbor' ),
	) as $key => $label ) {
		$fields[ $key ] = array(
			'label'    => $label,
			'type'     => str_ends_with( $key, '_key' ) ? 'secret' : ( str_ends_with( $key, '_url' ) ? 'url' : 'text' ),
			'default'  => '',
			'required' => true,
		);
	}
	$fields['restrictions_confirmed'] = array(
		'label'   => TQH_Guarded_Messages::tqh_get( 'I configured browser referrer/API restrictions, server IP/API restrictions, billing and the applicable Google terms and privacy disclosures.', 'torqueharbor' ),
		'type'    => 'checkbox',
		'default' => false,
	);
	return array(
		'label'    => 'Google Maps Platform',
		'feature'  => TQH_Guarded_Messages::tqh_get( 'Address suggestions, service areas and mobile travel fees', 'torqueharbor' ),
		'fields'   => $fields,
		'validate' => 'tqh_maps_validate_config',
		'status'   => 'tqh_maps_status',
	);
}

/**
 * Validates saved shapes without claiming that restrictions or connectivity work.
 *
 * @since 1.0.0
 * @param array $config Complete current private account.
 * @return array|WP_Error Unchanged valid account or safe failure.
 */
function tqh_maps_validate_config( array $config ) {
	if ( ! is_bool( $config['enabled'] ?? null ) || ! is_bool( $config['restrictions_confirmed'] ?? null ) || ! is_int( $config['_revision'] ?? null ) || 0 > $config['_revision'] ) {
		return tqh_maps_error( 'setup' );
	}
	foreach ( array( 'browser_key', 'server_key', 'map_id', 'terms_url', 'privacy_url' ) as $key ) {
		$value = $config[ $key ] ?? null;
		if ( ! is_string( $value ) || 2048 < strlen( $value ) || preg_match( '/[\s\x00-\x1f\x7f]/', $value ) ) {
			return tqh_maps_error( 'setup' );
		}
		if ( '' === $value ) {
			continue;
		}
		if ( str_ends_with( $key, '_key' ) && 1 !== preg_match( '/^[A-Za-z0-9_-]{20,256}$/D', $value ) ) {
			return tqh_maps_error( 'setup' );
		}
		if ( 'map_id' === $key && ( 'DEMO_MAP_ID' === $value || 1 !== preg_match( '/^[a-fA-F0-9]{8,64}$/D', $value ) ) ) {
			return tqh_maps_error( 'setup' );
		}
		if ( str_ends_with( $key, '_url' ) ) {
			$parts = wp_parse_url( $value );
			if ( ! is_array( $parts ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return tqh_maps_error( 'setup' );
			}
		}
	}
	if ( '' !== $config['browser_key'] && hash_equals( $config['browser_key'], $config['server_key'] ) ) {
		return tqh_maps_error( 'separate_keys_required' );
	}
	return $config;
}

/**
 * Returns truthful setup facts for the real consolidated dashboard warning.
 *
 * @since 1.0.0
 * @param array $config Private current account.
 * @return array Exact public D20 status.
 */
function tqh_maps_status( array $config ): array {
	$missing = array();
	foreach ( tqh_maps_definition()['fields'] as $key => $field ) {
		if ( ! empty( $field['required'] ) && '' === ( $config[ $key ] ?? '' ) ) {
			$missing[] = $field['label'];
		}
	}
	if ( empty( $config['restrictions_confirmed'] ) ) {
		$missing[] = TQH_Guarded_Messages::tqh_get( 'Restricted account and policy setup', 'torqueharbor' );
	}
	return array(
		'state'   => $missing ? 'unconfigured' : 'configured_unverified',
		'missing' => $missing,
		'message' => $missing ? TQH_Guarded_Messages::tqh_get( 'Complete Google Maps setup to enable address suggestions and automatic travel fees. Manual address entry remains available.', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Google Maps values are saved. Billing, API restrictions and actual lookups remain unverified.', 'torqueharbor' ),
	);
}

/**
 * Exposes only the intentionally public restricted browser key and public links.
 *
 * @since 1.0.0
 * @return array Minimal browser configuration; server key is never returned.
 */
function tqh_maps_public_config(): array {
	$config = tqh_admin_get_service_config( 'google_maps' );
	if ( $config instanceof WP_Error || empty( $config['enabled'] ) || tqh_maps_validate_config( $config ) instanceof WP_Error || tqh_maps_status( $config )['missing'] ) {
		return array( 'enabled' => false );
	}
	return array(
		'enabled'    => true,
		'browserKey' => $config['browser_key'],
		'mapId'      => $config['map_id'],
		'termsUrl'   => $config['terms_url'],
		'privacyUrl' => $config['privacy_url'],
		'loading'    => TQH_Guarded_Messages::tqh_get( 'Loading address suggestions…', 'torqueharbor' ),
		'ready'      => TQH_Guarded_Messages::tqh_get( 'Search for an address or continue with manual entry.', 'torqueharbor' ),
		'failed'     => TQH_Guarded_Messages::tqh_get( 'Address suggestions are unavailable. You can still enter the address manually.', 'torqueharbor' ),
	);
}

/**
 * Renders a usable manual address and explicit optional map mounting control.
 *
 * @since 1.0.0
 * @param string $address Current user-entered address.
 * @param string $name Optional. Actual form field name. Default manual_address.
 */
function tqh_maps_render_address( string $address, string $name = 'manual_address' ): void {
	$config = tqh_maps_public_config();
	$id     = wp_unique_id( 'tqh-maps-address-' );
	wp_enqueue_script( 'tqh-maps', TQH_URL . 'assets/js/maps/maps.js', array(), TQH_VERSION, true );
	wp_enqueue_style( 'tqh-maps', TQH_URL . 'assets/css/maps/maps.css', array(), TQH_VERSION );
	?>
	<div class="tqh-maps" data-tqh-maps="<?php echo esc_attr( TQH_Data::tqh_json( $config ) ); ?>">
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( TQH_Guarded_Messages::tqh_get( 'Service address', 'torqueharbor' ) ); ?></label>
		<textarea id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" maxlength="2000" rows="3" data-tqh-manual-address><?php echo esc_textarea( $address ); ?></textarea>
		<?php if ( $config['enabled'] ) : ?>
			<button type="button" data-tqh-maps-load><?php echo esc_html( TQH_Guarded_Messages::tqh_get( 'Find address with Google Maps', 'torqueharbor' ) ); ?></button>
			<p class="tqh-maps__disclosure"><?php echo esc_html( TQH_Guarded_Messages::tqh_get( 'Using address suggestions sends your search to Google Maps.', 'torqueharbor' ) ); ?> <a href="<?php echo esc_url( $config['termsUrl'] ); ?>"><?php echo esc_html( TQH_Guarded_Messages::tqh_get( 'Terms of Use', 'torqueharbor' ) ); ?></a> · <a href="<?php echo esc_url( $config['privacyUrl'] ); ?>"><?php echo esc_html( TQH_Guarded_Messages::tqh_get( 'Privacy Policy', 'torqueharbor' ) ); ?></a></p>
		<?php endif; ?>
		<p data-tqh-maps-status role="status" aria-live="polite"></p>
		<div data-tqh-maps-search></div>
		<div class="tqh-maps__canvas" data-tqh-maps-canvas hidden></div>
	</div>
	<?php
}

/**
 * Lists the actual policy edit fields without provider-derived coordinate storage.
 *
 * @since 1.0.0
 * @return array Fixed names and customer labels.
 */
function tqh_maps_policy_fields(): array {
	return array(
		'latitude_e7'  => TQH_Guarded_Messages::tqh_get( 'Origin latitude (decimal degrees)', 'torqueharbor' ),
		'longitude_e7' => TQH_Guarded_Messages::tqh_get( 'Origin longitude (decimal degrees)', 'torqueharbor' ),
		'radius_m'     => TQH_Guarded_Messages::tqh_get( 'Service-area radius (metres)', 'torqueharbor' ),
		'max_route_m'  => TQH_Guarded_Messages::tqh_get( 'Maximum distance per route leg (metres; 0 means unlimited)', 'torqueharbor' ),
		'included_m'   => TQH_Guarded_Messages::tqh_get( 'Included total travel distance (metres)', 'torqueharbor' ),
		'base_minor'   => TQH_Guarded_Messages::tqh_get( 'Base travel fee (currency minor units)', 'torqueharbor' ),
		'per_km_minor' => TQH_Guarded_Messages::tqh_get( 'Travel fee per kilometre (currency minor units)', 'torqueharbor' ),
		'currency'     => TQH_Guarded_Messages::tqh_get( 'Travel fee currency (ISO code)', 'torqueharbor' ),
	);
}

/**
 * Reads the chosen active location and current policy for a capability-protected form.
 *
 * @since 1.0.0
 * @return array|WP_Error Safe actual editing data.
 */
function tqh_maps_read_policy() {
	if ( ! current_user_can( 'tqh_manage_catalog' ) || null === TQH_Maps::tqh_plugin() ) {
		return tqh_maps_error( 'access' );
	}
	$records = TQH_Maps::tqh_plugin()->tqh_records();
	$offset  = isset( $_GET['tqh_maps_offset'] ) && is_scalar( $_GET['tqh_maps_offset'] ) ? min( 1000000, absint( $_GET['tqh_maps_offset'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded location navigation.
	$page    = $records->tqh_query_records(
		'location',
		array(
			'status'   => 'active',
			'archived' => 0,
		),
		100,
		$offset
	);
	if ( $page instanceof WP_Error ) {
		return $page;
	}
	$items = $page['items'];
	// This read-only selector never authorizes a save; the command checks current revisions.
	$selected = isset( $_GET['tqh_maps_location'] ) && is_scalar( $_GET['tqh_maps_location'] ) ? absint( $_GET['tqh_maps_location'] ) : ( $items[0]['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only capability-protected location navigation.
	$location = $selected ? $records->tqh_get_record( 'location', $selected ) : null;
	if ( $location instanceof WP_Error || null === $location || 0 !== $location['archived'] || 'active' !== $location['status'] ) {
		return tqh_maps_error( 'location' );
	}
	$policies = $records->tqh_find_records( 'maps_policy', array( 'code' => 'maps-location-' . $selected ), 2 );
	if ( $policies instanceof WP_Error || 1 < count( $policies ) ) {
		return tqh_maps_error( 'policy' );
	}
	$policy = $policies[0] ?? null;
	$data   = $policy['data'] ?? array(
		'enabled'      => false,
		'latitude_e7'  => 0,
		'longitude_e7' => 0,
		'radius_m'     => 0,
		'max_route_m'  => 0,
		'included_m'   => 0,
		'base_minor'   => 0,
		'per_km_minor' => 0,
		'currency'     => 'USD',
		'round_trip'   => false,
	);
	return array_merge(
		$data,
		array(
			'location_id'       => $selected,
			'location_revision' => $location['revision'],
			'revision'          => $policy['revision'] ?? 0,
			'_locations'        => $items,
			'_offset'           => $offset,
			'_total'            => $page['total'],
			'_label'            => $location['label'],
		)
	);
}

/**
 * Renders real revision-bound policy settings using the D20 owned form.
 *
 * @since 1.0.0
 * @param array $saved Actual saved policy and read-only navigation.
 * @param array $submitted Safely retained failed form input.
 */
function tqh_maps_render_policy( array $saved, array $submitted ): void {
	$value = $submitted ? array_merge( $saved, $submitted ) : $saved;
	foreach ( array(
		$saved['_offset'] - 100 => TQH_Guarded_Messages::tqh_get( 'Previous locations', 'torqueharbor' ),
		$saved['_offset'] + 100 => TQH_Guarded_Messages::tqh_get( 'Next locations', 'torqueharbor' ),
	) as $offset => $label ) {
		if ( 0 <= $offset && $offset < $saved['_total'] ) {
			echo '<p><a href="' . esc_url(
				add_query_arg(
					array(
						'page'            => 'torqueharbor-settings',
						'tqh_maps_offset' => $offset,
					),
					admin_url( 'admin.php' )
				) . '#tqh-category-' . sanitize_title(
					TQH_Guarded_Messages::tqh_get(
						'Locations',
						'torqueharbor'
					)
				)
			) . '">' . esc_html( $label ) . '</a></p>';
		}
	}
	foreach ( $saved['_locations'] as $location ) {
		echo '<a href="' . esc_url(
			add_query_arg(
				array(
					'page'              => 'torqueharbor-settings',
					'tqh_maps_location' => $location['id'],
					'tqh_maps_offset'   => $saved['_offset'],
				),
				admin_url( 'admin.php' )
			) . '#tqh-category-' . sanitize_title( TQH_Guarded_Messages::tqh_get( 'Locations', 'torqueharbor' ) )
		) . '">' . esc_html( $location['label'] ) . '</a> ';
	}
	echo '<p>' . esc_html( $saved['_label'] ) . '</p>';
	echo '<p>' . esc_html( TQH_Guarded_Messages::tqh_get( 'Enter coordinates you own or obtained independently. The circular area uses a spherical distance approximation with a one-metre boundary margin. Fees use each actual driving leg; provider lookups do not reserve travel time.', 'torqueharbor' ) ) . '</p>';
	foreach ( array( 'location_id', 'location_revision', 'revision' ) as $key ) {
		echo '<input type="hidden" name="tqh_values[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $saved[ $key ] ) . '">';
	}
	foreach ( array(
		'enabled'    => TQH_Guarded_Messages::tqh_get( 'Apply this location service area and travel fee', 'torqueharbor' ),
		'round_trip' => TQH_Guarded_Messages::tqh_get( 'Charge both separately calculated route directions', 'torqueharbor' ),
	) as $key => $label ) {
		echo '<p><label><input type="checkbox" name="tqh_values[' . esc_attr( $key ) . ']" value="1" ' . checked( ! empty( $value[ $key ] ), true, false ) . '> ' . esc_html( $label ) . '</label></p>';
	}
	foreach ( tqh_maps_policy_fields() as $key => $label ) {
		if ( in_array( $key, array( 'latitude_e7', 'longitude_e7' ), true ) && is_int( $value[ $key ] ?? null ) ) {
			$absolute      = abs( $value[ $key ] );
			$value[ $key ] = ( 0 > $value[ $key ] ? '-' : '' ) . intdiv( $absolute, 10000000 ) . '.' . str_pad( (string) ( $absolute % 10000000 ), 7, '0', STR_PAD_LEFT );
		}
		echo '<p><label for="tqh-maps-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><br><input id="tqh-maps-' . esc_attr( $key ) . '" name="tqh_values[' . esc_attr( $key ) . ']" type="text" value="' . esc_attr( is_scalar( $value[ $key ] ?? null ) ? (string) $value[ $key ] : '' ) . '" required></p>';
	}
}

/**
 * Parses only explicit form scalar shapes before the guarded policy validator.
 *
 * @since 1.0.0
 * @param array $raw Posted policy fields.
 * @return array|WP_Error Exact typed save payload.
 */
function tqh_maps_parse_policy( array $raw ) {
	$keys = array_merge( array_keys( tqh_maps_policy_fields() ), array( 'enabled', 'round_trip', 'location_id', 'location_revision', 'revision' ) );
	if ( array_diff( array_keys( $raw ), $keys ) ) {
		return tqh_maps_error( 'policy' );
	}
	$value = array();
	foreach ( $keys as $key ) {
		$input = $raw[ $key ] ?? '';
		if ( in_array( $key, array( 'enabled', 'round_trip' ), true ) ) {
			if ( ! in_array( $input, array( '', '1' ), true ) ) {
				return tqh_maps_error( 'policy' );
			}
			$value[ $key ] = '1' === $input;
		} elseif ( in_array( $key, array( 'latitude_e7', 'longitude_e7' ), true ) ) {
			if ( ! is_string( $input ) || 1 !== preg_match( '/^(-?)(0|[1-9][0-9]{0,2})(?:\.([0-9]{1,7}))?$/D', $input, $parts ) ) {
				return tqh_maps_error( 'policy' );
			}
			$value[ $key ] = ( '-' === $parts[1] ? -1 : 1 ) * ( (int) $parts[2] * 10000000 + (int) str_pad( $parts[3] ?? '', 7, '0', STR_PAD_RIGHT ) );
		} elseif ( 'currency' === $key ) {
			if ( ! is_string( $input ) ) {
				return tqh_maps_error( 'policy' );
			}
			$value[ $key ] = $input;
		} else {
			if ( ! is_string( $input ) || 1 !== preg_match( '/^-?(?:0|[1-9][0-9]{0,15})$/D', $input ) ) {
				return tqh_maps_error( 'policy' );
			}
			$value[ $key ] = (int) $input;
		}
	}
	$payload           = array_intersect_key( $value, array_flip( array( 'location_id', 'location_revision', 'revision' ) ) );
	$payload['policy'] = array_diff_key( $value, $payload );
	try {
		TQH_Maps_Values::tqh_policy( $payload['policy'] );
		return $payload;
	} catch ( TQH_Domain_Exception $error ) {
		return tqh_maps_error( 'policy' );
	}
}

/**
 * Saves through the actual domain command rather than ordinary pricing options.
 *
 * @since 1.0.0
 * @param array     $value Validated typed save payload.
 * @param TQH_Actor $actor Actual D20 manager actor.
 * @param string    $key Stable D20 command key.
 * @return array|WP_Error Current persisted policy identity.
 */
function tqh_maps_save_policy( array $value, TQH_Actor $actor, string $key ) {
	return TQH_Maps::tqh_plugin()->tqh_commands()->tqh_execute( 'maps.policy.save', $value, $actor, $key );
}

/**
 * Registers real setup and functional location policy forms after init.
 *
 * @since 1.0.0
 */
function tqh_maps_register_settings(): void {
	tqh_admin_register_service( 'google_maps', tqh_maps_definition() );
	tqh_admin_register_settings_group(
		'maps_travel',
		array(
			'label'      => TQH_Guarded_Messages::tqh_get( 'Mobile service areas and travel fees', 'torqueharbor' ),
			'category'   => TQH_Guarded_Messages::tqh_get( 'Locations', 'torqueharbor' ),
			'page'       => 'settings',
			'capability' => 'tqh_manage_catalog',
			'read'       => 'tqh_maps_read_policy',
			'render'     => 'tqh_maps_render_policy',
			'validate'   => 'tqh_maps_parse_policy',
			'save'       => 'tqh_maps_save_policy',
		)
	);
}
