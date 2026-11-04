<?php
/**
 * Fixed local payment preparation and real outside-unit transport execution.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reuses actual provider operations without accepting fabricated payment facts.
 *
 * @since 1.0.0
 */
final class TQH_API_Payments {

	/**
	 * Prepares real configuration or runs one existing scoped payment operation.
	 *
	 * Source tokens are transient-only and refused for MCP actors. Hosted return
	 * destinations must stay within this exact installation. Provider facts are
	 * authenticated by the existing payment engine, never by this API payload.
	 *
	 * @since 1.0.0
	 * @param string    $operation Fixed prepare, prepare_action or payments.run.
	 * @param array     $payload Typed actual domain input, with transient token only for REST.
	 * @param TQH_Actor $actor Actual scoped API actor.
	 * @param string    $key Stable exact prepare intent; run retains the persisted operation identity.
	 * @return array|WP_Error Actual preparation/transport result or refusal.
	 */
	public static function tqh_write( string $operation, #[SensitiveParameter] array $payload, TQH_Actor $actor, string $key ): array|WP_Error {
		try {
			TQH_Data::tqh_require( 'api' === $actor->tqh_kind() && in_array( $operation, array( 'finance.online.prepare', 'finance.online.prepare_action', 'payments.run' ), true ) );
			$run = 'payments.run' === $operation;
			if ( $run ) {
				TQH_API_Values::tqh_shape( $payload, array( 'operation_id', 'return_url' ), array( 'cancel_url', 'source_token' ) );
			}
			$context = tqh_plugin()->tqh_records()->tqh_snapshot(
				static function ( TQH_Unit_Of_Work $unit ) use ( $operation, $payload, $actor ): array {
					TQH_API_Credentials::tqh_guard( $unit, $actor, $operation );
					if ( 'finance.online.prepare' === $operation ) {
						TQH_Data::tqh_require( is_string( $payload['provider'] ?? null ) );
						return array( 'provider' => $payload['provider'] );
					}
					$row = TQH_API_Values::tqh_record( $unit, 'payment_operation', TQH_API_Values::tqh_integer( $payload['operation_id'] ?? null, 1 ) );
					TQH_Finance::tqh_access( $unit, $row['parent_id'], $actor );
					return array( 'provider' => $row['data']['provider'] );
				}
			);
			if ( $context instanceof WP_Error ) {
				return $context;
			}
			TQH_Data::tqh_require( in_array( $context['provider'], array( 'stripe', 'paypal', 'authorize_net', 'square' ), true ) );
			$config = TQH_Payment_Operations::tqh_configure( $context['provider'] );
			if ( $config instanceof WP_Error ) {
				return $config;
			}
			if ( ! $run ) {
				return tqh_plugin()->tqh_commands()->tqh_execute( $operation, $payload, $actor, $key );
			}
			$transient = array(
				'return_url' => self::tqh_return_url( $payload['return_url'] ),
				'cancel_url' => self::tqh_return_url( $payload['cancel_url'] ?? $payload['return_url'] ),
			);
			if ( isset( $payload['source_token'] ) ) {
				TQH_Data::tqh_require( ! str_ends_with( $actor->tqh_context()['credential'], '.mcp' ) && 'square' === $context['provider'] && is_string( $payload['source_token'] ) && 0 < strlen( $payload['source_token'] ) && 2048 >= strlen( $payload['source_token'] ) && ! preg_match( '/[\x00-\x20\x7F]/', $payload['source_token'] ) );
				$transient['source_token'] = $payload['source_token'];
			}
			return TQH_Payment_Operations::tqh_run( $payload['operation_id'], $actor, $transient );
		} catch ( TQH_Domain_Exception $error ) {
			return $error->tqh_error();
		}
	}

	/**
	 * Validates the actual same-origin installation path without accepting traversal.
	 *
	 * @since 1.0.0
	 * @param mixed $url Actual submitted hosted return/cancel destination.
	 * @return string Validated exact local installation URL.
	 */
	private static function tqh_return_url( mixed $url ): string {
		TQH_Data::tqh_require( is_string( $url ) && 4096 >= strlen( $url ) && ! preg_match( '/[\x00-\x20\x7F\\\\]/', $url ) );
		$actual = wp_parse_url( $url );
		$home   = wp_parse_url( home_url( '/' ) );
		TQH_Data::tqh_require( is_array( $actual ) && is_array( $home ) && ! isset( $actual['user'] ) && ! isset( $actual['pass'] ) && ( $actual['scheme'] ?? '' ) === $home['scheme'] && ( $actual['host'] ?? '' ) === $home['host'] && ( $actual['port'] ?? null ) === ( $home['port'] ?? null ) );
		$path = rawurldecode( $actual['path'] ?? '/' );
		TQH_Data::tqh_require( ! str_contains( $path, '\\' ) && ! preg_match( '#(?:^|/)\.{1,2}(?:/|$)#', $path ) && str_starts_with( $path, $home['path'] ?? '/' ) );
		return $url;
	}
}
