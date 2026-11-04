<?php
/**
 * Shared native-host controls and direct public-renderer bridge.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Translates host storage representations without duplicating public business rules.
 *
 * @since 1.0.0
 */
final class TQH_Embed {
	/**
	 * Actual application dependency, set only by the trusted module bootstrap.
	 *
	 * @var TQH_Plugin|null
	 */
	private static $tqh_application = null;

	/**
	 * Supplies the actual application for capability-bound entity reads.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual application instance.
	 */
	public static function tqh_set_plugin( TQH_Plugin $plugin ): void {
		self::$tqh_application = $plugin;
	}
	/**
	 * Returns native controls and their exact shared defaults.
	 *
	 * @since 1.0.0
	 * @return array Fixed shared field descriptors.
	 */
	public static function tqh_fields(): array {
		return array(
			'view'                => array(
				'label'   => __( 'View', 'torqueharbor' ),
				'type'    => 'string',
				'default' => 'booking',
				'options' => array(
					'booking' => __( 'Booking', 'torqueharbor' ),
					'catalog' => __( 'Service catalog', 'torqueharbor' ),
					'portal'  => __( 'Customer portal', 'torqueharbor' ),
				),
			),
			'service_id'          => array(
				'label'       => __( 'Service', 'torqueharbor' ),
				'type'        => 'integer',
				'default'     => 0,
				'record_type' => 'service',
			),
			'category_id'         => array(
				'label'       => __( 'Service category', 'torqueharbor' ),
				'type'        => 'integer',
				'default'     => 0,
				'record_type' => 'service_category',
			),
			'location_id'         => array(
				'label'       => __( 'Location', 'torqueharbor' ),
				'type'        => 'integer',
				'default'     => 0,
				'record_type' => 'location',
			),
			'vehicle_category_id' => array(
				'label'       => __( 'Vehicle category', 'torqueharbor' ),
				'type'        => 'integer',
				'default'     => 0,
				'record_type' => 'vehicle_category',
			),
			'staff_id'            => array(
				'label'       => __( 'Staff member', 'torqueharbor' ),
				'type'        => 'integer',
				'default'     => 0,
				'record_type' => 'resource',
			),
			'rental_vehicle_id'   => array(
				'label'       => __( 'Rental vehicle', 'torqueharbor' ),
				'type'        => 'integer',
				'default'     => 0,
				'record_type' => 'vehicle',
			),
			'show_filters'        => array(
				'label'   => __( 'Show catalog filters', 'torqueharbor' ),
				'type'    => 'boolean',
				'default' => true,
			),
			'show_faq'            => array(
				'label'   => __( 'Show frequently asked questions', 'torqueharbor' ),
				'type'    => 'boolean',
				'default' => true,
			),
			'popup'               => array(
				'label'   => __( 'Open in a popup', 'torqueharbor' ),
				'type'    => 'boolean',
				'default' => false,
			),
			'trigger_label'       => array(
				'label'   => __( 'Popup button label', 'torqueharbor' ),
				'type'    => 'string',
				'default' => 'Book a service',
			),
		);
	}

	/**
	 * Returns exact defaults for native host registration, not authoritative selection.
	 *
	 * @since 1.0.0
	 * @return array Typed shared defaults.
	 */
	public static function tqh_defaults(): array {
		$defaults = array();
		foreach ( self::tqh_fields() as $key => $field ) {
			$defaults[ $key ] = $field['default'];
		}
		return $defaults;
	}

	/**
	 * Decodes only known native fields and delegates all semantic validation.
	 *
	 * @since 1.0.0
	 * @param array $attributes Native host fields, with host wrapper metadata allowed.
	 * @return array|WP_Error Shared normalized attributes or honest validation failure.
	 */
	public static function tqh_normalize( array $attributes ) {
		if ( ! class_exists( 'TQH_Public_Attributes' ) || ! function_exists( 'tqh_public_render' ) ) {
			return new WP_Error( 'tqh_embed_unavailable', __( 'This view is temporarily unavailable.', 'torqueharbor' ), array( 'status' => 503 ) );
		}
		$values = array();
		foreach ( self::tqh_fields() as $key => $field ) {
			$value = array_key_exists( $key, $attributes ) ? $attributes[ $key ] : $field['default'];
			if ( 'integer' === $field['type'] && is_string( $value ) ) {
				if ( ! preg_match( '/^(0|[1-9][0-9]{0,18})$/D', $value ) || false === filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) ) ) {
					return new WP_Error( 'tqh_embed_selection', __( 'Choose a valid selection.', 'torqueharbor' ), array( 'status' => 400 ) );
				}
				$value = (int) $value;
			}
			if ( 'boolean' === $field['type'] && is_string( $value ) ) {
				if ( ! in_array( $value, array( 'on', 'off', 'yes', 'no', 'true', 'false', '1', '0', '' ), true ) ) {
					return new WP_Error( 'tqh_embed_toggle', __( 'Choose a valid display option.', 'torqueharbor' ), array( 'status' => 400 ) );
				}
				$value = in_array( $value, array( 'on', 'yes', 'true', '1' ), true );
			}
			$values[ $key ] = $value;
		}
		return TQH_Public_Attributes::tqh_normalize( $values );
	}

	/**
	 * Calls the live shared renderer and retains its escaped complete markup.
	 *
	 * WordPress post-only sanitization would remove form controls; a strict allowed-markup policy
	 * belongs to the shared renderer that owns its complete accessible workflow.
	 *
	 * @since 1.0.0
	 * @param array $attributes Native host fields.
	 * @return string Actual live renderer markup or escaped unavailable feedback.
	 */
	public static function tqh_render( array $attributes ): string {
		$values = self::tqh_normalize( $attributes );
		if ( is_wp_error( $values ) ) {
			return '<p class="tqh-embed-status" role="status">' . esc_html( $values->get_error_message() ) . '</p>';
		}
		wp_enqueue_script( 'tqh-embed-hosts' );
		return '<div class="tqh-native-embed">' . tqh_public_render( $values ) . '</div>';
	}

	/**
	 * Echoes markup through WordPress's explicit trusted-HTML output boundary.
	 *
	 * @since 1.0.0
	 * @param array $attributes Native host fields.
	 */
	public static function tqh_output( array $attributes ): void {
		// The shared renderer owns final context escaping, including its form markup.
		echo wp_kses( self::tqh_render( $attributes ), self::tqh_allowed_html() );
	}

	/**
	 * Preserves safe native forms and popup semantics at echo-only host boundaries.
	 *
	 * @since 1.0.0
	 * @return array WordPress post HTML plus bounded interactive form markup.
	 */
	public static function tqh_allowed_html(): array {
		$tags   = wp_kses_allowed_html( 'post' );
		$global = array(
			'id'       => true,
			'class'    => true,
			'role'     => true,
			'title'    => true,
			'hidden'   => true,
			'tabindex' => true,
			'aria-*'   => true,
			'data-*'   => true,
		);
		$extra  = array(
			'form'     => array( 'method', 'action', 'enctype', 'autocomplete', 'novalidate', 'name' ),
			'input'    => array( 'type', 'name', 'value', 'placeholder', 'required', 'disabled', 'readonly', 'checked', 'multiple', 'accept', 'capture', 'min', 'max', 'step', 'minlength', 'maxlength', 'pattern', 'autocomplete', 'inputmode', 'form' ),
			'button'   => array( 'type', 'name', 'value', 'disabled', 'form', 'popovertarget', 'popovertargetaction' ),
			'select'   => array( 'name', 'required', 'disabled', 'multiple', 'size', 'autocomplete', 'form' ),
			'option'   => array( 'value', 'selected', 'disabled', 'label' ),
			'optgroup' => array( 'label', 'disabled' ),
			'textarea' => array( 'name', 'required', 'disabled', 'readonly', 'rows', 'cols', 'minlength', 'maxlength', 'placeholder', 'autocomplete', 'form' ),
			'label'    => array( 'for' ),
			'fieldset' => array( 'disabled', 'name', 'form' ),
			'legend'   => array(),
			'dialog'   => array( 'open' ),
			'template' => array(),
			'progress' => array( 'value', 'max' ),
			'output'   => array( 'for', 'name', 'form' ),
			'details'  => array( 'open', 'name' ),
			'summary'  => array(),
			'noscript' => array(),
			'svg'      => array( 'viewbox', 'xmlns', 'width', 'height', 'fill', 'stroke', 'focusable' ),
			'path'     => array( 'd', 'fill', 'stroke', 'stroke-width', 'fill-rule', 'clip-rule' ),
		);
		foreach ( $extra as $tag => $attributes ) {
			$tags[ $tag ] = array_merge( $global, array_fill_keys( $attributes, true ) );
		}
		foreach ( $tags as $tag => $attributes ) {
			$tags[ $tag ] = array_merge( $global, $attributes );
		}
		return $tags;
	}
	/**
	 * Gets bounded current private admin labels without exposing customer records.
	 *
	 * @since 1.0.0
	 * @param string $field Fixed shared entity field.
	 * @return array Integer identity to label, including a no-preselection choice.
	 */
	public static function tqh_choices( string $field ): array {
		$choices = array( 0 => __( 'Let the customer choose', 'torqueharbor' ) );
		$fields  = self::tqh_fields();
		if ( ! isset( $fields[ $field ]['record_type'] ) || ! current_user_can( 'edit_posts' ) || ! current_user_can( 'tqh_manage_catalog' ) || null === self::$tqh_application ) {
			return $choices;
		}
		$type    = $fields[ $field ]['record_type'];
		$filters = array(
			'archived' => 0,
			'status'   => 'active',
			'order_by' => 'label',
			'order'    => 'ASC',
		);
		if ( 'rental_vehicle_id' === $field ) {
			$filters['company_rentable'] = true;
		}
		if ( 'staff_id' === $field ) {
			$filters['code'] = 'staff';
		}
		$offset = 0;
		do {
			$page = self::$tqh_application->tqh_records()->tqh_query_records( $type, $filters, 100, $offset );
			if ( is_wp_error( $page ) ) {
				return $choices;
			}
			foreach ( $page['items'] as $record ) {
				$choices[ $record['id'] ] = $record['label'];
			}
			$count   = count( $page['items'] );
			$offset += $count;
		} while ( 0 < $count && $offset < $page['total'] );
		return $choices;
	}

	/**
	 * Registers a capability-protected read-only live preview endpoint.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_routes(): void {
		register_rest_route(
			'torqueharbor/v1',
			'/embed-preview',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'tqh_preview_permission' ),
				'callback'            => array( __CLASS__, 'tqh_preview' ),
			)
		);
	}

	/**
	 * Requires actual editing authority; REST cookie nonce validation stays in core.
	 *
	 * @since 1.0.0
	 * @return bool Whether the current user can use native editor previews.
	 */
	public static function tqh_preview_permission(): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Returns uncached actual shared markup with a bounded client correlation key.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Authenticated native editor request.
	 * @return WP_REST_Response|WP_Error Preview markup or honest unavailable/input error.
	 */
	public static function tqh_preview( WP_REST_Request $request ) {
		$body    = $request->get_json_params();
		$encoded = wp_json_encode( $body );
		if ( ! is_array( $body ) || array_diff( array_keys( $body ), array( 'attributes', 'request_key' ) ) || ! is_array( $body['attributes'] ?? null ) || ! is_string( $body['request_key'] ?? null ) || ! preg_match( '/^[A-Za-z0-9_.:-]{1,100}$/D', $body['request_key'] ) || ! is_string( $encoded ) || 4096 < strlen( $encoded ) || array_diff( array_keys( $body['attributes'] ), array_keys( self::tqh_fields() ) ) ) {
			return new WP_Error( 'tqh_embed_preview_input', __( 'The preview settings are invalid.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$values = self::tqh_normalize( $body['attributes'] );
		if ( is_wp_error( $values ) ) {
			return $values;
		}
		$response = new WP_REST_Response(
			array(
				'html'        => tqh_public_render( $values ),
				'request_key' => $body['request_key'],
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
