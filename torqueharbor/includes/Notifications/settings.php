<?php
/**
 * Notification sender policy and bounded private delivery history controls.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates complete ordinary notification settings without normalizing bad input.
 *
 * @since 1.0.0
 * @param array $values Complete typed policy.
 * @return array|WP_Error Validated policy or safe failure.
 */
function tqh_notifications_validate_settings( array $values ) {
	if ( array_diff( array_keys( $values ), array( 'from_email', 'from_name', 'transport', 'retention_days', '_revision' ) ) || 5 !== count( $values ) || ! is_string( $values['from_email'] ?? null ) || 254 < strlen( $values['from_email'] ) || ! is_email( $values['from_email'] ) || preg_match( '/[\s\x00-\x1f\x7f]/', $values['from_email'] ) || ! is_string( $values['from_name'] ?? null ) || '' === trim( $values['from_name'] ) || 100 < mb_strlen( $values['from_name'] ) || preg_match( '/[<>\x00-\x1f\x7f]/', $values['from_name'] ) || ! in_array( $values['transport'] ?? null, array( 'wp_mail', 'mailgun', 'sendgrid', 'amazon_ses' ), true ) || ! is_int( $values['retention_days'] ?? null ) || 1 > $values['retention_days'] || 90 < $values['retention_days'] || ! is_int( $values['_revision'] ?? null ) || 0 > $values['_revision'] ) {
		return tqh_notifications_error( 'settings_invalid' );
	}
	return $values;
}

/**
 * Reads a genuinely absent policy as safe local WordPress defaults.
 *
 * @since 1.0.0
 * @return array|WP_Error Private validated sender policy.
 */
function tqh_notifications_settings() {
	$values = get_option( 'tqh_notification_settings', null );
	if ( null === $values ) {
		$values = array(
			'from_email'     => get_option( 'admin_email', '' ),
			'from_name'      => 'TorqueHarbor',
			'transport'      => 'wp_mail',
			'retention_days' => 30,
			'_revision'      => 0,
		);
	}
	return is_array( $values ) ? tqh_notifications_validate_settings( $values ) : tqh_notifications_error( 'settings_invalid' );
}

/**
 * Validates browser policy input while retaining exact revision semantics.
 *
 * @since 1.0.0
 * @param array $raw Unslashed browser values supplied by the admin registry.
 * @return array|WP_Error Complete typed policy.
 */
function tqh_notifications_validate_input( array $raw ) {
	foreach ( array( 'retention_days', '_revision' ) as $field ) {
		if ( ! isset( $raw[ $field ] ) || ! is_string( $raw[ $field ] ) || ! preg_match( '/^(?:0|[1-9][0-9]{0,8})$/D', $raw[ $field ] ) ) {
			return tqh_notifications_error( 'settings_invalid' );
		}
		$raw[ $field ] = (int) $raw[ $field ];
	}
	return tqh_notifications_validate_settings( $raw );
}

/**
 * Saves one authorized policy revision without sending or switching provider setup.
 *
 * @since 1.0.0
 * @param array     $values Complete validated policy.
 * @param TQH_Actor $actor Actual settings operator.
 * @param string    $key Stable registry operation identity.
 * @return array|WP_Error Explicit persistence outcome.
 */
function tqh_notifications_save_settings( array $values, TQH_Actor $actor, string $key ) {
	$validated = tqh_notifications_validate_settings( $values );
	$current   = tqh_notifications_settings();
	if ( ! $actor->tqh_can( 'tqh_manage_settings' ) || ! preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $key ) || is_wp_error( $validated ) || is_wp_error( $current ) || $current['_revision'] !== $values['_revision'] ) {
		return tqh_notifications_error( 'settings_conflict' );
	}
	++$values['_revision'];
	if ( ! update_option( 'tqh_notification_settings', $values, false ) && get_option( 'tqh_notification_settings' ) !== $values ) {
		return tqh_notifications_error( 'settings_save' );
	}
	return array( 'status' => 'complete' );
}

/**
 * Renders sender controls inside the existing authorized registry form.
 *
 * @since 1.0.0
 * @param array $saved Current validated settings.
 * @param array $submitted Request-local values after a rejected save.
 */
function tqh_notifications_render_settings( array $saved, array $submitted ): void {
	$values = $saved;
	foreach ( array( 'from_email', 'from_name', 'transport', 'retention_days', '_revision' ) as $field ) {
		if ( isset( $submitted[ $field ] ) && is_scalar( $submitted[ $field ] ) ) {
			$values[ $field ] = (string) $submitted[ $field ];
		}
	}
	echo '<p>' . esc_html__( 'Use a sender address authorized by your mail service. Customer addresses belong in Reply-To, never From. Optional transports also require their own enabled account settings.', 'torqueharbor' ) . '</p>';
	foreach ( array(
		'from_email' => TQH_Guarded_Messages::tqh_get( 'Authorized From address', 'torqueharbor' ),
		'from_name'  => TQH_Guarded_Messages::tqh_get( 'Sender name', 'torqueharbor' ),
	) as $field => $label ) {
		echo '<p><label for="tqh-notification-' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label><br><input class="regular-text" id="tqh-notification-' . esc_attr( $field ) . '" type="' . ( 'from_email' === $field ? 'email' : 'text' ) . '" name="tqh_values[' . esc_attr( $field ) . ']" value="' . esc_attr( $values[ $field ] ) . '" required></p>';
	}
	echo '<p><label for="tqh-notification-transport">' . esc_html__( 'Email transport', 'torqueharbor' ) . '</label><br><select id="tqh-notification-transport" name="tqh_values[transport]">';
	foreach ( array(
		'wp_mail'    => TQH_Guarded_Messages::tqh_get( 'WordPress email', 'torqueharbor' ),
		'mailgun'    => 'Mailgun API',
		'sendgrid'   => 'SendGrid SMTP',
		'amazon_ses' => 'Amazon SES SMTP',
	) as $id => $label ) {
		echo '<option value="' . esc_attr( $id ) . '" ' . selected( $values['transport'], $id, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select></p><p><label for="tqh-notification-retention">' . esc_html__( 'Terminal history retention (days)', 'torqueharbor' ) . '</label><br><input id="tqh-notification-retention" type="number" min="1" max="90" name="tqh_values[retention_days]" value="' . esc_attr( $values['retention_days'] ) . '" required></p>';
	echo '<p>' . esc_html__( 'Retention removes sensitive details from old accepted or failed intents while preserving duplicate prevention. Pending, processing and uncertain intents remain available for review.', 'torqueharbor' ) . '</p><input type="hidden" name="tqh_values[_revision]" value="' . esc_attr( $values['_revision'] ) . '">';
}

/**
 * Renders one bounded page of safe metadata, without recipients or secret payloads.
 *
 * @since 1.0.0
 * @param array $saved Empty registry state; history is read from its authoritative facade.
 * @param array $submitted Request-local rejected selection.
 */
function tqh_notifications_render_history( array $saved, array $submitted ): void {
	$selection    = array_merge( $saved, $submitted );
	$selected_ids = is_array( $selection['retry_ids'] ?? null ) ? $selection['retry_ids'] : array();
	$page         = filter_input(
		INPUT_GET,
		'tqh_notification_page',
		FILTER_VALIDATE_INT,
		array(
			'options' => array(
				'min_range' => 1,
				'max_range' => 100000,
			),
		)
	);
	$page         = is_int( $page ) ? $page : 1;
	$rows         = TQH_Notifications::tqh_records()->tqh_find_outbox( array(), 21, ( $page - 1 ) * 20 );
	if ( is_wp_error( $rows ) ) {
		echo '<p>' . esc_html__( 'Delivery history is currently unavailable.', 'torqueharbor' ) . '</p>';
		return;
	}
	$more   = 20 < count( $rows );
	$rows   = array_slice( $rows, 0, 20 );
	$labels = array(
		'pending'    => TQH_Guarded_Messages::tqh_get( 'Queued', 'torqueharbor' ),
		'processing' => TQH_Guarded_Messages::tqh_get( 'Sending', 'torqueharbor' ),
		'sent'       => TQH_Guarded_Messages::tqh_get( 'Transport accepted', 'torqueharbor' ),
		'failed'     => TQH_Guarded_Messages::tqh_get( 'Failed or suppressed', 'torqueharbor' ),
		'uncertain'  => TQH_Guarded_Messages::tqh_get( 'Acceptance uncertain', 'torqueharbor' ),
		'discarded'  => TQH_Guarded_Messages::tqh_get( 'Retired failure', 'torqueharbor' ),
	);
	echo '<p>' . esc_html__( 'Transport acceptance does not prove mailbox delivery. Uncertain acceptance requires review and explicit duplicate-risk confirmation before retry. At most five attempts are allowed within one day of the first attempt.', 'torqueharbor' ) . '</p><table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Notification delivery history', 'torqueharbor' ) . '</caption><thead><tr>';
	foreach ( array( TQH_Guarded_Messages::tqh_get( 'Retry', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'ID', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Event', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'State', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Attempts', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'Updated (UTC)', 'torqueharbor' ) ) as $label ) {
		echo '<th scope="col">' . esc_html( $label ) . '</th>';
	}
	echo '</tr></thead><tbody>';
	foreach ( $rows as $row ) {
		$history = $row['result']['history'] ?? array();
		$last    = $history ? $history[ count( $history ) - 1 ] : array();
		$label   = 'suppressed' === ( $last['result']['outcome'] ?? '' ) ? TQH_Guarded_Messages::tqh_get( 'Suppressed by current state', 'torqueharbor' ) : ( $labels[ $row['status'] ] ?? TQH_Guarded_Messages::tqh_get( 'Unavailable', 'torqueharbor' ) );
		echo '<tr><td>';
		if ( TQH_Notifications::tqh_can_retry( $row ) ) {
			echo '<label><span class="screen-reader-text">' . esc_html__( 'Retry intent', 'torqueharbor' ) . ' ' . esc_html( $row['id'] ) . '</span><input type="checkbox" name="tqh_values[retry_ids][]" value="' . esc_attr( $row['id'] ) . '" ' . checked( in_array( (string) $row['id'], $selected_ids, true ), true, false ) . '></label>';
		}
		echo '</td><td>' . esc_html( $row['id'] ) . '</td><td>' . esc_html( $row['event'] ) . '</td><td>' . esc_html( $label );
		if ( in_array( $row['event'], array( 'domain.twilio', 'domain.vonage', 'domain.whatsapp', 'domain.telegram', 'messaging.whatsapp.unmonitored' ), true ) && function_exists( 'tqh_messaging_delivery_status' ) ) {
			tqh_notifications_render_delivery( (int) $row['id'], TQH_Actor::tqh_current_user() );
		}
		echo '</td><td>' . esc_html( $row['attempts'] ) . '</td><td>' . esc_html( $row['updated_at'] ) . '</td></tr>';
	}
	if ( ! $rows ) {
		echo '<tr><td colspan="6">' . esc_html__( 'No delivery intents on this page.', 'torqueharbor' ) . '</td></tr>';
	}
	echo '</tbody></table><p><label><input type="checkbox" name="tqh_values[confirm_uncertain]" value="1"> ' . esc_html__( 'I reviewed uncertain acceptance and accept that retry may send a duplicate.', 'torqueharbor' ) . '</label></p>';
	foreach ( array(
		-1 => TQH_Guarded_Messages::tqh_get( 'Previous history page', 'torqueharbor' ),
		1  => TQH_Guarded_Messages::tqh_get( 'Next history page', 'torqueharbor' ),
	) as $direction => $label ) {
		if ( ( -1 === $direction && 1 < $page ) || ( 1 === $direction && $more ) ) {
			echo '<p><a href="' . esc_url(
				add_query_arg(
					array(
						'page'                  => 'torqueharbor-advanced',
						'tqh_notification_page' => $page + $direction,
					),
					admin_url( 'admin.php' )
				)
			) . '">' . esc_html( $label ) . '</a></p>';
		}
	}
}

/**
 * Renders bounded provider acceptance and receipt facts without message content.
 *
 * @since 1.0.0
 * @param int       $outbox_id Persisted notification identity.
 * @param TQH_Actor $actor Current settings operator captured outside a snapshot.
 */
function tqh_notifications_render_delivery( int $outbox_id, TQH_Actor $actor ): void {
	$status = tqh_messaging_delivery_status( $outbox_id, $actor );
	if ( is_wp_error( $status ) ) {
		echo '<p>' . esc_html__( 'Provider delivery history is currently unavailable.', 'torqueharbor' ) . '</p>';
		return;
	}
	$providers = array(
		'twilio'   => 'Twilio',
		'vonage'   => 'Vonage',
		'whatsapp' => 'WhatsApp',
		'telegram' => 'Telegram',
	);
	$labels    = array(
		'sending'     => __( 'Sending', 'torqueharbor' ),
		'accepted'    => __( 'Accepted', 'torqueharbor' ),
		'uncertain'   => __( 'Uncertain', 'torqueharbor' ),
		'queued'      => __( 'Queued', 'torqueharbor' ),
		'submitted'   => __( 'Submitted', 'torqueharbor' ),
		'buffered'    => __( 'Buffered', 'torqueharbor' ),
		'sent'        => __( 'Sent', 'torqueharbor' ),
		'failed'      => __( 'Failed', 'torqueharbor' ),
		'undelivered' => __( 'Undelivered', 'torqueharbor' ),
		'rejected'    => __( 'Rejected', 'torqueharbor' ),
		'expired'     => __( 'Expired', 'torqueharbor' ),
		'delivered'   => __( 'Delivered', 'torqueharbor' ),
		'read'        => __( 'Read', 'torqueharbor' ),
		'unknown'     => __( 'Unknown', 'torqueharbor' ),
	);
	if ( ! $status['attempts'] ) {
		return;
	}
	echo '<ul>';
	foreach ( $status['attempts'] as $attempt ) {
		$provider   = $providers[ $attempt['provider'] ] ?? __( 'Messaging provider', 'torqueharbor' );
		$acceptance = $labels[ $attempt['acceptance'] ] ?? $labels['unknown'];
		$receipts   = array();
		foreach ( array_unique( $attempt['delivery_states'] ) as $state ) {
			$receipts[] = $labels[ $state ] ?? $labels['unknown'];
		}
		echo '<li>' . esc_html(
			sprintf(
				/* translators: 1: Provider name, 2: Attempt number, 3: Transport acceptance state. */
				__( '%1$s, attempt %2$d: transport %3$s.', 'torqueharbor' ),
				$provider,
				$attempt['attempt'],
				$acceptance
			)
		) . ' ' . esc_html(
			sprintf(
				/* translators: %s: Provider delivery receipt states or an explicit absence. */
				__( 'Delivery receipts: %s.', 'torqueharbor' ),
				$receipts ? implode( ', ', $receipts ) : __( 'None recorded', 'torqueharbor' )
			)
		) . '</li>';
	}
	echo '</ul>';
	if ( $status['limited'] ) {
		echo '<p>' . esc_html__( 'Only the latest five messaging attempts are shown.', 'torqueharbor' ) . '</p>';
	}
}

/**
 * Parses a deliberate bounded retry selection.
 *
 * @since 1.0.0
 * @param array $raw Unslashed registry values.
 * @return array|WP_Error Typed selected IDs and explicit uncertainty consent.
 */
function tqh_notifications_validate_retry( array $raw ) {
	if ( array_diff( array_keys( $raw ), array( 'retry_ids', 'confirm_uncertain' ) ) || ! is_array( $raw['retry_ids'] ?? null ) || ! $raw['retry_ids'] || 20 < count( $raw['retry_ids'] ) || ( isset( $raw['confirm_uncertain'] ) && '1' !== $raw['confirm_uncertain'] ) ) {
		return tqh_notifications_error( 'retry_request' );
	}
	$ids = array();
	foreach ( $raw['retry_ids'] as $id ) {
		if ( ! is_string( $id ) || ! preg_match( '/^[1-9][0-9]{0,8}$/D', $id ) ) {
			return tqh_notifications_error( 'retry_request' );
		}
		$ids[] = (int) $id;
	}
	return array(
		'ids'               => array_values( array_unique( $ids ) ),
		'confirm_uncertain' => isset( $raw['confirm_uncertain'] ),
	);
}

/**
 * Queues eligible selected retries and returns only a safe count to the registry.
 *
 * @since 1.0.0
 * @param array     $values Validated selection.
 * @param TQH_Actor $actor Actual settings operator.
 * @param string    $key Stable operation identity.
 * @return array|WP_Error Explicit queued count or failure; no send occurs here.
 */
function tqh_notifications_save_retry( array $values, TQH_Actor $actor, string $key ) {
	$result = TQH_Notifications::tqh_retry( $values['ids'], $actor, $key, $values['confirm_uncertain'] );
	return is_wp_error( $result ) ? $result : array(
		'status' => 'complete',
		'queued' => count( $result ),
	);
}

/**
 * Queues at most twenty current known failures; uncertainty is excluded.
 *
 * @since 1.0.0
 * @param TQH_Actor $actor Actual authorized settings operator.
 * @param string    $key Stable confirmed tool operation identity.
 * @return array|WP_Error Actual safe retry result.
 */
function tqh_notifications_retry_failed( TQH_Actor $actor, string $key ) {
	$rows = TQH_Notifications::tqh_records()->tqh_find_outbox( array( 'status' => 'failed' ), 100 );
	if ( is_wp_error( $rows ) ) {
		return $rows;
	}
	$ids = array();
	foreach ( $rows as $row ) {
		if ( TQH_Notifications::tqh_can_retry( $row ) ) {
			$prepared = TQH_Notifications::tqh_prepare( $row );
			if ( ! is_wp_error( $prepared ) && 'ready' === $prepared['outcome'] ) {
				$ids[] = $row['id'];
			}
		}
		if ( 20 === count( $ids ) ) {
			break;
		}
	}
	return $ids ? tqh_notifications_save_retry(
		array(
			'ids'               => $ids,
			'confirm_uncertain' => false,
		),
		$actor,
		$key
	) : array(
		'status' => 'complete',
		'queued' => 0,
	);
}

/**
 * Registers real policy, history and retry controls after the shared admin API exists.
 *
 * @since 1.0.0
 */
function tqh_notifications_register_settings(): void {
	tqh_admin_register_settings_group(
		'notification_policy',
		array(
			'label'      => TQH_Guarded_Messages::tqh_get( 'Notification email', 'torqueharbor' ),
			'category'   => TQH_Guarded_Messages::tqh_get( 'Notifications', 'torqueharbor' ),
			'page'       => 'advanced',
			'capability' => 'tqh_manage_settings',
			'read'       => 'tqh_notifications_settings',
			'render'     => 'tqh_notifications_render_settings',
			'validate'   => 'tqh_notifications_validate_input',
			'save'       => 'tqh_notifications_save_settings',
		)
	);
	tqh_admin_register_settings_group(
		'notification_history',
		array(
			'label'      => TQH_Guarded_Messages::tqh_get( 'Delivery history and selected retry', 'torqueharbor' ),
			'category'   => TQH_Guarded_Messages::tqh_get( 'Notifications', 'torqueharbor' ),
			'page'       => 'advanced',
			'capability' => 'tqh_manage_settings',
			'read'       => static function (): array {
				return array();
			},
			'render'     => 'tqh_notifications_render_history',
			'validate'   => 'tqh_notifications_validate_retry',
			'save'       => 'tqh_notifications_save_retry',
		)
	);
	tqh_admin_register_tool(
		'notification_retry',
		array(
			'label'       => TQH_Guarded_Messages::tqh_get( 'Retry eligible failed notifications', 'torqueharbor' ),
			'description' => TQH_Guarded_Messages::tqh_get( 'Queue up to twenty current known failures from the first hundred failed intents. Current event eligibility, five-attempt and one-day limits apply. Accepted, processing, retired and uncertain intents are excluded. This action queues retries; it does not prove delivery.', 'torqueharbor' ),
			'capability'  => 'tqh_manage_settings',
			'execute'     => 'tqh_notifications_retry_failed',
		)
	);
}
