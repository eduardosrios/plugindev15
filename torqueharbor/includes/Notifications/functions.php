<?php
/**
 * Trusted notification event registration and bounded message validation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates a safe notification error without message bodies or credentials.
 *
 * @since 1.0.0
 * @param string $code Safe internal reason.
 * @param bool   $retryable Optional. Whether a known failure permits retry. Default false.
 * @return WP_Error Generic notification failure.
 */
function tqh_notifications_error( string $code, bool $retryable = false ): WP_Error {
	return new WP_Error( 'tqh_notification_' . $code, TQH_Guarded_Messages::tqh_get( 'The notification could not be completed. Review its current status before retrying.', 'torqueharbor' ), array( 'retryable' => $retryable ) );
}

/**
 * Registers fixed trusted current-state and optional channel delivery callbacks.
 *
 * @since 1.0.0
 * @param string        $event Explicit domain event name.
 * @param callable      $resolve Pure resolver receiving a read unit and payload.
 * @param callable|null $deliver Optional. Actual selected channel transport. Default null uses email.
 * @return true|WP_Error Registration result.
 */
function tqh_notifications_register_event( string $event, callable $resolve, ?callable $deliver = null ) {
	return TQH_Notifications::tqh_register_event( $event, $resolve, $deliver );
}

/**
 * Enqueues one recipient/event/version intent within the caller's guarded command.
 *
 * @since 1.0.0
 * @param TQH_Unit_Of_Work $unit Existing guarded domain transaction.
 * @param string           $event Registered actual domain event.
 * @param array            $payload Stable identifiers/version, never a callback.
 * @param string           $dedupe_key Stable recipient/event/version identity.
 * @param string|null      $available_at Optional. Actual UTC due time. Default null is immediate.
 * @return int Durable outbox identity.
 */
function tqh_notifications_enqueue( TQH_Unit_Of_Work $unit, string $event, array $payload, string $dedupe_key, ?string $available_at = null ): int {
	TQH_Data::tqh_require( TQH_Notifications::tqh_has_event( $event ) );
	return $unit->tqh_enqueue( $event, $payload, $dedupe_key, $available_at );
}

/**
 * Checks strict UTC timestamps without filters or implicit date normalization.
 *
 * @since 1.0.0
 * @param mixed $value Candidate timestamp.
 * @return bool Whether the exact timestamp is valid.
 */
function tqh_notifications_is_date( $value ): bool {
	if ( ! is_string( $value ) ) {
		return false;
	}
	$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
	return false !== $date && $date->format( 'Y-m-d H:i:s' ) === $value;
}

/**
 * Validates a single current recipient and bounded in-memory email content.
 *
 * @since 1.0.0
 * @param array $message Trusted resolver output, validated before transport.
 * @return array|WP_Error Exact validated message or safe failure.
 */
function tqh_notifications_validate_message( array $message ) {
	if ( array_diff( array_keys( $message ), array( 'to', 'subject', 'text', 'reply_to', 'attachments' ) ) ) {
		return tqh_notifications_error( 'message' );
	}
	foreach ( array( 'to', 'subject', 'text' ) as $key ) {
		if ( ! isset( $message[ $key ] ) || ! is_string( $message[ $key ] ) || '' === trim( $message[ $key ] ) ) {
			return tqh_notifications_error( 'message' );
		}
	}
	if ( 254 < strlen( $message['to'] ) || ! TQH_Guarded_Text::tqh_email( $message['to'] ) || preg_match( '/[\x00-\x20\x7F]/', $message['to'] ) || 250 < mb_strlen( $message['subject'] ) || preg_match( '/[\x00-\x1F\x7F]/', $message['subject'] ) || 65536 < strlen( $message['text'] ) || str_contains( $message['text'], "\0" ) ) {
		return tqh_notifications_error( 'message' );
	}
	if ( isset( $message['reply_to'] ) && ( ! is_string( $message['reply_to'] ) || 254 < strlen( $message['reply_to'] ) || ! TQH_Guarded_Text::tqh_email( $message['reply_to'] ) || preg_match( '/[\x00-\x20\x7F]/', $message['reply_to'] ) ) ) {
		return tqh_notifications_error( 'reply_to' );
	}
	$message['attachments'] = $message['attachments'] ?? array();
	if ( ! is_array( $message['attachments'] ) || 3 < count( $message['attachments'] ) ) {
		return tqh_notifications_error( 'attachments' );
	}
	$bytes = 0;
	foreach ( $message['attachments'] as $attachment ) {
		if ( ! is_array( $attachment ) || array_diff( array_keys( $attachment ), array( 'name', 'type', 'content' ) ) || ! is_string( $attachment['name'] ?? null ) || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,99}$/D', $attachment['name'] ) || ! in_array( $attachment['type'] ?? null, array( 'text/calendar', 'application/pdf' ), true ) || ! is_string( $attachment['content'] ?? null ) || '' === $attachment['content'] ) {
			return tqh_notifications_error( 'attachments' );
		}
		$bytes += strlen( $attachment['content'] );
		if ( 2097152 < $bytes ) {
			return tqh_notifications_error( 'attachments' );
		}
	}
	return $message;
}
