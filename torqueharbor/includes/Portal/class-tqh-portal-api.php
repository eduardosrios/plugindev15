<?php
/**
 * Session-bound private portal routes and fixed domain actions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reuses current domain authorities without exposing a generic command endpoint.
 *
 * @since 1.0.0
 */
final class TQH_Portal_API {

	/**
	 * Registers only protected POST reads and fixed actions.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register(): void {
		foreach ( array( 'read', 'action', 'file' ) as $operation ) {
			register_rest_route(
				'torqueharbor/v1',
				'/portal/' . $operation,
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'TQH_Public_Session', 'tqh_permission' ),
					'callback'            => array( __CLASS__, 'tqh_' . $operation ),
				)
			);
		}
	}

	/**
	 * Delivers bytes only through the actual verified enclosing account or guest.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual session-authorized download.
	 * @return WP_REST_Response Safe failure; successful binary delivery exits natively.
	 */
	public static function tqh_file( WP_REST_Request $request ): WP_REST_Response {
		try {
			$body = self::tqh_body( $request );
			TQH_Access::tqh_shape( $body, array( 'id' ) );
			TQH_Data::tqh_require( is_int( $body['id'] ) && 0 < $body['id'] );
			return self::tqh_reply( TQH_Private_Files::tqh_download_for_actor( $body['id'], TQH_Public_Session::tqh_actor() ) );
		} catch ( TQH_Domain_Exception $failure ) {
			return self::tqh_reply( $failure->tqh_error() );
		} catch ( JsonException $failure ) {
			return self::tqh_reply( new WP_Error( 'tqh_portal_json', __( 'Choose a valid protected file.', 'torqueharbor' ) ) );
		}
	}

	/**
	 * Reads a bounded JSON object without accepting arbitrary paths or callbacks.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual session-authorized request.
	 * @return array Exact object or a domain exception handled at this HTTP boundary.
	 */
	private static function tqh_body( WP_REST_Request $request ): array {
		TQH_Data::tqh_require( 131072 >= strlen( $request->get_body() ) );
		$body = json_decode( $request->get_body(), true, 32, JSON_THROW_ON_ERROR );
		TQH_Data::tqh_require( is_array( $body ) && ! array_is_list( $body ) );
		return $body;
	}

	/**
	 * Prevents personalized successes and failures from entering shared caches.
	 *
	 * @since 1.0.0
	 * @param array|WP_Error $result Current safe result or domain failure.
	 * @return WP_REST_Response Private response with a truthful HTTP status.
	 */
	public static function tqh_reply( array|WP_Error $result ): WP_REST_Response {
		$status = 200;
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : 400;
			$status = 400 <= $status && 600 > $status ? $status : 400;
			$error  = array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
			);
			if ( is_array( $data ) ) {
				foreach ( array( 'retry_same_key', 'committed', 'uncertain' ) as $key ) {
					if ( array_key_exists( $key, $data ) && ( is_bool( $data[ $key ] ) || 'unknown' === $data[ $key ] ) ) {
						$error[ $key ] = $data[ $key ];
					}
				}
			}
			$result = array( 'error' => $error );
		}
		$response = new WP_REST_Response( $result, $status );
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'Vary', 'Cookie, X-WP-Nonce, X-TQH-CSRF' );
		$response->header( 'X-Robots-Tag', 'noindex, nofollow' );
		return $response;
	}

	/**
	 * Returns the current owner page and its native HTML fragment.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual session-authorized read.
	 * @return WP_REST_Response Safe private page or validation failure.
	 */
	public static function tqh_read( WP_REST_Request $request ): WP_REST_Response {
		try {
			$body = self::tqh_body( $request );
			TQH_Access::tqh_shape( $body, array( 'section' ), array( 'filters', 'limit', 'offset' ) );
			TQH_Data::tqh_require( is_string( $body['section'] ) && is_array( $body['filters'] ?? array() ) && is_int( $body['limit'] ?? 20 ) && is_int( $body['offset'] ?? 0 ) );
			$actor  = TQH_Public_Session::tqh_actor();
			$result = TQH_Portal_Model::tqh_read( $body['section'], $body['filters'] ?? array(), $actor, $body['limit'] ?? 20, $body['offset'] ?? 0 );
			if ( ! is_wp_error( $result ) ) {
				$result['html'] = TQH_Portal_View::tqh_render( $result, $actor );
			}
			return self::tqh_reply( $result );
		} catch ( TQH_Domain_Exception $failure ) {
			return self::tqh_reply( $failure->tqh_error() );
		} catch ( JsonException $failure ) {
			return self::tqh_reply( new WP_Error( 'tqh_portal_json', __( 'Submit a valid portal form.', 'torqueharbor' ) ) );
		}
	}

	/**
	 * Executes a fixed action with the actual enclosing actor and stable retry key.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual session-authorized mutation or preview.
	 * @return WP_REST_Response Actual domain outcome without raw saved records.
	 */
	public static function tqh_action( WP_REST_Request $request ): WP_REST_Response {
		try {
			$body = self::tqh_body( $request );
			TQH_Access::tqh_shape( $body, array( 'action', 'values' ) );
			$key = $request->get_header( 'x-tqh-key' );
			TQH_Data::tqh_require( is_string( $body['action'] ) && is_array( $body['values'] ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $key ) );
			return self::tqh_reply( self::tqh_dispatch( $body['action'], $body['values'], TQH_Public_Session::tqh_actor(), $key ) );
		} catch ( TQH_Domain_Exception $failure ) {
			return self::tqh_reply( $failure->tqh_error() );
		} catch ( JsonException $failure ) {
			return self::tqh_reply( new WP_Error( 'tqh_portal_json', __( 'Submit a valid portal form.', 'torqueharbor' ) ) );
		}
	}

	/**
	 * Parses only canonical nonnegative browser integers without float coercion.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual native control value.
	 * @param int   $minimum Optional. Inclusive lower bound. Default one.
	 * @return int Validated bounded native identity.
	 */
	public static function tqh_integer( mixed $value, int $minimum = 1 ): int {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^(0|[1-9][0-9]{0,17})$/D', $value ) );
		$integer = (int) $value;
		TQH_Data::tqh_require( $minimum <= $integer && (string) $integer === $value );
		return $integer;
	}

	/**
	 * Resolves the original owned booking selection without client-selected subjects.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual current booking identity.
	 * @param int       $revision Exact displayed booking revision.
	 * @param TQH_Actor $actor Actual customer or currently assigned authorized staff.
	 * @param string    $type Optional. Fixed booking or rental domain. Default booking.
	 * @return array|WP_Error Current canonical selection or stale/ownership failure.
	 */
	private static function tqh_reschedule_seed( int $id, int $revision, TQH_Actor $actor, string $type = 'booking' ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $revision, $actor, $type ): array {
				$booking = 'rental' === $type ? TQH_Rentals::tqh_access( $unit, $id, $actor ) : TQH_Bookings::tqh_access( $unit, 'booking', $id, $actor );
				TQH_Data::tqh_require( $revision === $booking['revision'] && 'scheduled' === $booking['status'] );
				$quote = $unit->tqh_get_record( 'quote', $booking['data']['quote_id'] );
				TQH_Data::tqh_require( null !== $quote && $quote['customer_id'] === $booking['customer_id'] && $quote['vehicle_id'] === $booking['vehicle_id'] && is_array( $quote['data']['selection'] ?? null ) );
				$selection                                        = $quote['data']['selection'];
				$selection[ 'reschedule_' . $type . '_id' ]       = $id;
				$selection[ 'reschedule_' . $type . '_revision' ] = $revision;
				$selection['service_id']                          = $booking['data']['service_id'];
				$selection['customer_id']                         = $booking['customer_id'];
				$selection['vehicle_id']                          = $booking['vehicle_id'];
				$selection['location_id']                         = $booking['location_id'];
				$selection['staff_id']                            = $booking['staff_id'];
				if ( 'rental' === $type ) {
					$selection['return_location_id'] = $booking['data']['return_location_id'];
				}
				$selection['start_at'] = '';
				$selection['end_at']   = '';
				return $selection;
			}
		);
	}

	/**
	 * Routes only explicit selected portal operations to existing domain producers.
	 *
	 * @since 1.0.0
	 * @param string    $action Fixed portal action, never a supplied bus command.
	 * @param array     $values Native control values; identities remain strict strings.
	 * @param TQH_Actor $actor Actual enclosing account or verified form session.
	 * @param string    $key Stable mutation identity; unchanged on ambiguous retries.
	 * @return array|WP_Error Safe outcome or actual authority/validation failure.
	 */
	public static function tqh_dispatch( string $action, array $values, TQH_Actor $actor, string $key ): array|WP_Error {
		$section = str_starts_with( $action, 'rental.' ) ? 'rentals' : ( str_starts_with( $action, 'booking.' ) || str_starts_with( $action, 'reschedule.' ) ? 'appointments' : ( str_starts_with( $action, 'maintenance.' ) ? 'maintenance' : ( 'schedule.save' === $action ? 'staff' : 'profile' ) ) );
		if ( ! TQH_Portal_Settings::tqh_enabled( $section ) ) {
			return new WP_Error( 'tqh_portal_disabled', __( 'This portal section is disabled. Contact the service team.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		if ( in_array( $action, array( 'reschedule.prepare', 'rental.prepare' ), true ) ) {
			return self::tqh_prepare_quote( $action, $values, $actor, $key );
		}
		$bus = tqh_plugin()->tqh_commands();
		if ( 'rental.detail' === $action ) {
			TQH_Access::tqh_shape( $values, array( 'id' ) );
			$page = TQH_Portal_Model::tqh_read( 'rentals', array( 'id' => self::tqh_integer( $values['id'] ) ), $actor, 1 );
			if ( is_wp_error( $page ) || ! $page['available'] ) {
				return is_wp_error( $page ) ? $page : new WP_Error( 'tqh_portal_producer', $page['context']['message'] );
			}
			TQH_Data::tqh_require( 1 === count( $page['items'] ) );
			return array( 'review_html' => TQH_Portal_View::tqh_rental_detail( $page['items'][0] ) );
		} elseif ( 'rental.quote' === $action ) {
			TQH_Access::tqh_shape( $values, array( 'id', 'revision', 'start_at', 'end_at' ), array( 'maps_prepared' ) );
			if ( ! class_exists( 'TQH_Rentals', false ) ) {
				return new WP_Error( 'tqh_portal_producer', __( 'Rental rescheduling is awaiting its authoritative service connection.', 'torqueharbor' ) );
			}
			$selection = self::tqh_reschedule_seed( self::tqh_integer( $values['id'] ), self::tqh_integer( $values['revision'] ), $actor, 'rental' );
			if ( is_wp_error( $selection ) ) {
				return $selection;
			}
			TQH_Data::tqh_require( is_string( $values['start_at'] ) && is_string( $values['end_at'] ) );
			$selection['start_at'] = $values['start_at'];
			$selection['end_at']   = $values['end_at'];
			$payload               = array( 'selection' => $selection );
			if ( isset( $values['maps_prepared'] ) ) {
				TQH_Data::tqh_require( is_string( $values['maps_prepared'] ) && class_exists( 'TQH_Maps_Consumers', false ) );
				$original = $values;
				unset( $original['maps_prepared'] );
				$payload = TQH_Maps_Consumers::tqh_open( $values['maps_prepared'], 'portal.' . $action, $original, $actor, $key );
			}
			$quote = $bus->tqh_execute( 'quotes.create', $payload, $actor, $key );
			if ( is_wp_error( $quote ) ) {
				return $quote;
			}
			$html = TQH_Portal_View::tqh_quote( $quote, $actor );
			return is_wp_error( $html ) ? $html : array( 'review_html' => $html );
		} elseif ( in_array( $action, array( 'rental.cancel', 'rental.reschedule' ), true ) ) {
			$required = 'rental.cancel' === $action ? array( 'id', 'revision', 'reason' ) : array( 'id', 'revision', 'quote_id', 'quote_revision', 'reason', 'accepted' );
			TQH_Access::tqh_shape( $values, $required, 'rental.reschedule' === $action ? array( 'booking_answers', 'driver_answers' ) : array() );
			foreach ( array( 'id', 'revision', 'quote_id', 'quote_revision' ) as $field ) {
				if ( isset( $values[ $field ] ) ) {
					$values[ $field ] = self::tqh_integer( $values[ $field ] );
				}
			}
			if ( 'rental.reschedule' === $action ) {
				TQH_Data::tqh_require( '1' === $values['accepted'] );
				unset( $values['accepted'] );
			}
			$result = $bus->tqh_execute( 'rentals.' . substr( $action, 7 ), $values, $actor, $key );
		} elseif ( 'profile.save' === $action ) {
			TQH_Access::tqh_shape( $values, array( 'id', 'revision', 'display_name', 'timezone' ) );
			$payload             = TQH_Catalog_Form::tqh_parse( array_intersect_key( $values, TQH_Access::tqh_profile_fields() ), TQH_Access::tqh_profile_fields() );
			$payload['id']       = self::tqh_integer( $values['id'], 0 );
			$payload['revision'] = self::tqh_integer( $values['revision'], 0 );
			$result              = $bus->tqh_execute( 'access.profile.save', $payload, $actor, $key );
		} elseif ( 'contact.save' === $action ) {
			TQH_Access::tqh_shape( $values, array( 'id', 'revision', 'name', 'email', 'phone', 'company', 'billing_address', 'custom_fields' ) );
			$values['id']       = self::tqh_integer( $values['id'] );
			$values['revision'] = self::tqh_integer( $values['revision'] );
			$result             = $bus->tqh_execute( 'customers.save', $values, $actor, $key );
		} elseif ( 'schedule.save' === $action ) {
			TQH_Access::tqh_shape( $values, array( 'resource_id', 'revision', 'section', 'values' ) );
			TQH_Data::tqh_require( is_string( $values['section'] ) && is_array( $values['values'] ) );
			$section = TQH_Access::tqh_schedule_section( $values['section'] );
			$fields  = array_intersect_key( TQH_Resource_Policy::tqh_fields(), array_flip( $section['fields'] ) );
			$payload = array(
				'resource_id' => self::tqh_integer( $values['resource_id'] ),
				'revision'    => self::tqh_integer( $values['revision'] ),
				'section'     => $values['section'],
				'values'      => TQH_Catalog_Form::tqh_parse( $values['values'], $fields ),
			);
			$result  = $bus->tqh_execute( 'access.staff_schedule.save', $payload, $actor, $key );
		} elseif ( in_array( $action, array( 'link.issue', 'verification.issue', 'verification.check' ), true ) ) {
			TQH_Access::tqh_shape( $values, array( 'customer_id' ), 'verification.check' === $action ? array( 'code' ) : array() );
			$id    = self::tqh_integer( $values['customer_id'] );
			$scope = 'tqh_portal_profile_' . $id;
			if ( 'link.issue' === $action ) {
				return TQH_Account_Links::tqh_issue( $id, $actor, $key );
			}
			if ( 'verification.issue' === $action ) {
				return TQH_Customer_Verification::tqh_issue( $id, $scope, $actor, $key );
			}
			return $bus->tqh_execute(
				'customers.verification.verify',
				array(
					'customer_id' => $id,
					'scope'       => $scope,
					'code'        => $values['code'] ?? '',
				),
				$actor,
				$key
			);
		} elseif ( 'maintenance.resolve' === $action ) {
			TQH_Access::tqh_shape( $values, array( 'due_id', 'revision', 'action', 'note' ) );
			$values['due_id']             = self::tqh_integer( $values['due_id'] );
			$values['revision']           = self::tqh_integer( $values['revision'] );
			$values['clear_rental_block'] = false;
			$result                       = $bus->tqh_execute( 'maintenance.due.resolve', $values, $actor, $key );
		} elseif ( in_array( $action, array( 'booking.cancel', 'booking.start', 'booking.no_show', 'booking.complete' ), true ) ) {
			TQH_Access::tqh_shape( $values, array( 'id', 'revision', 'reason' ), 'booking.cancel' === $action ? array( 'type' ) : array() );
			$values['id']       = self::tqh_integer( $values['id'] );
			$values['revision'] = self::tqh_integer( $values['revision'] );
			$result             = $bus->tqh_execute( 'bookings.' . substr( $action, 8 ), $values, $actor, $key );
		} elseif ( in_array( $action, array( 'reschedule.slots', 'reschedule.quote' ), true ) ) {
			$extra = 'reschedule.slots' === $action ? array( 'date', 'cursor' ) : array( 'start_at', 'maps_prepared' );
			TQH_Access::tqh_shape( $values, array( 'id', 'revision' ), $extra );
			$selection = self::tqh_reschedule_seed( self::tqh_integer( $values['id'] ), self::tqh_integer( $values['revision'] ), $actor );
			if ( is_wp_error( $selection ) ) {
				return $selection;
			}
			if ( 'reschedule.slots' === $action ) {
				TQH_Data::tqh_require( is_string( $values['date'] ?? null ) && is_string( $values['cursor'] ?? '' ) );
				return TQH_Available_Slots::tqh_find( $selection, $values['date'], $actor, $values['cursor'] ?? '' );
			}
			TQH_Data::tqh_require( is_string( $values['start_at'] ?? null ) );
			$selection['start_at'] = $values['start_at'];
			$payload               = array( 'selection' => $selection );
			if ( isset( $values['maps_prepared'] ) ) {
				TQH_Data::tqh_require( is_string( $values['maps_prepared'] ) && class_exists( 'TQH_Maps_Consumers', false ) );
				$original = $values;
				unset( $original['maps_prepared'] );
				$payload = TQH_Maps_Consumers::tqh_open( $values['maps_prepared'], 'portal.' . $action, $original, $actor, $key );
			}
			$quote = $bus->tqh_execute( 'quotes.create', $payload, $actor, $key );
			if ( is_wp_error( $quote ) ) {
				return $quote;
			}
			$html = TQH_Portal_View::tqh_quote( $quote, $actor );
			if ( is_wp_error( $html ) ) {
				return $html;
			}
			$quote['review_html'] = $html;
			return $quote;
		} elseif ( 'reschedule.confirm' === $action ) {
			TQH_Access::tqh_shape( $values, array( 'id', 'revision', 'quote_id', 'quote_revision', 'reason', 'accepted' ), array( 'booking_answers' ) );
			TQH_Data::tqh_require( '1' === $values['accepted'] );
			unset( $values['accepted'] );
			foreach ( array( 'id', 'revision', 'quote_id', 'quote_revision' ) as $field ) {
				$values[ $field ] = self::tqh_integer( $values[ $field ] );
			}
			$result = $bus->tqh_execute( 'bookings.reschedule', $values, $actor, $key );
		} else {
			return new WP_Error( 'tqh_portal_action', __( 'Choose an available portal action.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'status'  => 'committed',
			'message' => __( 'Your change was saved. Reload the current section to see its latest state.', 'torqueharbor' ),
		);
	}
	/**
	 * Prepares only the actual owned original selection before quote submission.
	 *
	 * @since 1.0.0
	 * @param string    $action Fixed reschedule.prepare or rental.prepare action.
	 * @param array     $values Original typed owner form, without replacement identities.
	 * @param TQH_Actor $actor Actual enclosing owner or verified session.
	 * @param string    $key Original subsequent quote operation identity.
	 * @return array|WP_Error Exact signed prepared payload or safe failure.
	 */
	private static function tqh_prepare_quote( string $action, array $values, TQH_Actor $actor, string $key ): array|WP_Error {
		$rental = 'rental.prepare' === $action;
		TQH_Access::tqh_shape( $values, $rental ? array( 'id', 'revision', 'start_at', 'end_at' ) : array( 'id', 'revision', 'start_at' ) );
		$selection = self::tqh_reschedule_seed( self::tqh_integer( $values['id'] ), self::tqh_integer( $values['revision'] ), $actor, $rental ? 'rental' : 'booking' );
		if ( $selection instanceof WP_Error ) {
			return $selection;
		}
		TQH_Data::tqh_require( is_string( $values['start_at'] ) && ( ! $rental || is_string( $values['end_at'] ) ) && class_exists( 'TQH_Maps_Consumers', false ) );
		$selection['start_at'] = $values['start_at'];
		if ( $rental ) {
			$selection['end_at'] = $values['end_at'];
		}
		$prepared = TQH_Maps_Consumers::tqh_prepare( $selection, $actor );
		if ( $prepared instanceof WP_Error ) {
			return $prepared;
		}
		$purpose = $rental ? 'portal.rental.quote' : 'portal.reschedule.quote';
		return array(
			'prepared' => TQH_Maps_Consumers::tqh_seal( $purpose, $values, array( 'selection' => $prepared['selection'] ), $actor, $key ),
			'state'    => $prepared['state'],
		);
	}
}
