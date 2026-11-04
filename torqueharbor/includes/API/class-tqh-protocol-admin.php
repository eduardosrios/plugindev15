<?php
/**
 * Native protocol settings, credential management and truthful setup status.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps secrets in the immediate protected response and outside saved markup.
 *
 * @since 1.0.0
 */
final class TQH_Protocol_Admin {

	/**
	 * Request-local safe feedback and once-displayed secret.
	 *
	 * @var array
	 */
	private static array $tqh_result = array();
	/**
	 * Request-local rejected bounded form values.
	 *
	 * @var array
	 */
	private static array $tqh_submitted = array();

	/**
	 * Registers actual settings after init, avoiding early textdomain loading.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_register_settings(): void {
		if ( ! function_exists( 'tqh_admin_register_settings_group' ) ) {
			return;
		}
		tqh_admin_register_settings_group(
			'local_protocols',
			array(
				'label'      => __( 'Calendars and local automation', 'torqueharbor' ),
				'category'   => __( 'Integrations', 'torqueharbor' ),
				'capability' => 'tqh_manage_settings',
				'page'       => 'advanced',
				'read'       => array( __CLASS__, 'tqh_read_settings' ),
				'render'     => array( __CLASS__, 'tqh_render_settings' ),
				'validate'   => array( __CLASS__, 'tqh_validate_settings' ),
				'save'       => array( __CLASS__, 'tqh_save_settings' ),
			)
		);
	}

	/**
	 * Reads the actual durable settings identity and policy.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Actual current policy or refusal.
	 */
	public static function tqh_read_settings(): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Protocol_Policy::tqh_current( $unit ) );
	}

	/**
	 * Parses explicit form booleans and revisions without loose coercion.
	 *
	 * @since 1.0.0
	 * @param array $raw Actual unslashed shared settings values.
	 * @return array|WP_Error Exact typed command policy.
	 */
	public static function tqh_validate_settings( array $raw ): array|WP_Error {
		try {
			TQH_API_Values::tqh_shape( $raw, array( 'id', 'revision' ), array_keys( TQH_Protocol_Policy::tqh_defaults() ) );
			$policy = array();
			foreach ( TQH_Protocol_Policy::tqh_defaults() as $field => $default ) {
				TQH_Data::tqh_require( ! isset( $raw[ $field ] ) || '1' === $raw[ $field ] );
				$policy[ $field ] = isset( $raw[ $field ] );
			}
			return array(
				'id'       => self::tqh_number( $raw['id'] ),
				'revision' => self::tqh_number( $raw['revision'] ),
				'policy'   => TQH_Protocol_Policy::tqh_validate( $policy ),
			);
		} catch ( TQH_Domain_Exception $error ) {
			return $error->tqh_error();
		}
	}

	/**
	 * Saves the actual revision through the same guarded domain bus.
	 *
	 * @since 1.0.0
	 * @param array     $values Typed exact policy command.
	 * @param TQH_Actor $actor Actual settings manager.
	 * @param string    $key Stable shared settings intent.
	 * @return array|WP_Error Actual saved identity or refusal.
	 */
	public static function tqh_save_settings( array $values, TQH_Actor $actor, string $key ): array|WP_Error {
		return tqh_plugin()->tqh_commands()->tqh_execute( 'protocol.policy.save', $values, $actor, $key );
	}

	/**
	 * Renders real switches with explicit direction and safe disabled defaults.
	 *
	 * @since 1.0.0
	 * @param array $saved Actual saved policy identity.
	 * @param array $submitted Request-local rejected input.
	 * @return void
	 */
	public static function tqh_render_settings( array $saved, array $submitted ): void {
		$labels = array(
			'calendar_enabled'    => __( 'Enable individual ICS downloads and local subscriptions', 'torqueharbor' ),
			'attachments_enabled' => __( 'Attach authorized appointment ICS to supported notifications', 'torqueharbor' ),
			'qr_enabled'          => __( 'Enable QR containing the individual appointment ICS data', 'torqueharbor' ),
			'api_enabled'         => __( 'Enable scoped local REST API credentials', 'torqueharbor' ),
			'mcp_enabled'         => __( 'Enable installation-owned Claude Desktop / MCP tools', 'torqueharbor' ),
		);
		echo '<input type="hidden" name="tqh_values[id]" value="' . esc_attr( (string) $saved['id'] ) . '"><input type="hidden" name="tqh_values[revision]" value="' . esc_attr( (string) $saved['revision'] ) . '">';
		foreach ( $labels as $field => $label ) {
			$enabled = array() === $submitted ? $saved['data'][ $field ] : '1' === ( $submitted[ $field ] ?? '' );
			echo '<p><label><input type="checkbox" name="tqh_values[' . esc_attr( $field ) . ']" value="1" ' . checked( $enabled, true, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		echo '<p>' . esc_html__( 'Calendar clients subscribe to a private feed served by this installation. No Google, Outlook or Apple account is fetched or synchronized. Import uses a local ICS file and explicit conflict review.', 'torqueharbor' ) . '</p><p>' . esc_html__( 'MCP requires the local API switch, a current scoped credential and the installation owner’s Claude Desktop command configuration. No chatbot, model service or seller relay is used. Setup is not verified by credential presence.', 'torqueharbor' ) . '</p><p><a href="' . esc_url( admin_url( 'admin.php?page=torqueharbor-tools#tqh-local-protocols' ) ) . '">' . esc_html__( 'Manage credentials, feeds and calendar import', 'torqueharbor' ) . '</a></p>';
	}

	/**
	 * Deliberately parses one bounded native whole-number string.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual native control input.
	 * @return int Validated nonnegative integer.
	 */
	public static function tqh_number( mixed $value ): int {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^(0|[1-9][0-9]{0,17})$/D', $value ) );
		return (int) $value;
	}

	/**
	 * Parses exact minute precision explicitly labeled UTC native controls.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual datetime-local input interpreted as UTC.
	 * @return string Exact UTC instant.
	 */
	private static function tqh_utc( mixed $value ): string {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D', $value ) );
		return TQH_API_Values::tqh_instant( str_replace( 'T', ' ', $value ) . ':00' );
	}

	/**
	 * Processes only fixed protected native actions, never a client command name.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_handle(): void {
		if ( ! isset( $_POST['tqh_protocol_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'tqh_manage_settings' ) ) {
			return;
		}
		check_admin_referer( 'tqh_protocol_action' );
		nocache_headers();
		try {
			$raw    = wp_unslash( $_POST );
			$action = TQH_API_Values::tqh_text( $raw['tqh_protocol_action'], 40 );
			$key    = TQH_API_Values::tqh_text( $raw['tqh_protocol_key'] ?? '', 128 );
			$actor  = TQH_Actor::tqh_current_user();
			foreach ( array( 'label', 'expires_at', 'subject', 'timezone', 'from', 'until', 'resource' ) as $field ) {
				if ( isset( $raw[ $field ] ) && is_string( $raw[ $field ] ) && 200 >= strlen( $raw[ $field ] ) ) {
					self::$tqh_submitted[ $field ] = $raw[ $field ];
				}
			}
			if ( 'credential_issue' === $action ) {
				TQH_Data::tqh_require( is_array( $raw['scopes'] ?? null ) );
				$result = TQH_API_Credentials::tqh_issue(
					array(
						'label'      => TQH_API_Values::tqh_text( $raw['label'] ?? '' ),
						'scopes'     => $raw['scopes'],
						'expires_at' => self::tqh_utc( $raw['expires_at'] ?? '' ),
					),
					$actor,
					$key
				);
			} elseif ( 'feed_issue' === $action ) {
				TQH_Data::tqh_require( is_string( $raw['subject'] ?? null ) && 1 === preg_match( '/^(all|asset|staff):([0-9]{1,18})$/D', $raw['subject'], $parts ) );
				$result = TQH_Calendar_Feeds::tqh_issue(
					array(
						'scope'      => $parts[1],
						'subject_id' => self::tqh_number( $parts[2] ),
						'label'      => TQH_API_Values::tqh_text( $raw['label'] ?? '' ),
						'expires_at' => self::tqh_utc( $raw['expires_at'] ?? '' ),
					),
					$actor,
					$key
				);
			} elseif ( 'credential_revoke' === $action || 'feed_revoke' === $action ) {
				$result = tqh_plugin()->tqh_commands()->tqh_execute(
					'credential_revoke' === $action ? 'api.credentials.revoke' : 'calendar.feed.revoke',
					array(
						'id'       => self::tqh_number( $raw['id'] ?? null ),
						'revision' => self::tqh_number( $raw['revision'] ?? null ),
					),
					$actor,
					$key
				);
			} elseif ( 'import_preview' === $action ) {
				$result = self::tqh_upload_preview( $raw, $actor, $key );
			} elseif ( 'import_apply' === $action ) {
				TQH_Data::tqh_require( is_array( $raw['selected_indices'] ?? null ) );
				$indices = array_map( array( __CLASS__, 'tqh_number' ), $raw['selected_indices'] );
				$result  = tqh_plugin()->tqh_commands()->tqh_execute(
					'calendar.import.apply',
					array(
						'id'               => self::tqh_number( $raw['id'] ?? null ),
						'revision'         => self::tqh_number( $raw['revision'] ?? null ),
						'selected_indices' => $indices,
					),
					$actor,
					$key
				);
			} elseif ( 'dismiss_setup' === $action ) {
				update_user_meta( get_current_user_id(), 'tqh_protocol_setup_dismissed', self::tqh_status_fingerprint() );
				$result = array( 'status' => 'complete' );
			} else {
				TQH_Domain_Exception::tqh_raise( 'tqh_protocol_action', __( 'Choose an available protocol action.', 'torqueharbor' ) );
			}
			self::$tqh_result = $result instanceof WP_Error ? array( 'error' => $result->get_error_message() ) : $result;
		} catch ( TQH_Domain_Exception $error ) {
			self::$tqh_result = array( 'error' => $error->getMessage() );
		} catch ( Throwable $error ) {
			self::$tqh_result = array( 'error' => __( 'The local action could not be completed. Review the current setup and try a new intent only after checking its result.', 'torqueharbor' ) );
		}
	}

	/**
	 * Reads only an actual local uploaded file and parses it before the guard.
	 *
	 * @since 1.0.0
	 * @param array     $raw Actual validated-provenance native input.
	 * @param TQH_Actor $actor Actual resource manager.
	 * @param string    $key Stable current import intent.
	 * @return array|WP_Error Actual stored preview or refusal.
	 */
	private static function tqh_upload_preview( array $raw, TQH_Actor $actor, string $key ): array|WP_Error {
		check_admin_referer( 'tqh_protocol_action' );
		TQH_Data::tqh_require( is_string( $raw['resource'] ?? null ) && 1 === preg_match( '/^([1-9][0-9]{0,17}):([1-9][0-9]{0,17})$/D', $raw['resource'], $parts ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve PHP's actual upload metadata for strict provenance/type/size checks immediately below.
		$upload = $_FILES['tqh_calendar_file'] ?? null;
		TQH_Data::tqh_require( is_array( $upload ) && UPLOAD_ERR_OK === ( $upload['error'] ?? null ) && is_string( $upload['tmp_name'] ?? null ) && is_uploaded_file( $upload['tmp_name'] ) && 1048576 >= filesize( $upload['tmp_name'] ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- This is a provenance-checked local PHP upload; remote HTTP is explicitly forbidden.
		$bytes = file_get_contents( $upload['tmp_name'] );
		TQH_Data::tqh_require( is_string( $bytes ) );
		$parsed = TQH_Calendar_Parser::tqh_parse( $bytes, TQH_API_Values::tqh_text( $raw['timezone'] ?? '', 100 ), self::tqh_utc( $raw['from'] ?? '' ), self::tqh_utc( $raw['until'] ?? '' ) );
		return tqh_plugin()->tqh_commands()->tqh_execute(
			'calendar.import.preview',
			array(
				'resource_id'       => self::tqh_number( $parts[1] ),
				'resource_revision' => self::tqh_number( $parts[2] ),
				'parsed'            => $parsed,
			),
			$actor,
			$key
		);
	}

	/**
	 * Starts one actual native action form with nonce and unique intent key.
	 *
	 * @since 1.0.0
	 * @param string $action Trusted literal action.
	 * @param bool   $upload Whether local multipart upload is needed.
	 * @return void
	 */
	public static function tqh_form( string $action, bool $upload = false ): void {
		echo '<form method="post" action="' . esc_url( 'dismiss_setup' === $action ? '' : admin_url( 'admin.php?page=torqueharbor-tools#tqh-local-protocols' ) ) . '"' . ( $upload ? ' enctype="multipart/form-data"' : '' ) . '>';
		wp_nonce_field( 'tqh_protocol_action' );
		echo '<input type="hidden" name="tqh_protocol_action" value="' . esc_attr( $action ) . '"><input type="hidden" name="tqh_protocol_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
	}

	/**
	 * Renders one bounded native text or datetime control with rejected value.
	 *
	 * @since 1.0.0
	 * @param string $field Trusted field name.
	 * @param string $label Translated field label.
	 * @param string $initial Default current value.
	 * @param string $type Trusted text or datetime-local type.
	 * @return void
	 */
	public static function tqh_input( string $field, string $label, string $initial = '', string $type = 'text' ): void {
		echo '<p><label>' . esc_html( $label ) . '<br><input required type="' . esc_attr( $type ) . '" name="' . esc_attr( $field ) . '" maxlength="200" value="' . esc_attr( self::$tqh_submitted[ $field ] ?? $initial ) . '"></label></p>';
	}

	/**
	 * Returns request-local feedback for the owning Tools renderer.
	 *
	 * @since 1.0.0
	 * @return array Safe feedback plus once-only secret or private feed URL.
	 */
	public static function tqh_result(): array {
		return self::$tqh_result;
	}

	/**
	 * Derives a policy-bound setup notice dismissal identity outside guards.
	 *
	 * @since 1.0.0
	 * @return string Current public setup-status fingerprint.
	 */
	private static function tqh_status_fingerprint(): string {
		return hash( 'sha256', wp_json_encode( self::tqh_read_settings() ) );
	}

	/**
	 * Shows a factual dismissible setup warning and keeps status in Advanced.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_notice(): void {
		if ( ! current_user_can( 'tqh_manage_settings' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ( 'dashboard' !== $screen->id && ! str_contains( $screen->id, 'torqueharbor' ) ) ) {
			return;
		}
		$policy = self::tqh_read_settings();
		if ( $policy instanceof WP_Error || ! $policy['data']['mcp_enabled'] || get_user_meta( get_current_user_id(), 'tqh_protocol_setup_dismissed', true ) === self::tqh_status_fingerprint() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Claude Desktop / MCP setup and live client validation required', 'torqueharbor' ) . '</strong></p><p>' . esc_html__( 'Affected feature: local MCP lookup and actions. Required setup: PHP 8.3 command, this installation’s WordPress root, a scoped expiring credential and Claude Desktop configuration. A configured client session has not been verified. Status remains in Advanced after dismissal.', 'torqueharbor' ) . '</p><p><a href="' . esc_url( admin_url( 'admin.php?page=torqueharbor-advanced' ) ) . '">' . esc_html__( 'Review calendar and local automation settings', 'torqueharbor' ) . '</a></p>';
		self::tqh_form( 'dismiss_setup' );
		submit_button( __( 'Dismiss this setup notice', 'torqueharbor' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}
}
