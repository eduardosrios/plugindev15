<?php
/**
 * Trusted domain notification registration and current channel consent validation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads current explicit transactional consent without invoking hooks inside a snapshot.
 *
 * @since 1.0.0
 * @param TQH_Unit_Of_Work $unit Current consistent read unit.
 * @param int              $customer_id Explicit customer profile.
 * @param string           $channel sms or whatsapp.
 * @param string           $destination Exact current E.164 phone.
 * @return bool Whether actual active current details have this explicit grant.
 */
function tqh_messaging_has_consent( TQH_Unit_Of_Work $unit, int $customer_id, string $channel, string $destination ): bool {
	$customer = $unit->tqh_get_record( 'customer', $customer_id );
	$consent  = $customer['data']['messaging_consent'][ $channel ] ?? array();
	return in_array( $channel, array( 'sms', 'whatsapp' ), true ) && tqh_messaging_is_phone( $destination ) && null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] && ( $customer['data']['phone'] ?? null ) === $destination && true === ( $consent['granted'] ?? false ) && ( $consent['destination'] ?? null ) === $destination;
}

/**
 * Registers an actual domain resolver with mandatory current customer consent checks.
 *
 * @since 1.0.0
 * @param string   $event Fixed actual domain event name.
 * @param callable $resolve Pure actual current-domain resolver.
 * @return true|WP_Error Actual D13 registry result.
 */
function tqh_messaging_register_event( string $event, callable $resolve ) {
	return tqh_notifications_register_event(
		$event,
		static function ( TQH_Unit_Of_Work $unit, array $payload ) use ( $resolve ): array {
			$result = $resolve( $unit, $payload );
			if ( 'ready' !== ( $result['outcome'] ?? null ) ) {
				return $result; }
			$message  = $result['message'] ?? array();
			$provider = $message['provider'] ?? '';
			if ( ! in_array( $provider, array( 'twilio', 'vonage', 'whatsapp', 'telegram' ), true ) || ( 'telegram' !== $provider && ( ! is_int( $message['customer_id'] ?? null ) || ! is_string( $message['to'] ?? null ) || ! tqh_messaging_has_consent( $unit, $message['customer_id'], 'whatsapp' === $provider ? 'whatsapp' : 'sms', $message['to'] ) ) ) || ( 'telegram' === $provider && true !== ( $message['staff_alert'] ?? false ) ) ) {
				return array(
					'outcome' => 'suppressed',
					'reason'  => 'consent_or_destination',
				); }
			return $result;
		},
		array( 'TQH_Messaging', 'tqh_send' )
	);
}

/**
 * Validates exact bounded current content against the selected account destination.
 *
 * @since 1.0.0
 * @param array $message Trusted current domain message.
 * @param array $config Actual enabled provider settings.
 * @return bool Whether the exact provider payload is safe and selected.
 */
function tqh_messaging_valid_message( array $message, array $config ): bool {
	if ( array_diff( array_keys( $message ), array( 'provider', 'to', 'text', 'customer_id', 'template_kind', 'parameters', 'staff_alert', 'auto_reply_id', 'auto_reply_revision' ) ) || ! is_string( $message['to'] ?? null ) ) {
		return false; }
	$provider = $message['provider'];
	if ( ( isset( $message['auto_reply_id'] ) || isset( $message['auto_reply_revision'] ) ) && ( 'whatsapp' !== $provider || ! is_int( $message['auto_reply_id'] ?? null ) || 0 >= $message['auto_reply_id'] || ! is_int( $message['auto_reply_revision'] ?? null ) || 0 >= $message['auto_reply_revision'] ) ) {
		return false;
	}
	if ( 'telegram' === $provider ) {
		if ( empty( $config['staff_destination'] ) || $message['to'] !== $config['chat_id'] || true !== ( $message['staff_alert'] ?? false ) ) {
			return false; }
	} elseif ( ! tqh_messaging_is_phone( $message['to'] ) ) {
		return false; }
	if ( 'whatsapp' === $provider && ! isset( $message['auto_reply_id'] ) ) {
		if ( ! in_array( $message['template_kind'] ?? null, array( 'booking', 'maintenance', 'pickup', 'return' ), true ) || ! is_array( $message['parameters'] ?? null ) || 10 < count( $message['parameters'] ) ) {
			return false; }
		foreach ( $message['parameters'] as $text ) {
			if ( ! is_string( $text ) || '' === trim( $text ) || 1024 < mb_strlen( $text ) || preg_match( '/[\x00-\x1f\x7f]/', $text ) ) {
				return false; }
		}
		return true;
	}
	return is_string( $message['text'] ?? null ) && '' !== trim( $message['text'] ) && ( 'telegram' === $provider ? 4096 : 600 ) >= mb_strlen( $message['text'] ) && ! str_contains( $message['text'], "\0" );
}
