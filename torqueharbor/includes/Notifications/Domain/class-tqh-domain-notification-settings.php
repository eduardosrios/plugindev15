<?php
/**
 * Native per-service notification policy controls in the actual D20 shell.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides bounded actual service choices and revision-safe policy saves.
 *
 * @since 1.0.0
 */
final class TQH_Domain_Notification_Settings {

	/**
	 * Reads actual service choices and selected policy in one coherent snapshot.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Safe native settings state.
	 */
	public static function tqh_read() {
		$id   = filter_input( INPUT_GET, 'tqh_notification_service', FILTER_VALIDATE_INT );
		$page = filter_input( INPUT_GET, 'tqh_notification_service_page', FILTER_VALIDATE_INT );
		$id   = is_int( $id ) && 0 < $id ? $id : 0;
		$page = is_int( $page ) && 0 < $page && 40000 >= $page ? $page : 1;
		return TQH_Notifications::tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $page ): array {
				$rows     = $unit->tqh_find_records(
					'service',
					array(
						'status'   => 'active',
						'archived' => 0,
					),
					26,
					( $page - 1 ) * 25
				);
				$more     = 25 < count( $rows );
				$rows     = array_slice( $rows, 0, 25 );
				$selected = 0 < $id ? $unit->tqh_get_record( 'service', $id ) : ( $rows[0] ?? null );
				if ( null !== $selected && ( 0 !== $selected['archived'] || 'active' !== $selected['status'] ) ) {
					$selected = null;
				}
				$policy  = null !== $selected ? TQH_Domain_Notification_Policy::tqh_current( $unit, $selected['id'] ) : array(
					'revision' => 0,
					'data'     => TQH_Domain_Notification_Policy::tqh_defaults(),
				);
				$choices = array();
				foreach ( $rows as $row ) {
					$choices[] = array(
						'id'    => $row['id'],
						'label' => $row['label'],
					);
				}
				return array(
					'service_id'    => $selected['id'] ?? 0,
					'service_label' => $selected['label'] ?? '',
					'revision'      => $policy['revision'],
					'data'          => $policy['data'],
					'services'      => $choices,
					'page'          => $page,
					'has_more'      => $more,
				);
			}
		);
	}

	/**
	 * Converts only exact browser strings to typed command values outside guards.
	 *
	 * @since 1.0.0
	 * @param array $raw Unslashed native registry input.
	 * @return array|WP_Error Typed validated command payload.
	 */
	public static function tqh_validate( array $raw ) {
		try {
			TQH_Data::tqh_require( 3 === count( $raw ) && ! array_diff( array_keys( $raw ), array( 'service_id', 'revision', 'data' ) ) && is_array( $raw['data'] ?? null ) );
			foreach ( array( 'service_id', 'revision' ) as $field ) {
				TQH_Data::tqh_require( is_string( $raw[ $field ] ?? null ) && 1 === preg_match( '/^(?:0|[1-9][0-9]{0,8})$/D', $raw[ $field ] ) );
				$raw[ $field ] = (int) $raw[ $field ];
			}
			foreach ( array( 'email_immediate', 'email_reminders', 'maintenance_email', 'whatsapp', 'telegram', 'calendar' ) as $field ) {
				TQH_Data::tqh_require( in_array( $raw['data'][ $field ] ?? null, array( '0', '1' ), true ) );
				$raw['data'][ $field ] = '1' === $raw['data'][ $field ];
			}
			TQH_Data::tqh_require( is_string( $raw['data']['reminder_minutes'] ?? null ) && 1 === preg_match( '/^[1-9][0-9]{0,4}$/D', $raw['data']['reminder_minutes'] ) && 0 < $raw['service_id'] );
			$raw['data']['reminder_minutes'] = (int) $raw['data']['reminder_minutes'];
			TQH_Domain_Notification_Policy::tqh_validate( $raw['data'] );
			return $raw;
		} catch ( TQH_Domain_Exception $error ) {
			return new WP_Error( 'tqh_notification_service_input', __( 'Choose an active service and valid notification settings.', 'torqueharbor' ) );
		}
	}

	/**
	 * Delegates authorization, optimistic revision and persistence to the real bus.
	 *
	 * @since 1.0.0
	 * @param array     $values Exact typed command payload.
	 * @param TQH_Actor $actor Actual settings manager.
	 * @param string    $key Stable native operation identity.
	 * @return array|WP_Error Actual command outcome.
	 */
	public static function tqh_save( array $values, TQH_Actor $actor, string $key ) {
		return tqh_plugin()->tqh_commands()->tqh_execute( 'notifications.service.save', $values, $actor, $key );
	}

	/**
	 * Renders useful real service links and accessible choices in the existing form.
	 *
	 * @since 1.0.0
	 * @param array $saved Actual coherent read model.
	 * @param array $submitted Request-local rejected values.
	 */
	public static function tqh_render( array $saved, array $submitted ): void {
		$values       = $saved;
		$submitted_id = is_scalar( $submitted['service_id'] ?? null ) ? (string) $submitted['service_id'] : '';
		$saved_id     = (string) $saved['service_id'];
		if ( $saved_id === $submitted_id ) {
			foreach ( $saved['data'] as $key => $value ) {
				if ( is_scalar( $submitted['data'][ $key ] ?? null ) ) {
					$values['data'][ $key ] = $submitted['data'][ $key ];
				}
			}
			if ( is_scalar( $submitted['revision'] ?? null ) ) {
				$values['revision'] = $submitted['revision'];
			}
		}
		echo '<p>' . esc_html__( 'Choose a service. These operational notices use current customer contact details, current appointments and current account totals. Marketing consent is separate.', 'torqueharbor' ) . '</p><ul>';
		foreach ( $saved['services'] as $service ) {
			$url = add_query_arg(
				array(
					'page'                          => 'torqueharbor-settings',
					'tqh_notification_service'      => $service['id'],
					'tqh_notification_service_page' => $saved['page'],
				),
				admin_url( 'admin.php' )
			);
			echo '<li><a href="' . esc_url( $url ) . '" ' . ( $service['id'] === $saved['service_id'] ? 'aria-current="true"' : '' ) . '>' . esc_html( $service['label'] ) . '</a></li>';
		}
		echo '</ul>';
		foreach ( array(
			-1 => __( 'Previous services', 'torqueharbor' ),
			1  => __( 'Next services', 'torqueharbor' ),
		) as $direction => $label ) {
			if ( ( -1 === $direction && 1 < $saved['page'] ) || ( 1 === $direction && $saved['has_more'] ) ) {
				echo '<p><a href="' . esc_url(
					add_query_arg(
						array(
							'page' => 'torqueharbor-settings',
							'tqh_notification_service_page' => $saved['page'] + $direction,
						),
						admin_url( 'admin.php' )
					)
				) . '">' . esc_html( $label ) . '</a></p>';
			}
		}
		if ( 0 === $saved['service_id'] ) {
			echo '<p>' . esc_html__( 'No active service selected. Add or activate a service first.', 'torqueharbor' ) . '</p>';
			return;
		}
		echo '<h3>' . esc_html( $saved['service_label'] ) . '</h3>';
		$booleans = array(
			'email_immediate'   => __( 'Immediate customer email', 'torqueharbor' ),
			'email_reminders'   => __( 'Timed appointment, pickup and return email', 'torqueharbor' ),
			'maintenance_email' => __( 'Maintenance owner email', 'torqueharbor' ),
			'whatsapp'          => __( 'Customer WhatsApp templates', 'torqueharbor' ),
			'telegram'          => __( 'Administrator-authorized Telegram staff alerts', 'torqueharbor' ),
			'calendar'          => __( 'Attach calendar event when Calendar attachments are enabled', 'torqueharbor' ),
		);
		foreach ( $booleans as $key => $label ) {
			self::tqh_select(
				$key,
				$label,
				array(
					'0' => __( 'Off', 'torqueharbor' ),
					'1' => __( 'On', 'torqueharbor' ),
				),
				(string) (int) $values['data'][ $key ]
			);
		}
		self::tqh_select(
			'sms',
			__( 'Customer SMS provider', 'torqueharbor' ),
			array(
				'none'   => __( 'Off', 'torqueharbor' ),
				'twilio' => 'Twilio',
				'vonage' => 'Vonage',
			),
			(string) $values['data']['sms']
		);
		self::tqh_select(
			'reminder_approval',
			__( 'Send timed reminders for', 'torqueharbor' ),
			array(
				'approved_only' => __( 'Approved live reservations', 'torqueharbor' ),
				'any_live'      => __( 'Any live reservation, showing its actual approval status', 'torqueharbor' ),
			),
			(string) $values['data']['reminder_approval']
		);
		echo '<p><label for="tqh-domain-reminder-minutes">' . esc_html__( 'Reminder lead time (minutes)', 'torqueharbor' ) . '</label><br><input id="tqh-domain-reminder-minutes" type="number" min="5" max="10080" name="tqh_values[data][reminder_minutes]" value="' . esc_attr( $values['data']['reminder_minutes'] ) . '" required></p><input type="hidden" name="tqh_values[service_id]" value="' . esc_attr( $saved['service_id'] ) . '"><input type="hidden" name="tqh_values[revision]" value="' . esc_attr( $values['revision'] ) . '">';
		echo '<p>' . esc_html__( 'Maintenance timing comes from the actual date, odometer or engine-hour schedule. SMS and WhatsApp also require current transactional consent and an enabled configured provider. WhatsApp parameters are service/vehicle, customer/time, location/total, and current status. Telegram uses only the administrator-authorized operational staff destination. Provider setup warnings remain on the Dashboard. No message is sent while saving.', 'torqueharbor' ) . '</p>';
	}

	/**
	 * Renders an escaped labeled native select.
	 *
	 * @since 1.0.0
	 * @param string $key Fixed policy key.
	 * @param string $label Translated customer label.
	 * @param array  $options Fixed safe values and labels.
	 * @param string $value Current typed selection.
	 */
	private static function tqh_select( string $key, string $label, array $options, string $value ): void {
		echo '<p><label for="tqh-domain-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><br><select id="tqh-domain-' . esc_attr( $key ) . '" name="tqh_values[data][' . esc_attr( $key ) . ']">';
		foreach ( $options as $option => $text ) {
			echo '<option value="' . esc_attr( $option ) . '" ' . selected( $value, (string) $option, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p>';
	}

	/**
	 * Registers the real policy group after translations and the D20 API exist.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register(): void {
		tqh_admin_register_settings_group(
			'notification_service_policy',
			array(
				'label'      => __( 'Service notifications', 'torqueharbor' ),
				'category'   => __( 'Notifications', 'torqueharbor' ),
				'page'       => 'settings',
				'capability' => 'tqh_manage_settings',
				'read'       => array( __CLASS__, 'tqh_read' ),
				'render'     => array( __CLASS__, 'tqh_render' ),
				'validate'   => array( __CLASS__, 'tqh_validate' ),
				'save'       => array( __CLASS__, 'tqh_save' ),
			)
		);
	}
}
