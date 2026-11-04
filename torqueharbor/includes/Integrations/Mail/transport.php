<?php
/**
 * Real local WordPress, Mailgun API and selected named SMTP mail transports.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads only WordPress's existing MIME and SMTP implementation.
 *
 * @since 1.0.0
 */
function tqh_mail_load_phpmailer(): void {
	foreach ( array( 'PHPMailer/Exception.php', 'PHPMailer/PHPMailer.php', 'PHPMailer/SMTP.php', 'class-wp-phpmailer.php' ) as $file ) {
		require_once ABSPATH . WPINC . '/' . $file;
	}
	require_once __DIR__ . '/class-tqh-mail-smtp.php';
}

/**
 * Builds one MIME message with an authorized sender and separate customer Reply-To.
 *
 * @since 1.0.0
 * @param array $message Validated current recipient/content.
 * @param array $settings Validated notification sender settings.
 * @param array $row Actual outbox identity, or explicit connection-test identity.
 * @return WP_PHPMailer Prepared vendor mailer, without a connection.
 */
function tqh_mail_message( array $message, array $settings, array $row ): WP_PHPMailer {
	tqh_mail_load_phpmailer();
	$mail = new WP_PHPMailer( true );
	$mail->set( 'CharSet', 'UTF-8' );
	$mail->set( 'Encoding', 'base64' );
	$mail->setFrom( $settings['from_email'], $settings['from_name'], false );
	$mail->set( 'Sender', $settings['from_email'] );
	$mail->addAddress( $message['to'] );
	if ( isset( $message['reply_to'] ) ) {
		$mail->addReplyTo( $message['reply_to'] );
	}
	$mail->set( 'Subject', $message['subject'] );
	$mail->set( 'Body', $message['text'] );
	$mail->isHTML( false );
	$mail->set( 'MessageID', tqh_mail_message_id( $settings, $row ) );
	foreach ( $message['attachments'] ?? array() as $attachment ) {
		$mail->addStringAttachment( $attachment['content'], $attachment['name'], 'base64', $attachment['type'] );
	}
	return $mail;
}

/**
 * Creates a stable trace identity without claiming SMTP/provider deduplication.
 *
 * @since 1.0.0
 * @param array $settings Authorized sender settings.
 * @param array $row Durable message or explicit test identity.
 * @return string RFC message identifier.
 */
function tqh_mail_message_id( array $settings, array $row ): string {
	$domain = substr( strrchr( $settings['from_email'], '@' ), 1 );
	return '<tqh-' . substr( hash( 'sha256', $row['dedupe_key'] ), 0, 40 ) . '@' . $domain . '>';
}

/**
 * Returns a safe transport outcome with no recipient/body/credential disclosure.
 *
 * @since 1.0.0
 * @param string $provider Actual selected transport.
 * @param string $state accepted, failed or uncertain.
 * @param string $reason Short safe reason.
 * @param bool   $retryable Optional. Known retryable rejection. Default false.
 * @param string $message_id Optional. Provider acceptance trace. Default empty.
 * @return array Actual bounded outcome.
 */
function tqh_mail_outcome( string $provider, string $state, string $reason, bool $retryable = false, string $message_id = '' ): array {
	return array(
		'provider'   => $provider,
		'state'      => $state,
		'reason'     => $reason,
		'retryable'  => $retryable,
		'message_id' => $message_id,
	);
}

/**
 * Sends one default WordPress message, preserving global mailer identity afterward.
 *
 * @since 1.0.0
 * @param array $message Validated current content.
 * @param array $settings Authorized sender settings.
 * @param array $row Actual outbox identity.
 * @return array Acceptance or explicit uncertainty, never delivery proof.
 */
function tqh_mail_wordpress( array $message, array $settings, array $row ): array {
	$used_mailer = null;
	$previous    = array();
	$configure   = static function ( $mailer ) use ( $message, $settings, $row, &$used_mailer, &$previous ): void {
		$used_mailer = $mailer;
		$previous    = array(
			'MessageID' => get_object_vars( $mailer )['MessageID'],
			'Sender'    => get_object_vars( $mailer )['Sender'],
		);
		$mailer->setFrom( $settings['from_email'], $settings['from_name'], false );
		$mailer->set( 'Sender', $settings['from_email'] );
		$mailer->set( 'MessageID', tqh_mail_message_id( $settings, $row ) );
		foreach ( $message['attachments'] as $attachment ) {
			$mailer->addStringAttachment( $attachment['content'], $attachment['name'], 'base64', $attachment['type'] );
		}
	};
	add_action( 'phpmailer_init', $configure, PHP_INT_MAX );
	try {
		$headers = array( 'From: ' . $settings['from_email'], 'Content-Type: text/plain; charset=UTF-8' );
		if ( isset( $message['reply_to'] ) ) {
			$headers[] = 'Reply-To: ' . $message['reply_to'];
		}
		$accepted = wp_mail( $message['to'], $message['subject'], $message['text'], $headers );
		return tqh_mail_outcome( 'wp_mail', $accepted ? 'accepted' : 'uncertain', $accepted ? 'local_transport_accepted' : 'local_transport_unconfirmed' );
	} catch ( Throwable $error ) {
		return tqh_mail_outcome( 'wp_mail', 'uncertain', 'local_transport_unconfirmed' );
	} finally {
		remove_action( 'phpmailer_init', $configure, PHP_INT_MAX );
		if ( null !== $used_mailer ) {
			$used_mailer->set( 'MessageID', $previous['MessageID'] );
			$used_mailer->set( 'Sender', $previous['Sender'] );
		}
	}
}

/**
 * Configures a fixed official named SMTP account with mandatory verified STARTTLS.
 *
 * @since 1.0.0
 * @param WP_PHPMailer       $mail Prepared vendor mailer.
 * @param string             $provider sendgrid or amazon_ses.
 * @param array              $config Private validated provider configuration.
 * @param TQH_Mail_SMTP|null $smtp Optional. Trusted internal test instance, never a client setting.
 * @return TQH_Mail_SMTP Tracking SMTP instance.
 */
function tqh_mail_configure_smtp( WP_PHPMailer $mail, string $provider, array $config, ?TQH_Mail_SMTP $smtp = null ): TQH_Mail_SMTP {
	$smtp = $smtp ?? new TQH_Mail_SMTP();
	$smtp->setTimeout( 10 );
	$vendor_limit          = 'Timelimit';
	$smtp->{$vendor_limit} = 15;
	$smtp->do_debug        = 0;
	$mail->setSMTPInstance( $smtp );
	$mail->isSMTP();
	$mail->set( 'Host', 'sendgrid' === $provider ? 'smtp.sendgrid.net' : 'email-smtp.' . $config['region'] . '.amazonaws.com' );
	$mail->set( 'Port', 587 );
	$mail->set( 'SMTPAuth', true );
	$mail->set( 'AuthType', 'LOGIN' );
	$mail->set( 'Username', 'sendgrid' === $provider ? 'apikey' : $config['smtp_username'] );
	$mail->set( 'Password', 'sendgrid' === $provider ? $config['api_key'] : $config['smtp_password'] );
	$mail->set( 'SMTPSecure', \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS );
	$mail->set( 'SMTPAutoTLS', false );
	$mail->set( 'SMTPKeepAlive', false );
	$mail->set( 'SMTPDebug', 0 );
	$mail->set( 'Timeout', 10 );
	$mail->set(
		'SMTPOptions',
		array(
			'ssl' => array(
				'verify_peer'       => true,
				'verify_peer_name'  => true,
				'allow_self_signed' => false,
				'crypto_method'     => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
			),
		)
	);
	return $smtp;
}

/**
 * Uses the actual PHPMailer SMTP protocol while retaining unknown DATA outcomes.
 *
 * @since 1.0.0
 * @param WP_PHPMailer       $mail Current prepared message.
 * @param string             $provider Named SMTP provider.
 * @param array              $config Private validated credentials.
 * @param bool               $connect_only Optional. Authenticate then quit without sending. Default false.
 * @param TQH_Mail_SMTP|null $smtp Optional. Trusted internal test instance. Default null creates vendor transport.
 * @return array Actual acceptance/rejection/uncertainty or connection-test result.
 */
function tqh_mail_smtp( WP_PHPMailer $mail, string $provider, array $config, bool $connect_only = false, ?TQH_Mail_SMTP $smtp = null ): array {
	$smtp = tqh_mail_configure_smtp( $mail, $provider, $config, $smtp );
	try {
		$accepted = $connect_only ? $mail->smtpConnect() : $mail->send();
		if ( $accepted || 'accepted' === $smtp->tqh_phase() ) {
			return tqh_mail_outcome( $provider, 'accepted', $connect_only ? 'smtp_authenticated_no_message' : 'smtp_accepted', false, $connect_only ? '' : $mail->getLastMessageID() );
		}
	} catch ( Throwable $error ) {
		// The SMTP phase, rather than exception text, determines safe retry behavior.
		if ( 'accepted' === $smtp->tqh_phase() ) {
			return tqh_mail_outcome( $provider, 'accepted', 'smtp_accepted', false, $mail->getLastMessageID() );
		}
	} finally {
		try {
			$mail->smtpClose();
		} catch ( Throwable $cleanup_error ) {
			// Cleanup cannot erase an established acceptance or authorize a resend.
			$smtp->close();
		}
	}
	if ( 'uncertain' === $smtp->tqh_phase() ) {
		return tqh_mail_outcome( $provider, 'uncertain', 'smtp_data_unconfirmed' );
	}
	$code = $smtp->tqh_failure_code();
	return tqh_mail_outcome( $provider, 'failed', 'smtp_rejected', 500 > $code );
}

/**
 * Encodes HTTP Basic credentials with WordPress's existing sodium compatibility API.
 *
 * @since 1.0.0
 * @param string $bytes Exact authentication bytes.
 * @return string Padded RFC 4648 encoding.
 */
function tqh_mail_base64( string $bytes ): string {
	if ( ! class_exists( 'ParagonIE_Sodium_Compat' ) ) {
		require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
	}
	return ParagonIE_Sodium_Compat::bin2base64( $bytes, ParagonIE_Sodium_Compat::BASE64_VARIANT_ORIGINAL );
}

/**
 * Submits actual MIME through Mailgun's fixed region/domain API.
 *
 * @since 1.0.0
 * @param WP_PHPMailer $mail Current authorized MIME message.
 * @param array        $config Private Mailgun configuration.
 * @param string       $recipient Exact validated recipient.
 * @param bool         $test_mode Optional. Official no-delivery test mode. Default false.
 * @return array Actual provider acceptance/rejection/uncertainty.
 */
function tqh_mail_mailgun( WP_PHPMailer $mail, array $config, string $recipient, bool $test_mode = false ): array {
	if ( ! $mail->preSend() ) {
		return tqh_mail_outcome( 'mailgun', 'failed', 'mime_invalid' );
	}
	$mime = $mail->getSentMIMEMessage();
	do {
		$boundary = 'tqh-mail-' . wp_generate_uuid4();
	} while ( str_contains( $mime, $boundary ) );
	$fields = array(
		'to'                => $recipient,
		'o:tracking'        => 'no',
		'o:tracking-clicks' => 'no',
		'o:tracking-opens'  => 'no',
	);
	if ( $test_mode ) {
		$fields['o:testmode'] = 'yes';
	}
	$body = '';
	foreach ( $fields as $name => $value ) {
		$body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
	}
	$body    .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"message\"; filename=\"notification.eml\"\r\nContent-Type: message/rfc822\r\n\r\n" . $mime . "\r\n--" . $boundary . "--\r\n";
	$base     = 'eu' === $config['region'] ? 'https://api.eu.mailgun.net' : 'https://api.mailgun.net';
	$response = wp_remote_post(
		$base . '/v3/' . rawurlencode( $config['domain'] ) . '/messages.mime',
		array(
			'timeout'             => 20,
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => 65536,
			'headers'             => array(
				'Authorization' => 'Basic ' . tqh_mail_base64( 'api:' . $config['api_key'] ),
				'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
			),
			'body'                => $body,
		)
	);
	if ( is_wp_error( $response ) ) {
		return tqh_mail_outcome( 'mailgun', 'uncertain', 'api_acceptance_unconfirmed' );
	}
	$code = wp_remote_retrieve_response_code( $response );
	if ( 200 === $code ) {
		$result = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( is_array( $result ) && is_string( $result['id'] ?? null ) && '' !== $result['id'] && 998 >= strlen( $result['id'] ) ) {
			return tqh_mail_outcome( 'mailgun', 'accepted', $test_mode ? 'api_test_mode_accepted' : 'api_queued', false, $result['id'] );
		}
		return tqh_mail_outcome( 'mailgun', 'uncertain', 'api_response_unconfirmed' );
	}
	if ( 400 > $code || 500 <= $code || in_array( $code, array( 408, 409 ), true ) ) {
		return tqh_mail_outcome( 'mailgun', 'uncertain', 'api_acceptance_unconfirmed' );
	}
	return tqh_mail_outcome( 'mailgun', 'failed', 'api_rejected', 429 === $code );
}

/**
 * Delivers only a current validated email using the explicitly selected transport.
 *
 * @since 1.0.0
 * @param array $message Current resolver output.
 * @param array $row Actual durable outbox identity.
 * @return array Real transport outcome, not mailbox delivery evidence.
 */
function tqh_mail_send( array $message, array $row ): array {
	$message  = tqh_notifications_validate_message( $message );
	$settings = tqh_notifications_settings();
	if ( is_wp_error( $message ) || is_wp_error( $settings ) ) {
		return tqh_mail_outcome( 'wp_mail', 'failed', 'message_or_sender_invalid' );
	}
	$provider = $settings['transport'];
	if ( 'wp_mail' === $provider ) {
		return tqh_mail_wordpress( $message, $settings, $row );
	}
	$config = tqh_mail_config( $provider );
	if ( is_wp_error( $config ) ) {
		return tqh_mail_outcome( $provider, 'failed', 'provider_setup_required' );
	}
	try {
		$mail = tqh_mail_message( $message, $settings, $row );
		return 'mailgun' === $provider ? tqh_mail_mailgun( $mail, $config, $message['to'] ) : tqh_mail_smtp( $mail, $provider, $config );
	} catch ( Throwable $error ) {
		return tqh_mail_outcome( $provider, 'uncertain', 'transport_unconfirmed' );
	}
}

/**
 * Explicitly tests saved account authentication without recipient delivery.
 *
 * @since 1.0.0
 * @param string    $provider Actual selected provider.
 * @param TQH_Actor $actor Current authorized settings operator.
 * @param string    $key Stable explicit test request identity.
 * @return array|WP_Error Completed connection test or safe failure.
 */
function tqh_mail_test_connection( string $provider, TQH_Actor $actor, string $key ) {
	if ( ! $actor->tqh_can( 'tqh_manage_settings' ) ) {
		return tqh_notifications_error( 'test_access' );
	}
	$config   = tqh_mail_config( $provider, true );
	$settings = tqh_notifications_settings();
	if ( is_wp_error( $config ) || is_wp_error( $settings ) ) {
		return tqh_notifications_error( 'test_setup' );
	}
	$fingerprint = tqh_mail_fingerprint( $provider, $config );
	$prior       = get_option( 'tqh_mail_test_' . $provider, array() );
	if ( is_array( $prior ) && ( $prior['key'] ?? '' ) === $key ) {
		return ( $prior['fingerprint'] ?? '' ) === $fingerprint && 'verified' === ( $prior['state'] ?? '' ) ? array(
			'status' => 'complete',
			'scope'  => 'connection_only',
		) : tqh_notifications_error( 'test_previous_result' );
	}
	$message = array(
		'to'          => $settings['from_email'],
		'subject'     => TQH_Guarded_Messages::tqh_get( 'TorqueHarbor connection test', 'torqueharbor' ),
		'text'        => TQH_Guarded_Messages::tqh_get( 'This is a provider test-mode connectivity check. No recipient delivery is requested.', 'torqueharbor' ),
		'attachments' => array(),
	);
	try {
		$mail    = tqh_mail_message( $message, $settings, array( 'dedupe_key' => 'connection-test:' . $key ) );
		$outcome = 'mailgun' === $provider ? tqh_mail_mailgun( $mail, $config, $message['to'], true ) : tqh_mail_smtp( $mail, $provider, $config, true );
	} catch ( Throwable $error ) {
		$outcome = tqh_mail_outcome( $provider, 'uncertain', 'connection_unconfirmed' );
	}
	$accepted = 'accepted' === $outcome['state'];
	$proof    = array(
		'fingerprint' => $fingerprint,
		'key'         => $key,
		'state'       => $accepted ? 'verified' : 'failed',
		'at'          => gmdate( 'Y-m-d H:i:s' ),
		'scope'       => 'connection_only',
	);
	if ( ! update_option( 'tqh_mail_test_' . $provider, $proof, false ) && get_option( 'tqh_mail_test_' . $provider ) !== $proof ) {
		return tqh_notifications_error( 'test_receipt' );
	}
	return $accepted ? array(
		'status'                      => 'complete',
		'scope'                       => 'connection_only',
		'recipient_delivery_verified' => false,
	) : tqh_notifications_error( 'test_failed' );
}
