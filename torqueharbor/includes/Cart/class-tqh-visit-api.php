<?php
/**
 * Fixed same-origin customer actions for actual package and grouped visit records.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Captures actual session identity and keeps arbitrary commands off the network.
 *
 * @since 1.0.0
 */
final class TQH_Visit_API {
	/**
	 * Fixed customer operations; administrative definitions have no public route.
	 *
	 * @var array<string,string>
	 */
	private const TQH_COMMANDS = array(
		'package-purchase'    => 'packages.purchase',
		'package-redeem'      => 'packages.redeem',
		'package-refresh'     => 'packages.refresh',
		'package-cancel'      => 'packages.cancel',
		'cart-create'         => 'cart.create',
		'cart-save-item'      => 'cart.item.save',
		'cart-remove-item'    => 'cart.item.remove',
		'cart-checkout'       => 'cart.checkout',
		'cart-apply-discount' => 'cart.discount.apply',
		'series-prepare'      => 'recurrence.prepare',
		'series-commit'       => 'recurrence.commit',
		'series-cancel'       => 'recurrence.cancel',
		'compound-commit'     => 'compound.commit',
		'compound-reschedule' => 'compound.reschedule',
		'waitlist-join'       => 'waitlist.join',
		'waitlist-cancel'     => 'waitlist.cancel',
		'waitlist-accept'     => 'waitlist.accept',
	);

	/**
	 * Registers explicit operations using the existing current session boundary.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_routes(): void {
		foreach ( array_merge( array( 'read', 'maps-prepare', 'cart-review', 'series-preview', 'compound-preview', 'compound-reschedule-preview' ), array_keys( self::TQH_COMMANDS ) ) as $operation ) {
			register_rest_route(
				'torqueharbor/v1',
				'/visits/' . $operation,
				array(
					'methods'             => 'POST',
					'permission_callback' => array( __CLASS__, 'tqh_permission' ),
					'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response|WP_Error => self::tqh_dispatch( $operation, $request ),
				)
			);
		}
	}

	/**
	 * Requires actual same-origin identity and CSRF validation.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual HTTP request.
	 * @return true|WP_Error Actual permission result.
	 */
	public static function tqh_permission( WP_REST_Request $request ): true|WP_Error {
		if ( ! class_exists( 'TQH_Public_Session' ) ) {
			return new WP_Error( 'tqh_visit_session', __( 'The customer session is unavailable. Contact the service provider.', 'torqueharbor' ), array( 'status' => 503 ) );
		}
		return TQH_Public_Session::tqh_permission( $request );
	}

	/**
	 * Dispatches one known route with typed input and a durable mutation key.
	 *
	 * @since 1.0.0
	 * @param string          $operation Fixed registered operation.
	 * @param WP_REST_Request $request Actual authenticated same-origin request.
	 * @return WP_REST_Response|WP_Error Safe result.
	 */
	private static function tqh_dispatch( string $operation, WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$raw = $request->get_json_params();
			TQH_Data::tqh_require( is_array( $raw ) );
			$actor = TQH_Public_Session::tqh_actor();
			if ( 'read' === $operation ) {
				TQH_Bookings::tqh_keys( $raw, array( 'section', 'filters', 'limit', 'offset' ) );
				TQH_Data::tqh_require( is_string( $raw['section'] ) && is_array( $raw['filters'] ) && is_int( $raw['limit'] ) && is_int( $raw['offset'] ) );
				$result = TQH_Visit_Model::tqh_read( $raw['section'], $raw['filters'], $actor, $raw['limit'], $raw['offset'] );
			} elseif ( 'maps-prepare' === $operation ) {
				TQH_Bookings::tqh_keys( $raw, array( 'operation', 'input' ) );
				TQH_Data::tqh_require( is_string( $raw['operation'] ) && is_array( $raw['input'] ) );
				$result = TQH_Maps_Consumers::tqh_prepare_visit( $raw['operation'], $raw['input'], $actor );
			} elseif ( isset( self::TQH_COMMANDS[ $operation ] ) ) {
				$key = $request->get_header( 'x-tqh-idempotency-key' );
				TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
				$result = tqh_plugin()->tqh_commands()->tqh_execute( self::TQH_COMMANDS[ $operation ], $raw, $actor, $key );
				if ( is_array( $result ) ) {
					$result = self::tqh_receipt( $result );
				}
			} else {
				$result = tqh_plugin()->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_preview( $unit, $operation, $raw, $actor ) );
			}
			if ( $result instanceof WP_Error ) {
				return $result;
			}
			$response = new WP_REST_Response( $result );
			$response->header( 'Cache-Control', 'no-store, private' );
			return $response;
		} catch ( TQH_Domain_Exception $error ) {
			return $error->tqh_error();
		}
	}

	/**
	 * Previews only actual current quotes and supplied trusted allocation facts.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Consistent read-only unit.
	 * @param string           $operation Fixed preview name.
	 * @param array            $raw Typed request.
	 * @param TQH_Actor        $actor Actual captured owner/manager.
	 * @return array Current review.
	 */
	public static function tqh_preview( TQH_Unit_Of_Work $unit, string $operation, array $raw, TQH_Actor $actor ): array {
		if ( 'cart-review' === $operation ) {
			TQH_Bookings::tqh_keys( $raw, array( 'id', 'revision', 'discount_code' ) );
			$cart = TQH_Visit_Values::tqh_owned( $unit, 'visit_cart', TQH_Visit_Values::tqh_int( $raw['id'] ), $actor, TQH_Visit_Values::tqh_int( $raw['revision'] ) );
			return TQH_Cart::tqh_review_in_unit( $unit, $cart, $actor, TQH_Visit_Values::tqh_text( $raw['discount_code'], 190 ) );
		}
		if ( 'series-preview' === $operation ) {
			TQH_Bookings::tqh_keys( $raw, array( 'specification', 'selection', 'alternatives' ), array( 'maps_proofs' ) );
			TQH_Data::tqh_require( is_array( $raw['specification'] ) && is_array( $raw['selection'] ) && is_array( $raw['alternatives'] ) && is_array( $raw['maps_proofs'] ?? array() ) );
			return TQH_Recurrence::tqh_preview_in_unit( $unit, $raw['specification'], $raw['selection'], $raw['alternatives'], $actor, $raw['maps_proofs'] ?? array() );
		}
		if ( 'compound-reschedule-preview' === $operation ) {
			TQH_Bookings::tqh_keys( $raw, array( 'id', 'revision', 'definition_id', 'definition_revision', 'choices' ) );
			TQH_Data::tqh_require( is_array( $raw['choices'] ) );
			return TQH_Compound_Booking::tqh_preview_reschedule( $unit, TQH_Visit_Values::tqh_int( $raw['id'] ), TQH_Visit_Values::tqh_int( $raw['revision'] ), TQH_Visit_Values::tqh_int( $raw['definition_id'] ), TQH_Visit_Values::tqh_int( $raw['definition_revision'] ), $raw['choices'], $actor );
		}
		TQH_Data::tqh_require( 'compound-preview' === $operation );
		TQH_Bookings::tqh_keys( $raw, array( 'definition_id', 'definition_revision', 'choices' ) );
		TQH_Data::tqh_require( is_array( $raw['choices'] ) );
		return TQH_Compound_Visits::tqh_plan_in_unit( $unit, TQH_Visit_Values::tqh_int( $raw['definition_id'] ), TQH_Visit_Values::tqh_int( $raw['definition_revision'] ), $raw['choices'], $actor );
	}

	/**
	 * Returns a minimal committed receipt; detail is fetched through owned models.
	 *
	 * @since 1.0.0
	 * @param array $result Actual committed result containing domain records.
	 * @return array Safe identities and explicit payment scope only.
	 */
	public static function tqh_receipt( array $result ): array {
		$records = array();
		$walk    = static function ( array $value ) use ( &$walk, &$records ): void {
			if ( isset( $value['type'], $value['id'], $value['revision'] ) && is_string( $value['type'] ) && is_int( $value['id'] ) && is_int( $value['revision'] ) ) {
				$records[ $value['type'] . ':' . $value['id'] ] = array_intersect_key( $value, array_flip( array( 'type', 'id', 'revision', 'label', 'status', 'currency', 'amount_minor' ) ) );
				return;
			}
			foreach ( $value as $child ) {
				if ( is_array( $child ) ) {
					$walk( $child );
				}
			}
		};
		$walk( $result );
		return array(
			'committed'              => true,
			'records'                => array_values( $records ),
			'account_id'             => $result['account_id'] ?? 0,
			'collection_account_ids' => $result['collection_account_ids'] ?? array(),
			'payment_scope'          => $result['payment_scope'] ?? null,
		);
	}
}
