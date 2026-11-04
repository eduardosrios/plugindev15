<?php
/**
 * Validated shared settings and integration registry.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps ordinary options separate from guarded domain commands.
 *
 * @since 1.0.0
 */
class TQH_Admin_Registry {
	/**
	 * Trusted service schemas, keyed by integration ID.
	 *
	 * @var array
	 */
	private $tqh_services = array();

	/**
	 * Actual domain settings groups.
	 *
	 * @var array
	 */
	private $tqh_groups = array();

	/**
	 * Actual operational tool registrations.
	 *
	 * @var array
	 */
	private $tqh_tools = array();

	/**
	 * Checks a bounded internal registration identifier.
	 *
	 * @since 1.0.0
	 * @param mixed $id Candidate identifier.
	 * @return bool Whether the identifier has the supported machine format.
	 */
	private function tqh_valid_id( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[a-z][a-z0-9_]{1,47}$/D', $id );
	}

	/**
	 * Registers one concrete service schema without creating stored options.
	 *
	 * @since 1.0.0
	 * @param string $id Integration ID.
	 * @param array  $definition Labels, fields and optional trusted callbacks.
	 * @return true|WP_Error Success or a rejected/duplicate definition.
	 */
	public function tqh_register_service( $id, $definition ) {
		if ( ! $this->tqh_valid_id( $id ) || ! is_array( $definition ) || isset( $this->tqh_services[ $id ] ) ) {
			return new WP_Error( 'tqh_invalid_service', TQH_Guarded_Messages::tqh_get( 'The integration registration is invalid or duplicated.', 'torqueharbor' ) );
		}
		foreach ( array( 'label', 'feature' ) as $key ) {
			if ( ! isset( $definition[ $key ] ) || ! is_string( $definition[ $key ] ) || '' === trim( $definition[ $key ] ) ) {
				return new WP_Error( 'tqh_invalid_service', TQH_Guarded_Messages::tqh_get( 'The integration needs a name and an affected feature.', 'torqueharbor' ) );
			}
		}
		if ( ! isset( $definition['fields'] ) || ! is_array( $definition['fields'] ) || isset( $definition['fields']['enabled'], $definition['fields']['_revision'] ) ) {
			return new WP_Error( 'tqh_invalid_service_fields', TQH_Guarded_Messages::tqh_get( 'The integration field schema is invalid.', 'torqueharbor' ) );
		}
		foreach ( $definition['fields'] as $key => $field ) {
			if ( ! $this->tqh_valid_id( $key ) || in_array( $key, array( 'enabled', '_revision' ), true ) || ! is_array( $field ) || ! isset( $field['label'], $field['type'] ) || ! is_string( $field['label'] ) || ! in_array( $field['type'], array( 'text', 'secret', 'url', 'select', 'checkbox' ), true ) || ! array_key_exists( 'default', $field ) ) {
				return new WP_Error( 'tqh_invalid_service_fields', TQH_Guarded_Messages::tqh_get( 'The integration field schema is invalid.', 'torqueharbor' ) );
			}
			$default = $this->tqh_validate_field( $field['default'], $field );
			if ( is_wp_error( $default ) || ( isset( $field['required'] ) && ! is_bool( $field['required'] ) ) ) {
				return new WP_Error( 'tqh_invalid_service_default', TQH_Guarded_Messages::tqh_get( 'An integration field default is invalid.', 'torqueharbor' ) );
			}
		}
		foreach ( array( 'validate', 'status' ) as $key ) {
			if ( isset( $definition[ $key ] ) && ! is_callable( $definition[ $key ] ) ) {
				return new WP_Error( 'tqh_invalid_service_callback', TQH_Guarded_Messages::tqh_get( 'An integration callback is invalid.', 'torqueharbor' ) );
			}
		}
		$this->tqh_services[ $id ] = $definition;
		return true;
	}

	/**
	 * Returns trusted service definitions for the owning renderer.
	 *
	 * @since 1.0.0
	 * @return array Registered definitions, not stored credentials.
	 */
	public function tqh_services() {
		return $this->tqh_services;
	}

	/**
	 * Validates one declared scalar without damaging secret characters.
	 *
	 * @since 1.0.0
	 * @param mixed $value Already unslashed input or stored typed value.
	 * @param array $field Trusted field schema.
	 * @return string|bool|WP_Error Validated value or field error.
	 */
	private function tqh_validate_field( $value, $field ) {
		if ( 'checkbox' === $field['type'] ) {
			return is_bool( $value ) ? $value : new WP_Error( 'tqh_invalid_boolean', TQH_Guarded_Messages::tqh_get( 'Choose a valid On or Off value.', 'torqueharbor' ) );
		}
		if ( ! is_string( $value ) ) {
			return new WP_Error( 'tqh_invalid_text', TQH_Guarded_Messages::tqh_get( 'Enter a valid text value.', 'torqueharbor' ) );
		}
		if ( 'secret' === $field['type'] ) {
			return false === strpos( $value, "\0" ) ? $value : new WP_Error( 'tqh_invalid_secret', TQH_Guarded_Messages::tqh_get( 'The credential contains an invalid character.', 'torqueharbor' ) );
		}
		if ( 'select' === $field['type'] ) {
			return isset( $field['options'] ) && is_array( $field['options'] ) && array_key_exists( $value, $field['options'] ) ? $value : new WP_Error( 'tqh_invalid_choice', TQH_Guarded_Messages::tqh_get( 'Choose an available value.', 'torqueharbor' ) );
		}
		if ( 'url' === $field['type'] ) {
			if ( '' === $value ) {
				return '';
			}
			$valid_url = esc_url_raw( $value, array( 'https' ) );
			return '' !== $valid_url && wp_http_validate_url( $valid_url ) ? $valid_url : new WP_Error( 'tqh_invalid_url', TQH_Guarded_Messages::tqh_get( 'Enter a valid public HTTPS URL.', 'torqueharbor' ) );
		}
		return sanitize_text_field( $value );
	}

	/**
	 * Reads validated private integration configuration.
	 *
	 * @since 1.0.0
	 * @param string $id Registered integration ID.
	 * @return array|WP_Error Typed private configuration or a malformed-store error.
	 */
	public function tqh_get_service_config( $id ) {
		if ( ! is_string( $id ) || ! isset( $this->tqh_services[ $id ] ) ) {
			return new WP_Error( 'tqh_unknown_service', TQH_Guarded_Messages::tqh_get( 'The integration is not registered.', 'torqueharbor' ) );
		}
		$missing = new stdClass();
		$saved   = get_option( 'tqh_service_' . $id, $missing );
		$config  = array(
			'enabled'   => false,
			'_revision' => 0,
		);
		foreach ( $this->tqh_services[ $id ]['fields'] as $key => $field ) {
			$config[ $key ] = $field['default'];
		}
		if ( $missing === $saved ) {
			return $config;
		}
		if ( ! is_array( $saved ) || array_keys( $config ) !== array_keys( $saved ) || ! is_bool( $saved['enabled'] ) || ! is_int( $saved['_revision'] ) || 0 > $saved['_revision'] ) {
			return new WP_Error( 'tqh_invalid_saved_config', TQH_Guarded_Messages::tqh_get( 'Saved integration settings need review before use.', 'torqueharbor' ) );
		}
		foreach ( $this->tqh_services[ $id ]['fields'] as $key => $field ) {
			$value = $this->tqh_validate_field( $saved[ $key ], $field );
			if ( is_wp_error( $value ) || $value !== $saved[ $key ] ) {
				return new WP_Error( 'tqh_invalid_saved_config', TQH_Guarded_Messages::tqh_get( 'Saved integration settings need review before use.', 'torqueharbor' ) );
			}
		}
		return $saved;
	}

	/**
	 * Saves a complete typed service form after request authorization.
	 *
	 * @since 1.0.0
	 * @param string $id Registered service ID.
	 * @param array  $values Complete unslashed values, including a boolean enabled.
	 * @param array  $clear Explicit secret keys to clear. Default empty.
	 * @param int    $revision Expected saved revision. Default zero.
	 * @return true|WP_Error Saved result or validation/conflict failure.
	 */
	public function tqh_save_service( $id, $values, $clear = array(), $revision = 0 ) {
		if ( ! current_user_can( 'tqh_manage_settings' ) ) {
			return new WP_Error( 'tqh_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change these settings.', 'torqueharbor' ) );
		}
		$previous = $this->tqh_get_service_config( $id );
		if ( is_wp_error( $previous ) ) {
			return $previous;
		}
		if ( ! is_array( $values ) || ! is_array( $clear ) || ! is_int( $revision ) || $previous['_revision'] !== $revision || ! isset( $values['enabled'] ) || ! is_bool( $values['enabled'] ) ) {
			return new WP_Error( 'tqh_settings_conflict', TQH_Guarded_Messages::tqh_get( 'Settings changed or the request is invalid. Reopen this form before saving.', 'torqueharbor' ) );
		}
		$definition = $this->tqh_services[ $id ];
		$allowed    = array_merge( array( 'enabled' ), array_keys( $definition['fields'] ) );
		if ( array_diff( array_keys( $values ), $allowed ) || array_diff( $allowed, array_keys( $values ) ) ) {
			return new WP_Error( 'tqh_invalid_fields', TQH_Guarded_Messages::tqh_get( 'Submit only the complete declared settings fields.', 'torqueharbor' ) );
		}
		foreach ( $clear as $key ) {
			if ( ! is_string( $key ) || ! isset( $definition['fields'][ $key ] ) || 'secret' !== $definition['fields'][ $key ]['type'] ) {
				return new WP_Error( 'tqh_invalid_clear', TQH_Guarded_Messages::tqh_get( 'The credential-clear request is invalid.', 'torqueharbor' ) );
			}
		}
		$config = array(
			'enabled'   => $values['enabled'],
			'_revision' => $revision + 1,
		);
		foreach ( $definition['fields'] as $key => $field ) {
			$value = $this->tqh_validate_field( $values[ $key ], $field );
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			if ( 'secret' === $field['type'] && '' !== $value && in_array( $key, $clear, true ) ) {
				return new WP_Error( 'tqh_conflicting_secret', TQH_Guarded_Messages::tqh_get( 'Choose either a new credential or clearing its stored value.', 'torqueharbor' ) );
			}
			if ( 'secret' === $field['type'] && '' === $value && ! in_array( $key, $clear, true ) ) {
				$value = $previous[ $key ];
			}
			if ( $config['enabled'] && isset( $field['required'] ) && $field['required'] && '' === $value ) {
				return new WP_Error( 'tqh_required_setup', TQH_Guarded_Messages::tqh_get( 'Complete the required setup before turning this integration on.', 'torqueharbor' ) );
			}
			$config[ $key ] = $value;
		}
		if ( isset( $definition['validate'] ) ) {
			$validated = call_user_func( $definition['validate'], $config );
			if ( is_wp_error( $validated ) ) {
				return new WP_Error( 'tqh_service_validation', TQH_Guarded_Messages::tqh_get( 'The integration rejected these settings. Review the required setup and values.', 'torqueharbor' ) );
			}
			if ( ! is_array( $validated ) || $validated !== $config ) {
				return new WP_Error( 'tqh_service_validation', TQH_Guarded_Messages::tqh_get( 'The integration returned an invalid validation result.', 'torqueharbor' ) );
			}
		}
		$updated = update_option( 'tqh_service_' . $id, $config, false );
		if ( ! $updated && get_option( 'tqh_service_' . $id ) !== $config ) {
			return new WP_Error( 'tqh_settings_write_failed', TQH_Guarded_Messages::tqh_get( 'Settings could not be saved. Try again after reviewing the connection.', 'torqueharbor' ) );
		}
		return true;
	}

	/**
	 * Changes only the saved enabled state through the complete typed save path.
	 *
	 * Credentials and other settings come exclusively from the current store.
	 * Blank secret values retain their saved bytes through tqh_save_service().
	 *
	 * @since 1.0.0
	 * @param string $id Registered service ID.
	 * @param bool   $enabled Requested saved enabled state.
	 * @param int    $revision Expected saved revision.
	 * @return true|WP_Error Saved result or validation/conflict failure.
	 */
	public function tqh_toggle_service( $id, $enabled, $revision ) {
		if ( ! current_user_can( 'tqh_manage_settings' ) ) {
			return new WP_Error( 'tqh_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change these settings.', 'torqueharbor' ) );
		}
		$config = $this->tqh_get_service_config( $id );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		if ( ! is_bool( $enabled ) || ! is_int( $revision ) || $revision !== $config['_revision'] ) {
			return new WP_Error( 'tqh_settings_conflict', TQH_Guarded_Messages::tqh_get( 'Settings changed or the request is invalid. Reopen this form before saving.', 'torqueharbor' ) );
		}
		$values = array( 'enabled' => $enabled );
		foreach ( $this->tqh_services[ $id ]['fields'] as $key => $field ) {
			$values[ $key ] = 'secret' === $field['type'] ? '' : $config[ $key ];
		}
		return $this->tqh_save_service( $id, $values, array(), $revision );
	}

	/**
	 * Removes registered secret values from callback-supplied public text.
	 *
	 * @since 1.0.0
	 * @param string $text Public callback text.
	 * @param array  $config Private service configuration.
	 * @param array  $fields Trusted field schema.
	 * @return string Plain text without registered credential values.
	 */
	private function tqh_redact( $text, $config, $fields ) {
		foreach ( $fields as $key => $field ) {
			if ( 'secret' === $field['type'] && isset( $config[ $key ] ) && is_string( $config[ $key ] ) && '' !== $config[ $key ] ) {
				$text = str_replace( $config[ $key ], '[redacted]', $text );
			}
		}
		return sanitize_text_field( $text );
	}

	/**
	 * Builds factual public statuses without initiating connectivity tests.
	 *
	 * @since 1.0.0
	 * @return array Public status objects with no private configuration.
	 */
	public function tqh_get_service_statuses() {
		$statuses = array();
		foreach ( $this->tqh_services as $id => $definition ) {
			$config = $this->tqh_get_service_config( $id );
			$status = array(
				'state'   => 'unconfigured',
				'missing' => array(),
				'message' => '',
			);
			if ( is_wp_error( $config ) ) {
				$status['state']   = 'failed';
				$status['message'] = TQH_Guarded_Messages::tqh_get( 'Saved settings need review before use.', 'torqueharbor' );
				$config            = array(
					'enabled'   => false,
					'_revision' => 0,
				);
			} else {
				foreach ( $definition['fields'] as $key => $field ) {
					if ( isset( $field['required'] ) && $field['required'] && '' === $config[ $key ] ) {
						$status['missing'][] = $field['label'];
					}
				}
				if ( ! $status['missing'] ) {
					$status['state'] = $config['enabled'] ? 'configured_unverified' : 'disabled';
				}
				if ( isset( $definition['status'] ) ) {
					$reported = call_user_func( $definition['status'], $config );
					if ( is_array( $reported ) && isset( $reported['state'], $reported['missing'], $reported['message'] ) && in_array( $reported['state'], array( 'disabled', 'unconfigured', 'configured_unverified', 'verified', 'failed' ), true ) && is_array( $reported['missing'] ) && is_string( $reported['message'] ) && count( array_filter( $reported['missing'], 'is_string' ) ) === count( $reported['missing'] ) ) {
						$status = $reported;
					} else {
						$status = array(
							'state'   => 'failed',
							'missing' => array(),
							'message' => TQH_Guarded_Messages::tqh_get( 'The connection status could not be determined.', 'torqueharbor' ),
						);
					}
				}
			}
			$statuses[] = array(
				'id'           => $id,
				'label'        => sanitize_text_field( $definition['label'] ),
				'feature'      => sanitize_text_field( $definition['feature'] ),
				'enabled'      => $config['enabled'],
				'revision'     => $config['_revision'],
				'state'        => $status['state'],
				'missing'      => array_map(
					function ( $text ) use ( $config, $definition ) {
						return $this->tqh_redact( $text, $config, $definition['fields'] ); },
					$status['missing']
				),
				'message'      => $this->tqh_redact( $status['message'], $config, $definition['fields'] ),
				'settings_url' => admin_url( 'admin.php?page=torqueharbor-settings#tqh-service-' . $id ),
			);
		}
		return $statuses;
	}

	/**
	 * Registers a domain settings section with real read/render/save behavior.
	 *
	 * @since 1.0.0
	 * @param string $id Group ID.
	 * @param array  $definition Public metadata and trusted callback functions.
	 * @return true|WP_Error Successful registration or invalid-definition error.
	 */
	public function tqh_register_group( $id, $definition ) {
		if ( ! $this->tqh_valid_id( $id ) || ! is_array( $definition ) || isset( $this->tqh_groups[ $id ] ) ) {
			return new WP_Error( 'tqh_invalid_settings_group', TQH_Guarded_Messages::tqh_get( 'The settings section is invalid or duplicated.', 'torqueharbor' ) );
		}
		foreach ( array( 'label', 'category', 'capability' ) as $key ) {
			if ( ! isset( $definition[ $key ] ) || ! is_string( $definition[ $key ] ) || '' === $definition[ $key ] ) {
				return new WP_Error( 'tqh_invalid_settings_group', TQH_Guarded_Messages::tqh_get( 'The settings section needs a label, category and capability.', 'torqueharbor' ) );
			}
		}
		if ( ! isset( $definition['page'] ) || ! in_array( $definition['page'], array( 'settings', 'advanced' ), true ) ) {
			return new WP_Error( 'tqh_invalid_settings_page', TQH_Guarded_Messages::tqh_get( 'The settings section destination is invalid.', 'torqueharbor' ) );
		}
		foreach ( array( 'read', 'render', 'validate', 'save' ) as $key ) {
			if ( ! isset( $definition[ $key ] ) || ! is_callable( $definition[ $key ] ) ) {
				return new WP_Error( 'tqh_missing_settings_handler', TQH_Guarded_Messages::tqh_get( 'The settings section needs actual read, render, validate and save handlers.', 'torqueharbor' ) );
			}
		}
		$this->tqh_groups[ $id ] = $definition;
		return true;
	}

	/**
	 * Returns real registered domain settings groups.
	 *
	 * @since 1.0.0
	 * @return array Trusted group definitions.
	 */
	public function tqh_groups() {
		return $this->tqh_groups;
	}

	/**
	 * Registers a tool backed by an actual shared-domain operation.
	 *
	 * @since 1.0.0
	 * @param string $id Tool ID.
	 * @param array  $definition Public metadata and trusted execute callback.
	 * @return true|WP_Error Success or invalid-definition error.
	 */
	public function tqh_register_tool( $id, $definition ) {
		if ( ! $this->tqh_valid_id( $id ) || ! is_array( $definition ) || isset( $this->tqh_tools[ $id ] ) ) {
			return new WP_Error( 'tqh_invalid_tool', TQH_Guarded_Messages::tqh_get( 'The tool is invalid or duplicated.', 'torqueharbor' ) );
		}
		foreach ( array( 'label', 'description', 'capability' ) as $key ) {
			if ( ! isset( $definition[ $key ] ) || ! is_string( $definition[ $key ] ) || '' === $definition[ $key ] ) {
				return new WP_Error( 'tqh_invalid_tool', TQH_Guarded_Messages::tqh_get( 'The tool needs an actual action, description and capability.', 'torqueharbor' ) );
			}
		}
		if ( ! isset( $definition['execute'] ) || ! is_callable( $definition['execute'] ) ) {
			return new WP_Error( 'tqh_missing_tool_handler', TQH_Guarded_Messages::tqh_get( 'The tool needs a real operation handler.', 'torqueharbor' ) );
		}
		$this->tqh_tools[ $id ] = $definition;
		return true;
	}

	/**
	 * Returns actual registered tool definitions.
	 *
	 * @since 1.0.0
	 * @return array Trusted tools.
	 */
	public function tqh_tools() {
		return $this->tqh_tools;
	}

	/**
	 * Reads typed, limited public presentation options.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Headings/accent/revision or malformed-store error.
	 */
	public function tqh_get_presentation() {
		$defaults = array(
			'catalog_heading' => TQH_Guarded_Messages::tqh_get( 'Services', 'torqueharbor' ),
			'portal_heading'  => TQH_Guarded_Messages::tqh_get( 'Customer portal', 'torqueharbor' ),
			'accent_color'    => '#1047DC',
			'_revision'       => 0,
		);
		$missing  = new stdClass();
		$saved    = get_option( 'tqh_presentation_settings', $missing );
		if ( $missing === $saved ) {
			return $defaults;
		}
		if ( ! is_array( $saved ) || array_keys( $defaults ) !== array_keys( $saved ) || ! is_int( $saved['_revision'] ) || 0 > $saved['_revision'] ) {
			return new WP_Error( 'tqh_invalid_presentation', TQH_Guarded_Messages::tqh_get( 'Saved presentation settings need review.', 'torqueharbor' ) );
		}
		foreach ( array( 'catalog_heading', 'portal_heading' ) as $key ) {
			if ( ! is_string( $saved[ $key ] ) || '' === trim( $saved[ $key ] ) || sanitize_text_field( $saved[ $key ] ) !== $saved[ $key ] ) {
				return new WP_Error( 'tqh_invalid_presentation', TQH_Guarded_Messages::tqh_get( 'Saved presentation settings need review.', 'torqueharbor' ) );
			}
		}
		if ( ! is_string( $saved['accent_color'] ) || ! preg_match( '/^#[a-fA-F0-9]{6}$/D', $saved['accent_color'] ) ) {
			return new WP_Error( 'tqh_invalid_presentation', TQH_Guarded_Messages::tqh_get( 'Saved presentation settings need review.', 'torqueharbor' ) );
		}
		return $saved;
	}
}
