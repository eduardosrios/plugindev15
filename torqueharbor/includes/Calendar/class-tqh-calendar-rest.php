<?php
/**
 * Protected individual calendar data and revocable raw ICS subscriptions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Serves actual calendar bytes with no caching or referrer disclosure.
 *
 * @since 1.0.0
 */
final class TQH_Calendar_REST {

	/**
	 * Registers only fixed calendar routes.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_register(): void {
		register_rest_route(
			'torqueharbor/v1',
			'/calendar/feed/(?P<public>[a-f0-9]{32})/(?P<secret>[a-f0-9]{64})',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'tqh_feed' ),
			)
		);
		register_rest_route(
			'torqueharbor/v1',
			'/calendar/individual',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'tqh_permission' ),
				'callback'            => array( __CLASS__, 'tqh_individual' ),
			)
		);
	}

	/**
	 * Requires the actual same-origin public session and CSRF protection.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual current request.
	 * @return bool|WP_Error Actual session permission or refusal.
	 */
	public static function tqh_permission( WP_REST_Request $request ): bool|WP_Error {
		return class_exists( 'TQH_Public_Session' ) ? TQH_Public_Session::tqh_permission( $request ) : new WP_Error( 'tqh_calendar_session', __( 'The protected customer session is unavailable.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Supplies individual authorized ICS and optional exact-data QR bytes.
	 *
	 * @since 1.0.0
	 * @param string    $type Actual booking, assessment_request or rental.
	 * @param int       $id Actual current target.
	 * @param TQH_Actor $actor Actual protected current actor.
	 * @return array|WP_Error Actual ICS/QR projection or refusal.
	 */
	public static function tqh_bundle( string $type, int $id, TQH_Actor $actor ): array|WP_Error {
		$result = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $type, $id, $actor ): array {
				$policy = TQH_Protocol_Policy::tqh_current( $unit )['data'];
				TQH_Data::tqh_require( $policy['calendar_enabled'] && in_array( $type, array( 'booking', 'assessment_request', 'rental' ), true ) );
				$row = 'rental' === $type ? TQH_Rentals::tqh_access( $unit, $id, $actor ) : TQH_Bookings::tqh_access( $unit, $type, $id, $actor );
				TQH_Data::tqh_require( is_string( $row['start_at'] ) && is_string( $row['end_at'] ) && $row['start_at'] < $row['end_at'] );
				return array(
					'event'      => TQH_Calendar::tqh_event( $unit, $row ),
					'qr_enabled' => $policy['qr_enabled'],
				);
			}
		);
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		$ics = TQH_ICalendar::tqh_write( array( $result['event'] ) );
		try {
			return array(
				'name'          => 'torqueharbor-' . $type . '-' . $id . '.ics',
				'type'          => 'text/calendar',
				'content'       => $ics,
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Transport of generated local PNG bytes in JSON, never executable data.
				'qr_png_base64' => $result['qr_enabled'] ? base64_encode( TQH_ICalendar::tqh_qr( $ics ) ) : null,
			);
		} catch ( Throwable $error ) {
			return new WP_Error( 'tqh_calendar_qr', __( 'The local appointment QR could not be generated.', 'torqueharbor' ) );
		}
	}

	/**
	 * Returns individual bytes to the protected owner completion/Portal consumer.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual protected session request.
	 * @return WP_REST_Response|WP_Error Authorized individual payload or refusal.
	 */
	public static function tqh_individual( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$input = $request->get_json_params();
		if ( ! is_array( $input ) || 2 !== count( $input ) || array_diff( array( 'type', 'id' ), array_keys( $input ) ) || ! is_string( $input['type'] ) || ! is_int( $input['id'] ) || 0 >= $input['id'] ) {
			return new WP_Error( 'tqh_calendar_input', __( 'Choose an actual appointment or rental.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$result = self::tqh_bundle( $input['type'], $input['id'], TQH_Public_Session::tqh_actor() );
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		$response = new WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Fetches the actual current revocable subscription.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual strict path-bound token request.
	 * @return WP_REST_Response|WP_Error Actual ICS response envelope or refusal.
	 */
	public static function tqh_feed( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = TQH_Calendar_Feeds::tqh_fetch( $request['public'], $request['secret'] );
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		$response = new WP_REST_Response( array( 'content' => $result ) );
		$response->header( 'Content-Type', 'text/calendar; charset=UTF-8' );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		return $response;
	}

	/**
	 * Emits validated calendar bytes rather than JSON-encoding the subscription.
	 *
	 * @since 1.0.0
	 * @param bool             $served Whether another handler already served the response.
	 * @param WP_HTTP_Response $response Actual current REST response.
	 * @param WP_REST_Request  $request Actual current REST request.
	 * @return bool Whether the exact ICS response was served.
	 */
	public static function tqh_serve( bool $served, WP_HTTP_Response $response, WP_REST_Request $request ): bool {
		if ( $served || 1 !== preg_match( '#^/torqueharbor/v1/calendar/feed/[a-f0-9]{32}/[a-f0-9]{64}$#D', $request->get_route() ) || 200 !== $response->get_status() ) {
			return $served;
		}
		$data = $response->get_data();
		if ( is_array( $data ) && is_string( $data['content'] ?? null ) && str_starts_with( $data['content'], "BEGIN:VCALENDAR\r\n" ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Exact validated ICS bytes must retain RFC escaping and CRLF.
			echo $data['content'];
			return true;
		}
		return false;
	}

	/**
	 * Serves an actual manager/owner native nonce-protected individual file.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_native_download(): void {
		check_admin_referer( 'tqh_calendar_download' );
		$type   = isset( $_GET['type'] ) && is_string( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$raw_id = isset( $_GET['id'] ) && is_string( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		$id     = 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', $raw_id ) ? (int) $raw_id : 0;
		$result = self::tqh_bundle( $type, $id, TQH_Actor::tqh_current_user() );
		if ( $result instanceof WP_Error ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 403 ) );
		}
		$qr = isset( $_GET['format'] ) && 'qr' === $_GET['format'];
		if ( $qr && null === $result['qr_png_base64'] ) {
			wp_die( esc_html__( 'Appointment QR is switched off.', 'torqueharbor' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: ' . ( $qr ? 'image/png' : 'text/calendar; charset=UTF-8' ) );
		header( 'Content-Disposition: attachment; filename="' . ( $qr ? 'torqueharbor-appointment.png' : $result['name'] ) . '"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Authorized local ICS or generated PNG bytes, never HTML or executable content.
		echo $qr ? base64_decode( $result['qr_png_base64'], true ) : $result['content'];
		exit;
	}
}
