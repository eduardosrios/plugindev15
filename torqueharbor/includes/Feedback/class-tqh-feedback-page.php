<?php
/**
 * Private same-origin feedback page and fixed protected HTTP operations.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Collects a real rating without exposing an arbitrary public command dispatcher.
 *
 * @since 1.0.0
 */
final class TQH_Feedback_Page {
	/**
	 * Registers the local page and actual session-protected REST boundaries.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'admin_post_tqh_feedback', array( __CLASS__, 'tqh_page' ) );
		add_action( 'admin_post_nopriv_tqh_feedback', array( __CLASS__, 'tqh_page' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'tqh_routes' ) );
	}

	/**
	 * Registers only actual feedback read/submit actions under Public session CSRF.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_routes(): void {
		foreach ( array( 'read', 'submit' ) as $action ) {
			register_rest_route(
				'torqueharbor/v1',
				'/feedback/' . $action,
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'TQH_Public_Session', 'tqh_permission' ),
					'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response => self::tqh_request( $action, $request ),
				)
			);
		}
	}

	/**
	 * Rechecks bounded typed JSON before invoking one fixed domain method.
	 *
	 * @since 1.0.0
	 * @param string          $action Fixed registered read/submit.
	 * @param WP_REST_Request $request Actual CSRF/session-authorized request.
	 * @return WP_REST_Response Private result with truthful retry metadata.
	 */
	public static function tqh_request( string $action, WP_REST_Request $request ): WP_REST_Response {
		try {
			TQH_Data::tqh_require( in_array( $action, array( 'read', 'submit' ), true ) && $request->is_json_content_type() && 12000 >= strlen( $request->get_body() ) );
			$body = $request->get_json_params();
			TQH_Data::tqh_require( is_array( $body ) );
			$keys = 'read' === $action ? array( 'id', 'token' ) : array( 'id', 'token', 'rating', 'comment', 'key' );
			TQH_Discount_Values::tqh_shape( $body, $keys );
			TQH_Discount_Values::tqh_int( $body['id'], 1, PHP_INT_MAX );
			TQH_Data::tqh_require( is_string( $body['token'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $body['token'] ) );
			if ( 'read' === $action ) {
				return self::tqh_reply( TQH_Feedback::tqh_read( $body['id'], $body['token'] ) );
			}
			TQH_Data::tqh_require( is_string( $body['key'] ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $body['key'] ) );
			$key = $body['key'];
			unset( $body['key'] );
			return self::tqh_reply( tqh_plugin()->tqh_commands()->tqh_execute( 'feedback.submit', $body, TQH_Public_Session::tqh_actor(), $key ) );
		} catch ( TQH_Domain_Exception $failure ) {
			return self::tqh_reply( $failure->tqh_error() );
		}
	}

	/**
	 * Preserves uncertainty without returning arbitrary private error data.
	 *
	 * @since 1.0.0
	 * @param array|WP_Error $result Actual current domain result.
	 * @return WP_REST_Response Private minimal result.
	 */
	public static function tqh_reply( array|WP_Error $result ): WP_REST_Response {
		$status = 200;
		$body   = array( 'data' => $result );
		if ( is_wp_error( $result ) ) {
			$details = $result->get_error_data();
			$details = is_array( $details ) ? $details : array();
			$status  = is_int( $details['status'] ?? null ) && 400 <= $details['status'] && 599 >= $details['status'] ? $details['status'] : 400;
			$body    = array(
				'error' => array_merge(
					array(
						'code'    => $result->get_error_code(),
						'message' => $result->get_error_message(),
					),
					array_intersect_key(
						$details,
						array(
							'committed'      => true,
							'retry_same_key' => true,
							'uncertain'      => true,
						)
					)
				),
			);
		}
		$response = new WP_REST_Response( $body, $status );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		return $response;
	}

	/**
	 * Renders only an empty protected form; customer facts load after session proof.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_page(): void {
		try {
			$id    = TQH_Catalog_Form::tqh_integer( TQH_Discount_Admin::tqh_input( 'id', INPUT_GET ) );
			$token = TQH_Discount_Admin::tqh_input( 'token', INPUT_GET );
			TQH_Data::tqh_require( 0 < $id && 1 === preg_match( '/^[a-f0-9]{64}$/D', $token ) );
			nocache_headers();
			header( 'Referrer-Policy: no-referrer' );
			header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
			wp_enqueue_style( 'tqh-feedback', TQH_URL . 'assets/css/feedback/feedback.css', array(), TQH_VERSION );
			wp_enqueue_script( 'tqh-feedback', TQH_URL . 'assets/js/feedback/feedback.js', array( 'wp-i18n' ), TQH_VERSION, true );
			wp_set_script_translations( 'tqh-feedback', 'torqueharbor' );
			echo '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>' . esc_html__( 'Visit feedback', 'torqueharbor' ) . '</title>';
			wp_head();
			echo '</head><body><main class="tqh-feedback" data-tqh-feedback data-id="' . esc_attr( (string) $id ) . '" data-token="' . esc_attr( $token ) . '" data-api="' . esc_url( rest_url( 'torqueharbor/v1/feedback/' ) ) . '" data-session="' . esc_url( rest_url( 'torqueharbor/v1/public/session' ) ) . '"><h1>' . esc_html__( 'How was your visit?', 'torqueharbor' ) . '</h1><p data-tqh-feedback-status role="status" aria-live="polite">' . esc_html__( 'Opening your private feedback request…', 'torqueharbor' ) . '</p><form hidden><fieldset><legend>' . esc_html__( 'Rate your completed visit', 'torqueharbor' ) . '</legend><label for="tqh-feedback-rating">' . esc_html__( 'Rating', 'torqueharbor' ) . '</label><select id="tqh-feedback-rating" name="rating" required><option value="">' . esc_html__( 'Choose a rating', 'torqueharbor' ) . '</option>';
			for ( $rating = 1; $rating <= 5; ++$rating ) {
				echo '<option value="' . esc_attr( (string) $rating ) . '">' . esc_html( (string) $rating ) . ' / 5</option>';
			}
			echo '</select><label for="tqh-feedback-comment">' . esc_html__( 'Comments, optional', 'torqueharbor' ) . '</label><textarea id="tqh-feedback-comment" name="comment" rows="5" maxlength="2000"></textarea><p>' . esc_html__( 'Comments must fit within 2,000 UTF-8 bytes. Submitted feedback cannot be replaced through this link.', 'torqueharbor' ) . '</p><button type="submit">' . esc_html__( 'Submit feedback', 'torqueharbor' ) . '</button></fieldset></form><div data-tqh-feedback-saved></div><noscript><p>' . esc_html__( 'Enable JavaScript to open this session-protected feedback form.', 'torqueharbor' ) . '</p></noscript></main>';
			wp_footer();
			echo '</body></html>';
			exit;
		} catch ( TQH_Domain_Exception $failure ) {
			wp_die( esc_html( $failure->getMessage() ) );
		}
	}
}
